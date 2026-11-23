<?php

/**
 * Bootstrap file for Reviews Feed plugin
 *
 * @package suspended SmashBalloon\Reviews
 */

if (! defined('ABSPATH')) {
	exit; // Exit if accessed directly.
}

if (!defined('SBR_DBVERSION')) {
	define('SBR_DBVERSION', '1.5');
}

if (!defined('SBR_MENU_SLUG')) {
	define('SBR_MENU_SLUG', 'sbr');
}

if (!defined('SBR_SLUG')) {
	define('SBR_SLUG', 'sbr');
}

if (!defined('SBR_PLUGIN_URL')) {
	define('SBR_PLUGIN_URL', plugin_dir_url(__FILE__));
}


if (!defined('SBR_REST_DOMAIN')) {
	define('SBR_REST_DOMAIN', 'SBR/v1');
}

if (!defined('SBR_SMASH_USAGE_TRACKING_API_URL')) {
	define('SBR_SMASH_USAGE_TRACKING_API_URL', 'https://usage.smashballoon.com/api');
}

// Common Library Assets URL
if (!defined('SB_COMMON_ASSETS')) {
	define('SB_COMMON_ASSETS', plugin_dir_url(__FILE__) . 'vendor/smashballoon/customizer/sb-common/');
}

// Common Library Assets URL
if (!defined('SB_COMMON_ASSETS_DIR')) {
	define('SB_COMMON_ASSETS_DIR', __DIR__ . '/vendor/smashballoon/customizer/sb-common/');
}

// Customizer Assets URL
if (!defined('SB_CUSTOMIZER_ASSETS')) {
	define('SB_CUSTOMIZER_ASSETS', plugin_dir_url(__FILE__) . 'vendor/smashballoon/customizer/sb-common/sb-customizer');
}

if (!defined('SB_CUSTOMIZER_COMMON_ASSETS')) {
	define('SB_CUSTOMIZER_COMMON_ASSETS', plugin_dir_url(__FILE__) . 'vendor/smashballoon/customizer/sb-common/assets/');
}

//Customizer Tabs Path
if (!defined('SBR_CUSTOMIZER_TABS_PATH')) {
	define('SBR_CUSTOMIZER_TABS_PATH', __DIR__ . '/class/Common/Customizer/Tabs/');
}

//Customizer Tabs Name Space
if (!defined('SBR_CUSTOMIZER_TABS_NAMESPACE')) {
	define('SBR_CUSTOMIZER_TABS_NAMESPACE', 'SmashBalloon\Reviews\Common\Customizer\Tabs\\');
}

//Settings Page Tabs Path
if (!defined('SBR_SETTINGSPAGE_TABS_PATH')) {
	define('SBR_SETTINGSPAGE_TABS_PATH', __DIR__ . '/class/Common/Settings/Tabs/');
}

//Settings Page Tabs Name Space
if (!defined('SBR_SETTINGSPAGE_TABS_NAMESPACE')) {
	define('SBR_SETTINGSPAGE_TABS_NAMESPACE', 'SmashBalloon\Reviews\Common\Settings\Tabs\\');
}

// Relay API URL - Single URL for all providers
// Override locally via wp-config.php: define('SBR_RELAY_BASE_URL', 'http://your-local-url/api/v1.0/');
if (!defined('SBR_RELAY_BASE_URL')) {
	define('SBR_RELAY_BASE_URL', 'https://reviews.smashballoon.com/api/v1.0/');
}

if (!defined('SBR_CONNECT_SITE_URL')) {
	define('SBR_CONNECT_SITE_URL', 'https://connect.smashballoon.com/auth/rv/');
}


if (!defined('SBR_CRON_UPDATE_CACHE_TIME')) {
	define('SBR_CRON_UPDATE_CACHE_TIME', 60 * 60 * 24 * 60);
}

//Feed Locator
if (!defined('SBR_FEED_LOCATOR')) {
	define('SBR_FEED_LOCATOR', 'sbr_feed_locator');
}

