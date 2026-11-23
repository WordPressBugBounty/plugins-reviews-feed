<?php

namespace SmashBalloon\Reviews\Tests\Unit\Invitations;

require_once __DIR__ . '/InvitationsDbTestCase.php';

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use SmashBalloon\Reviews\Pro\Integrations\Invitations\Admin\InvitationsAjax;

/**
 * The Review Invitations AJAX side: which settings need the first-party form, and refusing a
 * save whose "Another platform" target has no usable source. Both depend on which store
 * plugins are active, so each test defines them in a process of its own.
 */
class InvitationsAjaxTest extends InvitationsDbTestCase
{
	/**
	 * @param string $target
	 *
	 * @return string The refusal, or ''.
	 */
	private function refusal($target)
	{
		return (string) $this->call_private(new InvitationsAjax(), 'unusable_source_target', array( 'enabled' => true, 'woo_target' => $target, 'edd_target' => 'form' ));
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	public function test_an_inactive_platform_never_needs_the_review_form()
	{
		require_once __DIR__ . '/fixtures/woo-only.php';

		$this->assertFalse(InvitationsAjax::uses_review_form(array( 'woo_target' => 'source:3', 'edd_target' => 'form' )), 'EDD is not installed, so its default "form" target sends nobody');
		$this->assertTrue(InvitationsAjax::uses_review_form(array( 'woo_target' => 'form', 'edd_target' => 'source:3' )));
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	public function test_an_unticked_store_never_needs_the_review_form()
	{
		require_once __DIR__ . '/fixtures/woo-only.php';

		$this->assertTrue(InvitationsAjax::uses_review_form(array( 'woo_target' => 'form', 'edd_target' => 'form' )));
		$this->assertFalse(InvitationsAjax::uses_review_form(array( 'woo_enabled' => false, 'woo_target' => 'form', 'edd_target' => 'form' )), 'WooCommerce unticked in setup');
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	public function test_another_platform_without_a_source_is_refused_not_silently_changed()
	{
		require_once __DIR__ . '/fixtures/woo-only.php';

		$this->assertStringContainsString('WooCommerce orders', $this->refusal('source:0'));

		$this->db()->row = null;
		$this->assertNotSame('', $this->refusal('source:42'), 'a source that no longer exists');

		$this->db()->row = array( 'id' => 42, 'provider' => 'trustpilot', 'name' => 'TP', 'account_id' => '', 'info' => '{"url":"https://www.trustpilot.com/review/x"}' );
		$this->assertNotSame('', $this->refusal('source:42'), 'a listing-only source buyers cannot review on');

		$this->db()->row = array( 'id' => 43, 'provider' => 'google', 'name' => 'G', 'account_id' => 'ChIJabc', 'info' => '{}' );
		$this->assertSame('', $this->refusal('source:43'), 'a reviewable source saves');
		$this->assertSame('', $this->refusal('product'), 'a keyword target is not a source');
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	public function test_an_inactive_platforms_stale_source_does_not_block_saving()
	{
		require_once __DIR__ . '/fixtures/woo-only.php';

		$refusal = (string) $this->call_private(new InvitationsAjax(), 'unusable_source_target', array( 'enabled' => true, 'woo_target' => 'product', 'edd_target' => 'source:999' ));

		$this->assertSame('', $refusal);
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	public function test_an_unticked_stores_stale_source_does_not_block_turning_on()
	{
		require_once __DIR__ . '/fixtures/platform-functions.php';

		$settings = array( 'enabled' => true, 'woo_target' => 'product', 'edd_target' => 'source:999' );

		$this->assertNotSame('', (string) $this->call_private(new InvitationsAjax(), 'unusable_source_target', $settings), 'ticked, it still refuses');
		$this->assertSame('', (string) $this->call_private(new InvitationsAjax(), 'unusable_source_target', $settings + array( 'edd_enabled' => false )));
		$this->assertSame('', (string) $this->call_private(new InvitationsAjax(), 'unusable_source_target', array( 'enabled' => true, 'woo_enabled' => false, 'woo_target' => 'source:999', 'edd_target' => 'form' )));
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	public function test_switching_invitations_off_saves_even_with_an_unusable_target()
	{
		require_once __DIR__ . '/fixtures/woo-only.php';

		$refusal = (string) $this->call_private(new InvitationsAjax(), 'unusable_source_target', array( 'enabled' => false, 'woo_target' => 'source:0', 'edd_target' => 'form' ));

		$this->assertSame('', $refusal);
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	public function test_the_test_email_goes_to_send_to_or_falls_back_to_the_admin()
	{
		if (! function_exists('wp_get_current_user')) {
			eval('function wp_get_current_user() { return (object) array( "user_email" => "admin@example.com" ); }');
		}

		$ajax = new InvitationsAjax();

		$_POST['to'] = 'aman@northwind.test';
		$this->assertSame('aman@northwind.test', $this->call_private($ajax, 'test_recipient'));

		$_POST['to'] = 'not an address';
		$this->assertSame('admin@example.com', $this->call_private($ajax, 'test_recipient'));

		unset($_POST['to']); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Test fixture.
		$this->assertSame('admin@example.com', $this->call_private($ajax, 'test_recipient'));
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	public function test_a_new_collection_name_is_sanitised_and_capped()
	{
		$ajax = new InvitationsAjax();

		$_POST['new_collection'] = '  <b>Bean</b> club  ';
		$this->assertSame('Bean club', $this->call_private($ajax, 'posted_collection_name'));

		$_POST['new_collection'] = str_repeat('a', 250);
		$this->assertSame(200, mb_strlen((string) $this->call_private($ajax, 'posted_collection_name')));

		unset($_POST['new_collection']); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Test fixture.
		$this->assertSame('', $this->call_private($ajax, 'posted_collection_name'));
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	public function test_the_preview_from_line_is_what_wp_mail_would_send()
	{
		if (! function_exists('network_home_url')) {
			eval('function network_home_url() { return "https://www.northwind.test/"; }');
		}

		$this->assertSame(array( 'name' => get_bloginfo('name'), 'email' => 'wordpress@northwind.test' ), InvitationsAjax::preview_sender(array()), 'no sender fields: the store\'s name at wp_mail()\'s address, www. dropped');
		$this->assertSame(
			array( 'name' => 'Northwind Coffee', 'email' => 'hello@northwind.test' ),
			InvitationsAjax::preview_sender(array( 'from_name' => 'Northwind Coffee', 'from_email' => 'hello@northwind.test' ))
		);

		$GLOBALS['wp_filter_mock']['wp_mail_from'] = 'smtp@relay.test';
		$this->assertSame('smtp@relay.test', InvitationsAjax::preview_sender(array( 'from_email' => 'hello@northwind.test' ))['email'], 'an SMTP plugin\'s filter wins, as it does in wp_mail()');
		unset($GLOBALS['wp_filter_mock']['wp_mail_from']);
	}

	public function test_bulk_cancel_counts_what_changed_and_ignores_junk_ids()
	{
		$this->db()->update_returns = array( 1, 0 );

		$result = ( new InvitationsAjax() )->bulk_apply('cancel', array( 4, '4', 'x', -2, 9 ));

		$this->assertSame(array( 'done' => 1, 'skipped' => 1 ), $result, 'two distinct ids; the second row was no longer waiting');
		$this->assertCount(2, $this->db()->updates);
	}

	public function test_bulk_refuses_an_unknown_action_or_no_ids()
	{
		$ajax = new InvitationsAjax();

		$this->assertNull($ajax->bulk_apply('delete', array( 4 )));
		$this->assertNull($ajax->bulk_apply('cancel', array()));
		$this->assertNull($ajax->bulk_apply('cancel', 'nope'));
	}

	/**
	 * Runs one route and returns its halt: the wp_send_json_* it ended with and the HTTP status, or 'past_guard'.
	 *
	 * @param string               $route
	 * @param array<string, mixed> $post  More POST fields than the nonce.
	 *
	 * @return array{0: string, 1: int|null, 2: mixed}
	 */
	private function run_route($route, array $post = array())
	{
		$GLOBALS['sbr_test_nonce_ok'] = true;
		$GLOBALS['sbr_test_user_can'] = true;
		$_POST                        = array_merge(array( 'nonce' => 'n' ), $post);

		try {
			( new InvitationsAjax() )->{'ajax_' . $route}();
		} catch (\SBR_Test_Halt $halt) {
			return array( $halt->getMessage(), $halt->status, $halt->payload );
		} catch (\Error $past_guard) {
			// The handler went on to WordPress functions the bootstrap doesn't stub: guard() let it through.
			return array( 'past_guard', null, null );
		} finally {
			$_POST = array();
		}

		return array( '', null, null );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	public function test_the_preview_is_addressed_to_the_sample_buyer_not_the_admin()
	{
		require_once __DIR__ . '/fixtures/elite.php';
		sbr_test_set_tier(3);
		if (! function_exists('wp_get_current_user')) {
			eval('function wp_get_current_user() { return (object) array( "ID" => 1, "user_email" => "admin@shop.test", "display_name" => "Site Admin" ); }');
		}

		list( $kind, , $payload ) = $this->run_route('preview', array( 'settings' => wp_json_encode(array()) ));

		$this->assertSame('wp_send_json_success', $kind);
		$this->assertSame(array( 'name' => 'Alex Morgan', 'email' => 'alex.morgan@example.com' ), is_array($payload) ? $payload['to'] : null);
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	public function test_the_save_reply_gives_the_screen_its_text_as_typed()
	{
		require_once __DIR__ . '/fixtures/elite.php';
		sbr_test_set_tier(3);
		// What a save stores for "Hi <3" (sanitize_text_field() encodes the lone "<").
		$GLOBALS['wp_options_mock']['sbr_invitations_settings'] = array( 'enabled' => false, 'setup_step' => 1, 'heading' => 'Hi &lt;3' );

		list( $kind, , $payload ) = $this->run_route('save', array( 'settings' => wp_json_encode(array( 'setup_step' => 1, 'heading' => 'Hi &lt;3' )) ));

		$this->assertSame('wp_send_json_success', $kind);
		$this->assertSame('Hi <3', is_array($payload) ? ( $payload['settings']['heading'] ?? '' ) : '');
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	public function test_a_row_action_takes_only_a_whole_positive_id_never_one_absint_would_fold()
	{
		require_once __DIR__ . '/fixtures/elite.php';
		sbr_test_set_tier(3);
		$GLOBALS['wp_options_mock']['sbr_invitations_settings'] = array( 'enabled' => true, 'setup_step' => 4 );

		foreach (array( 'cancel', 'send_now' ) as $route) {
			foreach (array( '-2', '2.9', '2e0', '2abc', '0', ' 2', "2\n", '2%2E9' ) as $id) {
				list( $kind, $status ) = $this->run_route($route, array( 'id' => $id ));
				$this->assertSame(array( 'wp_send_json_error', 409 ), array( $kind, $status ), "{$route} id '{$id}'");
			}
		}
		$this->assertSame(array(), $this->db()->updates, 'no row was cancelled or claimed');

		list( $kind ) = $this->run_route('cancel', array( 'id' => '2' ));
		$this->assertNotSame('wp_send_json_error', $kind, 'a real id still reaches the store');
		$this->assertSame(2, $this->db()->updates[0]['where']['id']);
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	public function test_a_lapsed_licence_still_refuses_every_route_that_changes_something()
	{
		require_once __DIR__ . '/fixtures/elite.php';
		sbr_test_set_tier(1);
		$GLOBALS['wp_options_mock']['sbr_invitations_settings'] = array( 'enabled' => true, 'setup_step' => 4 );

		foreach (array( 'save', 'test', 'bulk', 'cancel', 'send_now' ) as $route) {
			list( $kind, $status ) = $this->run_route($route);
			$this->assertSame(array( 'wp_send_json_error', 403 ), array( $kind, $status ), $route);
		}
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	public function test_a_test_email_the_site_could_not_send_says_it_was_the_mail_stack()
	{
		require_once __DIR__ . '/fixtures/elite.php';
		sbr_test_set_tier(3);
		if (! function_exists('wp_get_current_user')) {
			eval('function wp_get_current_user() { return (object) array( "user_email" => "admin@example.com", "display_name" => "Aman" ); }');
		}
		$GLOBALS['wp_options_mock']['sbr_invitations_settings'] = array( 'enabled' => false, 'setup_step' => 4 );
		$GLOBALS['sbr_test_mail_spy']                           = static function () {
			return false;
		};

		list( $kind, $status, $payload ) = $this->run_route('test');

		$this->assertSame(array( 'wp_send_json_error', 500 ), array( $kind, $status ));
		$this->assertSame('mail', is_array($payload) ? ( $payload['reason'] ?? '' ) : '', 'the screen blames the mail setup only for this one');
		$this->assertNotSame('', is_array($payload) ? ( $payload['message'] ?? '' ) : '', 'the message stays, for old callers');
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	public function test_a_refused_test_email_carries_no_mail_reason()
	{
		require_once __DIR__ . '/fixtures/elite.php';
		sbr_test_set_tier(1);

		list( $kind, $status, $payload ) = $this->run_route('test');

		$this->assertSame(array( 'wp_send_json_error', 403 ), array( $kind, $status ));
		$this->assertArrayNotHasKey('reason', is_array($payload) ? $payload : array(), 'a licence refusal is not a mail failure');
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	public function test_a_lapsed_licence_may_read_its_history_only_once_setup_was_finished()
	{
		require_once __DIR__ . '/fixtures/elite.php';
		sbr_test_set_tier(1);
		$licence = 'Review Invitations need an active Elite licence.';

		$GLOBALS['wp_options_mock']['sbr_invitations_settings'] = array( 'enabled' => true, 'setup_step' => 4 );
		foreach (array( 'list', 'preview', 'view_email' ) as $route) {
			list( , , $payload ) = $this->run_route($route);
			$this->assertNotSame($licence, is_array($payload) ? ( $payload['message'] ?? '' ) : '', $route . ' passes the licence check once configured');
		}

		$GLOBALS['wp_options_mock']['sbr_invitations_settings'] = array( 'enabled' => false, 'setup_step' => 2 );
		foreach (array( 'list', 'preview', 'view_email' ) as $route) {
			list( $kind, $status, $payload ) = $this->run_route($route);
			$this->assertSame(array( 'wp_send_json_error', 403, $licence ), array( $kind, $status, is_array($payload) ? ( $payload['message'] ?? '' ) : '' ), $route . ' before setup');
		}
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	public function test_bulk_send_now_starts_a_sweep_now_instead_of_waiting_for_the_hourly_one()
	{
		require_once __DIR__ . '/fixtures/elite.php';
		sbr_test_set_tier(3);
		$GLOBALS['wp_options_mock']['sbr_invitations_settings'] = array( 'enabled' => true );
		$GLOBALS['wp_single_events_mock'] = array();
		$GLOBALS['wp_spawn_cron_calls']   = 0;

		$this->assertTrue(InvitationsAjax::sweep_soon());
		$this->assertCount(1, $GLOBALS['wp_single_events_mock']);
		$this->assertSame('sbr_review_invitations_sweep', $GLOBALS['wp_single_events_mock'][0]['hook']);
		$this->assertLessThanOrEqual(time(), $GLOBALS['wp_single_events_mock'][0]['timestamp'], 'due now, not in an hour');
		$this->assertSame(1, $GLOBALS['wp_spawn_cron_calls'], 'the loopback runs it off this request');
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	public function test_the_bulk_route_starts_the_sweep_only_for_a_send_now_that_changed_rows()
	{
		require_once __DIR__ . '/fixtures/elite.php';
		sbr_test_set_tier(3);
		$GLOBALS['wp_options_mock']['sbr_invitations_settings'] = array( 'enabled' => true );
		$GLOBALS['sbr_test_nonce_ok'] = true;
		$GLOBALS['sbr_test_user_can'] = true;

		$route = function ($bulk, array $query_returns) {
			$GLOBALS['wp_single_events_mock'] = array();
			$this->db()->query_returns        = $query_returns;
			$_POST = array( 'nonce' => 'n', 'bulk' => $bulk, 'ids' => '[4,9]' );

			try {
				( new InvitationsAjax() )->ajax_bulk();
				$this->fail('ajax_bulk() always answers with wp_send_json_*');
			} catch (\SBR_Test_Halt $halt) {
				$this->assertSame('wp_send_json_success', $halt->getMessage());
			} finally {
				$_POST = array();
			}

			return count($GLOBALS['wp_single_events_mock']);
		};

		$this->assertSame(1, $route('send_now', array( 1, 0 )), 'one row made due: the sweep starts now');
		$this->assertSame(0, $route('send_now', array( 0, 0 )), 'nothing changed: no sweep');
		$this->assertSame(0, $route('cancel', array( 1, 1 )), 'a cancel sends nothing');
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	public function test_bulk_send_now_while_paused_schedules_nothing()
	{
		require_once __DIR__ . '/fixtures/elite.php';
		sbr_test_set_tier(3);
		$GLOBALS['wp_options_mock']['sbr_invitations_settings'] = array( 'enabled' => false );
		$GLOBALS['wp_single_events_mock'] = array();
		$GLOBALS['wp_spawn_cron_calls']   = 0;

		$this->assertFalse(InvitationsAjax::sweep_soon(), 'paused: the rows wait for the first sweep after turning on');
		$this->assertSame(array(), $GLOBALS['wp_single_events_mock']);
		$this->assertSame(0, $GLOBALS['wp_spawn_cron_calls']);
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	public function test_a_refused_duplicate_starts_no_loopback_and_old_wordpress_success_still_does()
	{
		require_once __DIR__ . '/fixtures/elite.php';
		sbr_test_set_tier(3);
		$GLOBALS['wp_options_mock']['sbr_invitations_settings'] = array( 'enabled' => true );
		$GLOBALS['wp_single_events_mock'] = array();
		$GLOBALS['wp_spawn_cron_calls']   = 0;

		$GLOBALS['wp_single_event_returns'] = false;
		$this->assertFalse(InvitationsAjax::sweep_soon(), 'the hourly sweep is due anyway');
		$this->assertSame(0, $GLOBALS['wp_spawn_cron_calls']);

		$GLOBALS['wp_single_event_returns'] = null;
		$this->assertTrue(InvitationsAjax::sweep_soon(), 'WP < 5.1 returns null on success');
		$this->assertSame(1, $GLOBALS['wp_spawn_cron_calls']);
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	public function test_a_site_on_a_system_cron_gets_the_event_but_no_loopback()
	{
		require_once __DIR__ . '/fixtures/elite.php';
		sbr_test_set_tier(3);
		define('DISABLE_WP_CRON', true);
		$GLOBALS['wp_options_mock']['sbr_invitations_settings'] = array( 'enabled' => true );
		$GLOBALS['wp_single_events_mock'] = array();
		$GLOBALS['wp_spawn_cron_calls']   = 0;

		$this->assertTrue(InvitationsAjax::sweep_soon());
		$this->assertCount(1, $GLOBALS['wp_single_events_mock']);
		$this->assertSame(0, $GLOBALS['wp_spawn_cron_calls']);
	}
}
