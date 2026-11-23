<?php

namespace SmashBalloon\Reviews\Tests\Unit\Invitations;

require_once __DIR__ . '/InvitationsDbTestCase.php';
require_once __DIR__ . '/fixtures/admin-menu.php';

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use SmashBalloon\Reviews\Common\Invitations\InvitationsUpsell;
use SmashBalloon\Reviews\Common\UsageTracking\EventRecorder;
use SmashBalloon\Reviews\Common\UsageTracking\SmashUsageTracking;
use SmashBalloon\Reviews\Pro\Integrations\Invitations\Admin\InvitationsBuilder;

/**
 * SBR-157 / SBR-562: the Review Invitations upsell below Elite. The upgrade link carries the
 * plan as utm_term, the menu item shows only on a WooCommerce or EDD store and carries the
 * ELITE badge (Free included), and the locked screen counts views and clicks only with
 * usage-data consent. Pro and store fixtures define constants and functions, so those tests
 * run in their own process.
 */
class InvitationsUpsellTest extends InvitationsDbTestCase
{
	protected function setUp(): void
	{
		parent::setUp();
		$GLOBALS['sbr_test_submenus']              = array();
		$GLOBALS['sbr_test_actions']               = array();
		$GLOBALS['sbr_test_nonce_ok']              = false;
		$GLOBALS['sbr_test_user_can']              = false;
		$GLOBALS['sbr_test_nonce_actions_checked'] = array();
	}

	protected function tearDown(): void
	{
		unset($GLOBALS['sbr_test_submenus'], $GLOBALS['sbr_test_nonce_ok'], $GLOBALS['sbr_test_user_can']);
		$GLOBALS['sbr_test_actions']               = array();
		$GLOBALS['sbr_test_nonce_actions_checked'] = array();
		parent::tearDown();
	}

	/**
	 * Usage-data consent on, the way the SMASH-1130 tests switch it on for Free.
	 *
	 * @return void
	 */
	private function consent()
	{
		$GLOBALS['wp_options_mock']['sbr_settings']             = array_merge(
			(array) ( $GLOBALS['wp_options_mock']['sbr_settings'] ?? array() ),
			array( 'usagetracking' => true )
		);
		$GLOBALS['wp_options_mock']['sbc_data_sharing_consent'] = true;
	}

	/**
	 * @return array<string, string>
	 */
	private static function query($url)
	{
		$query = array();
		parse_str((string) wp_parse_url($url, PHP_URL_QUERY), $query);

		return $query;
	}

	/**
	 * @return int
	 */
	private static function event_count($name)
	{
		$events = $GLOBALS['wp_options_mock'][ EventRecorder::OPTION_NAME ] ?? array();

		return isset($events[ $name ]['count']) ? (int) $events[ $name ]['count'] : 0;
	}

	public function test_free_link_carries_the_requested_utm_set_and_the_free_plan()
	{
		$url = InvitationsUpsell::upgrade_url();

		$this->assertStringStartsWith('https://smashballoon.com/pricing/reviews-feed/?', $url);
		$this->assertSame(
			array(
				'utm_campaign' => 'reviews-free',
				'utm_source'   => 'reviews-feed',
				'utm_medium'   => 'upsell-menu',
				'utm_content'  => 'review-invitations',
				'utm_term'     => 'free',
			),
			self::query($url)
		);
	}

