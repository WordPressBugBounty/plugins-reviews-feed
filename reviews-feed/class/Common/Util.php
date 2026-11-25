<?php

// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
// Note: Table name interpolation is safe (uses internal constants, not user input).

namespace SmashBalloon\Reviews\Common;

use SmashBalloon\Reviews\Common\Builder\SBR_Sources;
use SmashBalloon\Reviews\Common\Customizer\DB;
use SmashBalloon\Reviews\Common\Helpers\SBR_Error_Handler;
use SmashBalloon\Reviews\Common\Utils\SourceFetchOutcome;
use SmashBalloon\Reviews\Pro\Integrations\Providers\EDD;
use Smashballoon\Customizer\V2\SB_Utils;

class Util
{
	public static function isProduction()
	{
		return SBR_PRODUCTION;
	}

	public static function UTMCampaign()
	{
		return '';
	}

	/**
	 * Get feature flags from config file
	 *
	 * @return array
	 */
	public static function get_feature_flags()
	{
		$config_file = SBR_PLUGIN_DIR . 'config/feature-flags.php';
		if (file_exists($config_file)) {
			return include $config_file;
		}
		return [];
	}

	/**
	 * Check if a provider is disabled via feature flags
	 *
	 * @param string $provider_type Provider type to check
	 * @return bool
	 */
	public static function is_provider_disabled($provider_type)
	{
		$flags = self::get_feature_flags();
		$disabled = isset($flags['disabled_providers']) ? $flags['disabled_providers'] : [];
		return in_array($provider_type, $disabled, true);
	}

	/**
	 * Resolve EDD's pluginRequired / pluginRequiredMessage for the customizer
	 * provider tile. Strict: in Pro the gate requires both EDD core AND the
	 * EDD Reviews extension — otherwise the modal would let users add a source
	 * the integration can't actually capture new reviews for.
	 *
	 * Free builds may not ship class/Pro/Integrations/Providers/EDD.php, so
	 * fall back to the prior core-only check there. Free never reaches this
	 * tile in the disabled-from-extension state anyway (EDD shows as an
	 * upsell, not a regular provider), but the fallback keeps parity with
	 * pre-existing behavior.
	 *
	 * @return array Two-key map: pluginRequired (bool), pluginRequiredMessage (string)
	 */
	private static function get_edd_provider_status()
	{
		if (class_exists(EDD::class)) {
			return [
				'pluginRequired'        => ! EDD::is_active_static(),
				'pluginRequiredMessage' => EDD::plugin_required_message(),
			];
		}

		return [
			'pluginRequired'        => ! ( class_exists('Easy_Digital_Downloads') || defined('EDD_VERSION') ),
			'pluginRequiredMessage' => __('Enable Easy Digital Downloads plugin to use it as a source', 'reviews-feed'),
		];
	}

	public static function get_providers()
	{
		// Filter out disabled providers
		$providers = array_filter(self::all_providers(), function ($provider) {
			return ! self::is_provider_disabled(is_string($provider['type'] ?? null) ? $provider['type'] : '');
		});

		return array_values($providers);
	}

	/**
	 * Display name for every platform a review or source can carry, keyed by type.
	 *
	 * Unlike get_providers() it keeps disabled platforms and adds the ones that are
	 * not an add-source tile. A platform mark is named from it, in PHP and, as
	 * `providerLabels`, in the customizer.
	 *
	 * @return array<string, string>
	 */
	public static function get_provider_labels()
	{
		// Form names match WpForms / FormidableForms::FORM_PLUGIN_NAME (Pro only); `sbr` is the
		// first-party review form (InvitationForm::FORM_PLUGIN_ID), named as its forms_list() pluginName.
		$labels = array(
			'wpforms'    => 'WPForms',
			'formidable' => 'Formidable Forms',
			'sbr'        => 'Reviews Feed',
			'zomato'     => 'Zomato',
		);

		foreach (self::all_providers() as $provider) {
			if (isset($provider['type'], $provider['name']) && is_string($provider['type']) && is_string($provider['name'])) {
				$labels[ $provider['type'] ] = $provider['name'];
			}
		}

		return $labels;
	}

	/**
	 * Every add-source platform, disabled ones included.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private static function all_providers()
	{
		$campaign = self::sbr_is_pro() ? 'reviews-pro' : 'reviews-free';

		$providers = [
			[
				'type'    => 'google',
				'name'    => 'Google',
				'heading' => __('Place ID', 'reviews-feed'),
				'placeholder' => __('Enter Place ID', 'reviews-feed'),
				'docLink' => 'https://smashballoon.com/doc/creating-a-google-api-key/?utm_campaign=' . $campaign . '&utm_source=settings&utm_medium=docs'
			],
			[
				'type' => 'facebook',
				'name' => 'Facebook'
			],
			[
				'type' => 'tripadvisor',
				'name' => 'TripAdvisor',
				'heading' => __('Page URL', 'reviews-feed'),
				'placeholder' => __('https://tripadvisor.com/...', 'reviews-feed'),
				// API key is OPTIONAL: the relay falls back to a shared TripAdvisor
				// Content API key when none is sent, so the add-source flow must keep
				// the Skip button. 'apiKey' => true still shows the (optional) key step;
				// dropping 'mandatoryApiKey' stops the customizer from hiding Skip and
				// gating Next on a non-empty field. (SMASH-1690 / WPSA #71949)
				'apiKey' => true,
				// Same shape as google and yelp above. The page itself is being
				// rewritten for Terra under SMASH-1974 — until it is, it still walks
				// the reader to the retired ?screen=credentials portal.
				'docLink' => 'https://smashballoon.com/doc/creating-a-tripadvisor-api-key/?utm_campaign=' . $campaign . '&utm_source=settings&utm_medium=docs'
			],
			[
				'type' => 'yelp',
				'name' => 'Yelp',
				'heading' => __('Page URL', 'reviews-feed'),
				'placeholder' => __('https://yelp.com/...', 'reviews-feed'),
				'docLink' => 'https://smashballoon.com/doc/creating-a-yelp-api-key/?utm_campaign=' . $campaign . '&utm_source=settings&utm_medium=docs'
			],
			[
				'type' => 'trustpilot',
				'name' => 'TrustPilot',
				'heading' => __('Page URL', 'reviews-feed'),
				'placeholder' => __('https://trustpilot.com/review/...', 'reviews-feed'),
				'onlyDetails' => true
			],
			[
				'type' => 'wordpress.org',
				'name' => 'WordPress.org',
				'heading' => __('Page URL', 'reviews-feed'),
				'placeholder' => __('https://wordpress.org/...', 'reviews-feed'),
				'onlyDetails' => true
			],
			[
				'type' => 'woocommerce',
				'name' => 'WooCommerce',
				'heading' => __('Product', 'reviews-feed'),
				'placeholder' => __('Select a product', 'reviews-feed'),
				'onlyDetails' => true,
				'isLocal' => true,
				'pluginRequired' => ! ( class_exists('WooCommerce') || function_exists('WC') ),
				'pluginRequiredMessage' => __('Enable WooCommerce plugin to use it as a source', 'reviews-feed'),
			],
			array_merge(
				[
					'type' => 'edd',
					'name' => 'Easy Digital Downloads',
					'heading' => __('Download', 'reviews-feed'),
					'placeholder' => __('Select a download', 'reviews-feed'),
					'onlyDetails' => true,
					'isLocal' => true,
				],
				self::get_edd_provider_status()
			),
			[
				'type' => 'airbnb',
				'name' => 'Airbnb',
				'heading' => __('Listing URL', 'reviews-feed'),
				'placeholder' => __('https://www.airbnb.com/rooms/...', 'reviews-feed'),
				'onlyDetails' => true
			],
			[
				'type' => 'booking',
				'name' => 'Booking.com',
				'heading' => __('Hotel URL', 'reviews-feed'),
				'placeholder' => __('https://www.booking.com/hotel/...', 'reviews-feed'),
				'onlyDetails' => true
			],
			[
				'type' => 'aliexpress',
				'name' => 'AliExpress',
				'heading' => __('Product URL', 'reviews-feed'),
				'placeholder' => __('https://www.aliexpress.com/item/...', 'reviews-feed'),
				'onlyDetails' => true
			]
		];

		return $providers;
	}

	/**
	* Used as a listener for the account connection process. If
	* data is returned from the account connection processed it's used
	* to generate the list of possible sources to chose from.
	*
	* @return array|bool
	*
	* @since 1.0
	*/
	public static function maybe_source_connection_data()
	{
		$nonce = !empty($_GET['cff_con']) ? sanitize_key($_GET['cff_con']) : '';
		if (!wp_verify_nonce($nonce, 'cff_con')) {
			return false;
		}

		if (
			isset($_GET['cff_access_token'])
			&& isset($_GET['cff_final_response'])
			&& $_GET['cff_final_response'] == 'true'
		) {
			$access_token = sanitize_text_field(wp_unslash($_GET['cff_access_token']));
			$return = Util::retrieve_available_pages($access_token);

			if ($return) {
				return $return;
			} else {
				return array('error' => __('Unable to connect to Facebook to retrieve account information.', 'reviews-feed'));
			}
		}
		return false;
	}

