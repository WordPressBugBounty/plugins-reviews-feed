<?php

namespace SmashBalloon\Reviews\Common\Invitations;

use Smashballoon\Customizer\V2\SB_Utils;
use SmashBalloon\Reviews\Common\AuthorizationStatusCheck;
use SmashBalloon\Reviews\Common\Badges\SBR_Trust_Badge_Builder;
use SmashBalloon\Reviews\Common\Builder\SBR_Sources;
use SmashBalloon\Reviews\Common\UsageTracking\Config;
use SmashBalloon\Reviews\Common\UsageTracking\EventRecorder;
use SmashBalloon\Reviews\Common\Util;
use Smashballoon\Stubs\Services\ServiceProvider;

/**
 * Review Invitations below Elite: the ELITE menu item, the locked screen and its upgrade link.
 *
 * Free ships no class/Pro, so the Free menu item lives here; on Pro, InvitationsBuilder owns the
 * menu and uses the helpers below. Shown only while WooCommerce or EDD is active.
 */
class InvitationsUpsell extends ServiceProvider
{
	const MENU_SLUG = 'sbr-review-invitations';
	const SCREEN    = 'reviewInvitations';

	const EVENT_VIEWED  = 'invitations_upsell_viewed';
	const EVENT_CLICKED = 'invitations_upsell_clicked';

	const CTA_UPGRADE  = 'upgrade';
	const CTA_ACTIVATE = 'activate';

	/** License tier → plan, the names ReviewsReporter::$tier_map uses (All Access counts as Elite here, as in Tier). */
	const PLANS = array(
		0 => 'free',
		1 => 'basic',
		2 => 'plus',
		3 => 'elite',
	);

	/**
	 * @return void
	 */
	public function register()
	{
		if (Util::sbr_is_pro() || ! function_exists('add_action')) {
			return;
		}

		add_action('admin_menu', array( $this, 'register_menu' ), 12);
		add_action('admin_menu', array( self::class, 'place_after_trust_badges' ), PHP_INT_MAX);
	}

	/**
	 * Free only.
	 *
	 * @return void
	 */
	public function register_menu()
	{
		if (! self::stores_active()) {
			return;
		}

		$cap = current_user_can('manage_reviews_feed_options') ? 'manage_reviews_feed_options' : 'manage_options';
		$cap = apply_filters('sbr_settings_pages_capability', $cap);

		$page = add_submenu_page('sbr', __('Review Invitations', 'reviews-feed'), self::locked_menu_title(), $cap, self::MENU_SLUG, array( self::class, 'render_screen' ), 4);

		if ($page) {
			add_action('load-' . $page, array( $this, 'enqueue_assets' ));
		}
	}

	/**
	 * @return void
	 */
	public function enqueue_assets()
	{
		self::enqueue_screen(self::locked_screen_data(self::platforms()));
	}

	/**
	 * WooCommerce or EDD: the only stores invitations can send for.
	 *
	 * Same probes as Pro's Platforms::woo_active() / edd_active().
	 *
	 * @return bool
	 */
	public static function stores_active()
	{
		return function_exists('wc_get_order') || function_exists('edd_get_payment_user_email');
	}

	/**
	 * @return array{woo: bool, edd: bool}
	 */
	public static function platforms()
	{
		return array(
			'woo' => function_exists('wc_get_order'),
			'edd' => function_exists('edd_get_payment_user_email'),
		);
	}

	/**
	 * The site's current plan; the Free plugin and a Pro site without a licence tier are both "free".
	 *
	 * @return string free|basic|plus|elite
	 */
	public static function plan()
	{
		if (! Util::sbr_is_pro()) {
			return 'free';
		}

		$tier = ( new AuthorizationStatusCheck() )->get_license_tier();

		return isset(self::PLANS[ $tier ]) ? self::PLANS[ $tier ] : 'free';
	}