	public function test_free_registers_the_menu_hook_but_shows_nothing_without_a_store()
	{
		$upsell = new InvitationsUpsell();
		$upsell->register();

		$this->assertSame('register_menu', $GLOBALS['sbr_test_actions']['admin_menu'][0]['callback'][1] ?? null);

		$upsell->register_menu();

		$this->assertArrayNotHasKey(InvitationsUpsell::MENU_SLUG, $GLOBALS['sbr_test_submenus']);
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	public function test_free_on_a_woocommerce_store_shows_the_elite_badged_item()
	{
		require_once __DIR__ . '/fixtures/woo-only.php';

		( new InvitationsUpsell() )->register_menu();

		$item = $GLOBALS['sbr_test_submenus'][ InvitationsUpsell::MENU_SLUG ] ?? null;
		$this->assertNotNull($item);
		$this->assertSame('sbr', $item['parent']);
		$this->assertSame('Review Invitations<span class="sb-men-pro sb-men-pro-tight">ELITE</span>', $item['title']);
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	public function test_pro_plan_follows_the_licence_tier()
	{
		require_once __DIR__ . '/fixtures/elite.php';

		$expected = array(
			0 => 'free',
			1 => 'basic',
			2 => 'plus',
			3 => 'elite',
		);

		foreach ($expected as $tier => $plan) {
			sbr_test_set_tier($tier);
			$this->assertSame($plan, InvitationsUpsell::plan(), "tier {$tier}");
		}

		sbr_test_set_tier(1);
		$query = self::query(InvitationsUpsell::upgrade_url());
		$this->assertSame('reviews-pro', $query['utm_campaign']);
		$this->assertSame('basic', $query['utm_term']);
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	public function test_on_pro_the_common_service_leaves_the_menu_to_the_pro_builder()
	{
		require_once __DIR__ . '/fixtures/elite.php';

		( new InvitationsUpsell() )->register();

		$this->assertArrayNotHasKey('admin_menu', $GLOBALS['sbr_test_actions']);
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	public function test_pro_below_elite_hides_the_item_without_a_store()
	{
		require_once __DIR__ . '/fixtures/elite.php';
		sbr_test_set_tier(2);

		( new InvitationsBuilder() )->register_menu();

		$this->assertArrayNotHasKey(InvitationsBuilder::MENU_SLUG, $GLOBALS['sbr_test_submenus']);
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	public function test_pro_below_elite_on_a_store_shows_the_badge_and_a_plus_link()
	{
		require_once __DIR__ . '/fixtures/elite.php';
		require_once __DIR__ . '/fixtures/woo-only.php';
		sbr_test_set_tier(2);
		$this->consent();

		$builder = new InvitationsBuilder();
		$builder->register_menu();

		$this->assertSame(
			'Review Invitations<span class="sb-men-pro sb-men-pro-tight">ELITE</span>',
			$GLOBALS['sbr_test_submenus'][ InvitationsBuilder::MENU_SLUG ]['title'] ?? null
		);

		$data = $builder->screen_data();
		$this->assertTrue($data['locked']);
		$this->assertTrue($data['trackUpsell']);
		$this->assertSame('plus', self::query($data['upgradeURL'])['utm_term']);
		$this->assertArrayNotHasKey('settings', $data, 'A locked screen must not ship the settings.');
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	public function test_elite_keeps_the_item_without_a_store_and_without_a_badge()
	{
		require_once __DIR__ . '/fixtures/elite.php';
		sbr_test_set_tier(3);

		( new InvitationsBuilder() )->register_menu();

		$this->assertSame('Review Invitations', $GLOBALS['sbr_test_submenus'][ InvitationsBuilder::MENU_SLUG ]['title'] ?? null);
	}

	public function test_a_locked_screen_counts_a_view_only_with_consent()
	{
		InvitationsUpsell::record_view(array( 'locked' => true ));
		$this->assertSame(0, self::event_count(InvitationsUpsell::EVENT_VIEWED), 'No consent, no count.');

		$this->consent();
		InvitationsUpsell::record_view(array( 'locked' => false ));
		$this->assertSame(0, self::event_count(InvitationsUpsell::EVENT_VIEWED), 'The unlocked screen is not an upsell.');

		InvitationsUpsell::record_view(array( 'locked' => true ));
		$this->assertSame(1, self::event_count(InvitationsUpsell::EVENT_VIEWED));
	}

	public function test_free_locked_screen_data_reports_consent_to_the_screen()
	{
		$this->assertFalse(InvitationsUpsell::locked_screen_data(array())['trackUpsell']);

		$this->consent();
		$data = InvitationsUpsell::locked_screen_data(array( 'woo' => true, 'edd' => false ));

		$this->assertTrue($data['locked']);
		$this->assertTrue($data['trackUpsell']);
		$this->assertSame(InvitationsUpsell::upgrade_url(), $data['upgradeURL']);
		$this->assertSame(array( 'woo' => true, 'edd' => false ), $data['platforms']);
	}

	public function test_free_offers_pro_elite_with_the_lite_discount()
	{
		$cta = InvitationsUpsell::cta();

		$this->assertSame(InvitationsUpsell::CTA_UPGRADE, $cta['kind']);
		$this->assertSame('Upgrade to Pro Elite', $cta['label']);
		$this->assertSame(InvitationsUpsell::upgrade_url(), $cta['url']);
		$this->assertTrue($cta['liteDiscount']);
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	public function test_pro_below_elite_offers_elite_without_the_lite_discount()
	{
		require_once __DIR__ . '/fixtures/elite.php';
		sbr_test_set_tier(2);

		$cta = InvitationsUpsell::cta();

		$this->assertSame('Upgrade to Elite', $cta['label']);
		$this->assertFalse($cta['liteDiscount']);
		$this->assertSame('plus', self::query($cta['url'])['utm_term']);
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	public function test_pro_without_a_valid_license_is_sent_to_activate_and_is_not_counted()
	{
		require_once __DIR__ . '/fixtures/elite.php';
		sbr_test_set_tier(3, false);
		$this->consent();

		$data = InvitationsUpsell::locked_screen_data(array());

		$this->assertSame(InvitationsUpsell::CTA_ACTIVATE, $data['cta']['kind']);
		$this->assertSame('Activate your license', $data['cta']['label']);
		// sbr-settings is not registered on Pro without a valid license (SBR_Settings_Builder::add_to_menu).
		$this->assertStringEndsWith('admin.php?page=sbr', $data['cta']['url']);
		$this->assertNotSame('', $data['cta']['note']);
		$this->assertFalse($data['trackUpsell'], 'Activating is not an upsell click.');

		InvitationsUpsell::record_view($data);
		$this->assertSame(0, self::event_count(InvitationsUpsell::EVENT_VIEWED), 'Nor an upsell view.');
	}

	public function test_the_click_route_is_registered_on_the_shared_usage_tracker()
	{
		( new SmashUsageTracking() )->register();

		$hook = 'wp_ajax_' . SmashUsageTracking::INVITATIONS_UPSELL_CLICKED_ACTION;
		$this->assertSame('wp_ajax_sbr_invitations_upsell_clicked', $hook);
		$this->assertSame('ajax_invitations_upsell_clicked', $GLOBALS['sbr_test_actions'][ $hook ][0]['callback'][1] ?? null);
	}

	public function test_a_click_is_counted_only_with_consent_a_valid_nonce_and_the_capability()
	{
		$tracking = new SmashUsageTracking();

		$this->consent();
		$GLOBALS['sbr_test_user_can'] = true;
		$this->assertSame('wp_send_json_error', $this->halt($tracking), 'Bad nonce.');
		$this->assertContains('sbr-admin', $GLOBALS['sbr_test_nonce_actions_checked']);

		$GLOBALS['sbr_test_nonce_ok'] = 1;
		$GLOBALS['sbr_test_user_can'] = false;
		$this->assertSame('wp_send_json_error', $this->halt($tracking), 'No capability.');
		$this->assertSame(0, self::event_count(InvitationsUpsell::EVENT_CLICKED));

		$GLOBALS['sbr_test_user_can'] = true;
		$this->assertSame('wp_send_json_success', $this->halt($tracking));
		$this->assertSame(1, self::event_count(InvitationsUpsell::EVENT_CLICKED));

		$GLOBALS['wp_options_mock']['sbr_settings']['usagetracking'] = false;
		$GLOBALS['wp_options_mock']['sbc_data_sharing_consent']      = false;
		$this->assertSame('wp_send_json_error', $this->halt($tracking), 'Consent withdrawn.');
		$this->assertSame(1, self::event_count(InvitationsUpsell::EVENT_CLICKED));
	}

	/**
	 * @return string The wp_send_json_* function the handler ended with.
	 */
	private function halt(SmashUsageTracking $tracking)
	{
		try {
			$tracking->ajax_invitations_upsell_clicked();
		} catch (\SBR_Test_Halt $halt) {
			return $halt->getMessage();
		}

		return 'no response';
	}
}