	/**
	 * Uses the Facebook API to retrieve a list of pages for the
	 * access token
	 *
	 * @param string $access_token
	 *
	 * @return array|bool
	 *
	 * @since 1.0
	 */
	public static function retrieve_available_pages($access_token)
	{
		//Get User Info
		$user_url = 'https://graph.facebook.com/me?fields=name,id,picture&access_token=' . urlencode($access_token);
		$user_id_data = wp_remote_retrieve_body(wp_remote_get($user_url));
		$user_id_data_arr = json_decode($user_id_data, true);

		$url = 'https://graph.facebook.com/me/accounts?fields=access_token,name,id,overall_star_rating,rating_count&limit=500&access_token=' . urlencode($access_token);
		$pages_data = wp_remote_retrieve_body(wp_remote_get($url));
		$pages_data_arr = json_decode($pages_data, true);


		if (isset($pages_data_arr['data'])) {
			$return = [
				'user' => $user_id_data_arr,
				'pages' => $pages_data_arr['data'],
			];

			return $return;
		} elseif (isset($pages_data_arr['error'])) {
			return $pages_data_arr;
		} else {
			return [
				'error' => [
					'code' => 'HTTP Request',
					'message' => __('Your server could not complete a remote request to Facebook\'s API. Your host may be blocking access or
                    there may be a problem with your server.', 'reviews-feed')
				]
			];
		}
	}

	public static function currentPageIs($page)
	{
		$current_screen = get_current_screen();
		return $current_screen !== null && !empty($current_screen) && strpos($current_screen->id, $page) !== false;
	}

	/**
	 * Check Notices for no Provider API KEY
	 *
	 *
	 * @return boolean
	 *
	 * @since 1.0
	 */
	public static function check_notice_provider_nokey($api_limits)
	{
		$noapi_providers = ['wordpress.org', 'trustpilot'];
		$is_true = $api_limits == $noapi_providers ? false : true;

		foreach ($noapi_providers as $provider) {
			if ($api_limits == [$provider]) {
				$is_true = false;
			}
		}
		return $is_true;
	}

	/**
	 * Returns a list of notices to be displayed in the SB Reviews Pages
	 *
	 *
	 * @return array
	 *
	 * @since 1.0
	 */
	public static function get_plugin_notices()
	{
		$notices = [];

		$api_limits = get_option('sbr_apikeys_limit', []);
		$should_show_notice = is_array($api_limits) && sizeof($api_limits) > 0 && Util::check_notice_provider_nokey($api_limits);
		if ($should_show_notice) {
			array_push($notices, [
				'type' => 'error',
				'heading' => __('New reviews will not display until an API key is entered for your sources.', 'reviews-feed'),
				'description' => __('Due to API limitations your feeds will not show new reviews until you enter an API key on the settings page.', 'reviews-feed'),
				'actions' => [
					[
						'type' => 'primary',
						'text' => __('How to create an API key', 'reviews-feed'),
						'link' => admin_url('admin.php?page=sbr-settings')
					],
					[
						'type' => 'secondary',
						'text' => __('Go to Settings page', 'reviews-feed'),
						'link' => admin_url('admin.php?page=sbr-settings')
					]
				]
			]);
		}

		$noAPIKeyProviders = ['trustpilot', 'wordpress.org'];
		$noAPIProviderxists = count(array_intersect($noAPIKeyProviders, $api_limits)) ? true : false;

		if ($noAPIProviderxists) {
			array_push($notices, [
				'type' => 'error',
				'heading' => __('You have reached the number of allowed sources.', 'reviews-feed'),
				'description' => __('Due to API limitations your feeds will not show new reviews because you have reached the number of allowed sources.', 'reviews-feed'),
			]);
		}

		// Unshift, not push. Customizer bundles before SMASH-2411 render
		// pluginNotices[0] and nothing else, so a later notice is invisible
		// whenever an earlier one fires. Both
		// notices above gate on `sbr_apikeys_limit`, which is currently never
		// populated (SMASH-1901 D3), so appending happened to work; the moment
		// that bug is fixed it would have silently suppressed this one on exactly
		// the sites hitting source limits. This has a hard external deadline and
		// they do not, so it goes first rather than depending on a bug staying
		// broken.
		$tripadvisor_sunset = self::get_tripadvisor_sunset_notice();
		if ($tripadvisor_sunset !== null) {
			array_unshift($notices, $tripadvisor_sunset);
		}

		// Last: a bundle older than SMASH-2411 still renders only pluginNotices[0].
		$failing_sources = self::get_failing_sources_notice();
		if ($failing_sources !== null) {
			$notices[] = $failing_sources;
		}

		return $notices;
	}

	/**
	 * A source name as HTML text for PluginNotices' innerHTML: decoded, then escaped, so "I &lt;3 Cafe"
	 * (sanitize_text_field()'s storage) reads "I <3 Cafe" and a stored tag reads as text. No strip: it cuts
	 * "I <3 Cafe" to "I". Both transports keep the escape — the JSON responses and wp_localize_script(), which
	 * decodes only top-level scalars (class-wp-scripts.php:657); pluginNotices is nested.
	 *
	 * @param string $text
	 * @return string
	 */
	private static function notice_html($text)
	{
		return esc_html(trim(html_entity_decode($text, ENT_QUOTES, 'UTF-8')));
	}

	/** How many failing source names the notice lists before "and N more". */
	const FAILING_SOURCES_NOTICE_NAMES = 5;

	/**
	 * Name the sources a feed uses that the site itself has to fix (SMASH-2411): config states, such as an inactive
	 * WooCommerce or EDD. Provider failures are never shown to the client; we monitor providers ourselves.
	 *
	 * @return array|null Notice in the get_plugin_notices() shape, or null.
	 */
	public static function get_failing_sources_notice()
	{
		$db = new DB();
		$failing = [];
		foreach ($db->sources_with_fetch_state() as $row) {
			$state = SourceFetchOutcome::decode_state((string) $row['error']);
			if ($state === null || $state['scope'] !== SourceFetchOutcome::SCOPE_CONFIG) {
				continue;
			}
			$name = self::notice_html((string) $row['name']);
			$failing[(string) $row['account_id']] = $name !== '' ? $name : self::notice_html((string) $row['account_id']);
		}
		if (empty($failing)) {
			return null;
		}

		// Exact ids from each feed's settings: a LIKE would let "acme" match "acme-shop".
		$used = array_values(array_intersect_key($failing, array_flip($db->feed_source_ids())));
		if (empty($used)) {
			return null;
		}

		$names = implode(', ', array_slice($used, 0, self::FAILING_SOURCES_NOTICE_NAMES));
		$more = count($used) - self::FAILING_SOURCES_NOTICE_NAMES;
		if ($more > 0) {
			/* translators: 1: comma-separated source names, 2: how many more sources */
			$names = sprintf(__('%1$s and %2$d more', 'reviews-feed'), $names, $more);
		}

		return [
			'type' => 'error',
			'heading' => __('Some sources could not fetch new reviews.', 'reviews-feed'),
			'description' => sprintf(
				/* translators: %s: comma-separated source names */
				__('Affected: %s. The plugin or item these sources read reviews from isn\'t available. Reviews already saved still show in your feeds.', 'reviews-feed'),
				$names
			),
		];
	}

	/**
	 * Timestamp TripAdvisor deprecates every legacy Content API key.
	 *
	 * Verbatim from docs.terra.tripadvisor.com/docs/faq.md: "The legacy Content
	 * API will be sunset and API keys deprecated on August 31, 2026."
	 */
	const TRIPADVISOR_CONTENT_API_SUNSET = '2026-08-31T23:59:59+00:00';

	/**
	 * Warn only the sites that have to act (SMASH-1835).
	 *
	 * A site running its OWN legacy TripAdvisor key loses it on the sunset date,
	 * and only the site owner can replace it. A keyless site needs no notice: it
	 * rides the relay's shared credential and moves platforms without any action
	 * here, so nagging it would be noise about something it cannot fix.
	 *
	 * @return array|null Notice in the get_plugin_notices() shape, or null.
	 */
	public static function get_tripadvisor_sunset_notice()
	{
		$stored_keys = get_option('sbr_apikeys', []);
		$key = is_array($stored_keys) && isset($stored_keys['tripadvisor']) && is_string($stored_keys['tripadvisor'])
			? trim($stored_keys['tripadvisor'])
			: '';

		// No key of their own, or already a Terra key — nothing to do.
		if ($key === '' || self::is_tripadvisor_terra_key($key)) {
			return null;
		}

		// A dying key only matters if something is actually using it.
		if (empty(SBR_Sources::sources_by_providers(['tripadvisor']))) {
			return null;
		}

		$sunset = strtotime(self::TRIPADVISOR_CONTENT_API_SUNSET);
		$has_passed = $sunset !== false && time() > $sunset;

		// The const is the only place the date lives. It used to be hardcoded in
		// the copy as well, so moving the const would have left the heading
		// quoting the old date while the branch flipped. Interpolating also keeps
		// a date change from invalidating every translation of these strings, and
		// renders in the site's own format.
		// get_option() is mixed, and a site can store an empty date_format.
		// 'F j, Y' is WP's own default and renders the date the copy used to
		// hardcode.
		$date_format = get_option('date_format');
		$date_format = is_string($date_format) && $date_format !== '' ? $date_format : 'F j, Y';

		$sunset_date = $sunset === false
			? substr(self::TRIPADVISOR_CONTENT_API_SUNSET, 0, 10)
			: date_i18n($date_format, $sunset);

		$heading = $has_passed
			? __('Your TripAdvisor API key has stopped working', 'reviews-feed')
			/* translators: %s: date TripAdvisor retires the legacy Content API. */
			: sprintf(__('Your TripAdvisor API key stops working on %s', 'reviews-feed'), $sunset_date);

		// Two ways out, and the cheaper one is listed first on purpose: removing
		// the key falls back to the connection built into the plugin and needs
		// no account anywhere. No doc link here on purpose: the notice's job is
		// the two remedies, and the key doc is one click away on the page the
		// button lands on.
		$description = $has_passed
			/* translators: %s: date TripAdvisor retired the legacy Content API. */
			? sprintf(__('TripAdvisor retired the API this key belongs to on %s. Remove the key on the Settings page to switch back to the connection built into the plugin, or replace it with a key from TripAdvisor\'s new Terra platform.', 'reviews-feed'), $sunset_date)
			: __('TripAdvisor is retiring the API this key belongs to. Before then, either remove the key on the Settings page to switch back to the connection built into the plugin, or replace it with a key from TripAdvisor\'s new Terra platform.', 'reviews-feed');

		return [
			// 'error' for both states, not 'warning': the renderer puts this
			// straight onto data-type (PluginNotices.js:25) and sb-common.css
			// only styles [data-type=error], so anything else renders unstyled.
			'type' => 'error',
			'heading' => $heading,
			'description' => $description,
			'actions' => [
				[
					'type' => 'primary',
					'text' => __('Manage API Keys', 'reviews-feed'),
					// Anchored: the API keys section sits ~1700px down a ~3200px page, so
					// landing at the top left the remedy off screen. The customizer scrolls
					// to this id once the section renders (SettingsPage.js).
					'link' => admin_url('admin.php?page=sbr-settings') . '#sbr-settings-apikeys',
				],
			],
		];
	}

	/**
	 * Terra issues UUIDs; legacy Content API keys are 32 hex characters. The two
	 * sets cannot overlap, which is what lets the relay route per key — mirror of
	 * TripAdvisor::looksLikeTerraKey() in sb-relay.
	 *
	 * @param string $key
	 *
	 * @return bool
	 */
	public static function is_tripadvisor_terra_key($key)
	{
		if (!is_string($key)) {
			return false;
		}

		return preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $key) === 1;
	}

	/**
	 * Get Smahballoon Plugins Info
	 *
	 * @since 1.0
	 */
	public static function get_plugins_info()
	{
		$installed_plugins = get_plugins();
		$campaign = self::sbr_is_pro() ? 'reviews-pro' : 'reviews-free';

		$plugins_list = [
			'facebook' => [
				'free' => 'custom-facebook-feed/custom-facebook-feed.php',
				'pro' => 'custom-facebook-feed-pro/custom-facebook-feed.php',
				'link' => 'https://smashballoon.com/custom-facebook-feed/?utm_campaign=' . $campaign . '&utm_source=about-us&utm_medium=marketing'
			],
			'instagram' => [
				'free' => 'instagram-feed/instagram-feed.php',
				'pro' => 'instagram-feed-pro/instagram-feed.php',
				'link' => 'https://smashballoon.com/instagram-feed/?utm_campaign=' . $campaign . '&utm_source=about-us&utm_medium=marketing'
			],
			'twitter' => [
				'free' => 'custom-twitter-feeds/custom-twitter-feed.php',
				'pro' => 'custom-twitter-feeds-pro/custom-twitter-feed.php',
				'link' => 'https://smashballoon.com/custom-twitter-feeds/?utm_campaign=' . $campaign . '&utm_source=about-us&utm_medium=marketing'
			],
			'youtube' => [
				'free' => 'feeds-for-youtube/youtube-feed.php',
				'pro' => 'youtube-feed-pro/youtube-feed.php',
				'link' => 'https://smashballoon.com/youtube-feed/?utm_campaign=' . $campaign . '&utm_source=about-us&utm_medium=marketing'
			]
		];

		foreach ($plugins_list as $name => $plugin) {
			$type = 'none';
			$activated = 'none';
			if (isset($installed_plugins[$plugin['free']])) {
				$type = 'free';
				$activated = is_plugin_active($plugin['free']);
			}
			if (isset($installed_plugins[$plugin['pro']])) {
				$type = 'pro';
				$activated = is_plugin_active($plugin['pro']);
			}
			$plugins_list[$name]['activated'] = $activated;
			$plugins_list[$name]['type'] = $type;
		}

		return [
			'facebook' => [
				'plugin' => $plugins_list['facebook']['pro'],
				'link' => $plugins_list['facebook']['link'],
				'download_plugin' => 'https://downloads.wordpress.org/plugin/custom-facebook-feed.zip',
				'title' => __('Custom Facebook Feed', 'reviews-feed'),
				'description' => __('Add Facebook posts from your timeline, albums and much more.', 'reviews-feed'),
				'icon' => 'fb-icon.svg',
				'activated' => $plugins_list['facebook']['activated'],
				'type' => $plugins_list['facebook']['type'],
			],
			'instagram' => [
				'plugin' => $plugins_list['instagram']['pro'],
				'link' => $plugins_list['instagram']['link'],
				'download_plugin' => 'https://downloads.wordpress.org/plugin/instagram-feed.zip',
				'title' => __('Instagram Feed', 'reviews-feed'),
				'description' => __('A quick and elegant way to add your Instagram posts to your website. ', 'reviews-feed'),
				'icon' => 'insta-icon.svg',
				'activated' => $plugins_list['instagram']['activated'],
				'type' => $plugins_list['instagram']['type'],
			],
			'twitter' => [
				'plugin' => $plugins_list['twitter']['pro'],
				'link' => $plugins_list['twitter']['link'],
				'download_plugin' => 'https://downloads.wordpress.org/plugin/custom-twitter-feeds.zip',
				'title' => __('Custom Twitter Feeds', 'reviews-feed'),
				'description' => __('A customizable way to display tweets from your Twitter account. ', 'reviews-feed'),
				'icon' => 'twitter-icon.svg',
				'activated' => $plugins_list['twitter']['activated'],
				'type' => $plugins_list['twitter']['type'],
			],
			'youtube' => [
				'plugin' => $plugins_list['youtube']['pro'],
				'link' => $plugins_list['youtube']['link'],
				'download_plugin' => 'https://downloads.wordpress.org/plugin/feeds-for-youtube.zip',
				'title' => __('Feeds for YouTube', 'reviews-feed'),
				'description' => __('A simple yet powerful way to display videos from YouTube. ', 'reviews-feed'),
				'icon' => 'youtube-icon.svg',
				'activated' => $plugins_list['youtube']['activated'],
				'type' => $plugins_list['youtube']['type'],
			]
		];
	}

	/**
	 * Determine WPVibe's install/activation status.
	 *
	 * Scans the installed-plugins list for a plugin whose folder is
	 * `vibe-ai/`, rather than assuming a specific main-file name -- a
	 * plugin's wp.org slug and its main file are not guaranteed to match.
	 * Mirrors Instagram Feed Pro's SBI_Global_Settings::get_wpvibe_status()
	 * (cascaded to Reviews Feed per SBR-499 / SMASH-1994).
	 *
	 * @since SBR-499
	 *
	 * @return array{status: string, basename: string|null} status is one
	 *               of 'not_installed' | 'inactive' | 'active'.
	 */
	public static function get_wpvibe_status()
	{
		if (!function_exists('get_plugins')) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		$wpvibe_basename = null;
		foreach (array_keys(get_plugins()) as $plugin_file) {
			// get_plugins() keys are always strings (relative plugin file
			// paths); array_keys() types them int|string only because PHP's
			// array key type is inherently mixed. The cast keeps phpstan
			// (local phpstan.neon, level 9) satisfied for strtok() and
			// is_plugin_active() below without widening the real contract.
			$plugin_file = (string) $plugin_file;
			if (strtok($plugin_file, '/') === 'vibe-ai') {
				$wpvibe_basename = $plugin_file;
				break;
			}
		}

		if (null === $wpvibe_basename) {
			return array(
				'status' => 'not_installed',
				'basename' => null,
			);
		}

		return array(
			'status' => is_plugin_active($wpvibe_basename) ? 'active' : 'inactive',
			'basename' => $wpvibe_basename,
		);
	}

