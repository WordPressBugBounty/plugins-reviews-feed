<?php

namespace SmashBalloon\Reviews\Tests\Unit\Invitations;

require_once __DIR__ . '/InvitationsDbTestCase.php';

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use SmashBalloon\Reviews\Pro\Integrations\Invitations\Admin\ActivityStore;
use SmashBalloon\Reviews\Pro\Integrations\Invitations\InvitationScheduler;
use SmashBalloon\Reviews\Pro\Integrations\Invitations\InvitationSender;
use SmashBalloon\Reviews\Pro\Integrations\Invitations\InvitationsRepository;
use SmashBalloon\Reviews\Pro\Integrations\Invitations\InviteTarget;

/**
 * SBR-157 browser QA, round 2: Activity search by the order number it shows, a handled row dated by
 * when it was handled, a reinstated order invited again, and a disputed EDD payment kept waiting.
 */
class InvitationsQaRound2Test extends InvitationsDbTestCase
{
	public function test_an_order_number_typed_as_the_table_shows_it_finds_the_order()
	{
		$this->assertSame('woo:2055', ActivityStore::order_search('#2055'));
		$this->assertSame('edd:1046', ActivityStore::order_search('EDD-1046'));
		$this->assertSame('edd:1046', ActivityStore::order_search('edd-1046'));
		$this->assertSame('2055', ActivityStore::order_search('2055'), 'a bare number still matches either store');
		$this->assertSame('#20 55', ActivityStore::order_search('#20 55'));

		( new ActivityStore() )->tab_page('sent', '#2055', 1);

		$this->assertStringContainsString('"%woo:2055%"', $this->db()->last_get_results_sql);
	}

	public function test_the_drawer_shows_the_buyers_line_breaks_and_a_literal_less_than()
	{
		$this->db()->rows = array(
			array( 'submission_id' => 'sbr-invitations-7', 'rating' => '4', 'content' => 'Good &lt;3 really. Second line.', 'json_data' => wp_json_encode(array( 'title' => 'Size &lt; M', 'text' => "Good <3 really.\nSecond line." )) ),
			array( 'submission_id' => 'sbr-invitations-8', 'rating' => '5', 'content' => 'Older row &amp; no copy', 'json_data' => '{"title":""}' ),
		);

		$reviews = ( new ActivityStore() )->reviews_for(array( 7, 8 ));

		$this->assertSame("Good <3 really.\nSecond line.", $reviews[7]['text'], 'the form\'s own copy, line breaks kept');
		$this->assertSame('Size < M', $reviews[7]['title']);
		$this->assertSame('Older row & no copy', $reviews[8]['text'], 'without a copy: the stored content, decoded');
	}

	public function test_a_cancelled_row_is_dated_when_it_was_cancelled_not_when_it_would_have_sent()
	{
		( new ActivityStore() )->cancel(3);

		// A missing key would read as now: strtotime(' UTC') is the current time.
		$this->assertArrayHasKey('scheduled_for', $this->db()->updates[0]['data']);
		$this->assertEqualsWithDelta(time(), strtotime($this->db()->updates[0]['data']['scheduled_for'] . ' UTC'), 5);
	}