	/**
	 * @return string
	 */
	public static function upgrade_url()
	{
		$args = array(
			'utm_campaign' => Util::sbr_is_pro() ? 'reviews-pro' : 'reviews-free',
			'utm_source'   => 'reviews-feed',
			'utm_medium'   => 'upsell-menu',
			'utm_content'  => 'review-invitations',
			'utm_term'     => self::plan(),
		);

		return 'https://smashballoon.com/pricing/reviews-feed/?' . http_build_query($args, '', '&');
	}

	/**
	 * Moves Review Invitations right after Trust Badges, as the prototype's menu has it. Positions can't:
	 * About Us registers at the same index later and lands in between. Runs once every item is in.
	 *
	 * @return void
	 */
	public static function place_after_trust_badges()
	{
		global $submenu;

		if (! isset($submenu['sbr']) || ! is_array($submenu['sbr'])) {
			return;
		}

		$items = array_values($submenu['sbr']);
		$ours  = null;

		foreach ($items as $index => $item) {
			if (is_array($item) && ( $item[2] ?? '' ) === self::MENU_SLUG) {
				$ours = $item;
				unset($items[ $index ]);
				break;
			}
		}

		$items = array_values($items);

		foreach ($items as $index => $item) {
			if ($ours !== null && is_array($item) && ( $item[2] ?? '' ) === 'sbr-trust-badges') {
				array_splice($items, $index + 1, 0, array( $ours ));
				$submenu['sbr'] = $items; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Reordering our own parent menu's items.

				return;
			}
		}
	}

	/**
	 * Matches the "Elite feature" label on the locked screen.
	 *
	 * @return string
	 */
	public static function locked_menu_title()
	{
		// The badge's own class keeps it on the item's line (public/admin-global.css), where the longer name wrapped it.
		return __('Review Invitations', 'reviews-feed') . '<span class="sb-men-pro sb-men-pro-tight">' . esc_html__('ELITE', 'reviews-feed') . '</span>';
	}

	/**
	 * The locked screen's button for this install. Free needs Pro and the Elite plan (Basic does not
	 * unlock it); a Pro site without a valid licence may already own Elite, so it is sent to activate
	 * rather than sold an upgrade.
	 *
	 * @return array{kind: string, label: string, url: string, liteDiscount: bool, note: string}
	 */
	public static function cta()
	{
		if (! Util::sbr_is_pro()) {
			return array(
				'kind'         => self::CTA_UPGRADE,
				'label'        => __('Upgrade to Pro Elite', 'reviews-feed'),
				'url'          => self::upgrade_url(),
				'liteDiscount' => true,
				'note'         => '',
			);
		}

		if (! function_exists('check_license_valid') || ! check_license_valid()) {
			return array(
				'kind'         => self::CTA_ACTIVATE,
				'label'        => __('Activate your license', 'reviews-feed'),
				// Not sbr-settings: Pro registers that page only with a valid license (SBR_Settings_Builder, add_to_menu).
				'url'          => admin_url('admin.php?page=sbr'),
				'liteDiscount' => false,
				'note'         => __('Your Reviews Feed Pro license is not active. Review Invitations works with an active Elite license.', 'reviews-feed'),
			);
		}

		return array(
			'kind'         => self::CTA_UPGRADE,
			'label'        => __('Upgrade to Elite', 'reviews-feed'),
			'url'          => self::upgrade_url(),
			'liteDiscount' => false,
			'note'         => '',
		);
	}

	/**
	 * @param array<string, mixed> $platforms
	 *
	 * @return array<string, mixed>
	 */
	public static function locked_screen_data(array $platforms)
	{
		$cta = self::cta();

		return array(
			'locked'      => true,
			'cta'         => $cta,
			'upgradeURL'  => self::upgrade_url(),
			'trackUpsell' => $cta['kind'] === self::CTA_UPGRADE && Config::is_enabled(),
			'platforms'   => $platforms,
		);
	}