	/**
	 * Get Smahballoon Recommended Plugins Info
	 *
	 * @since 1.0
	 */
	public static function get_smashballoon_recommended_plugins_info()
	{
		$installed_plugins = get_plugins();
		return [
				'wpforms'         => [
					'plugin'          => 'wpforms-lite/wpforms.php',
					'download_plugin' => 'https://downloads.wordpress.org/plugin/wpforms-lite.zip',
					'title'           => __('WPForms', 'reviews-feed'),
					'description'     => __('The most beginner friendly drag & drop WordPress forms plugin allowing you to create beautiful contact forms, subscription forms, payment forms, and more in minutes, not hours!', 'reviews-feed'),
					'icon'            => 'plugin-wpforms.png',
					'installed'       => isset($installed_plugins['wpforms-lite/wpforms.php']),
					'activated'       => is_plugin_active('wpforms-lite/wpforms.php'),
				],
				'monsterinsights' => [
					'plugin'          => 'google-analytics-for-wordpress/googleanalytics.php',
					'download_plugin' => 'https://downloads.wordpress.org/plugin/google-analytics-for-wordpress.zip',
					'title'           => __('MonsterInsights', 'reviews-feed'),
					'description'     => __('MonsterInsights makes it “effortless” to properly connect your WordPress site with Google Analytics, so you can start making data-driven decisions to grow your business.', 'reviews-feed'),
					'icon'            => 'plugin-mi.png',
					'installed'       => isset($installed_plugins['google-analytics-for-wordpress/googleanalytics.php']),
					'activated'       => is_plugin_active('google-analytics-for-wordpress/googleanalytics.php'),
				],
				'optinmonster'    => [
					'plugin'          => 'optinmonster/optin-monster-wp-api.php',
					'download_plugin' => 'https://downloads.wordpress.org/plugin/optinmonster.zip',
					'title'           => __('OptinMonster', 'reviews-feed'),
					'description'     => __('Our high-converting optin forms like Exit-Intent® popups, Fullscreen Welcome Mats, and Scroll boxes help you dramatically boost conversions and get more email subscribers.', 'reviews-feed'),
					'icon'            => 'plugin-om.png',
					'installed'       => isset($installed_plugins['optinmonster/optin-monster-wp-api.php']),
					'activated'       => is_plugin_active('optinmonster/optin-monster-wp-api.php'),
				],
				'wp_mail_smtp'    => [
					'plugin'          => 'wp-mail-smtp/wp_mail_smtp.php',
					'download_plugin' => 'https://downloads.wordpress.org/plugin/wp-mail-smtp.zip',
					'title'           => __('WP Mail SMTP', 'reviews-feed'),
					'description'     => __('Make sure your website\'s emails reach the inbox. Our goal is to make email deliverability easy and reliable. Trusted by over 1 million websites.', 'reviews-feed'),
					'icon'            => 'plugin-smtp.png',
					'installed'       => isset($installed_plugins['wp-mail-smtp/wp_mail_smtp.php']),
					'activated'       => is_plugin_active('wp-mail-smtp/wp_mail_smtp.php'),
				],
				'rafflepress'     => [
					'plugin'          => 'rafflepress/rafflepress.php',
					'download_plugin' => 'https://downloads.wordpress.org/plugin/rafflepress.zip',
					'title'           => __('RafflePress', 'reviews-feed'),
					'description'     => __('Turn your visitors into brand ambassadors! Easily grow your email list, website traffic, and social media followers with powerful viral giveaways & contests.', 'reviews-feed'),
					'icon'            => 'plugin-rp.png',
					'installed'       => isset($installed_plugins['rafflepress/rafflepress.php']),
					'activated'       => is_plugin_active('rafflepress/rafflepress.php'),
				],
				'aioseo'          => [
					'plugin'          => 'all-in-one-seo-pack/all_in_one_seo_pack.php',
					'download_plugin' => 'https://downloads.wordpress.org/plugin/all-in-one-seo-pack.zip',
					'title'           => __('All in One SEO Pack', 'reviews-feed'),
					'description'     => __('Out-of-the-box SEO for WordPress. Features like XML Sitemaps, SEO for custom post types, SEO for blogs, business sites, or ecommerce sites, and much more.', 'reviews-feed'),
					'icon'            => 'plugin-seo.png',
					'installed'       => isset($installed_plugins['all-in-one-seo-pack/all_in_one_seo_pack.php']),
					'activated'       => is_plugin_active('all-in-one-seo-pack/all_in_one_seo_pack.php'),
				]
				];
	}
	/**
	 * Get other active plugins of Smash Balloon
	 *
	 * @since 4.4.0
	 */
	public static function get_sb_active_plugins_info()
	{
		// get the WordPress's core list of installed plugins
		if (!function_exists('get_plugins')) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$installed_plugins = get_plugins();

		$is_facebook_installed = false;
		$facebook_plugin = 'custom-facebook-feed/custom-facebook-feed.php';
		if (isset($installed_plugins['custom-facebook-feed-pro/custom-facebook-feed.php'])) {
			$is_facebook_installed = true;
			$facebook_plugin = 'custom-facebook-feed-pro/custom-facebook-feed.php';
		} elseif (isset($installed_plugins['custom-facebook-feed/custom-facebook-feed.php'])) {
			$is_facebook_installed = true;
		}

		$is_instagram_installed = false;
		$instagram_plugin = 'instagram-feed/instagram-feed.php';
		if (isset($installed_plugins['instagram-feed-pro/instagram-feed.php'])) {
			$is_instagram_installed = true;
			$instagram_plugin = 'instagram-feed-pro/instagram-feed.php';
		} elseif (isset($installed_plugins['instagram-feed/instagram-feed.php'])) {
			$is_instagram_installed = true;
		}

		$is_twitter_installed = false;
		$twitter_plugin = 'custom-twitter-feeds/custom-twitter-feed.php';
		if (isset($installed_plugins['custom-twitter-feeds-pro/custom-twitter-feed.php'])) {
			$is_twitter_installed = true;
			$twitter_plugin = 'custom-twitter-feeds-pro/custom-twitter-feed.php';
		} elseif (isset($installed_plugins['custom-twitter-feeds/custom-twitter-feed.php'])) {
			$is_twitter_installed = true;
		}

		$is_youtube_installed = false;
		$youtube_plugin = 'feeds-for-youtube/youtube-feed.php';
		if (isset($installed_plugins['youtube-feed-pro/youtube-feed-pro.php'])) {
			$is_youtube_installed = true;
			$youtube_plugin = 'youtube-feed-pro/youtube-feed-pro.php';
		} elseif (isset($installed_plugins['feeds-for-youtube/youtube-feed.php'])) {
			$is_youtube_installed = true;
		}

		$is_social_wall_installed = isset($installed_plugins['social-wall/social-wall.php']) ? true : false;
		$social_wall_plugin = 'social-wall/social-wall.php';


		return array(
			'is_facebook_installed' => $is_facebook_installed,
			'is_instagram_installed' => $is_instagram_installed,
			'is_twitter_installed' => $is_twitter_installed,
			'is_youtube_installed' => $is_youtube_installed,
			'is_social_wall_installed' => $is_social_wall_installed,
			'facebook_plugin' => $facebook_plugin,
			'instagram_plugin' => $instagram_plugin,
			'twitter_plugin' => $twitter_plugin,
			'youtube_plugin' => $youtube_plugin,
			'social_wall_plugin' => $social_wall_plugin,
			'installed_plugins' => $installed_plugins
		);
	}

	/**
	 * SBR Get Whitespace
	 *
	 * @since 1.0
	 *
	 * @param int $times
	 *
	 * @return string
	 */
	public static function get_whitespace($times)
	{
		return str_repeat('&nbsp;', $times);
	}

	/**
	 * Get Site and Server Info
	 *
	 * @since 1.0
	 *
	 * @return string
	 */
	public static function get_site_n_server_info()
	{
		$allow_url_fopen = ini_get('allow_url_fopen') ? "Yes" : "No";
		$php_curl = is_callable('curl_init') ? "Yes" : "No";
		$php_json_decode = function_exists("json_decode") ? "Yes" : "No";
		$php_ssl = in_array('https', stream_get_wrappers()) ? "Yes" : "No";

		$output = '## SITE/SERVER INFO: ##' . "</br>";
		$output .= 'Plugin Version:' . self::get_whitespace(11) . SBRVER . "</br>";
		$output .= 'Site URL:' . self::get_whitespace(17) . self::support_info_text(site_url()) . "</br>";
		$output .= 'Home URL:' . self::get_whitespace(17) . self::support_info_text(home_url()) . "</br>";
		$output .= 'WordPress Version:' . self::get_whitespace(8) . self::support_info_text(get_bloginfo('version')) . "</br>";
		$output .= 'PHP Version:' . self::get_whitespace(14) . PHP_VERSION . "</br>";
		// Not always set — CLI and some FPM/SAPI setups omit it — so an unguarded
		// read is an "Undefined array key" warning printed into the Support page.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- reading server metadata for the support panel, not form data.
		$server_software = isset($_SERVER['SERVER_SOFTWARE']) ? wp_unslash($_SERVER['SERVER_SOFTWARE']) : '';

		$output .= 'Web Server Info:' . self::get_whitespace(10) . self::support_info_text($server_software) . "</br>";
		$output .= 'PHP allow_url_fopen:' . self::get_whitespace(6) . $allow_url_fopen . "</br>";
		$output .= 'PHP cURL:' . self::get_whitespace(17) . $php_curl . "</br>";
		$output .= 'JSON:' . self::get_whitespace(21) . $php_json_decode . "</br>";
		$output .= 'SSL Stream:' . self::get_whitespace(15) . $php_ssl . "</br>";
		$output .= "</br>";

		return $output;
	}

	/**
	 * Get Active Plugins
	 *
	 * @since 1.0
	 *
	 * @return string
	 */
	public static function get_active_plugins_info()
	{
		$plugins = get_plugins();
		$active_plugins = get_option('active_plugins');
		$output = "## ACTIVE PLUGINS: ## </br>";

		foreach ($plugins as $plugin_path => $plugin) {
			if (in_array($plugin_path, $active_plugins)) {
				$output .= self::support_info_text($plugin['Name']) . ': ' . self::support_info_text($plugin['Version']) . "</br>";
			}
		}

		$output .= "</br>";

		return $output;
	}


	/**
	 * Get Global Settings
	 *
	 * @since 1.0
	 *
	 * @return string
	 */
	public static function get_global_settings_info()
	{
		$output = '## GLOBAL SETTINGS: ## </br>';
		$sbr_settings = get_option('sbr_settings', array());
		if (! is_array($sbr_settings)) {
			$sbr_settings = array();
		}

		$plugin_status = new AuthorizationStatusCheck();

		$statuses = $plugin_status->get_statuses();

		if (Util::sbr_is_pro()) {
			$output .= 'License key: ';
			if (isset($sbr_settings['license_key'])) {
				$output .= self::support_info_text($sbr_settings['license_key']);
			} else {
				$output .= ' Not added';
			}

			$output .= '</br>';
			$output .= 'License Tier: ';
			if (isset($statuses['license_tier'])) {
				$output .= self::support_info_text($statuses['license_tier']);
			} else {
				$output .= ' Not Set';
			}
			$output .= '</br>';
			$output .= 'License status: ';
			if (isset($sbr_settings['license_status'])) {
				$output .= self::support_info_text($sbr_settings['license_status']);
			} else {
				$output .= ' Inactive';
			}
			$output .= '</br>';
		}
		$output .= 'Preserve settings if plugin is removed: ';
		$output .= isset($sbr_settings['preserve_settings']) && ($sbr_settings['preserve_settings']) ? 'Yes' : 'No';
		$output .= '</br>';
		$output .= 'Caching: ';
		$output .= $statuses['license_tier'] === 3 ? 'Twice daily' : 'daily';

		$output .= '</br>';
		$output .= 'GDPR: ';
		$output .= isset($sbr_settings['gdpr']) ? self::support_info_text($sbr_settings['gdpr']) : ' Not setup';
		$output .= '</br>';
		$output .= 'Optimize Images: ';
		$output .= self::optimize_images_enabled($sbr_settings) ? 'Enabled' : 'Disabled';
		$output .= '</br>';
		$output .= 'Usage Tracking: ';
		$output .= \SmashBalloon\Reviews\Common\UsageTracking\Config::is_enabled() ? 'Enabled' : 'Disabled';
		$output .= '</br>';
		$output .= self::get_usage_tracking_debug_info();
		$output .= 'Enqueue in Head: ';
		$output .= isset($sbr_settings['enqueue_js_in_header']) && $sbr_settings['enqueue_js_in_header'] === true ? 'Enabled' : 'Disabled';
		$output .= '</br>';
		$output .= 'Admin Error Notice: ';
		$output .= isset($sbr_settings['admin_error_notices']) && $sbr_settings['admin_error_notices'] === true ? 'Enabled' : 'Disabled';
		$output .= '</br>';
		$output .= 'Feed Issue Email Reports: ';
		$output .= isset($sbr_settings['feed_issue_reports']) && $sbr_settings['feed_issue_reports'] === true ? 'Enabled' : 'Disabled';
		$output .= '</br>';
		$output .= '</br>';
		return $output;
	}

