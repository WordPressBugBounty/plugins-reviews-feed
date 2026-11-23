<?php

namespace SmashBalloon\Reviews\Tests\Unit\Invitations;

require_once __DIR__ . '/InvitationsDbTestCase.php';

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use SmashBalloon\Reviews\Pro\Integrations\Invitations\Form\ReviewFormEndpoint;
use SmashBalloon\Reviews\Pro\Integrations\Invitations\InvitationScheduler;
use SmashBalloon\Reviews\Pro\Integrations\Invitations\InvitationSender;
use SmashBalloon\Reviews\Pro\Integrations\Invitations\InvitationsRepository;
use SmashBalloon\Reviews\Pro\Integrations\Invitations\InviteTarget;
use SmashBalloon\Reviews\Pro\Integrations\Invitations\OptOut;
use SmashBalloon\Reviews\Pro\Integrations\Invitations\Platforms;
use SmashBalloon\Reviews\Pro\Integrations\Invitations\Privacy;
use SmashBalloon\Reviews\Pro\Integrations\Invitations\Triggers\EddTrigger;
use SmashBalloon\Reviews\Pro\Integrations\Invitations\Triggers\WooCommerceTrigger;

/**
 * Review round 4 on sb-reviews #545 (the audit and the adversarial QA pass):
 * refunded or cancelled orders are not invited (F1), WooCommerce's own request holds every
 * WooCommerce destination (F2), renewals and repeat buyers inside the cap are not invited (A2/F3),
 * retention strips form submissions (A1), unsubscribe links carry their own key and a front-end URL
 * (A4, A5), and an open form link with nowhere to save says so first (F4).
 */
class InvitationsReviewRound4Test extends InvitationsDbTestCase
{
	protected function tearDown(): void
	{
		$GLOBALS['sbr_test_actions'] = array();
		$_GET                        = array();
		$_POST                       = array();
		parent::tearDown();
	}

	/**
	 * @return InvitationsRepository&object
	 */
	private function recording_repository()
	{
		return new class extends InvitationsRepository {
			/** @var array<int, array<int, mixed>> */
			public $calls = array();

			/** @var bool */
			public $recent = false;

			public function claim($id)
			{
				return true;
			}

			public function has_opted_out($email_hash)
			{
				return false;
			}

			public function invited_since($email_hash, $since)
			{
				$this->calls[] = array( 'invited_since', $since );

				return $this->recent;
			}

			public function set_status($id, $status, $reason = '')
			{
				$this->calls[] = array( 'status', $status, $reason );

				return true;
			}

			public function withdraw_for_order($order_ref, $reason)
			{
				$this->calls[] = array( 'withdraw', $order_ref, $reason );

				return 1;
			}

			public function schedule(array $data)
			{
				$this->calls[] = array( 'schedule', $data );

				return 1;
			}
		};
	}

	/**
	 * @param array<string, mixed> $settings
	 *
	 * @return void
	 */
	private function elite_on(array $settings = array())
	{
		require_once __DIR__ . '/fixtures/elite.php';
		sbr_test_set_tier(3);
		$GLOBALS['wp_options_mock']['sbr_invitations_settings'] = array_merge(array( 'enabled' => true, 'delay_days' => 7 ), $settings);
	}

	/**
	 * @param array<string, mixed> $extra
	 *
	 * @return array<string, mixed>
	 */
	private function purchase(array $extra = array())
	{
		return array_merge(
			array(
				'platform'      => 'woo',
				'order_ref'     => 'woo:9',
				'email'         => 'buyer@example.com',
				'customer_name' => 'Ana',
				'user_id'       => 0,
				'items'         => array( array( 'id' => 5, 'name' => 'Mug' ) ),
				'consent'       => null,
			),
			$extra
		);
	}

	/**
	 * @param object $repository
	 *
	 * @return array<string, mixed>|null The scheduled row.
	 */
	private static function scheduled_row($repository)
	{
		foreach ($repository->calls as $call) {
			if ($call[0] === 'schedule') {
				return $call[1];
			}
		}

		return null;
	}