	/**
	 * @return void
	 */
	public static function render_screen()
	{
		// SB_CUSTOMIZER_ASSETS belongs to whichever Smash Balloon plugin loads first, so the bundle
		// may predate this screen; it would mount nothing and say nothing.
		if (! SBR_Trust_Badge_Builder::bundle_has_screens(self::SCREEN)) {
			?>
			<div class="wrap">
				<h1><?php esc_html_e('Review Invitations', 'reviews-feed'); ?></h1>
				<div class="notice notice-error">
					<p><strong><?php esc_html_e('Review Invitations cannot be displayed in this build.', 'reviews-feed'); ?></strong></p>
					<p><?php esc_html_e('The screen is part of the Smash Balloon customizer package, and the copy loaded on this site does not include it yet. Invitations already scheduled keep sending. Updating all Smash Balloon plugins to their latest versions restores this screen.', 'reviews-feed'); ?></p>
				</div>
			</div>
			<?php

			return;
		}

		echo '<div id="sb-app" class="sb-fs"></div>';
	}

	/**
	 * A locked screen offering the upgrade counts as an upsell view (not the activate-your-license
	 * one); EventRecorder drops it without usage-data consent.
	 *
	 * @param array<string, mixed> $screen_data
	 *
	 * @return void
	 */
	public static function record_view(array $screen_data)
	{
		$kind = is_array($screen_data['cta'] ?? null) ? ( $screen_data['cta']['kind'] ?? '' ) : self::CTA_UPGRADE;

		if (! empty($screen_data['locked']) && $kind === self::CTA_UPGRADE) {
			EventRecorder::record(self::EVENT_VIEWED);
		}
	}

	/**
	 * @param array<string, mixed> $screen_data
	 *
	 * @return void
	 */
	public static function enqueue_screen(array $screen_data)
	{
		self::record_view($screen_data);

		$data = array(
			'ajaxHandler'       => admin_url('admin-ajax.php'),
			'adminHomeURL'      => admin_url('admin.php'),
			'adminPostURL'      => admin_url('post.php'),
			'nonce'             => wp_create_nonce('sbr-admin'),
			'assetsURL'         => SB_COMMON_ASSETS,
			'iconsList'         => SB_Utils::get_icons(),
			'isPro'             => Util::sbr_is_pro(),
			'isProPlus'         => Util::sbr_is_pro_plus(),
			'providers'         => Util::get_providers(),
			'pluginStatus'      => ( new AuthorizationStatusCheck() )->get_statuses(),
			'freeRetrieverData' => Util::get_free_retriever_data(),
			'feedData'          => array(),
			'feedsList'         => array(),
			'feedsCount'        => 0,
			'sourcesList'       => SBR_Sources::get_sources_list(),
			'sourcesCount'      => SBR_Sources::get_sources_count(),
			'reactScreen'       => self::SCREEN,
			'reviewInvitations' => $screen_data,
		);

		/**
		 * @param array<string, mixed> $data Localised data for the Review Invitations screen.
		 */
		$data = apply_filters('sbr_invitations_builder_data', $data);

		$js_file = SB_CUSTOMIZER_ASSETS . '/build/static/js/main.js';

		if (! SB_Utils::is_production()) {
			$js_file = 'http://localhost:3000/static/js/main.js';
		} else {
			wp_enqueue_style(
				'sb-customizer-style',
				SB_CUSTOMIZER_ASSETS . '/build/static/css/main.css',
				array(),
				Util::asset_version('vendor/smashballoon/customizer/sb-common/sb-customizer/build/static/css/main.css')
			);
		}

		wp_enqueue_script(
			'sb-customizer-app',
			$js_file,
			array( 'wp-i18n', 'jquery' ),
			Util::asset_version('vendor/smashballoon/customizer/sb-common/sb-customizer/build/static/js/main.js'),
			true
		);
		wp_localize_script('sb-customizer-app', 'sb_customizer', $data);
		wp_set_script_translations('sb-customizer-app', 'reviews-feed', SBR_PLUGIN_DIR . 'languages/');
	}
}