	/**
	 * Usage-tracking send-state lines for the System Info page, so support
	 * can tell "never registered" from "registered but sends fail" from
	 * "cron not firing" at a glance.
	 *
	 * @return string
	 */
	private static function get_usage_tracking_debug_info()
	{
		$state = get_option(\SmashBalloon\Reviews\Common\UsageTracking\Config::OPTION_TRACKING, array());
		$state = is_array($state) ? $state : array();
		$next  = wp_next_scheduled(\SmashBalloon\Reviews\Common\UsageTracking\Config::CRON_HOOK);
		$token = get_option(\SmashBalloon\Reviews\Common\UsageTracking\Config::OPTION_SITE_TOKEN, '');

		$output  = 'Usage Tracking Registered: ';
		$output .= (is_string($token) && '' !== $token) ? 'Yes' : 'No';
		$output .= '</br>';
		$output .= 'Usage Tracking Last Sent: ';
		$output .= ! empty($state['last_send']) ? gmdate('Y-m-d H:i:s', (int) $state['last_send']) . ' UTC' : 'Never';
		$output .= '</br>';
		$output .= 'Usage Tracking Last Attempt: ';
		$output .= ! empty($state['last_attempt'])
			? gmdate('Y-m-d H:i:s', (int) $state['last_attempt']) . ' UTC (status ' . (isset($state['last_status']) ? (int) $state['last_status'] : 0) . ', ' . (isset($state['consecutive_failures']) ? (int) $state['consecutive_failures'] : 0) . ' consecutive failures)'
			: 'Never';
		$output .= '</br>';
		$output .= 'Usage Tracking Next Scheduled: ';
		$output .= $next ? gmdate('Y-m-d H:i:s', (int) $next) . ' UTC' : 'Not scheduled';
		$output .= '</br>';

		return $output;
	}

	/**
	 * Get Feeds Settings
	 *
	 * @since 1.0
	 *
	 * @return string
	 */
	public static function get_sources_settings_info()
	{
		$output = '## SOURCES: ## </br>';
		$source_list = SBR_Sources::get_sources_list();
		foreach ($source_list as $feed) {
			// SMASH-2031: this whole string is rendered raw by the Support page.
			// The name arrives from the provider and is entity-decoded before
			// storage (SBR_Feed_Saver_Manager.php:993), so a crafted business or
			// plugin name would otherwise reach that sink as live markup.
			$output .= self::support_info_text($feed['name']) . ' ( ' . self::support_info_text(strtoupper($feed['provider'])) . ' => ' . self::support_info_text($feed['account_id']) . ' )';
			$output .= '</br>';
		}
		$output .= '</br>';

		return $output;
	}

	/**
	 * Get Feeds Settings
	 *
	 * @since 1.0
	 *
	 * @return string
	 */
	public static function get_api_settings_info()
	{
		$output = '## API KEYS: ## </br>';
		$api_keys = get_option('sbr_apikeys', []);
		// get_option() returns whatever is stored, so a corrupted row could be
		// a scalar here and the foreach below would fatal on PHP 8 — same
		// coercion SBR_Error_Handler::get_errors() does for SMASH-1544.
		if (! is_array($api_keys)) {
			$api_keys = [];
		}

		foreach ($api_keys as $id => $api) {
			// sbr_apikeys holds strings today but is a free-form option; a
			// non-scalar used to concatenate as "Array" plus a PHP notice.
			$value = is_scalar($api) ? (string) $api : wp_json_encode($api);
			$output .= self::support_info_text(ucfirst((string) $id)) . ' => ' . self::support_info_text(is_string($value) ? $value : '');
			$output .= '</br>';
		}
		$output .= '</br>';

		return $output;
	}



	/**
	 * Get Feeds Settings
	 *
	 * @since 1.0
	 *
	 * @return string
	 */
	public static function get_feeds_settings_info()
	{
		$output = '## FEEDS: ## </br>';

		$feeds_list = DB::get_feeds_list();

		$i = 0;
		foreach ($feeds_list as $feed) {
			if ($i >= 25) {
				break;
			}
			$output .= self::support_info_text($feed['feed_name']);
			if (isset($feed['settings'])) {
				$output .= '</br>';
				if (!empty($feed['sourcesList'])) {
					foreach ($feed['sourcesList'] as $id => $source) {
						$output .= self::support_info_text($source['name']);
						$output .= ' (' . self::support_info_text(ucfirst($source['name'])) . ' => ' . self::support_info_text($source['account_id']) . ')';
						$output .= '</br>';
					}
				}
			}
			$output .= '</br>';
			if (isset($feed['location_summary']) && count($feed['location_summary']) > 0) {
				$first_feed = $feed['location_summary'][0];
				if (!empty($first_feed['link'])) {
					$output .= self::support_info_text($first_feed['link']) . '?sb_debug';
					$output .= '</br>';
				}
			}

			if ($i < (count($feeds_list) - 1)) {
				$output .= '</br>';
			}
			$i++;
		}
		$output .= '</br>';

		return $output;
	}

	/**
	 * Get Posts Table Info
	 *
	 * @since 1.0
	 *
	 * @return string
	 */
	public static function get_posts_table_info()
	{
		$output = '## POSTS: ## </br>';

		global $wpdb;
		$table_name = $wpdb->prefix . 'sbr_posts';
		$feeds_posts_table_name = $wpdb->prefix . 'sbr_reviews_posts';

		if ($wpdb->get_var("show tables like '$feeds_posts_table_name'") !== $feeds_posts_table_name) {
			$output .= 'no feeds posts table</br>';
		} else {
			$last_result = $wpdb->get_results("SELECT * FROM $feeds_posts_table_name ORDER BY id DESC LIMIT 1;");
			if (is_array($last_result) && isset($last_result[0])) {
				$output .= '## FEEDS POSTS TABLE ##</br>';
				foreach ($last_result as $column) {
					foreach ($column as $key => $value) {
						$output .= self::support_info_text($key) . ': ' . self::support_info_text($value) . '</br>';
					}
				}
			} else {
				$output .= 'feeds posts has no rows';
				$output .= '</br>';
			}
		}
		$output .= '</br>';
		if ($wpdb->get_var("show tables like '$table_name'") !== $table_name) {
			$output .= 'no posts table</br>';
		} else {
			$last_result = $wpdb->get_results("SELECT * FROM $table_name ORDER BY id DESC LIMIT 1;");
			if (is_array($last_result) && isset($last_result[0])) {
				$output .= '## POSTS TABLE ##';
				$output .= '</br>';
				foreach ($last_result as $column) {
					foreach ($column as $key => $value) {
						$output .= self::support_info_text($key) . ': ' . self::support_info_text($value) . '</br>';
					}
				}
			} else {
				$output .= 'posts has no rows</br>';
			}
		}
		$output .= '</br>';

		return $output;
	}

	/**
	 * List of possible languages/translations
	 *
	 * @since 1.0
	 *
	 * @return array
	 */
	public static function get_translation_languages($include_default = false)
	{
		$languages = [
			'default' => 'Default',
			'' => 'No Translation',
			'en' =>	'English',
			'af' =>	'Afrikaans',
			'am' =>	'Amharic',
			'ar' =>	'Arabic',
			'az' =>	'Azerbaijani',
			'be' =>	'Belarusian',
			'bg' =>	'Bulgarian',
			'bn' =>	'Bengali',
			'bs' =>	'Bosnian',
			'ca' =>	'Catalan',
			'cs' =>	'Czech',
			'da' =>	'Danish',
			'de' =>	'German',
			'el' =>	'Greek',
			'en-AU' =>	'English (Australian)',
			'en-GB' =>	'English (Great Britain)',
			'es' =>	'Spanish',
			'es-419' =>	'Spanish (Latin America)',
			'et' =>	'Estonian',
			'eu' =>	'Basque',
			'fa' =>	'Farsi',
			'fi' =>	'Finnish',
			'fil' => 'Filipino',
			'fr' =>	'French',
			'fr-CA' =>	'French (Canada)',
			'gl' =>	'Galician',
			'gu' =>	'Gujarati',
			'hi' =>	'Hindi',
			'hr' =>	'Croatian',
			'hu' =>	'Hungarian',
			'hy' =>	'Armenian',
			'id' =>	'Indonesian',
			'is' =>	'Icelandic',
			'it' =>	'Italian	',
			'iw' =>	'Hebrew',
			'ja' =>	'Japanese',
			'ka' =>	'Georgian',
			'kk' =>	'Kazakh',
			'km' =>	'Khmer',
			'kn' =>	'Kannada',
			'ko' =>	'Korean',
			'ky' =>	'Kyrgyz',
			'lo' =>	'Lao',
			'lt' =>	'Lithuanian',
			'lv' =>	'Latvian',
			'mk' =>	'Macedonian',
			'ml' =>	'Malayalam',
			'mn' =>	'Mongolian',
			'mr' =>	'Marathi',
			'ms' =>	'Malay',
			'my' =>	'Burmese',
			'ne' =>	'Nepali',
			'nl' =>	'Dutch',
			'no' =>	'Norwegian',
			'pa' =>	'Punjabi',
			'pl' =>	'Polish',
			'pt' =>	'Portuguese',
			'pt-BR' => 'Portuguese (Brazil)',
			'pt-PT' => 'Portuguese (Portugal)',
			'ro' => 'Romanian',
			'ru' => 'Russian',
			'si' => 'Sinhalese',
			'sk' => 'Slovak',
			'sl' => 'Slovenian',
			'sq' => 'Albanian',
			'sr' => 'Serbian',
			'sv' => 'Swedish',
			'sw' => 'Swahili',
			'ta' => 'Tamil',
			'te' => 'Telugu',
			'th' => 'Thai',
			'tr' => 'Turkish',
			'uk' => 'Ukrainian',
			'ur' => 'Urdu',
			'uz' => 'Uzbek',
			'vi' => 'Vietnamese',
			'zh' => 'Chinese',
			'zh-CN' => 'Chinese (Simplified)',
			'zh-HK' => 'Chinese (Hong Kong)',
			'zh-TW' => 'Chinese (Traditional)',
			'zu' => 'Zulu'
		];
		if ($include_default === false) {
			array_shift($languages);
		}

		//Detect if WPMl is active then add the option
		if (defined('ICL_SITEPRESS_VERSION') && Util::sbr_is_pro()) {
			$position = $include_default ? 2 : 1;
			$languages = array_merge(
				array_slice($languages, 0, $position),
				['wpml' => 'Automatically by WPML'],
				array_slice($languages, $position)
			);
		}

		return $languages;
	}

	/**
	 * Get Language for API call
	 *
	 * @since 1.0
	 *
	 * @return string
	 */

	public static function get_settings_language($settings)
	{
		$args = isset($settings['localization']) && $settings['localization'] !== 'default'
				? $settings
				: wp_parse_args(get_option('sbr_settings', []), sbr_plugin_settings_defaults());

		return $args['localization'];
	}

	/**
	 * Get Language for API call
	 *
	 * @since 1.0
	 *
	 * @return string
	 */
	public static function get_api_call_language($settings)
	{
		$language = Util::sbr_is_pro()
			? \SmashBalloon\Reviews\Pro\Helpers\SBR_WPML::get_current_language(Util::get_settings_language($settings))
			: Util::get_settings_language($settings);

		/**
		 * Filter the language code sent to the provider API (e.g. Google Places).
		 * Lets a site map an unsupported locale to a supported one, e.g. a WPML
		 * `es-mx` site forcing `es-419` for Latin American Spanish. SMASH-1617.
		 * Read the current WPML language inside the callback (apply_filters
		 * 'wpml_current_language') if you need per-page context.
		 *
		 * @since 2.6.6
		 * @param string $language Resolved language code (or 'default').
		 */
		return apply_filters('sbr_google_api_language', $language);
	}

	/**
	 * Map a locale / WPML language code to a code the Google Places API accepts.
	 *
	 * Google only honours codes from its supported list (get_translation_languages);
	 * an unsupported value (e.g. WPML's `es-mx`) makes Google return reviews
	 * untranslated. This normalises common regional codes to a supported one.
	 * Spanish is special-cased: Spain dialects -> `es`, any other Spanish variant
	 * (es-mx, es-ar, …) -> `es-419` (Latin America) — region-stripping alone would
	 * wrongly land on Spain Spanish. Returns null when nothing supported matches,
	 * so callers can fall back (never send a bogus code). SMASH-1617.
	 *
	 * @since 2.6.6
	 * @param string|null $code Raw locale / WPML code (e.g. 'es-mx', 'pt-br', 'es_MX').
	 * @return string|null A Google-supported code, or null if unmappable.
	 */
	public static function map_wpml_to_google_language($code)
	{
		if (! is_string($code) || $code === '') {
			return null;
		}

		$allowed = self::get_translation_languages();

		// Already a supported code (exact match) — keep existing behaviour.
		if (isset($allowed[$code]) && $code !== 'default' && $code !== '') {
			return $code;
		}

		$norm = strtolower(str_replace('_', '-', $code));

		// Spanish: Spain -> es; every other variant (es-mx, es-ar, …) -> es-419.
		if ($norm === 'es' || $norm === 'es-es') {
			return 'es';
		}
		if (strpos($norm, 'es-') === 0) {
			return 'es-419';
		}

		// Case-insensitive match for region variants Google does list (pt-br -> pt-BR).
		foreach (array_keys($allowed) as $supported) {
			if (strtolower($supported) === $norm) {
				return $supported;
			}
		}

		// Strip the region and fall back to the base language if supported (fr-fr -> fr).
		$base = strtok($norm, '-');
		if ($base !== false && isset($allowed[$base])) {
			return $base;
		}

		return null;
	}