//Feed Table
if (!defined('SBR_FEEDS_TABLE')) {
	define('SBR_FEEDS_TABLE', 'sbr_feeds');
}

//Feed Sources
if (!defined('SBR_SOURCES_TABLE')) {
	define('SBR_SOURCES_TABLE', 'sbr_sources');
}

//Feed Caches
if (!defined('SBR_FEED_CACHES_TABLE')) {
	define('SBR_FEED_CACHES_TABLE', 'sbr_feed_caches');
}

//Reviews Post Table
if (!defined('POSTS_TABLE_NAME')) {
	define('POSTS_TABLE_NAME', 'sbr_reviews_posts');
}

//Feed Posts
if (!defined('SBR_POSTS_TABLE')) {
	define('SBR_POSTS_TABLE', 'sbr_reviews_posts');
}
// Review invitations' tables and the form submissions they write to (SBR-157): Pro creates them, but Free
// still erases, exports and prunes what a downgraded store kept (Common\Invitations\Privacy).
if (!defined('SBR_FORM_SUBMISSIONS')) {
	define('SBR_FORM_SUBMISSIONS', 'sbr_form_submissions');
}
if (!defined('SBR_INVITATIONS_TABLE')) {
	define('SBR_INVITATIONS_TABLE', 'sbr_review_invitations');
}
if (!defined('SBR_INVITATION_OPTOUTS_TABLE')) {
	define('SBR_INVITATION_OPTOUTS_TABLE', 'sbr_review_invitation_optouts');
}

//Menu Slug
if (!defined('SBR_CUSTOMIZER_MENU_SLUG')) {
	define('SBR_CUSTOMIZER_MENU_SLUG', 'sbr');
}

// Identify plugin is in production mode
if (!defined('SBR_PRODUCTION')) {
	define('SBR_PRODUCTION', true);
}
if (!defined('SBR_REFRESH_THRESHOLD_OFFSET')) {
	define('SBR_REFRESH_THRESHOLD_OFFSET', 40 * 86400);
}
if (!defined('SBR_MINIMUM_INTERVAL')) {
	define('SBR_MINIMUM_INTERVAL', 600);
}
if (!defined('SBR_STORE_URL')) {
	define('SBR_STORE_URL', 'https://smashballoon.com/');
}

if (!defined('SBR_FB_CONNECT_URL')) {
	define('SBR_FB_CONNECT_URL', 'https://connect.smashballoon.com/auth/fb/');
}

require_once trailingslashit(SBR_PLUGIN_DIR) . 'vendor/autoload.php';
require_once trailingslashit(SBR_PLUGIN_DIR) . 'class/sbr-functions.php';


//Customizer container config
$customizerContainer = \Smashballoon\Customizer\V2\Container::getInstance();
$customizerContainer->set(\Smashballoon\Customizer\V2\Config\Proxy::class, new \SmashBalloon\Reviews\Common\Builder\Config\Proxy());
$serviceContainerClass = SmashBalloon\Reviews\Common\Util::sbr_is_pro() ? \SmashBalloon\Reviews\Pro\ServiceContainer::class : \SmashBalloon\Reviews\Common\ServiceContainer::class;
$commonServiceContainer = \SmashBalloon\Reviews\Common\Container::get_instance()->get($serviceContainerClass)->register();

// Initialize the About Us page.
if (class_exists('\SmashBalloon\Reviews\Vendor\Smashballoon\Framework\Packages\AboutUs\AboutUsManager')) {
	$sbr_about_plugin_file = defined('SBR_PRO') && SBR_PRO
		? SBR_PLUGIN_DIR . 'sb-reviews-pro.php'
		: SBR_PLUGIN_DIR . 'sb-reviews.php';

	\SmashBalloon\Reviews\Vendor\Smashballoon\Framework\Packages\AboutUs\AboutUsManager::init(
		array(
			'plugin_slug'    => 'sb-reviews',
			'plugin_name'    => 'Reviews Feed',
			'plugin_version' => SBRVER,
			'plugin_file'    => $sbr_about_plugin_file,
			'menu_parent'    => 'sbr',
			'page_slug'      => 'sbr-about',
			'menu_position'  => 4,
			'is_pro'         => defined('SBR_PRO') && SBR_PRO,
		)
	);
}