	// ── F1: the order is re-read ─────────────────────────────────────────

	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	public function test_only_a_sale_that_still_stands_counts_as_completed()
	{
		require_once __DIR__ . '/fixtures/order-status.php';

		$this->assertNull(Platforms::order_still_completed(''), 'A row with no order reference is not judged.');
		$this->assertNull(Platforms::order_still_completed('shop:1'));

		// A deny-list: moving an order back to processing or on to a shipping plugin's status keeps the sale.
		$expect = array(
			'completed'  => true,
			'processing' => true,
			'on-hold'    => true,
			'delivered'  => true,
			'refunded'   => false,
			'cancelled'  => false,
			'failed'     => false,
			'trash'      => false,
		);

		foreach ($expect as $status => $ok) {
			$GLOBALS['sbr_test_woo_status'] = $status;
			$this->assertSame($ok, Platforms::order_still_completed('woo:5'), "woo {$status}");
		}

		unset($GLOBALS['sbr_test_woo_status']);
		$this->assertFalse(Platforms::order_still_completed('woo:5'), 'A deleted WooCommerce order.');

		$edd = array(
			'complete'           => true,
			'publish'            => true,
			'partially_refunded' => true,
			'refunded'           => false,
			'revoked'            => false,
			'failed'             => false,
			'abandoned'          => false,
		);

		foreach ($edd as $status => $ok) {
			$GLOBALS['sbr_test_edd_status'] = $status;
			$this->assertSame($ok, Platforms::order_still_completed('edd:7'), "edd {$status}");
		}

		$GLOBALS['sbr_test_edd_status'] = false;
		$this->assertFalse(Platforms::order_still_completed('edd:7'), 'A deleted EDD payment.');
	}