	/**
	 * Is Plugin Pro
	 *
	 * @since 1.0
	 *
	 * @return boolean
	 */
	public static function sbr_is_pro()
	{
		return defined('SBR_PRO') && SBR_PRO === true;
	}

	/**
	 * The feed cache matching the feed class this site builds: Pro\FeedCache on Pro, whose set_wpml() Pro\Feed::init()
	 * calls on WPML sites; Common\FeedCache has none, so pairing it with Pro\Feed fataled (SMASH-2381).
	 *
	 * @param string $cache_id Cache id.
	 * @param int    $cache_time Cache time in seconds.
	 *
	 * @return FeedCache
	 */
	public static function feed_cache_for_site($cache_id, $cache_time = 0)
	{
		if (self::sbr_is_pro() && class_exists('\\SmashBalloon\\Reviews\\Pro\\FeedCache')) {
			return new \SmashBalloon\Reviews\Pro\FeedCache($cache_id, $cache_time);
		}

		return new FeedCache($cache_id, $cache_time);
	}

	/**
	 * Check if user has Pro Plus tier
	 *
	 * @since 2.5.0
	 *
	 * @return boolean
	 */
	public static function sbr_is_pro_plus()
	{
		if (!self::sbr_is_pro()) {
			return false;
		}

		// Read from sbr_statuses where license_tier is written during license activation
		// This is consistent with AuthorizationStatusCheck::get_license_tier()
		$statuses = get_option('sbr_statuses', []);
		$license_tier = $statuses['license_tier'] ?? 0;

		// Handle All Access Bundle special case (same as AuthorizationStatusCheck)
		if (
			isset($statuses['license_info']['item_name'])
			&& $statuses['license_info']['item_name'] === 'All Access Bundle - All Plugins Unlimited'
		) {
			$license_tier = 3;
		}

		// Tiers: 1 = Pro Basic, 2 = Pro Plus, 3 = Elite
		// Pro Plus and Elite (tiers 2 and 3) have full access
		return (int) $license_tier >= 2;
	}