$sbr_main_plugin_file = defined('SBR_PRO') && SBR_PRO
	? SBR_PLUGIN_DIR . 'sb-reviews-pro.php'
	: SBR_PLUGIN_DIR . 'sb-reviews.php';
register_deactivation_hook(
	$sbr_main_plugin_file,
	function () {
		wp_clear_scheduled_hook(\SmashBalloon\Reviews\Common\UsageTracking\Config::CRON_HOOK);
		// Review invitations' sweep and prune (InvitationsManager::SWEEP_HOOK / PRUNE_HOOK): Pro schedules them
		// again on its next load, so nothing is left queued with no listener after deactivating or switching to Free.
		wp_clear_scheduled_hook('sbr_review_invitations_sweep');
		wp_clear_scheduled_hook('sbr_review_invitations_prune');
	}
);

// Initialize the deactivation feedback survey.
if (class_exists('\SmashBalloon\Reviews\Vendor\Smashballoon\Framework\Packages\Feedback\FeedbackManager')) {
	$sbr_plugin_slug = defined('SBR_PRO') && SBR_PRO ? 'reviews-feed-pro' : 'reviews-feed';
	$sbr_plugin_file = defined('SBR_PRO') && SBR_PRO
		? SBR_PLUGIN_DIR . 'sb-reviews-pro.php'
		: SBR_PLUGIN_DIR . 'sb-reviews.php';

	\SmashBalloon\Reviews\Vendor\Smashballoon\Framework\Packages\Feedback\FeedbackManager::init([
		'plugin_slug'        => $sbr_plugin_slug,
		'plugin_name'        => 'Smash Balloon Reviews Feed',
		'plugin_version'     => SBRVER,
		'plugin_file'        => $sbr_plugin_file,
		'support_url'        => 'https://smashballoon.com/support/',
		'enable_help_widget' => true,
		'help_url'           => 'https://smashballoon.com/docs/reviews/',
	]);
}

// Initialize the WP-compliance Consent package.
if (class_exists('\SmashBalloon\Reviews\Vendor\Smashballoon\Framework\Packages\Consent\ConsentManager')) {
	$sbr_pro = ( class_exists('\SmashBalloon\Reviews\Common\Util') && \SmashBalloon\Reviews\Common\Util::sbr_is_pro() );
	\SmashBalloon\Reviews\Vendor\Smashballoon\Framework\Packages\Consent\ConsentManager::init(
		array(
			'plugin_slug'         => 'reviews-feed',
			'plugin_name'         => $sbr_pro ? 'Reviews Feed Pro' : 'Reviews Feed',
			'utm_slug'            => 'reviews',
			'legacy_class'        => 'SBR_Consent',
			'is_pro'              => $sbr_pro,
			'show_reprompt_modal' => ! $sbr_pro,
			'pro_init_option'     => $sbr_pro ? 'sbr_pro_consent_initialized' : null,
			// SMASH-2630: sites that had opted in to usage tracking keep sharing
			// after the consent update (run once by the package). Reads the raw
			// toggle, because Config::is_enabled() already includes the consent gate.
			// SMASH-2686: 2.10.0 saved usagetracking = true as a default on any
			// Settings save, so the toggle alone is not proof. A stored site token
			// is: only the 2.11.0+ tracker stores one, and only while enabled.
			'legacy_optin'        => static function () {
				$settings = get_option('sbr_settings', array());
				if (! is_array($settings) || empty($settings['usagetracking'])) {
					return false;
				}
				$token = get_option(\SmashBalloon\Reviews\Common\UsageTracking\Config::OPTION_SITE_TOKEN, '');
				return is_string($token) && '' !== $token;
			},
		)
	);
}