	public function test_a_store_plugin_that_is_not_loaded_is_unknown_not_refunded()
	{
		// No WooCommerce or EDD functions in this process: a deactivated store must not wipe the queue.
		$this->assertFalse(function_exists('wc_get_order'));
		$this->assertNull(Platforms::order_still_completed('woo:5'));
		$this->assertNull(Platforms::order_still_completed('edd:7'));

		$repository                   = $this->recording_repository();
		$mailed                       = 0;
		$GLOBALS['sbr_test_mail_spy'] = static function () use (&$mailed) {
			$mailed++;

			return true;
		};

		( new InvitationSender($repository) )->send(
			array( 'id' => 3, 'email' => 'buyer@example.com', 'email_hash' => 'h', 'order_ref' => 'woo:5', 'target_url' => 'https://shop.test/p#reviews' )
		);

		$this->assertSame(1, $mailed, 'Sent, as before the order check existed.');
		$this->assertNotContains(array( 'status', InvitationsRepository::STATUS_SUPPRESSED, InviteTarget::REASON_ORDER_NOT_COMPLETED ), $repository->calls);
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	public function test_a_refunded_order_is_withdrawn_at_send_time_and_not_mailed()
	{
		require_once __DIR__ . '/fixtures/order-status.php';
		$GLOBALS['sbr_test_woo_status'] = 'refunded';
		$repository                     = $this->recording_repository();
		$mailed                         = 0;
		$GLOBALS['sbr_test_mail_spy']   = static function () use (&$mailed) {
			$mailed++;

			return true;
		};

		$sent = ( new InvitationSender($repository) )->send(
			array( 'id' => 3, 'email' => 'buyer@example.com', 'email_hash' => 'h', 'order_ref' => 'woo:5', 'target_url' => 'https://shop.test/p#reviews' )
		);

		$this->assertFalse($sent);
		$this->assertSame(0, $mailed);
		$this->assertSame(array( 'status', InvitationsRepository::STATUS_SUPPRESSED, InviteTarget::REASON_ORDER_NOT_COMPLETED ), $repository->calls[0]);
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	public function test_a_completed_order_is_still_mailed()
	{
		require_once __DIR__ . '/fixtures/order-status.php';
		$GLOBALS['sbr_test_woo_status'] = 'completed';
		$repository                     = $this->recording_repository();
		$mailed                         = 0;
		$GLOBALS['sbr_test_mail_spy']   = static function () use (&$mailed) {
			$mailed++;

			return true;
		};

		$sent = ( new InvitationSender($repository) )->send(
			array( 'id' => 3, 'email' => 'buyer@example.com', 'email_hash' => 'h', 'order_ref' => 'woo:5', 'target_url' => 'https://shop.test/p#reviews' )
		);

		$this->assertTrue($sent);
		$this->assertSame(1, $mailed);
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	public function test_a_refund_or_cancel_withdraws_the_waiting_invitation_and_a_completion_does_not()
	{
		require_once __DIR__ . '/fixtures/order-status.php';
		$this->elite_on();

		$repository = $this->recording_repository();
		$woo        = new WooCommerceTrigger();
		$woo->set_repository($repository);

		$woo->on_status_change(5, 'completed', 'refunded');
		$woo->on_status_change(6, 'completed', 'cancelled');
		$woo->on_status_change(8, 'processing', 'completed');
		$woo->on_status_change(11, 'completed', 'processing');
		$woo->on_status_change(12, 'completed', 'on-hold');

		$edd = new EddTrigger();
		$edd->set_repository($repository);

		$edd->on_status_change(7, 'refunded', 'complete');
		$edd->on_status_change(9, 'partially_refunded', 'complete');
		$edd->on_status_change(10, 'complete', 'pending');
		$edd->on_status_change(13, 'revoked', 'complete');

		$this->assertSame(
			array(
				array( 'withdraw', 'woo:5', InviteTarget::REASON_ORDER_NOT_COMPLETED ),
				array( 'withdraw', 'woo:6', InviteTarget::REASON_ORDER_NOT_COMPLETED ),
				array( 'withdraw', 'edd:7', InviteTarget::REASON_ORDER_NOT_COMPLETED ),
				array( 'withdraw', 'edd:13', InviteTarget::REASON_ORDER_NOT_COMPLETED ),
			),
			$repository->calls
		);
	}

	public function test_both_triggers_listen_for_status_changes()
	{
		$GLOBALS['sbr_test_actions'] = array();

		( new WooCommerceTrigger() )->register();
		( new EddTrigger() )->register();

		$this->assertSame('on_status_change', $GLOBALS['sbr_test_actions']['woocommerce_order_status_changed'][0]['callback'][1] ?? null);
		$this->assertSame('on_status_change', $GLOBALS['sbr_test_actions']['edd_update_payment_status'][0]['callback'][1] ?? null);
	}

	// ── F2: WooCommerce's own request holds every WooCommerce destination ──

	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	public function test_the_native_request_holds_the_form_destination_and_the_guest_fallback()
	{
		require_once __DIR__ . '/fixtures/woo-only.php';
		$this->elite_on(array( 'woo_target' => 'form' ));
		require_once __DIR__ . '/fixtures/woo-native-request.php';

		$scheduler = new InvitationScheduler($this->recording_repository());

		$this->assertSame(InviteTarget::REASON_WOO_NATIVE, $scheduler->decide('woo', array( array( 'id' => 5, 'name' => 'Mug' ) ), 3)['target']->reason(), 'Review form.');

		$GLOBALS['wp_options_mock']['sbr_invitations_settings']['woo_target'] = 'product';
		$GLOBALS['wp_options_mock']['woocommerce_review_rating_verification_required'] = 'yes';
		$this->assertSame(InviteTarget::REASON_WOO_NATIVE, $scheduler->decide('woo', array( array( 'id' => 5, 'name' => 'Mug' ) ), 0)['target']->reason(), 'Guest sent to the form.');

		$this->assertNotSame(InviteTarget::REASON_WOO_NATIVE, $scheduler->decide('edd', array( array( 'id' => 5, 'name' => 'Ebook' ) ), 0)['target']->reason(), 'EDD is not WooCommerce.');
	}

	// ── A2 / F3: renewals and the per-address cap ──────────────────────

	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	public function test_a_renewal_is_not_invited()
	{
		$this->elite_on(array( 'woo_target' => 'form' ));
		$repository = $this->recording_repository();

		( new InvitationScheduler($repository) )->schedule_for_purchase($this->purchase(array( 'renewal' => true )));

		$row = self::scheduled_row($repository);
		$this->assertSame(InvitationsRepository::STATUS_SUPPRESSED, $row['status'] ?? null);
		$this->assertSame(InviteTarget::REASON_RENEWAL, $row['suppress_reason'] ?? null);
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	public function test_an_address_invited_in_the_last_30_days_is_not_invited_again()
	{
		$this->elite_on(array( 'woo_target' => 'form' ));
		$repository         = $this->recording_repository();
		$repository->recent = true;

		( new InvitationScheduler($repository) )->schedule_for_purchase($this->purchase());

		$row = self::scheduled_row($repository);
		$this->assertSame(InviteTarget::REASON_RECENTLY_INVITED, $row['suppress_reason'] ?? null);

		$since = strtotime($repository->calls[0][1] . ' UTC');
		$this->assertEqualsWithDelta(time() - 30 * DAY_IN_SECONDS, $since, 5, 'The window is 30 days back.');
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	public function test_the_filter_can_turn_the_cap_off()
	{
		$this->elite_on(array( 'woo_target' => 'form' ));
		$GLOBALS['wp_filter_mock']['sbr_invitations_frequency_days'] = 0;
		$repository         = $this->recording_repository();
		$repository->recent = true;

		( new InvitationScheduler($repository) )->schedule_for_purchase($this->purchase());

		$this->assertNotSame(InviteTarget::REASON_RECENTLY_INVITED, self::scheduled_row($repository)['suppress_reason'] ?? '');
		$this->assertSame(array(), array_filter($repository->calls, static function ($call) {
			return $call[0] === 'invited_since';
		}));
	}

	// ── A1: retention reaches form submissions ─────────────────────────

	public function test_old_form_submissions_lose_the_address_and_order_and_keep_the_review()
	{
		$this->db()->rows = array(
			array( 'id' => 1, 'submission_id' => 'sbr-1', 'json_data' => wp_json_encode(array( 'email' => 'b@example.com', 'order_ref' => 'woo:9', 'text' => 'Great mug' )) ),
			array( 'id' => 2, 'submission_id' => 'sbr-2', 'json_data' => wp_json_encode(array( 'text' => 'Already clean' )) ),
		);

		$changed = ( new Privacy() )->prune_submissions(180);

		$this->assertSame(1, $changed);

		$first = $this->db()->updates[0];
		$this->assertSame(array( 'id' => 1 ), $first['where']);
		$this->assertSame(array( 'text' => 'Great mug' ), json_decode($first['data']['json_data'], true));

		// The lookup itself (later queries overwrite last_get_results_sql when rows match).
		$this->db()->rows = array();
		( new Privacy() )->prune_submissions(180);
		$this->assertStringContainsString('plugin = %s AND date < %s', $this->db()->last_get_results_sql);
		$this->assertSame('sbr', $this->db()->last_args[0]);
	}

	// ── A4 / A5: the unsubscribe link ──────────────────────────────────

	public function test_the_unsubscribe_link_is_signed_with_its_own_key_on_the_front_end()
	{
		$key = str_repeat('k', 64);
		$GLOBALS['wp_options_mock'][ OptOut::KEY_OPTION ] = $key;
		$hash = hash('sha256', 'buyer@example.com');

		$this->assertSame(hash_hmac('sha256', $hash, $key), OptOut::token($hash));
		$this->assertNotSame(hash_hmac('sha256', $hash, wp_salt('auth')), OptOut::token($hash), 'Rotating salts must not break sent links.');

		$url = OptOut::url($hash);
		$this->assertStringStartsWith(home_url('/'), $url);
		$this->assertStringNotContainsString('wp-admin', $url);
		$this->assertStringContainsString(OptOut::QUERY_VAR . '=1', $url);
		$this->assertTrue(( new OptOut() )->is_valid($hash, OptOut::token($hash)));
		$this->assertTrue(( new OptOut() )->is_valid($hash, hash_hmac('sha256', $hash, wp_salt('auth'))), 'Links signed before the key existed still work.');
		$this->assertFalse(( new OptOut() )->is_valid($hash, hash_hmac('sha256', $hash, 'someone-elses-key')));
	}

	public function test_the_front_end_flag_reaches_the_handler_and_admin_post_still_does()
	{
		$GLOBALS['sbr_test_actions'] = array();
		$optout                      = new class extends OptOut {
			/** @var int */
			public $handled = 0;

			public function handle()
			{
				$this->handled++;
			}
		};

		$optout->register();
		$this->assertArrayHasKey('admin_post_nopriv_' . OptOut::ACTION, $GLOBALS['sbr_test_actions'], 'Links already in inboxes.');
		$this->assertSame('maybe_handle', $GLOBALS['sbr_test_actions']['template_redirect'][0]['callback'][1] ?? null);

		$optout->maybe_handle();
		$this->assertSame(0, $optout->handled, 'No flag, no handling.');

		$_GET[ OptOut::QUERY_VAR ] = '1';
		$optout->maybe_handle();
		$this->assertSame(1, $optout->handled);
	}

	public function test_a_key_is_created_once_without_overwriting_one_that_exists()
	{
		OptOut::key();

		$insert = (string) end($this->db()->queries);
		$this->assertStringContainsString('INSERT IGNORE', $insert);
		$this->assertStringContainsString(OptOut::KEY_OPTION, $insert);
	}

	// ── A5 / F4: the review form ───────────────────────────────────────

	public function test_the_form_posts_to_the_front_end_and_is_handled_there()
	{
		$this->assertSame(home_url('/'), ReviewFormEndpoint::action_url());

		$endpoint = new class extends ReviewFormEndpoint {
			/** @var int */
			public $submitted = 0;

			public function handle_submit()
			{
				$this->submitted++;
				throw new \RuntimeException('submitted');
			}
		};

		$_POST = array(
			'action' => ReviewFormEndpoint::ACTION,
			'token'  => str_repeat('a', 43),
		);

		try {
			$endpoint->maybe_render();
		} catch (\RuntimeException $e) {
			$this->assertSame('submitted', $e->getMessage());
		}

		$this->assertSame(1, $endpoint->submitted);
	}

	public function test_an_open_link_with_no_collection_to_save_into_is_paused_before_the_buyer_writes()
	{
		$endpoint = new class extends ReviewFormEndpoint {
			/**
			 * @param string $state
			 *
			 * @return string
			 */
			public function paused($state)
			{
				return $this->paused_if_unsavable($state);
			}
		};

		$this->assertSame('paused', $endpoint->paused('ok'), 'No collection is connected in this test.');
		$this->assertSame('used', $endpoint->paused('used'), 'Only an open link is paused.');
		$this->assertSame('invalid', $endpoint->paused('invalid'));
	}
}