	/**
	 * Get List of Upsell Modal Content
	 *
	 * @since 1.0
	 *
	 * @return array
	 */
	public static function upsell_modal_content()
	{
		// Pro users (including Pro Plus) don't need provider upsell modals
		// Note: Review Alert Pro Plus upsells are handled separately in SBR_ReviewAlert_Builder
		if (Util::sbr_is_pro()) {
			return [];
		}

		// Free users get all upsell modals
		return [
			'facebookProvider' => [
				'heading' => __('Upgrade to Pro to display Facebook reviews', 'reviews-feed'),
				'description' => __('Upgrade to our "Plus" tier to display reviews from the well known social media platform.', 'reviews-feed'),
				'image' => 'upsell-facebook.png',
				'buttons' => [
					'lite' => 'https://smashballoon.com/reviews-feed/reviews-lite-upgrade/?utm_campaign=reviews-free&utm_source=all-feeds&utm_medium=facebook-modal&utm_content=LiteUsers50OFF',
					'upgrade' => 'https://smashballoon.com/reviews-feed/reviews-lite-upgrade/?utm_campaign=reviews-free&utm_source=customizer&utm_medium=facebook-modal&utm_content=Upgrade',
				# 'demo' => 'https://smashballoon.com/reviews-feed/demo/?utm_campaign=reviews-free&utm_source=customizer&utm_medium=responsive-modal&utm_content=ViewDemo'
				],

				'includeContent' => true
			],
			'trustpilotProvider' => [
				'heading' => __('Upgrade to Pro to display TrustPilot reviews', 'reviews-feed'),
				'description' => __('Upgrade to our "Plus" tier to display reviews from the well known business review site.', 'reviews-feed'),
				'image' => 'upsell-trustpilot.png',
				'buttons' => [
					'lite' => 'https://smashballoon.com/reviews-feed/reviews-lite-upgrade/?utm_campaign=reviews-free&utm_source=all-feeds&utm_medium=trustpilot-modal&utm_content=LiteUsers50OFF',
					'upgrade' => 'https://smashballoon.com/reviews-feed/reviews-lite-upgrade/?utm_campaign=reviews-free&utm_source=customizer&utm_medium=trustpilot-modal&utm_content=Upgrade'
				],
				'includeContent' => true
			],
			'tripadvisorProvider' => [
				'heading' => __('Upgrade to Pro to display TripAdvisor reviews', 'reviews-feed'),
				'description' => __('Upgrade to our "Elite" tier to display reviews from the well known travel advice site.', 'reviews-feed'),
				'image' => 'upsell-tripadvisor.png',
				'buttons' => [
					'lite' => 'https://smashballoon.com/reviews-feed/reviews-lite-upgrade/?utm_campaign=reviews-free&utm_source=all-feeds&utm_medium=tripadvisor-modal&utm_content=LiteUsers50OFF',
					'upgrade' => 'https://smashballoon.com/reviews-feed/reviews-lite-upgrade/?utm_campaign=reviews-free&utm_source=customizer&utm_medium=tripadvisor-modal&utm_content=Upgrade'
				],
				'includeContent' => true
			],
			'wordpress.orgProvider' => [
				'heading' => __('Upgrade to Pro to display WordPress.org reviews', 'reviews-feed'),
				'description' => __('Upgrade to our "Elite" tier to display reviews for plugins and themes.', 'reviews-feed'),
				'image' => 'upsell-wordpress.org.png',
				'buttons' => [
					'lite' => 'https://smashballoon.com/reviews-feed/reviews-lite-upgrade/?utm_campaign=reviews-free&utm_source=all-feeds&utm_medium=wordpressorg-modal&utm_content=LiteUsers50OFF',
					'upgrade' => 'https://smashballoon.com/reviews-feed/reviews-lite-upgrade/?utm_campaign=reviews-free&utm_source=customizer&utm_medium=wordpressorg-modal&utm_content=Upgrade'
				],
				'includeContent' => true
			],
			'woocommerceProvider' => [
				'heading' => __('Upgrade to Pro to display WooCommerce reviews', 'reviews-feed'),
				'description' => __('Upgrade to our "Plus" tier to display product reviews from your WooCommerce store.', 'reviews-feed'),
				'image' => 'upsell-woocommerce.png',
				'buttons' => [
					'lite' => 'https://smashballoon.com/reviews-feed/reviews-lite-upgrade/?utm_campaign=reviews-free&utm_source=all-feeds&utm_medium=woocommerce-modal&utm_content=LiteUsers50OFF',
					'upgrade' => 'https://smashballoon.com/reviews-feed/reviews-lite-upgrade/?utm_campaign=reviews-free&utm_source=customizer&utm_medium=woocommerce-modal&utm_content=Upgrade'
				],
				'includeContent' => true
			],
			'eddProvider' => [
				'heading' => __('Upgrade to Pro to display Easy Digital Downloads reviews', 'reviews-feed'),
				'description' => __('Upgrade to our "Plus" tier to display download reviews from your EDD store.', 'reviews-feed'),
				'image' => 'upsell-edd.png',
				'buttons' => [
					'lite' => 'https://smashballoon.com/pricing/reviews-feed/?utm_campaign=reviews-free&utm_source=all-feeds&utm_medium=edd-modal&utm_content=LiteUsers50OFF',
					'upgrade' => 'https://smashballoon.com/pricing/reviews-feed/?utm_campaign=reviews-free&utm_source=customizer&utm_medium=edd-modal&utm_content=Upgrade'
				],
				'includeContent' => true
			],
			'airbnbProvider' => [
				'heading' => __('Upgrade to Pro to display Airbnb reviews', 'reviews-feed'),
				'description' => __('Upgrade to our "Elite" tier to display reviews from the popular accommodation platform.', 'reviews-feed'),
				'image' => 'upsell-airbnb.png',
				'buttons' => [
					'lite' => 'https://smashballoon.com/reviews-feed/reviews-lite-upgrade/?utm_campaign=reviews-free&utm_source=all-feeds&utm_medium=airbnb-modal&utm_content=LiteUsers50OFF',
					'upgrade' => 'https://smashballoon.com/reviews-feed/reviews-lite-upgrade/?utm_campaign=reviews-free&utm_source=customizer&utm_medium=airbnb-modal&utm_content=Upgrade'
				],
				'includeContent' => true
			],
			'bookingProvider' => [
				'heading' => __('Upgrade to Pro to display Booking.com reviews', 'reviews-feed'),
				'description' => __('Upgrade to our "Elite" tier to display reviews from the leading travel booking site.', 'reviews-feed'),
				'image' => 'upsell-booking.png',
				'buttons' => [
					'lite' => 'https://smashballoon.com/reviews-feed/reviews-lite-upgrade/?utm_campaign=reviews-free&utm_source=all-feeds&utm_medium=booking-modal&utm_content=LiteUsers50OFF',
					'upgrade' => 'https://smashballoon.com/reviews-feed/reviews-lite-upgrade/?utm_campaign=reviews-free&utm_source=customizer&utm_medium=booking-modal&utm_content=Upgrade'
				],
				'includeContent' => true
			],
			'aliexpressProvider' => [
				'heading' => __('Upgrade to Pro to display AliExpress reviews', 'reviews-feed'),
				'description' => __('Upgrade to our "Plus" tier to display product reviews from the global marketplace.', 'reviews-feed'),
				'image' => 'upsell-aliexpress.png',
				'buttons' => [
					'lite' => 'https://smashballoon.com/reviews-feed/reviews-lite-upgrade/?utm_campaign=reviews-free&utm_source=all-feeds&utm_medium=aliexpress-modal&utm_content=LiteUsers50OFF',
					'upgrade' => 'https://smashballoon.com/reviews-feed/reviews-lite-upgrade/?utm_campaign=reviews-free&utm_source=customizer&utm_medium=aliexpress-modal&utm_content=Upgrade'
				],
				'includeContent' => true
			],
			'carouselModal' => [
				'heading' => __('Upgrade to Pro to get Carousel layout', 'reviews-feed'),
				'description' => __('An eye-catching rotating slider of your videos to add extra content in minimal space on your website.', 'reviews-feed'),
				'image' => 'upsell-carousel.png',
				'buttons' => [
					'lite' => 'https://smashballoon.com/reviews-feed/reviews-lite-upgrade/?utm_campaign=reviews-free&utm_source=all-feeds&utm_medium=carousel-modal&utm_content=LiteUsers50OFF',
					'upgrade' => 'https://smashballoon.com/reviews-feed/reviews-lite-upgrade/?utm_campaign=reviews-free&utm_source=customizer&utm_medium=carousel-modal&utm_content=Upgrade'
				],
				'includeContent' => true
			],
			'moreReviewsModal' => [
				'heading' => __('Upgrade to Pro to display more reviews', 'reviews-feed'),
				'description' => __('More layout settings to customize the look and feel of your reviews even more.', 'reviews-feed'),
				'image' => 'upsell-morereviews.png',
				'buttons' => [
					'lite' => 'https://smashballoon.com/reviews-feed/reviews-lite-upgrade/?utm_campaign=reviews-free&utm_source=all-feeds&utm_medium=num-reviews-modal&utm_content=LiteUsers50OFF',
					'upgrade' => 'https://smashballoon.com/reviews-feed/reviews-lite-upgrade/?utm_campaign=reviews-free&utm_source=customizer&utm_medium=num-reviews-modal&utm_content=Upgrade'
				],
				'includeContent' => true
			],
			'averageRatingModal' => [
				'heading' => __('Upgrade to Pro to display average rating', 'reviews-feed'),
				'description' => __('Boost social proof to make more sales conversions with the number of ratings and an average rating.', 'reviews-feed'),
				'image' => 'upsell-averagerating.png',
				'buttons' => [
					'lite' => 'https://smashballoon.com/reviews-feed/reviews-lite-upgrade/?utm_campaign=reviews-free&utm_source=all-feeds&utm_medium=average-rating-modal&utm_content=LiteUsers50OFF',
					'upgrade' => 'https://smashballoon.com/reviews-feed/reviews-lite-upgrade/?utm_campaign=reviews-free&utm_source=customizer&utm_medium=average-rating-modal&utm_content=Upgrade'
				],
				'includeContent' => true
			],
			'loadMoreModal' => [
				'heading' => __('Upgrade to Pro to add load more functionality', 'reviews-feed'),
				'description' => __('Overwhelm (in a good way) your visitors with additional reviews loaded on the page with a click.', 'reviews-feed'),
				'image' => 'upsell-loadmore.png',
				'buttons' => [
					'lite' => 'https://smashballoon.com/reviews-feed/reviews-lite-upgrade/?utm_campaign=reviews-free&utm_source=all-feeds&utm_medium=load-more-modal&utm_content=LiteUsers50OFF',
					'upgrade' => 'https://smashballoon.com/reviews-feed/reviews-lite-upgrade/?utm_campaign=reviews-free&utm_source=customizer&utm_medium=load-more-modal&utm_content=Upgrade'
				],
				'includeContent' => true
			],
			'reviewsMediaModal' => [
				'heading' => __('Upgrade to Pro to add images', 'reviews-feed'),
				'description' => __('Display images from Yelp and Tripadvisor reviews.', 'reviews-feed'),
				'image' => 'upsell-reviewsmedia.png',
				'buttons' => [
					'lite' => 'https://smashballoon.com/reviews-feed/reviews-lite-upgrade/?utm_campaign=reviews-free&utm_source=all-feeds&utm_medium=lite-upgrade-footer-coupon&utm_content=LiteUsers50OFF',
					'upgrade' => 'https://smashballoon.com/reviews-feed/reviews-lite-upgrade/?utm_campaign=reviews-free&utm_source=customizer&utm_medium=template-modal&utm_content=Upgrade'
				],
				'includeContent' => true
			],
			'authorImageModal' => [
				'heading' => __('Upgrade to Pro to display author images', 'reviews-feed'),
				'description' => __('Build brand trust with positive reviews from real customers.', 'reviews-feed'),
				'image' => 'upsell-authorimage.png',
				'buttons' => [
					'lite' => 'https://smashballoon.com/reviews-feed/reviews-lite-upgrade/?utm_campaign=reviews-free&utm_source=all-feeds&utm_medium=author-avatar-modal&utm_content=LiteUsers50OFF',
					'upgrade' => 'https://smashballoon.com/reviews-feed/reviews-lite-upgrade/?utm_campaign=reviews-free&utm_source=customizer&utm_medium=author-avatar-modal&utm_content=Upgrade'
				],
				'includeContent' => true
			],
			'filtersModal' => [
				'heading' => __('Upgrade to Pro to filter your reviews', 'reviews-feed'),
				'description' => __('Show only the most positive reviews and build brand trust with review filtering.', 'reviews-feed'),
				'image' => 'upsell-filters.png',
				'buttons' => [
					'lite' => 'https://smashballoon.com/reviews-feed/reviews-lite-upgrade/?utm_campaign=reviews-free&utm_source=all-feeds&utm_medium=star-filter-modal&utm_content=LiteUsers50OFF',
					'upgrade' => 'https://smashballoon.com/reviews-feed/reviews-lite-upgrade/?utm_campaign=reviews-free&utm_source=customizer&utm_medium=star-filter-modal&utm_content=Upgrade'
				],
				'includeContent' => true
			],
			'moderationModal' => [
				'heading' => __('Upgrade to Pro to moderate your reviews', 'reviews-feed'),
				'description' => __('Take complete control of what reviews show in the feed using keyword filters and a visual moderation system.', 'reviews-feed'),
				'image' => 'upsell-moderation.png',
				'buttons' => [
					'lite' => 'https://smashballoon.com/reviews-feed/reviews-lite-upgrade/?utm_campaign=reviews-free&utm_source=all-feeds&utm_medium=moderation-modal&utm_content=LiteUsers50OFF',
					'upgrade' => 'https://smashballoon.com/reviews-feed/reviews-lite-upgrade/?utm_campaign=reviews-free&utm_source=customizer&utm_medium=moderation-modal&utm_content=Upgrade'
				],
				'includeContent' => true
			],
			'templateModal' => [
				'heading' => __('Upgrade to Pro to get one-click templates!', 'reviews-feed'),
				'description' => __('Quickly create and preview new feeds with pre-configured options based on popular feed types.', 'reviews-feed'),
				'image' => 'upsell-template.png',
				'buttons' => [
					'lite' => 'https://smashballoon.com/reviews-feed/reviews-lite-upgrade/?utm_campaign=reviews-free&utm_source=all-feeds&utm_medium=template-modal&utm_content=LiteUsers50OFF',
					'upgrade' => 'https://smashballoon.com/reviews-feed/reviews-lite-upgrade/?utm_campaign=reviews-free&utm_source=customizer&utm_medium=template-modal&utm_content=Upgrade'
				],
				'includeContent' => true
			],
			'responsiveModal' => [
				'heading' => __('Upgrade to Pro for responsive layouts', 'reviews-feed'),
				'description' => __('Take control of your feed layouts by customizing number of reviews & columns', 'reviews-feed'),
				'image' => 'upsell-responsive.png',
				'buttons' => [
					'lite' => 'https://smashballoon.com/reviews-feed/reviews-lite-upgrade/?utm_campaign=reviews-free&utm_source=all-feeds&utm_medium=responsive-modal&utm_content=LiteUsers50OFF',
					'upgrade' => 'https://smashballoon.com/reviews-feed/reviews-lite-upgrade/?utm_campaign=reviews-free&utm_source=customizer&utm_medium=responsive-modal&utm_content=Upgrade'
				],
				'includeContent' => true
			],
			// Review Alert Upsell Modals
			'reviewAlertFeature' => [
				'heading' => __('Upgrade to Pro for Review Alerts', 'reviews-feed'),
				'description' => __('Display eye-catching review popups that cycle through your best reviews to boost social proof and conversions.', 'reviews-feed'),
				'image' => 'upsell-review-alert.png',
				'buttons' => [
					'lite' => 'https://smashballoon.com/pricing/reviews-feed/?utm_campaign=reviews-free&utm_source=review-alert&utm_medium=popup-feature-modal&utm_content=LiteUsers50OFF',
					'upgrade' => 'https://smashballoon.com/pricing/reviews-feed/?utm_campaign=reviews-free&utm_source=review-alert&utm_medium=popup-feature-modal&utm_content=Upgrade'
				],
				'includeContent' => true
			],
			'reviewAlertRecentReviews' => [
				'heading' => __('Upgrade to Pro for Recent Reviews popup', 'reviews-feed'),
				'description' => __('Cycle through your individual reviews one by one to showcase real customer feedback and build trust.', 'reviews-feed'),
				'image' => 'upsell-review-alert.png',
				'buttons' => [
					'lite' => 'https://smashballoon.com/pricing/reviews-feed/?utm_campaign=reviews-free&utm_source=review-alert&utm_medium=popup-recent-reviews-modal&utm_content=LiteUsers50OFF',
					'upgrade' => 'https://smashballoon.com/pricing/reviews-feed/?utm_campaign=reviews-free&utm_source=review-alert&utm_medium=popup-recent-reviews-modal&utm_content=Upgrade'
				],
				'includeContent' => true
			],
			'reviewAlertVariations' => [
				'heading' => __('Upgrade to Pro for more popup styles', 'reviews-feed'),
				'description' => __('Unlock V2 and V3 style variations for your notification popups with unique layouts and designs.', 'reviews-feed'),
				'image' => 'upsell-review-alert.png',
				'buttons' => [
					'lite' => 'https://smashballoon.com/pricing/reviews-feed/?utm_campaign=reviews-free&utm_source=review-alert&utm_medium=popup-variations-modal&utm_content=LiteUsers50OFF',
					'upgrade' => 'https://smashballoon.com/pricing/reviews-feed/?utm_campaign=reviews-free&utm_source=review-alert&utm_medium=popup-variations-modal&utm_content=Upgrade'
				],
				'includeContent' => true
			],
			'reviewAlertDarkTheme' => [
				'heading' => __('Upgrade to Pro for dark theme popups', 'reviews-feed'),
				'description' => __('Match your site\'s dark mode with elegant dark-themed notification popups.', 'reviews-feed'),
				'image' => 'upsell-review-alert.png',
				'buttons' => [
					'lite' => 'https://smashballoon.com/pricing/reviews-feed/?utm_campaign=reviews-free&utm_source=review-alert&utm_medium=popup-dark-theme-modal&utm_content=LiteUsers50OFF',
					'upgrade' => 'https://smashballoon.com/pricing/reviews-feed/?utm_campaign=reviews-free&utm_source=review-alert&utm_medium=popup-dark-theme-modal&utm_content=Upgrade'
				],
				'includeContent' => true
			],
			'reviewAlertCustomColor' => [
				'heading' => __('Upgrade to Pro for custom popup colors', 'reviews-feed'),
				'description' => __('Customize your popup accent color to perfectly match your brand identity.', 'reviews-feed'),
				'image' => 'upsell-review-alert.png',
				'buttons' => [
					'lite' => 'https://smashballoon.com/pricing/reviews-feed/?utm_campaign=reviews-free&utm_source=review-alert&utm_medium=popup-custom-color-modal&utm_content=LiteUsers50OFF',
					'upgrade' => 'https://smashballoon.com/pricing/reviews-feed/?utm_campaign=reviews-free&utm_source=review-alert&utm_medium=popup-custom-color-modal&utm_content=Upgrade'
				],
				'includeContent' => true
			],
			'reviewAlertMultiple' => [
				'heading' => __('Upgrade to Pro Plus for multiple popups', 'reviews-feed'),
				'description' => __('Create unlimited notification popups and display different popups on different pages.', 'reviews-feed'),
				'image' => 'upsell-review-alert.png',
				'buttons' => [
					'lite' => 'https://smashballoon.com/pricing/reviews-feed/?utm_campaign=reviews-free&utm_source=review-alert&utm_medium=popup-multiple-modal&utm_content=LiteUsers50OFF',
					'upgrade' => 'https://smashballoon.com/pricing/reviews-feed/?utm_campaign=reviews-free&utm_source=review-alert&utm_medium=popup-multiple-modal&utm_content=Upgrade'
				],
				'includeContent' => true
			],
			'reviewAlertTargeting' => [
				'heading' => __('Upgrade to Pro for page targeting', 'reviews-feed'),
				'description' => __('Control exactly where your notification popups appear with specific page targeting and exclusions.', 'reviews-feed'),
				'image' => 'upsell-review-alert.png',
				'buttons' => [
					'lite' => 'https://smashballoon.com/pricing/reviews-feed/?utm_campaign=reviews-free&utm_source=review-alert&utm_medium=popup-targeting-modal&utm_content=LiteUsers50OFF',
					'upgrade' => 'https://smashballoon.com/pricing/reviews-feed/?utm_campaign=reviews-free&utm_source=review-alert&utm_medium=popup-targeting-modal&utm_content=Upgrade'
				],
				'includeContent' => true
			],
			'reviewAlertBranding' => [
				'heading' => __('Remove Smash Balloon Branding', 'reviews-feed'),
				'description' => __('Present a clean, professional look by removing the \'Powered by\' badge from your notification popups.', 'reviews-feed'),
				'image' => 'upsell-review-alert.png',
				'buttons' => [
					'lite' => 'https://smashballoon.com/pricing/reviews-feed/?utm_campaign=reviews-free&utm_source=review-alert&utm_medium=popup-branding-modal&utm_content=LiteUsers50OFF',
					'upgrade' => 'https://smashballoon.com/pricing/reviews-feed/?utm_campaign=reviews-free&utm_source=review-alert&utm_medium=popup-branding-modal&utm_content=Upgrade',
					'learnMore' => 'https://smashballoon.com/reviews-feed/?utm_campaign=reviews-free&utm_source=review-alert&utm_medium=popup-branding-modal&utm_content=LearnMore'
				],
				'includeContent' => true
			]
		];
	}

	/**
	 * Get Pro Plus upsell content for Pro users
	 *
	 * Returns upsell modals for features that require Pro Plus tier.
	 *
	 * @since 2.5.0
	 *
	 * @return array
	 */
	public static function get_pro_plus_upsell_content()
	{
		return [
			'reviewAlertMultiple' => [
				'heading' => __('Upgrade to Pro Plus for multiple popups', 'reviews-feed'),
				'description' => __('Create unlimited notification popups and display different popups on different pages.', 'reviews-feed'),
				'image' => 'upsell-review-alert.png',
				'buttons' => [
					'upgrade' => 'https://smashballoon.com/pricing/reviews-feed/?utm_campaign=reviews-pro&utm_source=review-alert&utm_medium=popup-multiple-modal&utm_content=UpgradeToProPlus'
				],
				'includeContent' => false
			],
			'reviewAlertTargeting' => [
				'heading' => __('Upgrade to Pro Plus for page targeting', 'reviews-feed'),
				'description' => __('Control exactly where your notification popups appear with specific page targeting and exclusions.', 'reviews-feed'),
				'image' => 'upsell-review-alert.png',
				'buttons' => [
					'upgrade' => 'https://smashballoon.com/pricing/reviews-feed/?utm_campaign=reviews-pro&utm_source=review-alert&utm_medium=popup-targeting-modal&utm_content=UpgradeToProPlus'
				],
				'includeContent' => false
			],
			'reviewAlertBranding' => [
				'heading' => __('Remove Smash Balloon Branding', 'reviews-feed'),
				'description' => __('Present a clean, professional look by removing the \'Powered by\' badge from your notification popups.', 'reviews-feed'),
				'image' => 'upsell-review-alert.png',
				'buttons' => [
					'upgrade' => 'https://smashballoon.com/pricing/reviews-feed/?utm_campaign=reviews-pro&utm_source=review-alert&utm_medium=popup-branding-modal&utm_content=UpgradeToProPlus',
					'learnMore' => 'https://smashballoon.com/reviews-feed/?utm_campaign=reviews-pro&utm_source=review-alert&utm_medium=popup-branding-modal&utm_content=LearnMore'
				],
				'includeContent' => true
			]
		];
	}