	public function test_a_withdrawn_or_opted_out_row_is_dated_when_it_was_decided()
	{
		$repository = new InvitationsRepository();
		$repository->withdraw_for_order('woo:9', InviteTarget::REASON_ORDER_NOT_COMPLETED);
		$repository->cancel_scheduled_for(str_repeat('a', 64));

		$this->assertStringContainsString('SET status = %s, suppress_reason = %s, scheduled_for = %s WHERE order_ref', $this->db()->queries[0]);
		$this->assertStringContainsString('SET status = %s, scheduled_for = %s WHERE email_hash', $this->db()->queries[1]);
		$this->assertStringContainsString(gmdate('Y-m-d H:'), $this->db()->queries[0]);
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	public function test_a_reinstated_order_is_invited_again_but_an_owner_cancel_is_kept()
	{
		require_once __DIR__ . '/fixtures/elite.php';
		sbr_test_set_tier(3);
		$GLOBALS['wp_options_mock']['sbr_invitations_settings'] = array( 'enabled' => true, 'woo_enabled' => true, 'setup_step' => 4 );
		$repository = new class extends InvitationsRepository {
			/** @var array<int, string> */
			public $calls = array();

			public function release_withdrawn($order_ref)
			{
				$this->calls[] = 'release:' . $order_ref;

				return 1;
			}

			public function schedule(array $data)
			{
				$this->calls[] = 'schedule:' . $data['order_ref'];

				return 7;
			}

			public function has_opted_out($email_hash)
			{
				return false;
			}

			public function invited_since($email_hash, $since)
			{
				return false;
			}
		};

		( new InvitationScheduler($repository) )->schedule_for_purchase(array( 'order_ref' => 'woo:41', 'platform' => 'woo', 'email' => 'b@example.com', 'items' => array() ));

		$this->assertSame(array( 'release:woo:41', 'schedule:woo:41' ), $repository->calls, 'the withdrawn row goes first, so uniq_invite takes the new one');

		( new InvitationsRepository() )->release_withdrawn('woo:41');
		$sql = (string) end($this->db()->queries);
		$this->assertStringContainsString('DELETE FROM', $sql);
		$this->assertStringContainsString('"woo:41","suppressed","order_not_completed"', $sql, 'only a row the order\'s undoing withdrew');
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	public function test_a_disputed_edd_payment_waits_a_day_instead_of_being_withdrawn_or_sent()
	{
		require_once __DIR__ . '/fixtures/order-status.php';
		$GLOBALS['sbr_test_edd_status'] = 'on_hold';
		$repository = new class extends InvitationsRepository {
			/** @var array<int, mixed> */
			public $deferred = array();

			/** @var array<int, string> */
			public $statuses = array();

			public function claim($id)
			{
				return true;
			}

			public function has_opted_out($email_hash)
			{
				return false;
			}

			public function defer($id, $seconds)
			{
				$this->deferred[] = array( $id, $seconds );

				return true;
			}

			public function set_status($id, $status, $reason = '')
			{
				$this->statuses[] = $status;

				return true;
			}
		};
		$mailed                       = 0;
		$GLOBALS['sbr_test_mail_spy'] = static function () use (&$mailed) {
			$mailed++;

			return true;
		};

		$sent = ( new InvitationSender($repository) )->send(array( 'id' => 5, 'order_ref' => 'edd:5', 'email' => 'b@example.com', 'email_hash' => 'h', 'target_type' => 'form' ));

		$this->assertFalse($sent);
		$this->assertSame(0, $mailed);
		$this->assertSame(array( array( 5, DAY_IN_SECONDS ) ), $repository->deferred);
		$this->assertSame(array(), $repository->statuses, 'not withdrawn: the dispute may still be won');
	}

	public function test_invitations_sits_right_after_trust_badges_whatever_registered_in_between()
	{
		$GLOBALS['submenu'] = array(
			'sbr' => array(
				array( 'All Feeds', 'x', 'sbr' ),
				array( 'Trust Badges', 'x', 'sbr-trust-badges' ),
				array( 'About Us', 'x', 'sbr-about-us' ),
				array( 'Review Invitations', 'x', 'sbr-review-invitations' ),
				array( 'Settings', 'x', 'sbr-settings' ),
			),
		);

		\SmashBalloon\Reviews\Common\Invitations\InvitationsUpsell::place_after_trust_badges();
		$order = array_column($GLOBALS['submenu']['sbr'], 2);
		unset($GLOBALS['submenu']);

		$this->assertSame(array( 'sbr', 'sbr-trust-badges', 'sbr-review-invitations', 'sbr-about-us', 'sbr-settings' ), $order);
	}

	public function test_without_trust_badges_or_our_item_the_menu_is_left_alone()
	{
		$menu               = array( 'sbr' => array( array( 'All Feeds', 'x', 'sbr' ), array( 'Review Invitations', 'x', 'sbr-review-invitations' ) ) );
		$GLOBALS['submenu'] = $menu;

		\SmashBalloon\Reviews\Common\Invitations\InvitationsUpsell::place_after_trust_badges();
		$after = $GLOBALS['submenu'];
		unset($GLOBALS['submenu']);

		$this->assertSame($menu, $after, 'our item is not dropped when there is nothing to place it after');
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	public function test_a_deleted_order_says_deleted_and_a_second_invitation_to_one_address_waits_for_the_cap()
	{
		require_once __DIR__ . '/fixtures/order-status.php';
		$repository = new class extends InvitationsRepository {
			/** @var array<int, string> */
			public $reasons = array();

			/** @var string */
			public $another = '';

			/** @var array<int, int> */
			public $deferred = array();

			public function defer($id, $seconds)
			{
				$this->deferred[] = (int) $seconds;

				return true;
			}

			public function claim($id)
			{
				return true;
			}

			public function has_opted_out($email_hash)
			{
				return false;
			}

			public function other_invite_since($email_hash, $since, $id)
			{
				return $this->another;
			}

			public function set_status($id, $status, $reason = '')
			{
				$this->reasons[] = $reason;

				return true;
			}
		};
		$row = array( 'id' => 5, 'order_ref' => 'woo:5', 'email' => 'b@example.com', 'email_hash' => 'h', 'target_type' => 'product', 'target_url' => 'https://shop.example/p' );

		unset($GLOBALS['sbr_test_woo_status']); // wc_get_order() answers false: the order is gone.
		( new InvitationSender($repository) )->send($row);
		$GLOBALS['sbr_test_woo_status'] = 'refunded';
		( new InvitationSender($repository) )->send($row);
		$GLOBALS['sbr_test_woo_status'] = 'completed';
		$repository->another            = 'sent';
		( new InvitationSender($repository) )->send($row);

		$this->assertSame(array( InviteTarget::REASON_ORDER_GONE, InviteTarget::REASON_ORDER_NOT_COMPLETED, InviteTarget::REASON_RECENTLY_INVITED ), $repository->reasons);

		// Both rows claimed at once: each sees the other sending. Neither is suppressed, both wait an hour.
		$repository->another = 'sending';
		( new InvitationSender($repository) )->send($row);
		$this->assertCount(3, $repository->reasons, 'not suppressed while the other may still fail');
		$this->assertSame(array( HOUR_IN_SECONDS ), $repository->deferred);
	}

	public function test_the_cap_check_at_scheduling_ignores_scheduled_rows_and_times_a_sent_one_from_sent_at()
	{
		$this->assertFalse(( new InvitationsRepository() )->invited_since('h', '2026-11-01 00:00:00'), 'none found');

		// A scheduled row must not refuse the next order: a refund can still withdraw it (#545 QA triage 🟡1).
		$sql = (string) $this->db()->last_get_var_sql;
		$this->assertStringContainsString('WHERE email_hash = %s AND ( status = %s OR ( status = %s AND COALESCE(sent_at, created_at) >= %s ) ) LIMIT 1', $sql);
		$this->assertSame(array( 'h', 'sending', 'sent', '2026-11-01 00:00:00' ), $this->db()->last_args);
	}

	public function test_the_cap_check_at_send_ignores_this_row_and_prefers_a_sent_one()
	{
		$this->assertSame('', ( new InvitationsRepository() )->other_invite_since('h', '2026-11-01 00:00:00', 9), 'none found');

		$sql = (string) $this->db()->last_get_var_sql;
		// A sent row counts from when it was sent; a sending one always defers (DDEV MySQL proof on #545, 2026-11-13).
		$this->assertStringContainsString('WHERE email_hash = %s AND id <> %d AND ( status = %s OR ( status = %s AND COALESCE(sent_at, created_at) >= %s ) ) ORDER BY status = %s DESC', $sql);
		$this->assertSame(array( 'h', 9, 'sending', 'sent', '2026-11-01 00:00:00', 'sent' ), $this->db()->last_args);
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	public function test_the_sent_email_greets_by_the_checkout_first_name_and_an_erased_row_gets_none_back()
	{
		require_once __DIR__ . '/fixtures/order-status.php';
		$GLOBALS['sbr_test_woo_status']     = 'completed';
		$GLOBALS['sbr_test_woo_first_name'] = 'Mary Ann';
		$GLOBALS['sbr_test_mail_log']       = array();
		$repository = new class extends InvitationsRepository {
			public function claim($id)
			{
				return true;
			}

			public function has_opted_out($email_hash)
			{
				return false;
			}

			public function other_invite_since($email_hash, $since, $id)
			{
				return '';
			}

			public function set_status($id, $status, $reason = '')
			{
				return true;
			}
		};
		$row = array( 'id' => 5, 'order_ref' => 'woo:5', 'email' => 'b@example.com', 'email_hash' => 'h', 'customer_name' => 'Mary Ann Smith', 'target_type' => 'product', 'target_url' => 'https://shop.example/p' );

		( new InvitationSender($repository) )->send($row);
		$this->assertCount(1, $GLOBALS['sbr_test_mail_log']);
		$this->assertStringContainsString('Mary Ann', $GLOBALS['sbr_test_mail_log'][0]['message']);

		// What Activity and the preview build: no order read, the stored name's first word.
		$preview = ( new InvitationSender($repository) )->compose($row, array())['html'];
		$this->assertStringNotContainsString('Mary Ann', $preview);

		// An erased row keeps its order_ref but no name: the live order must not give one back.
		$erased = ( new InvitationSender($repository) )->compose(array_merge($row, array( 'customer_name' => '' )), array())['html'];
		$this->assertStringNotContainsString('Mary', $erased);
	}

	public function test_deferring_only_takes_back_the_row_this_send_holds()
	{
		( new InvitationsRepository() )->defer(5, DAY_IN_SECONDS);

		$this->assertSame(array( 'id' => 5, 'status' => 'sending' ), $this->db()->updates[0]['where']);
		$this->assertSame('scheduled', $this->db()->updates[0]['data']['status']);
	}
}