	/**
	 * Get List of Upsell Sidebar Cards
	 *
	 * @since 1.1
	 *
	 * @return array
	 */
	public static function sidebar_upsell_cards()
	{
		if (Util::sbr_is_pro()) {
			return [];
		}
		return [
			[
				'heading' => __('Display images', 'reviews-feed'),
				'description' => __('With the Pro version enable images like avatars and review  photos', 'reviews-feed'),
				'image'     => 'upswidget-images.png',
				'modal' => 'authorImageModal'
			],
			[
				'heading' => __('Get carousel layout', 'reviews-feed'),
				'description' => __('Show your reviews in a neat carousel with Review Feed Pro', 'reviews-feed'),
				'image'     => 'upswidget-carousel.png',
				'modal' => 'carouselModal'
			],
			[
				'heading' => __('Change your feed style with one-click templates!', 'reviews-feed'),
				'description' => __('Over 12 templates to choose from', 'reviews-feed'),
				'image'     => 'upswidget-templates.png',
				'modal' => 'templateModal'
			],
			[
				'heading' => __('Only show selected reviews with Moderation mode', 'reviews-feed'),
				'description' => __('Hide or show only certain reviews', 'reviews-feed'),
				'image'     => 'upswidget-moderation.png',
				'modal' => 'moderationModal'
			]
		];
	}


	/**
	 * Coerce a review's `provider`, `reviewer` and `source` into the array shapes
	 * every reader expects ($review['provider']['name'], $review['reviewer']['name'],
	 * $review['source']['id'], …). The relay can emit these as scalars (e.g.
	 * `provider` => 'google', or an error-shaped payload yielding a scalar
	 * `reviewer`/`source`), and PHP 7-era caches stored them that way in
	 * `json_data`. On PHP 8.0+ a direct nested read on a scalar fatals with
	 * "Cannot access offset of type string on string".
	 *
	 * This is the single source of truth used by SinglePostCache (both
	 * constructors) and every raw/DB-decoded read site: the dedup key build in
	 * PostAggregator::remove_duplicated_posts_list (front-end render, Feed.php:172)
	 * reads source['id'] + reviewer['name'] + provider['name'] off the raw post,
	 * parse_single_review reads reviewer/provider, and
	 * SBR_Feed_Saver_Manager::duplicate_collection reads reviewer/source.
	 *
	 * SMASH-1578 guarded whole-review + source shapes at the cache loops, SMASH-1587
	 * added provider; this also covers a scalar reviewer/source that the
	 * is_array($single_review)-only cache guard lets through to store()/dedup
	 * (reachable on WPSA-63160's associative-keyed payload). Healthy array data is
	 * left intact — missing keys are filled with empty strings (via array union),
	 * so the dedup key degrades to an empty segment instead of crashing.
	 *
	 * @param  mixed  $review
	 * @return mixed  Untouched when not an array (callers' is_array guards handle that).
	 */
	public static function normalize_review_shape($review)
	{
		if (!is_array($review)) {
			return $review;
		}

		if (isset($review['provider']) && is_string($review['provider'])) {
			$review['provider'] = ['name' => $review['provider']];
		} elseif (!isset($review['provider']) || !is_array($review['provider'])) {
			$review['provider'] = ['name' => ''];
		}
		if (!isset($review['reviewer']) || !is_array($review['reviewer'])) {
			$review['reviewer'] = [];
		}
		if (!isset($review['source']) || !is_array($review['source'])) {
			$review['source'] = [];
		}
		// Image containers iterated by resize_images() + add_local_image_urls().
		// A scalar here would fatal the foreach on PHP 8. Coerce a present
		// non-array to [] (leave absent untouched — they're optional). Element
		// shape is guarded at the loop sites (a flat URL-string element).
		foreach (['media', 'reviews_photos', 'reviewer_photos'] as $image_key) {
			if (isset($review[$image_key]) && !is_array($review[$image_key])) {
				$review[$image_key] = [];
			}
		}

		// Guarantee the exact keys every reader assumes are present and string,
		// so a scalar/partial provider, reviewer or source degrades to empty
		// segments instead of "Cannot access offset…" fatals or "Undefined array
		// key" notices in the dedup key build / parse_single_review / preview
		// backfill (SMASH-1587 + PR #484 Copilot review + WPSA-63160 follow-up).
		$review['provider'] += ['name' => ''];
		$review['reviewer'] += ['name' => '', 'avatar' => ''];
		$review['source']   += ['id' => '', 'url' => ''];
		if (!is_string($review['provider']['name'])) {
			$review['provider']['name'] = '';
		}
		if (!is_string($review['reviewer']['name'])) {
			$review['reviewer']['name'] = '';
		}
		if (!is_string($review['source']['id'])) {
			// Preserve a numeric id (cast), but never (string)-cast an array/object —
			// that would emit an "Array to string conversion" notice (PR #482 Copilot).
			$review['source']['id'] = is_scalar($review['source']['id'])
				? (string) $review['source']['id']
				: '';
		}

		return $review;
	}

	/**
	 * Decode a stored `json_data` column into a review array, or null.
	 *
	 * `json_decode()` hands back whatever the column's top-level JSON value is.
	 * A review is an object, so anything else — a JSON string literal from a
	 * double-encoded write, a number, a boolean, invalid JSON — is not one. Every
	 * caller used `!empty()` / `!== null` as its gate, which a non-empty string
	 * passes, and the very next line wrote `$post_json['source'] = …` onto it:
	 * on PHP 8 that is `TypeError: Cannot access offset of type string on string`
	 * (SMASH-2024, reported from PostAggregator.php:102 on a Google source).
	 *
	 * An already-decoded array is passed through so callers can hand in either.
	 * Moved here from PostAggregator in SMASH-2076; the old name delegates.
	 *
	 * @param  mixed $json_data Raw column value, or an already-decoded review.
	 * @return array|null       Decoded review, or null when it is not one.
	 */
	public static function decode_review_json($json_data)
	{
		if (is_array($json_data)) {
			return $json_data;
		}
		if (!is_string($json_data) || $json_data === '') {
			return null;
		}
		$decoded = json_decode($json_data, true);

		return is_array($decoded) ? $decoded : null;
	}

	/**
	 * Narrow a payload value to a string before handing it to a sanitiser.
	 *
	 * Shortcode attributes and JSON-decoded review payloads are `mixed`. A blind
	 * `(string)` cast is what level 9 objects to, and rightly — an array warns and an
	 * object without __toString() fatals. Non-scalars become ''.
	 *
	 * @param  mixed $value
	 * @return string
	 */
	public static function payload_string($value): string
	{
		if (is_string($value)) {
			return $value;
		}
		if (is_scalar($value)) {
			return (string) $value;
		}
		return '';
	}

	/**
	 * Sanitise a rating, preserving Facebook's 'positive'/'negative' sentinels.
	 *
	 * Parser::get_rating() maps those two strings to 5 and 1, and maps anything falsy
	 * to 1 — so coercing them (absint('positive') === 0) turns a 5-star recommendation
	 * into 1 star. Numerics pass through uncast because
	 * Feed::sort_array_byrating_and_date() compares stored ratings with ===, which a
	 * 5 -> 5.0 change would break. Values are NOT clamped to 0-5: that matches the
	 * previous behaviour, and every render sink already bounds the star loop.
	 *
	 * @param  mixed $rating
	 * @return float|int|string
	 */
	public static function sanitize_rating($rating)
	{
		if ($rating === 'positive' || $rating === 'negative') {
			return $rating;
		}
		if (is_numeric($rating)) {
			return $rating;
		}
		// absint(), not 0 — "3 stars" must stay 3. is_numeric('5 ') is false on PHP 7.4
		// (our floor), so trailing whitespace reaches this branch too.
		return absint(trim(self::payload_string($rating)));
	}

	/**
	 * Normalise a review time, keeping the non-numeric form.
	 *
	 * A date string is supported — SB_Analytics branches on is_numeric() — and
	 * FeedDisplay drops the date element entirely on a falsy time, so coercing to 0
	 * makes the date vanish rather than merely look wrong.
	 *
	 * @param  mixed $time
	 * @return int|string
	 */
	public static function sanitize_time($time)
	{
		if (is_numeric($time)) {
			return absint($time);
		}
		return sanitize_text_field(self::payload_string($time));
	}

	/**
	 * Sanitise a provider slug: sanitize_key() semantics, but the dot survives.
	 *
	 * The dot matters because 'wordpress.org' is a real slug (WordpressOrg::$name)
	 * compared as a literal at RemoteRequest:189, Util:274/:319 and
	 * SBR_Feed_Saver_Manager:743. Everything else sanitize_key() does is load-bearing
	 * and kept: downstream provider checks are lowercase case-sensitive literals, and
	 * FeedDisplay::provider_icon_url() concatenates this value into
	 * `assets/icons/{$provider}-provider.svg`, so the charset has to exclude `/`.
	 *
	 * @param  mixed $provider
	 * @return string
	 */
	public static function sanitize_provider_slug($provider): string
	{
		$slug = strtolower(trim(self::payload_string($provider)));
		$slug = (string) preg_replace('/[^a-z0-9._\-]/', '', $slug);
		// '..' survives the charset above and is never part of a real slug.
		return str_replace('..', '', $slug);
	}

	/**
	 * Narrow an avatar value to a safe URL.
	 *
	 * Deliberately a thin wrapper: esc_url_raw() already handles every obfuscation of
	 * a dangerous scheme, including the entity-encoded ones. Do not reintroduce a
	 * scheme test to preserve relative paths — the render site (author.php:25) wraps
	 * the value in esc_url(), which prepends the same `http://`, so a scheme-less
	 * avatar never worked end-to-end anyway.
	 *
	 * @param  mixed $url
	 * @return string
	 */
	public static function sanitize_avatar_url($url): string
	{
		return esc_url_raw(trim(wp_strip_all_tags(self::payload_string($url))));
	}

	 /**
	 * Transform Single Review for storing purposes
	 *
	 * @since 1.4
	 *
	 * @return array
	 */
	public static function parse_single_review($review, $provider_id, $review_id)
	{
		// Provider can arrive as a scalar slug (SMASH-1587); normalize before the
		// $review['provider']['name'] read below so it can't fatal on PHP 8.
		$review = self::normalize_review_shape($review);
		$name = $review['reviewer']['name'];
		$name_array = explode(' ', $name);
		$first_name = isset($review['reviewer']['first_name']) ? $review['reviewer']['first_name'] : $name_array[0];
		$last_name = isset($review['reviewer']['last_name']) ? $review['reviewer']['last_name'] : (isset($name_array[1]) ? $name_array[1] : '');

		$sanitized_review = [
			'time' 			=> $review['time'],
			'rating' 		=> $review['rating'],
			'provider_id' 	=> $provider_id,
			'review_id'		=> $review_id,
			'text' 			=> $review['text'],
			'title' 		=> isset($review['title']) ? $review['title'] : substr($review['text'], 0, 40),
			'reviewer'		=> [
				'name' 			=> $name,
				'first_name' 	=> $first_name,
				'last_name' 	=> $last_name,
				'avatar' 		=> $review['reviewer']['avatar']
			],
			'provider'		=> [
				'name' 	=> $review['provider']['name']
			],
			'source'		=> [
				'id' 	=> $provider_id,
				'url' 	=> ''
			]
		];
		return $sanitized_review;
	}


	public static function is_facebook_collection_post($post)
	{
		return ( isset($post['provider']) && isset($post['provider']['name']) && $post['provider']['name'] === 'facebook' &&  isset($post['provider_id']) && strpos($post['provider_id'], 'collection') !== false ) === true;
	}

	/**
	 * The rating to store for a Facebook collection row (SMASH-2288).
	 *
	 * Only Facebook's 'positive'/'negative' recommendation sentinels map to 5/1. A star value set by
	 * hand passes through: mapping every non-'positive' value to 1 stored manual 5-star reviews as 1.
	 *
	 * @param  array<string,mixed> $post
	 * @return mixed
	 */
	public static function facebook_collection_rating($post)
	{
		$rating = $post['rating'] ?? 0;
		if ($rating === 'positive') {
			return 5;
		}
		if ($rating === 'negative') {
			return 1;
		}
		return $rating;
	}

	/**
	 * Convert Object to Array
	 *
	 * @return array
	 *
	 * @since 1.0
	 */
	public static function object_to_array($data)
	{
		if (is_object($data)) {
			$data = json_decode(json_encode($data), true);
		}
		return $data;
	}

	/**
	 * Convert Object to Array
	 *
	 * @return array
	 *
	 * @since 1.0
	 */
	public static function get_free_retriever_data()
	{
		if (Util::sbr_is_pro()) {
			$retriever = new \SmashBalloon\Reviews\Pro\Utils\FreeRetriever();
		} else {
			$retriever = new \SmashBalloon\Reviews\Common\Utils\FreeRetriever();
		}
		return $retriever->get_settings();
	}

	/**
	 * Decode/strip passes support_info_text() will make before giving up.
	 *
	 * Legitimate input needs two or three. The cap exists because the pass count
	 * is otherwise the caller's nesting depth.
	 */
	private const SUPPORT_TEXT_MAX_PASSES = 12;

	/**
	 * Make a value safe for the Support-page info blob.
	 *
	 * SMASH-2031: this blob reaches the page through wp_localize_script(),
	 * which html_entity_decode()s every scalar it is given
	 * (wp-includes/class-wp-scripts.php:661), and the customizer then renders
	 * it with dangerouslySetInnerHTML. esc_html() is therefore undone in
	 * transit — the same decode-re-arms-the-payload chain as SMASH-1795, one
	 * layer up.
	 *
	 * Both operations have to run to a JOINT fixed point, and the order is why.
	 * Two ways a single pass leaks:
	 *
	 *   - Decode once and a doubly-encoded value is still half-encoded:
	 *     `&amp;lt;img …&amp;gt;` becomes `&lt;img …&gt;`, which holds no tag to
	 *     strip, and the transport's decode finishes the job. Hence the decode
	 *     loop.
	 *   - Strip last and stripping can *synthesise* the entity it was meant to
	 *     remove: `&amp;<x>lt;img …` is already a decode fixed point (`&amp;`
	 *     followed by `<x>lt;` is not an entity), so the loop is a no-op, and
	 *     then deleting `<x>` joins the halves into `&lt;img …`. Hence looping
	 *     the strip too. Six shapes did this, including numeric and hex forms
	 *     and an HTML comment as the filler.
	 *
	 * Looping until the whole step stops changing leaves a value that is a
	 * fixed point of BOTH: no entity left to decode and no tag left to strip.
	 * The transport then has one decode to spend and nothing to spend it on.
	 * It terminates because neither operation ever lengthens the string.
	 *
	 * Storage really does hold values encoded this deeply — SinglePostCache
	 * writes `post_content` and `json_data` unsanitised and
	 * get_posts_table_info() dumps the newest row verbatim, so a publicly
	 * submitted review reaches here.
	 *
	 * @param mixed $value Value destined for the info blob.
	 *
	 * @return string
	 */
	private static function support_info_text($value): string
	{
		if (! is_scalar($value)) {
			return '';
		}

		$value = (string) $value;
		$previous = null;
		$passes = 0;

		// Capped. Both loops run to a fixed point, and they do terminate — every
		// pass either shortens the string or leaves it alone — but the number of
		// passes is the caller's nesting depth and each pass re-scans the whole
		// string. Stored review content reaches here (see above), so a long value
		// of deeply layered entities costs O(length x depth) on an admin page
		// render. Nothing legitimate needs more than a couple of passes: an
		// entity-encoded tag is decode, strip, decode.
		while ($value !== $previous && $passes < self::SUPPORT_TEXT_MAX_PASSES) {
			$previous = $value;
			$passes++;

			$decoded = null;
			$decodes = 0;

			while ($value !== $decoded && $decodes < self::SUPPORT_TEXT_MAX_PASSES) {
				$decoded = $value;
				$decodes++;
				$value = html_entity_decode($value, ENT_QUOTES, 'UTF-8');
			}

			$value = wp_strip_all_tags($value);
		}

		// Still changing at the cap means the value was built to keep changing.
		// Returning '' rather than a partially decoded string: this is support
		// diagnostics, a value like that is not diagnostic, and an empty string
		// cannot carry anything to a sink whatever the sink does with it.
		if ($value !== $previous) {
			return '';
		}

		return $value;
	}

	/**
	 * Get Feeds Settings
	 *
	 * @since 1.0
	 *
	 * @return string
	 */
	public static function get_settings_page_errors()
	{
		$output = '## ERROR LOGS: ## </br></br>';
		$errors = SBR_Error_Handler::get_errors();
		$errors = array_reverse($errors);
		foreach ($errors as $error) {
			// SMASH-2031: the Support page renders this string through
			// dangerouslySetInnerHTML, so an entry poisoned before this fix
			// must still come out inert. The JSON_HEX_* flags escape `<`, `>`
			// and `&` in every key and value at any depth, leaving only JSON's
			// own structural quotes — inert in this text-node context, and
			// readable when the Copy button puts it on a support ticket.
			$encoded = wp_json_encode(
				$error,
				JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
			);
			$output .= false === $encoded ? '' : $encoded;
			$output .= '</br></br>';
		}
		$output .= '</br>';

		return $output;
	}

	/**
	 * Get Local Images/Avatar
	 * Upload folder name
	 *
	 * @since 2.0
	 *
	 * @return string
	 */
	public static function get_upload_folder_name()
	{
		$upload = wp_upload_dir();
		$folder = trailingslashit($upload['basedir']) . trailingslashit('sbr-feed-images');
		return $folder;
	}

	public static function should_store_local_images()
	{
		return self::optimize_images_enabled(get_option('sbr_settings', sbr_plugin_settings_defaults()));
	}

	/**
	 * The "Optimize Images" switch in a settings array: on when the key is absent (the default in
	 * sbr_plugin_settings_defaults()), otherwise its boolean value. It used to end in
	 * `!empty(x) ? x : true`, which turned every falsy value into true, so the switch did nothing.
	 *
	 * @param mixed $settings
	 */
	public static function optimize_images_enabled($settings): bool
	{
		if (! is_array($settings) || ! array_key_exists('optimize_images', $settings)) {
			return true;
		}
		return filter_var($settings['optimize_images'], FILTER_VALIDATE_BOOLEAN);
	}

	/**
	 * Convert an ISO-3166 alpha-2 country code to its regional-indicator flag emoji.
	 *
	 * Shared by the AliExpress feed author element (post-elements/author.php) and
	 * the Review Alerts popup (review-alerts/popup.php) so both render the same
	 * glyph from the same rules. Returns '' when the input is not a 2-letter code,
	 * or when mbstring is unavailable (some shared hosts ship without it) — callers
	 * simply skip the flag rather than fataling the render.
	 *
	 * @param string $cc Country code (e.g. "US", "de").
	 * @return string The flag emoji, or '' if not derivable.
	 */
	public static function country_flag_emoji($cc)
	{
		$cc = trim((string) $cc);
		// ISO-3166 alpha-2 only. ASCII regex, not ctype_alpha() — ctype_* is
		// locale-dependent and can accept non-ASCII letters, which would flow
		// into ord() and produce wrong codepoints (copilot #467).
		if (! preg_match('/^[A-Za-z]{2}$/', $cc) || ! function_exists('mb_chr')) {
			return '';
		}
		$up     = strtoupper($cc);
		$offset = 0x1F1E6 - ord('A');
		// phpcs:ignore PHPCompatibility.FunctionUse.NewFunctions.mb_chrFound -- guarded by the function_exists('mb_chr') check above; the sniff cannot see it
		return mb_chr(ord($up[0]) + $offset, 'UTF-8') . mb_chr(ord($up[1]) + $offset, 'UTF-8');
	}


	/**
	 * A cache-busting version for a bundled asset, derived from the FILE.
	 *
	 * `SBRVER` alone does not do this, despite comments in two builders saying it
	 * busts the cache "on a rebuilt bundle". It busts on a VERSION change. Two QA
	 * builds of the same version produce byte-different bundles behind an identical
	 * `?ver=` — and the customizer bundle ships `Cache-Control: max-age=2592000`,
	 * so the stale copy is held for thirty days.
	 *
	 * Measured on an InstaQA box 2026-09-09: after swapping in a rebuilt plugin the
	 * edge answered `cf-cache-status: HIT`, `age: 3008`, with the previous bundle —
	 * new PHP against old JS, which crashes the app and shows a blank screen nobody
	 * can reproduce locally.
	 *
	 * mtime, not a content hash: it changes whenever the file is replaced, costs one
	 * stat, and needs no build step to maintain.
	 *
	 * @param string $relative Path under the plugin directory.
	 *
	 * @return string|false
	 */
	public static function asset_version($relative)
	{
		$version = defined('SBRVER') ? SBRVER : false;

		if (! defined('SBR_PLUGIN_DIR')) {
			return $version;
		}

		// A missing or unreadable asset is not a reason to fail the enqueue — fall
		// back to the plugin version, which is what shipped before this existed.
		return self::file_version(SBR_PLUGIN_DIR . ltrim((string) $relative, '/'), $version) ?? $version;
	}

	/**
	 * Enqueue the shared customizer app (`sb-customizer-app`) and, in production, its stylesheet.
	 *
	 * Off production the dev server serves main.js and injects its own CSS, so nothing is versioned
	 * by a build file it does not load — that would report a miss on every page of a dev install.
	 *
	 * @return void
	 */
	public static function enqueue_customizer_app()
	{
		$js_file    = 'http://localhost:3000/static/js/main.js';
		$js_version = null;

		if (SB_Utils::is_production()) {
			wp_enqueue_style(
				'sb-customizer-style',
				SB_CUSTOMIZER_ASSETS . '/build/static/css/main.css',
				array(),
				self::customizer_asset_version('build/static/css/main.css')
			);

			$js_file    = SB_CUSTOMIZER_ASSETS . '/build/static/js/main.js';
			$js_version = self::customizer_asset_version('build/static/js/main.js');
		}

		wp_enqueue_script('sb-customizer-app', $js_file, array( 'wp-i18n', 'wp-api-fetch', 'jquery' ), $js_version, true);
	}

	/**
	 * asset_version() for the shared customizer bundle, read from the copy the browser loads.
	 *
	 * Not quiet on a miss of the served file: SBRVER still lets the enqueue work, but _doing_it_wrong()
	 * reports it, because a silent SBRVER is the 30-day stale bundle asset_version() was written to stop.
	 * An unmappable URL (a CDN) is not reported: the copy it falls back to is not the one served.
	 *
	 * @param string $relative Path under sb-customizer/, e.g. 'build/static/js/main.js'.
	 *
	 * @return string|false
	 */
	public static function customizer_asset_version($relative)
	{
		$version = defined('SBRVER') ? SBRVER : false;
		$path    = self::customizer_asset_path($relative);

		// A URL we cannot map (a CDN) is a blind spot: stat our own copy, as before SMASH-2076, but
		// stay quiet on a miss, since that copy is not the file served.
		if ($path === '') {
			return self::file_version(self::own_customizer_path($relative), $version) ?? $version;
		}

		$stamped = self::file_version($path, $version);

		if ($stamped !== null) {
			return $stamped;
		}

		_doing_it_wrong(
			__METHOD__,
			sprintf(
				'Customizer bundle file %1$s (served from %2$s) is not readable at %3$s. It is versioned by the plugin version instead, so a rebuilt bundle keeps its cached URL.',
				esc_html(ltrim((string) $relative, '/')),
				esc_html(defined('SB_CUSTOMIZER_ASSETS') ? (string) SB_CUSTOMIZER_ASSETS : ''),
				esc_html($path)
			),
			''
		);

		return $version;
	}

	/**
	 * Filesystem path of a customizer bundle file in the copy SB_CUSTOMIZER_ASSETS serves.
	 *
	 * Not SBR_PLUGIN_DIR: bootstrap.php:49 defines that constant behind `! defined()`, so
	 * another Smash Balloon plugin's vendor copy can own it.
	 *
	 * @param string $relative Path under sb-customizer/, e.g. 'build/static/js/main.js'.
	 *
	 * @return string Path, or '' when the URL is not under wp-content (a CDN, a relocated content dir).
	 */
	public static function customizer_asset_path($relative)
	{
		if (! defined('SB_CUSTOMIZER_ASSETS')) {
			// Nothing has defined it yet (unit tests, direct calls): our own copy is the one this build would use.
			return self::own_customizer_path($relative);
		}

		if (! defined('WP_CONTENT_URL') || ! defined('WP_CONTENT_DIR')) {
			return '';
		}

		// TODO(SMASH-2715): this repeats sb-customizer's SB_Utils::served_path() — call that instead — sb-customizer#259 is not merged or pinned here yet.
		// Scheme-less: plugin_dir_url() follows the request, so http/https can differ from WP_CONTENT_URL.
		$strip = static function ($value) {
			return (string) preg_replace('#^https?://#', '', (string) $value);
		};

		$base = rtrim($strip(WP_CONTENT_URL), '/');
		$here = rtrim($strip(SB_CUSTOMIZER_ASSETS), '/') . '/' . ltrim((string) $relative, '/');

		if ($base === '' || (string) WP_CONTENT_DIR === '' || strpos($here, $base . '/') !== 0) {
			return '';
		}

		return rtrim((string) WP_CONTENT_DIR, '/') . substr($here, strlen($base));
	}

	/**
	 * This plugin's own vendored copy of a customizer bundle file.
	 *
	 * @param string $relative Path under sb-customizer/.
	 *
	 * @return string Path, or '' when SBR_PLUGIN_DIR is not defined.
	 */
	private static function own_customizer_path($relative)
	{
		if (! defined('SBR_PLUGIN_DIR')) {
			return '';
		}

		return SBR_PLUGIN_DIR . 'vendor/smashballoon/customizer/sb-common/sb-customizer/' . ltrim((string) $relative, '/');
	}

	/**
	 * `<version>.<mtime>` for a readable file, or null.
	 *
	 * @param string       $path    Absolute path.
	 * @param string|false $version Plugin version, or false when unknown.
	 *
	 * @return string|null
	 */
	private static function file_version($path, $version)
	{
		if ($path === '' || ! is_readable($path)) {
			return null;
		}

		$mtime = filemtime($path);

		if ($mtime === false) {
			return null;
		}

		return (is_string($version) && $version !== '' ? $version : '0') . '.' . $mtime;
	}
}
