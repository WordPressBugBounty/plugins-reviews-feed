<?php

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL, Generic.Metrics.CyclomaticComplexity, WordPress.Security.EscapeOutput.OutputNotEscaped
// Note: Legacy file with complex feed saving logic. Direct DB queries and JSON output required for AJAX handlers.

/**
 * Reviews Feed Saver Manager
 *
 * @since 1.0
 */

namespace SmashBalloon\Reviews\Common\Builder;

if (! defined('ABSPATH')) {
	exit;
}

use SmashBalloon\Reviews\Common\Badges\SBR_Badge_Renderer;
use SmashBalloon\Reviews\Common\BusinessDataCache;
use SmashBalloon\Reviews\Common\Customizer\DB;
use SmashBalloon\Reviews\Common\Error_Reporter;
use SmashBalloon\Reviews\Common\FeedCache;
use SmashBalloon\Reviews\Common\Integrations\Providers\Google;
use SmashBalloon\Reviews\Common\Integrations\Providers\Yelp;
use SmashBalloon\Reviews\Common\Integrations\SBRelay;
use SmashBalloon\Reviews\Common\Parser;
use SmashBalloon\Reviews\Common\PostAggregator;
use SmashBalloon\Reviews\Common\RelayResponseCache;
use SmashBalloon\Reviews\Common\Services\SettingsManagerService;
use SmashBalloon\Reviews\Common\Traits\SBR_Feed_Templates_Settings;
use SmashBalloon\Reviews\Common\Util;
use SmashBalloon\Reviews\Common\Helpers\Data_Encryption;
use SmashBalloon\Reviews\Pro\Services\BulkUpdate\Bulk_External_Reviews_Update;
use SmashBalloon\Reviews\Pro\Services\BulkUpdate\Bulk_Reviews_Update;
use SmashBalloon\Reviews\Pro\Services\BulkUpdate\Bulk_EDD_Reviews_Update;
use SmashBalloon\Reviews\Pro\Services\BulkUpdate\Bulk_WooCommerce_Reviews_Update;

class SBR_Feed_Saver_Manager
{
	use SBR_Feed_Templates_Settings;

	/**
	 * AJAX hooks for various feed data related functionality
	 *
	 * @since 1.0
	 */
	public static function register()
	{
		add_action('wp_ajax_sbr_feed_saver_manager_builder_update', array('SmashBalloon\Reviews\Common\Builder\SBR_Feed_Saver_Manager', 'builder_update'));
		add_action('wp_ajax_sbr_feed_saver_manager_duplicate_feed', array('SmashBalloon\Reviews\Common\Builder\SBR_Feed_Saver_Manager', 'duplicate_feed'));
		add_action('wp_ajax_sbr_feed_saver_manager_delete_feeds', array('SmashBalloon\Reviews\Common\Builder\SBR_Feed_Saver_Manager', 'delete_feed'));
		add_action('wp_ajax_sbr_feed_saver_manager_fly_preview', array('SmashBalloon\Reviews\Common\Builder\SBR_Feed_Saver_Manager', 'feed_customizer_fly_preview'));
		add_action('wp_ajax_sbr_feed_saver_manager_start_moderation_mode', array('SmashBalloon\Reviews\Common\Builder\SBR_Feed_Saver_Manager', 'start_moderation_mode'));


		add_action('wp_ajax_sbr_feed_saver_manager_add_source', array('SmashBalloon\Reviews\Common\Builder\SBR_Feed_Saver_Manager', 'add_source'));
		add_action('wp_ajax_sbr_feed_saver_manager_add_facebook_source', array( 'SmashBalloon\Reviews\Common\Builder\SBR_Feed_Saver_Manager', 'add_facebook_source' ));
		// The bundled customizer (vendor/smashballoon/customizer AddSourceModal.js) still
		// sends the historical misspelled action name — keep it registered or adding a
		// Facebook source from the feed builder 400s.
		add_action('wp_ajax_sbr_feed_saver_manager_add_facebook_souce', array( 'SmashBalloon\Reviews\Common\Builder\SBR_Feed_Saver_Manager', 'add_facebook_source' ));
		add_action('wp_ajax_sbr_feed_saver_manager_connect_manual_facebook', array( 'SmashBalloon\Reviews\Common\Builder\SBR_Feed_Saver_Manager', 'add_manual_facebook_source' ));
		add_action('wp_ajax_sbr_feed_saver_manager_delete_source', array( 'SmashBalloon\Reviews\Common\Builder\SBR_Feed_Saver_Manager', 'delete_source' ));
		add_action('wp_ajax_sbr_feed_saver_manager_get_source_impact', array('SmashBalloon\Reviews\Common\Builder\SBR_Feed_Saver_Manager', 'get_source_impact'));
		add_action('wp_ajax_sbr_feed_saver_manager_update_api_key', array('SmashBalloon\Reviews\Common\Builder\SBR_Feed_Saver_Manager', 'update_api_key'));
		add_action('wp_ajax_sbr_import_feed_settings', array('SmashBalloon\Reviews\Common\Builder\SBR_Feed_Saver_Manager', 'import_feed_settings'));
		add_action('wp_ajax_sbr_clear_all_caches', array('SmashBalloon\Reviews\Common\Builder\SBR_Feed_Saver_Manager', 'clear_all_caches'));

		add_action('wp_ajax_sbr_feed_saver_manager_get_feed_list_page', array('SmashBalloon\Reviews\Common\Builder\SBR_Feed_Saver_Manager', 'get_feed_list_page'));
		add_action('wp_ajax_sbr_feed_saver_manager_create_new_collection', array('SmashBalloon\Reviews\Common\Builder\SBR_Feed_Saver_Manager', 'create_new_collection'));
		add_action('wp_ajax_sbr_feed_saver_manager_addupdate_review_collection', array('SmashBalloon\Reviews\Common\Builder\SBR_Feed_Saver_Manager', 'create_update_collection_review'));
		add_action('wp_ajax_sbr_feed_saver_manager_update_collection_name', array('SmashBalloon\Reviews\Common\Builder\SBR_Feed_Saver_Manager', 'update_collection_name'));
		add_action('wp_ajax_sbr_feed_saver_manager_get_source_posts', array('SmashBalloon\Reviews\Common\Builder\SBR_Feed_Saver_Manager', 'get_source_posts'));
		add_action('wp_ajax_sbr_feed_saver_manager_delete_review_from_collection', array('SmashBalloon\Reviews\Common\Builder\SBR_Feed_Saver_Manager', 'delete_review_from_collection'));
		add_action('wp_ajax_sbr_feed_saver_manager_add_multiple_reviews_collection', array('SmashBalloon\Reviews\Common\Builder\SBR_Feed_Saver_Manager', 'add_multiple_reviews_collection'));
		add_action('wp_ajax_sbr_feed_saver_manager_advanced_search_reviews', array('SmashBalloon\Reviews\Common\Builder\SBR_Feed_Saver_Manager', 'advanced_search_reviews'));
		add_action('wp_ajax_sbr_feed_saver_manager_duplicate_collection', array('SmashBalloon\Reviews\Common\Builder\SBR_Feed_Saver_Manager', 'duplicate_collection'));
		add_action('wp_ajax_sbr_feed_saver_manager_load_more_sources', array('SmashBalloon\Reviews\Common\Builder\SBR_Feed_Saver_Manager', 'load_more_sources'));
		add_action('wp_ajax_sbr_feed_saver_manager_load_more_collections', array('SmashBalloon\Reviews\Common\Builder\SBR_Feed_Saver_Manager', 'load_more_collections'));

		add_action('wp_ajax_sbr_feed_saver_manager_export_collection', array('SmashBalloon\Reviews\Common\Builder\SBR_Feed_Saver_Manager', 'export_collection'));
		add_action('wp_ajax_sbr_import_full_collection', array('SmashBalloon\Reviews\Common\Builder\SBR_Feed_Saver_Manager', 'import_full_collection'));
		add_action('wp_ajax_sbr_import_reviews_collection', array('SmashBalloon\Reviews\Common\Builder\SBR_Feed_Saver_Manager', 'import_reviews_collection'));


		add_action('wp_ajax_sbr_clear_error_logs', array('SmashBalloon\Reviews\Common\Helpers\SBR_Error_Handler', 'clear_all_error_ajax'));

		// After the post-clear background cron refresh repopulates wp_sbr_feed_caches,
		// re-flush 3rd-party page caches so any HTML they baked during the warm-up
		// window (when feed cache was empty) is evicted. See flush_third_party_caches().
		add_action('sbr_after_cron_refresh', array('SmashBalloon\Reviews\Common\Builder\SBR_Feed_Saver_Manager', 'flush_third_party_caches'));
	}

	/**
	 * Used in an AJAX call to update settings for a particular feed.
	 * Can also be used to create a new feed if no feed_id sent in
	 * $_POST data.
	 *
	 * @since 1.0
	 */
	public static function builder_update()
	{

		check_ajax_referer('sbr-admin', 'nonce');

		if (! sbr_current_user_can('manage_reviews_feed_options')) {
			wp_send_json_error();
		}

		$settings_data = $_POST;

		$feed_id = false;
		$is_new_feed = isset($settings_data['new_insert']) ? true : false;
		if (!empty($settings_data['feed_id'])) {
			$feed_id = sanitize_text_field($settings_data['feed_id']);
			unset($settings_data['feed_id']);
		} elseif (isset($settings_data['feed_id'])) {
			unset($settings_data['feed_id']);
		}
		unset($settings_data['action']);
		unset($settings_data['nonce']);

		if (!isset($settings_data['feed_name'])) {
			$settings_data['feed_name'] = '';
		}

		$update_feed = isset($settings_data['update_feed']) ? true : false;
		unset($settings_data['update_feed']);

		$settings_data = self::sanitize_settings($settings_data);

		//Check if New
		if ($is_new_feed) {
			$settings_data['sources'] = json_decode(stripslashes($settings_data['sources']));
			$is_collection = false;
			foreach ($settings_data['sources'] as $s_source) {
				if (!is_array($s_source) && strpos($s_source, 'collection') !== false) {
					$is_collection = true;
				}
			}
			if ($is_collection) {
				$settings_data['filterCharCountMin'] = 0;
			}

			$new_name = self::create_feed_name(stripslashes($settings_data['feed_name']));
			$settings_data['feed_name'] = !empty($new_name) ? $new_name : 'Reviews Feed';
			$settings_data = SBR_Feed_Saver_Manager::get_feed_settings_by_feed_templates($settings_data);
		}

		unset($settings_data['new_insert']);
		$feed_name = '';
		$feed_style = '';
		if ($update_feed) {
			$feed_name = stripslashes($settings_data['feed_name']);
			$feed_style = stripslashes($settings_data['feed_style']);
			$settings_data = json_decode(stripslashes($settings_data['settings']), true);
		}


		$feed_saver = new SBR_Feed_Saver($feed_id);
		$feed_saver->set_feed_name($feed_name);
		$feed_saver->set_feed_style($feed_style);
		$feed_saver->set_data($settings_data);

		$return = array(
			'success' => false,
			'feed_id' => false,
		);

		if (false !== $feed_saver->update_or_insert()) {
			$return = array(
				'success' => true,
				'feed_id' => $feed_saver->get_feed_id(),
			);
			if ($is_new_feed) {
				echo wp_json_encode($return);
				wp_die();
			} else {
				$feed_cache = Util::feed_cache_for_site((string) $feed_id);
				if (isset($_POST['get_posts']) && $_POST['get_posts'] == true) {
					$feed = Util::sbr_is_pro() ? new \SmashBalloon\Reviews\Pro\Feed($settings_data, $feed_id, $feed_cache) : new \SmashBalloon\Reviews\Common\Feed($settings_data, $feed_id, $feed_cache);
					$feed->init();
					$feed->get_set_cache();
					$posts = $feed->get_post_set_page();
					$return['posts'] = $posts;
					// SMASH-1610: the editor replaces its notice with whatever this returns.
					$return['relayErrors'] = $feed->get_relay_errors();
				}
			}
		}
		echo wp_json_encode($return);
		wp_die();
	}


	/**
	 * Create Feed Name
	 * This will create the feed name when creating new Feeds
	 *
	 * @since 1.0
	 */
	public static function create_feed_name($feed_name)
	{
		return DB::feeds_query_name($feed_name);
	}

	/**
	 * Used in an AJAX call to delete feeds from the Database
	 * $_POST data.
	 *
	 * @since 1.0
	 */
	public static function delete_feed()
	{
		check_ajax_referer('sbr-admin', 'nonce');

		if (!sbr_current_user_can('manage_reviews_feed_options')) {
			wp_send_json_error();
		}

		$feeds_id = json_decode(stripslashes($_POST['feeds_ids']));
		if (! empty($feeds_id) && is_array($feeds_id)) {
			$feeds_id = array_map('absint', $feeds_id);
			DB::delete_feeds_query($feeds_id);
		}
	}

	/**
	 * Used in an AJAX call to duplicate a Feed
	 * $_POST data.
	 *
	 * @since 1.0
	 */
	public static function duplicate_feed()
	{
		check_ajax_referer('sbr-admin', 'nonce');

		if (!sbr_current_user_can('manage_reviews_feed_options')) {
			wp_send_json_error();
		}

		if (! empty($_POST['feed_id'])) {
			$feed_id = absint($_POST['feed_id']);
			DB::duplicate_feed_query($feed_id);
		}
	}

	/**
	 * Used to retrieve Feed Posts for preview screen
	 * Returns Feed info or false!
	 *
	 *
	 *
	 * @since 1.0
	 */
	public static function feed_customizer_fly_preview()
	{
		check_ajax_referer('sbr-admin', 'nonce');

		if (!sbr_current_user_can('manage_reviews_feed_options')) {
			wp_send_json_error();
		}
		if (isset($_POST['feedID']) && isset($_POST['previewSettings'])) {
			$return = [
				'posts' => []
			];
			$preview_settings = json_decode(stripslashes($_POST['previewSettings']), true);
			$preview_settings = self::sanitize_settings($preview_settings);

			$feed_id = absint($_POST['feedID']);
			$feed_cache = Util::feed_cache_for_site((string) $feed_id, 30000);
			$feed_cache->clear('posts');
			$feed_cache->clear('header');
			$feed = Util::sbr_is_pro() ? new \SmashBalloon\Reviews\Pro\Feed($preview_settings, $feed_id, $feed_cache) : new \SmashBalloon\Reviews\Common\Feed($preview_settings, $feed_id, $feed_cache);
			$feed->init();

			$feed->get_set_cache();
			$posts            = $feed->get_post_set_page();

			$feed_id          = absint($_POST['feedID']);
			$feed_name        = sanitize_text_field(wp_unslash($_POST['feedName']));

			if (isset($posts['data'])) {
				$posts = $posts['data'];
			}

			if (isset($preview_settings['sortRandomEnabled']) && $preview_settings['sortRandomEnabled'] === true) {
				shuffle($posts);
			}

			// Array of Included Stars $preview_settings['includedStarFilters']


			$feed_saver = new SBR_Feed_Saver($feed_id);
			$feed_saver->set_feed_name($feed_name);
			$feed_saver->set_data($preview_settings);
			// Update feed settings depending on feed templates
			if (isset($_POST['isFeedTemplatesPopup'])) {
				$preview_settings = SBR_Feed_Saver_Manager::get_feed_settings_by_feed_templates($preview_settings);
				$return['settings'] = $preview_settings;
			}
			$return['posts'] = $posts;
			$sources_list = SBR_Sources::get_sources_list([
				'id' => !empty($preview_settings['sources']) && isset($preview_settings['sources']) ? $preview_settings['sources'] : [],
			]);
			// SMASH-1583: the customizer header (Header.js) reads these source
			// infos directly, so the admin preview must match the published feed.
			// Backfill the same empty per-source counts the front-end backfills
			// (Facebook recommendations report total_rating: 0) from the FULL
			// cached review set, so the preview's combined count + weighted
			// average line up with what visitors actually see.
			$return['sourcesList'] = self::backfill_preview_source_counts($sources_list, $feed->get_posts());
			// SMASH-1610: relay refusals behind an empty preview.
			$return['relayErrors'] = $feed->get_relay_errors();

			echo sbr_json_encode(
				$return
			);
		}
		wp_die();
	}

	/**
	 * SMASH-1583: backfill empty per-source review counts for the customizer
	 * preview so the admin preview header reports the same combined count +
	 * weighted average as the published feed (Facebook recommendations persist
	 * total_rating: 0). The backfill RULE itself lives in exactly one place —
	 * Parser::backfill_review_counts — and this method only adapts the
	 * DB-sourced row shape: `info` arrives as a JSON string and the id the
	 * Parser keys on may only exist as the row-level `account_id`. We decode
	 * `info` to an array, delegate, then re-encode the rows that came in as
	 * strings so React's SbUtils.jsonParse keeps receiving the shape it expects.
	 *
	 * Shared by both customizer-preview entry points — the fly-preview AJAX
	 * (feed_customizer_fly_preview) and the initial feed-builder hydration
	 * (SBR_Feed_Builder::customizer_feed_data) — so the preview shows the same
	 * counts on first open as it does after the first edit.
	 *
	 * @param array $sources_list Raw source rows (info is usually a JSON string).
	 * @param array $posts        Full normalized cached reviews (each with source.id).
	 * @return array The source rows with info.total_rating backfilled where empty.
	 */
	public static function backfill_preview_source_counts($sources_list, $posts)
	{
		if (! is_array($sources_list)) {
			return [];
		}
		if (empty($sources_list)) {
			return $sources_list;
		}

		// Normalise DB JSON-string `info` to arrays so the shared Parser rule
		// can run, remembering which rows to re-encode on the way out.
		$was_string = [];
		foreach ($sources_list as $key => $source) {
			if (! is_array($source) || ! is_string($source['info'] ?? null)) {
				continue;
			}
			$decoded = json_decode($source['info'], true);
			if (! is_array($decoded)) {
				continue;
			}
			// Parser keys on info.id; DB rows carry the id as account_id.
			if (! isset($decoded['id']) && isset($source['account_id'])) {
				$decoded['id'] = $source['account_id'];
			}
			$sources_list[$key]['info'] = $decoded;
			$was_string[$key] = true;
		}

		$sources_list = (new Parser())->backfill_review_counts($sources_list, $posts);

		foreach (array_keys($was_string) as $key) {
			if (isset($sources_list[$key]['info']) && is_array($sources_list[$key]['info'])) {
				$sources_list[$key]['info'] = wp_json_encode($sources_list[$key]['info']);
			}
		}
		return $sources_list;
	}

	/**
	 * Used to Start the Moderation Mode & retrieve Reviews
	 *
	 *
	 *
	 * @since 1.0
	 */
	public static function start_moderation_mode()
	{
		check_ajax_referer('sbr-admin', 'nonce');

		if (!sbr_current_user_can('manage_reviews_feed_options')) {
			wp_send_json_error();
		}
		if (isset($_POST['feedID']) && isset($_POST['previewSettings'])) {
			$preview_settings = json_decode(stripslashes($_POST['previewSettings']), true);
			$preview_settings = self::sanitize_settings($preview_settings);
			$feed_id = absint($_POST['feedID']);

			$preview_settings['numPostDesktop'] = 100;
			$preview_settings['numPostTablet'] = 100;
			$preview_settings['numPostMobile'] = 100;

			$feed_cache = Util::feed_cache_for_site((string) $feed_id, 30000);
			$feed = Util::sbr_is_pro() ? new \SmashBalloon\Reviews\Pro\Feed($preview_settings, $feed_id, $feed_cache) : new \SmashBalloon\Reviews\Common\Feed($preview_settings, $feed_id, $feed_cache);
			$feed->init();
			$posts = $feed->get_posts_for_moderation();

			echo sbr_json_encode(
				[
					'posts' => $posts
				]
			);
		}
		wp_die();
	}


	/**
	* Used to Add Sources
	*
	*
	*
	* @since 1.0
	*/
	public static function add_source()
	{
		check_ajax_referer('sbr-admin', 'nonce');

		if (!sbr_current_user_can('manage_reviews_feed_options')) {
			wp_send_json_error();
		}
		$return = [];

		if (isset($_POST['provider']) && isset($_POST['providerIdUrl'])) {
			$provider = sanitize_text_field($_POST['provider']);
			$api_keys = get_option('sbr_apikeys', []);
			$has_api_key_in_post = isset($_POST['apiKey']) && !empty($_POST['apiKey']) && $_POST['apiKey'] !== null;
			$has_stored_api_key = isset($api_keys[$provider]) && !empty($api_keys[$provider]);

			// Process if API key is provided in POST OR if one is already stored for this provider
			if ($has_api_key_in_post || $has_stored_api_key) {
				$data = array(
					'provider' => $provider,
					// esc_url_raw() only ltrim()s: a trailing space would reach the parsers as %20 (SMASH-1706).
					// is_string(), not a cast: `providerIdUrl[]=` would warn on PHP 8 and parse "Array".
					'providerIdUrl' => is_string($_POST['providerIdUrl']) ? esc_url_raw(trim($_POST['providerIdUrl'])) : '',
					'apiKey' => $has_api_key_in_post ? sanitize_text_field($_POST['apiKey']) : null,
				);
				$return = self::process_source_apikey($data);
			}
			$return['freeRetrieverData'] = Util::get_free_retriever_data();
			echo sbr_json_encode(
				$return
			);
		}
		wp_die();
	}

	/**
	 * @deprecated Misspelled variant kept for third-party callers; use add_facebook_source().
	 */
	public static function add_facebook_souce(): void
	{
		self::add_facebook_source();
	}

	/**
	* Used to Add Facebook Sources
	*
	*
	*
	* @since 1.0
	*/
	public static function add_facebook_source(): void
	{
		check_ajax_referer('sbr-admin', 'nonce');

		if (!sbr_current_user_can('manage_reviews_feed_options')) {
			wp_send_json_error();
		}

		if (isset($_POST['selectedFacebookPages']) && !empty($_POST['selectedFacebookPages'])) {
			$selected_facebook_pages = json_decode(stripslashes($_POST['selectedFacebookPages']), true);
			$encryption = new Data_Encryption();
			$reporter = new Error_Reporter();
			$reporter->remove_error('platform_data_deleted');
			$reporter->reset_api_errors();

			foreach ($selected_facebook_pages as $page) {
				$page['access_token'] = $encryption->maybe_encrypt($page['access_token']);
				SBR_Sources::update_or_insert($page);
			}
		}

		echo sbr_json_encode(
			[
				'sourcesCount' => SBR_Sources::get_sources_count(),
				'sourcesList' => SBR_Sources::get_sources_list()
			]
		);
		wp_die();
	}

	/**
	 * @deprecated Misspelled variant kept for third-party callers; use add_manual_facebook_source().
	 */
	public static function add_manual_facebook_souce(): void
	{
		self::add_manual_facebook_source();
	}

	/**
	* Used to Add Manual Facebook Source
	*
	*
	*
	* @since 1.0
	*/
	public static function add_manual_facebook_source(): void
	{
		check_ajax_referer('sbr-admin', 'nonce');

		if (!sbr_current_user_can('manage_reviews_feed_options')) {
			wp_send_json_error();
		}

		if (
			isset($_POST['pageType']) && ! empty($_POST['pageType']) &&
			isset($_POST['pageId']) && ! empty($_POST['pageId']) &&
			isset($_POST['pageToken']) && ! empty($_POST['pageToken'])
		) {
			$encryption = new Data_Encryption();
			$access_token = $_POST['pageToken'];
			\SmashBalloon\Reviews\Pro\Integrations\Providers\Facebook::connect_manual_source($_POST['pageId'], $access_token);
		}
		wp_die();
	}

	/**
	* Used to Add Sources
	*
	*
	*
	* @since 1.0
	*/
	/**
	 * Did the relay's `source/remove` succeed (or was the source already gone)?
	 *
	 * SBRelay::call() returns the full body on success (`success: true`) and the
	 * UNWRAPPED error envelope on failure (`{ id, code, success: false }` — no
	 * `error` key). So a real failure is `success === false`; a `sourceNotFound`
	 * / HTTP 404 means it's already gone (also "removed"); and an unreachable
	 * relay yields an empty array, which we treat as removable (fail-open, the
	 * prior behaviour). Without this, a failed remove read as success and the
	 * local delete went ahead anyway — orphaning the relay-side source, which
	 * then keeps counting against the per-license source cap.
	 *
	 * @param array $relay_response Decoded SBRelay::call() result.
	 * @return bool True when it is safe to delete the source locally.
	 */
	private static function relay_source_removed(array $relay_response): bool
	{
		$failed = isset($relay_response['success']) && false === $relay_response['success'];
		if (! $failed) {
			return true;
		}

		return 'sourceNotFound' === ($relay_response['id'] ?? null)
			|| 404 === (int) ($relay_response['code'] ?? 0);
	}

	/**
	 * @deprecated Misspelled variant kept for third-party callers; use delete_source().
	 */
	public static function delete_souce(): void
	{
		self::delete_source();
	}

	public static function delete_source(): void
	{
		check_ajax_referer('sbr-admin', 'nonce');

		if (!sbr_current_user_can('manage_reviews_feed_options')) {
			wp_send_json_error();
		}

		if (isset($_POST['sourceID'], $_POST['sourceAccountID'], $_POST['sourceProvider'])) {
			$source_id = sanitize_text_field($_POST['sourceID']);
			$source_account_id = sanitize_text_field($_POST['sourceAccountID']);
			$provider = sanitize_text_field($_POST['sourceProvider']);

			// Get source info before deletion to extract relay_source_id if available
			$source_record = SBR_Sources::get_single_source_info([
				'id' => $source_account_id,
				'provider' => $provider
			]);
			$source_info = !empty($source_record['info']) ? json_decode($source_record['info'], true) : [];
			// json_decode() returns null/false for malformed stored JSON; keep it an
			// array so the relay_source_id read below can't emit a PHP 8 "array offset
			// on null" warning (which would corrupt this AJAX handler's JSON response).
			if (!is_array($source_info)) {
				$source_info = [];
			}

			// For collections, just delete locally
			if (isset($_POST['isCollection']) && $_POST['isCollection']) {
				SBR_Sources::delete_source($source_id);
				PostAggregator::delete_reviews_by_provide_id($source_account_id);
			} else {
				// For relay-synced sources: delete from relay FIRST, then locally
				// This prevents orphaned sources if relay deletion fails
				$relay = new SBRelay(new SettingsManagerService());

				// Use source_id if available (preferred - eliminates URL encoding issues)
				// Otherwise fall back to place_id for backward compatibility
				if (!empty($source_info['relay_source_id'])) {
					$relay_args = [
						'source_id' => (int) $source_info['relay_source_id']
					];
				} else {
					$relay_args = [
						'place_id' => $source_account_id
					];
				}

				// Remove the source from the relay. The `source/remove` endpoint is
				// keyed by the source/place id and is provider-agnostic — every
				// provider inherits the same BaseProvider::removeSource() and the
				// provider name is never sent — so call it directly instead of
				// instantiating a per-provider class. This keeps the relay-first
				// delete working for every provider even when its class isn't loaded
				// (e.g. a TripAdvisor / Trustpilot / WordPress.org source on a site
				// where Pro is inactive after a downgrade), which previously fataled
				// with "Class ... not found". SBRelay::call() always returns a decoded
				// array, so we read it directly (the old per-provider removeSource()
				// wrapped this same call in wp_json_encode(), which made the response
				// check below dead code — a relay string is never an array).
				$relay_response = $relay->call('source/remove', $relay_args, 'POST', true);

				// Only block the local delete if the relay explicitly reported an error.
				// A "not found" (or 404) means the source was already gone from the relay,
				// which is fine. An unreachable relay returns no `error` key, so the local
				// delete still proceeds rather than wedging the source forever.
				// Only delete locally if the relay actually removed the source (or
				// it was already gone). See self::relay_source_removed() for how the
				// SBRelay envelope is interpreted. wp_send_json_error() terminates.
				if (! self::relay_source_removed($relay_response)) {
					wp_send_json_error([
						'message' => __('Failed to delete source from server. Please try again.', 'reviews-feed'),
						'relay_error' => $relay_response['id'] ?? ($relay_response['message'] ?? 'Unknown error'),
					]);
				}

				// Relay deletion succeeded (or source wasn't on relay) - safe to delete locally
				SBR_Sources::delete_source($source_id);

				// Also drop this source's cached reviews. wp_sbr_reviews_posts rows are
				// keyed by provider_id = the source account id for every provider deleted
				// here: the place_id for Google/Yelp, and the edd_multi_/wc_multi_ id for
				// EDD/Woo multi-sources (set_provider_id($source_id) when caching). So this
				// one call cleans them all — verified live (EDD multi-source 59 posts -> 0).
				// Without it the posts orphan after the source row is gone, and for the free
				// tier it also wedges re-adds: FreeRetriever's already_fetched() counts posts
				// by provider + provider_id, so a free user who deletes their one Google/Yelp
				// source still can't add one (nothing shows in the list, but the gate stays
				// closed). Overlapping EDD/Woo multi-sources are safe — each keeps its own
				// copies under its own account id, so deleting one never removes another
				// source's reviews (verified: sibling source's posts untouched). Mirrors the
				// cleanup the collection branch above already performs.
				PostAggregator::delete_reviews_by_provide_id($source_account_id);

				// SMASH-2663: and a re-add within the cache's TTL must not get the deleted source's relay answers.
				RelayResponseCache::forget_source($provider, $source_account_id);

				// The reviews are gone, so a re-add must import the history again (SMASH-2525).
				if (class_exists(Bulk_Reviews_Update::class)) {
					Bulk_Reviews_Update::forget_source($source_account_id, $provider);
				}
				if (class_exists(Bulk_External_Reviews_Update::class)) {
					Bulk_External_Reviews_Update::forget_source($source_account_id, $provider);
				}
				// Keyed by the bare product / download id, which another provider's id could equal; hence the provider check.
				if ($provider === 'woocommerce' && class_exists(Bulk_WooCommerce_Reviews_Update::class)) {
					Bulk_WooCommerce_Reviews_Update::forget_source($source_account_id);
				}
				if ($provider === 'edd' && class_exists(Bulk_EDD_Reviews_Update::class)) {
					Bulk_EDD_Reviews_Update::forget_source($source_account_id);
				}
				// No Pro bulk classes (the Free build drops class/Pro), so nothing above ran: clear the Pro routine's
				// done flag (ForgetDeletedSourcesHistoryRoutine::DONE_OPTION) and its next run forgets this source.
				if (! class_exists(Bulk_Reviews_Update::class) || ! class_exists(Bulk_External_Reviews_Update::class) || ! class_exists(Bulk_WooCommerce_Reviews_Update::class) || ! class_exists(Bulk_EDD_Reviews_Update::class)) {
					delete_option('sbr_forget_deleted_sources_history_done');
				}
			}
		}
		echo sbr_json_encode([
			'sourcesCount' => SBR_Sources::get_sources_count(),
			'sourcesList' => SBR_Sources::get_sources_list(),
			'freeRetrieverData'     => Util::get_free_retriever_data()
		]);
		wp_die();
	}

	/**
	 * Source reconciliation REMOVED (2026-06-24, SMASH-1585 follow-up).
	 *
	 * The relay's `sources/reconcile` treated an empty `place_ids` keep-list as
	 * "remove all", so a single false-empty from the plugin (e.g. a transient DB
	 * read error returning an empty set) could have wiped every relay-side source
	 * for a paying customer on a routine Clear All Caches. The behaviour was
	 * non-essential — the SMASH-1585 migration fix is the bearer-aware register
	 * rebind, and the per-source delete path already keeps the relay in sync — so
	 * the destructive sweep was removed rather than guarded. Do NOT reintroduce a
	 * keep-list/diff reconcile without an explicit, confirmed remove-all signal and
	 * cross-repo place_id + provider-list pinning tests.
	 */

	/**
	 * Get impact data for deleting a source
	 * Returns the count and names of feeds using this source
	 *
	 * @since 1.0
	 */
	public static function get_source_impact()
	{
		check_ajax_referer('sbr-admin', 'nonce');

		if (! sbr_current_user_can('manage_reviews_feed_options')) {
			wp_send_json_error();
		}

		if (! isset($_POST['sourceAccountID'])) {
			wp_send_json_error([ 'message' => __('Source account ID is required', 'reviews-feed') ]);
		}

		$source_account_id = sanitize_text_field($_POST['sourceAccountID']);

		global $wpdb;
		$feeds_table = $wpdb->prefix . SBR_FEEDS_TABLE;

		// Get all feeds that use this source (by account_id in settings JSON)
		$feeds = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, feed_name FROM $feeds_table WHERE settings LIKE %s ORDER BY feed_name ASC",
				'%' . $wpdb->esc_like($source_account_id) . '%'
			),
			ARRAY_A
		);

		$feeds_count = count($feeds);
		$max_display = 5;
		$has_more    = $feeds_count > $max_display;

		// Only return first 5 feed names
		$feeds_to_return = array_slice($feeds, 0, $max_display);
		$feeds_list      = array_map(function ($feed) {
			return [
				'id'   => $feed['id'],
				'name' => $feed['feed_name'],
			];
		}, $feeds_to_return);

		wp_send_json_success([
			'feeds_count' => $feeds_count,
			'feeds'       => $feeds_list,
			'has_more'    => $has_more,
		]);
	}

	/**
	 * import feed Settings
	 *
	 *
	 * @since 1.0
	 */
	public static function import_feed_settings()
	{
		check_ajax_referer('sbr-admin', 'nonce');

		if (!sbr_current_user_can('manage_reviews_feed_options')) {
			wp_send_json_error();
		}


		$filename = $_FILES['feedFile']['name'];
		$ext = pathinfo($filename, PATHINFO_EXTENSION);
		if ('json' !== $ext) {
			wp_send_json_error(['message' => __('JSON file needed. Your file is not in the correct format.', 'reviews-feed')]);
		}

		$imported_settings = file_get_contents($_FILES['feedFile']['tmp_name']);
		if (empty($imported_settings)) {
			wp_send_json_error(["message" => __("Don't have file, Please try again", "reviews-feed")]);
		}

		$feed_return = SBR_Feed_Saver_Manager::import_feed($imported_settings);
		// Note: wp_send_json() terminates execution, no wp_die() needed
		wp_send_json($feed_return, 200);
	}

	public static function check_api_limit($provider)
	{
		if (in_array($provider, ['trustpilot', 'wordpress.org'])) {
			return false;
		}
		$apikeys_limit = get_option('sbr_apikeys_limit', []);
		return is_array($apikeys_limit) && in_array($provider, $apikeys_limit);
	}


	public static function check_provider_apikey($provider)
	{
		$apikeys = get_option('sbr_apikeys', []);
		return is_array($apikeys) && isset($apikeys[$provider]) && !empty($apikeys[$provider]);
	}

	public static function limit_provider_api_calls($provider, $provider_id)
	{
		$retriever = Util::sbr_is_pro()
			? new \SmashBalloon\Reviews\Pro\Utils\FreeRetriever()
			: new \SmashBalloon\Reviews\Common\Utils\FreeRetriever();
		return !$retriever->check_api_call($provider, $provider_id);
	}


	/**
	 * Did the relay refuse the source because the keyless source limit is reached?
	 *
	 * SBRelay::call() returns the relay's error envelope unwrapped, so the limit arrives
	 * as `id: maxSourceLimitExceeded` (sb-relay SourceLimit middleware) with no `error`
	 * key. `error: sourceLimitExceeded` is the legacy shape, kept for BC: the keyless
	 * pre-flight in process_source_apikey() returns before this check is reached.
	 *
	 * @param array<string, mixed> $info Decoded relay response.
	 */
	public static function is_source_limit_error(array $info): bool
	{
		return 'sourceLimitExceeded' === ($info['error'] ?? null)
			|| 'maxSourceLimitExceeded' === ($info['id'] ?? null);
	}

	public static function update_api_limit($provider, $action)
	{
		$apikeys_limit = get_option('sbr_apikeys_limit', []);
		if ($action === 'add') {
			if (!in_array($provider, $apikeys_limit, true)) {
				array_push($apikeys_limit, $provider);
			}
		}
		if ($action === 'delete') {
			if (in_array($provider, $apikeys_limit)) {
				$apikeys_limit = array_diff($apikeys_limit, [$provider]);
			}
		}
		update_option('sbr_apikeys_limit', $apikeys_limit);
	}

	/**
	 * Add Or Update API Key
	 * for a value
	 *
	 * @param string $provider
	 * @param string $apikey
	 *
	 *
	 * @since 1.0
	 */
	public static function process_source_apikey($data)
	{
		$key_name = sanitize_key($data['provider']) . '_api_key';
		$provider = isset($data['provider']) ? $data['provider'] : false;
		$api_keys = get_option('sbr_apikeys', []);
		$relay_args = [];
		$return = [];

		if ($provider !== false) {
			$providers_bulk = sbr_get_bulk_providers();
			//If there is no providerIdUrl set, then the call is just for checking the API KEY
			switch ($provider) {
				case 'tripadvisor':
					// No providerIdUrl is the key-only probe from update_api_key(); it keeps 'XXX'.
					if (isset($data['providerIdUrl'])) {
						$input_error = self::get_tripadvisor_input_error($data['providerIdUrl']);
						if ($input_error !== null) {
							// SMASH-1706: nothing to resolve, so no relay round trip. Same shape the
							// customizer already shows for a relay refusal (`error` + `message`).
							return [
								'success'       => false,
								'error'         => 'invalidSourceUrl',
								'message'       => $input_error,
								'apiKeyLimits'  => get_option('sbr_apikeys_limit', []),
								'pluginNotices' => Util::get_plugin_notices(),
							];
						}
					}
					$relay_args['place_id'] = isset($data['providerIdUrl']) ? self::get_place_id_tripadvisor($data['providerIdUrl']) : 'XXX';
					break;
				case 'trustpilot':
						// update_api_key() builds $data with provider + apiKey only, so the key
						// probe reaches here with no providerIdUrl at all (SMASH-1973).
						// Reading it blind raised "Undefined array key".
						$relay_args['place_id'] = $data['providerIdUrl'] ?? '';
					break;
				case 'wordpress.org':
						$wordpressorg_args = self::get_place_id_wordpressorg($data['providerIdUrl'] ?? null);
						$relay_args['place_id'] = $wordpressorg_args['type'] . '/' . $wordpressorg_args['slug'];
						$relay_args['type'] = $wordpressorg_args['type'];
						$relay_args['slug'] = $wordpressorg_args['slug'];
					break;
				case 'woocommerce':
				case 'airbnb':
				case 'booking':
				case 'aliexpress':
					// These providers use dedicated AJAX endpoints
					// Return early with instruction to use specific endpoint
					return [
						'useSpecificEndpoint' => true,
						'provider' => $provider,
						'message' => 'Use provider-specific AJAX endpoint'
					];
				default:
					$relay_args['place_id'] = isset($data['providerIdUrl']) ? self::get_place_id($data['providerIdUrl']) : 'XXX';
					$relay_args['check_api_key'] = true;
					break;
			}

			//Check if we need to add the API Key
			if (isset($data['apiKey']) && !empty($data['apiKey']) && !is_null($data['apiKey']) && $data['apiKey'] !== 'null') {
				$relay_args['api_key'] = $data['apiKey'];
			} elseif (isset($api_keys[$provider]) && !empty($api_keys[$provider]) && $api_keys[$provider] !== null) {
				$relay_args['api_key'] = $api_keys[$provider];
			}

			if (!isset($relay_args['api_key']) || empty($relay_args['api_key']) || $relay_args['api_key'] === null || $relay_args['api_key'] === 'null') {
				unset($relay_args['api_key']);
			}

			//This Means that the users tries to get a new source
			//else tries to add API Key to be checked
			if (SBR_Feed_Saver_Manager::check_api_limit($provider) && !empty($relay_args['place_id']) && (empty($relay_args['api_key']) || is_null($relay_args['api_key']))) {
				return [
					'apiKeyLimits' => get_option('sbr_apikeys_limit', []),
					'pluginNotices' => Util::get_plugin_notices(),
					'error' => 'sourceLimitExceeded'
				];
			}
			$relay = new SBRelay(new SettingsManagerService());
			$info = false;
			switch ($provider) {
				case 'google':
					$google = new Google($relay);
					$settings = wp_parse_args(get_option('sbr_settings', []), sbr_plugin_settings_defaults());
					// Map the language (e.g. WPML es-mx -> es-419) instead of sending the
					// raw 'localization' sentinel to Google; SBRelay drops it if 'default'
					// (SMASH-1631, follow-up to SMASH-1617).
					$relay_args['language'] = Util::get_api_call_language($settings);
					$info = $google->getSourcesInfo($relay_args);
					break;
				case 'yelp':
					$yelp = new Yelp($relay);
					$info = $yelp->getSourcesInfo($relay_args);
					break;
				case 'tripadvisor':
					$tripadvisor = new \SmashBalloon\Reviews\Pro\Integrations\Providers\TripAdvisor($relay);
					$info = $tripadvisor->getSourcesInfo($relay_args);
					break;
				case 'trustpilot':
					$trustpilot = new \SmashBalloon\Reviews\Pro\Integrations\Providers\TrustPilot($relay);
					$info = $trustpilot->getSourcesInfo($relay_args);
					break;
				case 'wordpress.org':
					$wordpressorg = new \SmashBalloon\Reviews\Pro\Integrations\Providers\WordpressOrg($relay);
					$info = $wordpressorg->getSourcesInfo($relay_args);
					break;
			}
			if ($info !== false) {
				// A non-JSON body (an HTML error page, for instance) decodes to null, and
				// every offset read below then works on null.
				$info = json_decode($info, true);
				$info = is_array($info) ? $info : [];
				//Checks if there is an error
				if (
					!empty($info['error'])
					|| (isset($info['success']) && false === $info['success'])
				) {
					if (
						!empty($info['error'])
						&& $info['error'] === 'sourceLimitExceeded'
					) {
						SBR_Feed_Saver_Manager::update_api_limit($provider, 'add');
					}
					// AddSourceModal.js keys its API-key remedy on `error === 'sourceLimitExceeded'`. The flag is
					// deliberately not set here: it also freezes live fetches (Feed.php check_api_limit) — SMASH-1901.
					if (self::is_source_limit_error($info)) {
						$info['error'] = 'sourceLimitExceeded';
					}
					$info['apiKeyLimits'] = get_option('sbr_apikeys_limit', []);
					$info['pluginNotices'] = Util::get_plugin_notices();
					return $info;
				}
				/**
				 * This check for valid API key
				 * When valid the API response may return the source info
				 * OR
				 * Return an error which if it's invalid location
				 */
				// `info.error` arrives either as a code string or, alongside `info.errorId`,
				// as an object carrying the code under `info.error.error`. Comparing the
				// object to a string made every check below silently fall through.
				$error_code = self::get_source_error_code($info);
				$error_id   = self::get_source_error_id($info);

				// Only an explicit code may satisfy this gate. An errorId alone means the
				// relay failed for a reason it did not name, which is no evidence the key
				// works — treating it as such stored invalid keys as valid.
				$checkValidKey = (
						$error_code !== null && $error_code !== 'invalidKey'
					)
					|| !empty($info['info']['id'])
					|| !empty($info['info']['successId']);


				if (isset($data['apiKey']) && $data['apiKey'] !== null && $data['apiKey'] !== 'null' && $checkValidKey) {
					self::update_provider_apikey($provider, $data['apiKey']);

					self::check_google_api_type($provider, $info);

					$return['apikey'] = 'valid';
					SBR_Feed_Saver_Manager::update_api_limit($provider, 'delete');
					$info['apiKeyLimits'] = get_option('sbr_apikeys_limit', []);
				}

				if ($error_code !== null) {
					if ($error_code === 'invalidKey') {
						$return['apikey'] = 'invalid';
					}
					if ($error_code === 'invalidLocation') {
						$return['placeId'] = 'invalid';
					}
				}

				// Without this the object shape returns only the housekeeping keys
				// (apiKeys, sourcesList, …), which is indistinguishable from success:
				// the modal takes its success branch and the user is told nothing.
				if (($error_code !== null || $error_id !== null) && empty($info['info']['id'])) {
					$return['success'] = false;
					$return['error']   = $error_code !== null ? $error_code : $error_id;
					$return['message'] = self::get_source_error_message($info);
					if ($error_id !== null) {
						$return['errorId'] = $error_id;
					}
					$return['apiKeyLimits']  = get_option('sbr_apikeys_limit', []);
					$return['pluginNotices'] = Util::get_plugin_notices();

					return $return;
				}
				if (isset($info['info']['id'])) {
					$info['info']['provider'] = $provider;

					// Decode HTML entities in name and id/URL (fixes Danish characters like æ, ø, å)
					$info['info']['name'] = htmlspecialchars_decode(html_entity_decode($info['info']['name'], ENT_QUOTES | ENT_HTML5, 'UTF-8'), ENT_QUOTES);
					$info['info']['id'] = html_entity_decode($info['info']['id'], ENT_QUOTES | ENT_HTML5, 'UTF-8');
					if (isset($info['info']['url'])) {
						$info['info']['url'] = html_entity_decode($info['info']['url'], ENT_QUOTES | ENT_HTML5, 'UTF-8');
					}

					// Capture relay_source_id for future API calls (eliminates URL encoding issues)
					if (isset($info['source_id'])) {
						$info['info']['relay_source_id'] = $info['source_id'];
					}

					if (isset($info['info']['reviews'])) {
						$reviews_list = $info['info']['reviews'];
						unset($info['info']['reviews']);
						self::cache_single_posts_from_set($reviews_list, $info['info']);
					}


					SBR_Sources::update_or_insert($info['info']);
					$return['message'] = 'addedSource';
					$return['newAddedSource'] = $info['info'];
					SBR_Feed_Saver_Manager::update_api_limit($provider, 'delete');


					if (
						Util::sbr_is_pro()
						&& in_array($provider, $providers_bulk)
						&& !empty($data['apiKey'])
						&& $data['apiKey'] !== "null"
					) {
						$bulk_reviews = new \SmashBalloon\Reviews\Pro\Services\BulkUpdate\Bulk_Reviews_Update();
						$bulk_reviews->schedule_task([
							'source_account_id' => $info['info']['id'],
							'source_provider'	=> $provider
						]);
						if ($bulk_reviews->check_account_option($info['info']['id'])) {
							$return['bulkStarted']      = true;
						}
					}
				}
				$return['apiKeys']      = get_option('sbr_apikeys', []);
				$return['sourcesList']  = SBR_Sources::get_sources_list();
			}
		}

		$return['apiKeyLimits'] = get_option('sbr_apikeys_limit', []);
		$return['pluginNotices'] = Util::get_plugin_notices();
		$return['sourcesCount'] = SBR_Sources::get_sources_count();

		return $return;
	}

	public static function update_api_key()
	{
		if (! sbr_current_user_can('manage_reviews_feed_options') || ! check_ajax_referer('sbr-admin', 'nonce', false)) {
			wp_send_json_error([
				"error" => "Unauthorized Access",
				"message" => "You are not allowed to perform this action."
			]);
		}
		$return = [];
		if (isset($_POST['provider']) && isset($_POST['apiKey'])) {
			$provider = sanitize_text_field($_POST['provider']);
			$apiKey = sanitize_text_field($_POST['apiKey']);

			// External providers (airbnb, booking, aliexpress) don't require API keys
			// Keys are stored securely on the relay server
			$external_providers = ['airbnb', 'booking', 'aliexpress'];
			if (in_array($provider, $external_providers)) {
				$return = [
					'apiKeys' => get_option('sbr_apikeys', []),
					'apikey'  => 'not_required'
				];
			} elseif (!empty($_POST['removeApiKey']) && $_POST['removeApiKey'] === "true") {
				// Delete API Key from Plugin
				self::update_provider_apikey($provider, null);
				$return = [
					'apiKeys' => get_option('sbr_apikeys', []),
					'apikey'  => 'deleted'
				];
			} else {
				// Use existing logic for other providers
				$data = array(
					'provider' => $provider,
					'apiKey' => $apiKey
				);
				$return = self::process_source_apikey($data);
			}
		}
		$return['freeRetrieverData'] = Util::get_free_retriever_data();
		echo sbr_json_encode(
			$return
		);
		wp_die();
	}

	/**
	 * Summary of check_google_api_type
	 *
	 * @param mixed $provider
	 * @param mixed $info
	 *
	 * @return void
	 */
	public static function check_google_api_type($provider, $info)
	{
		if (
			$provider === 'google'
			&& !empty($info['info']['api_type'])
		) {
			self::update_provider_apikey('googleApiType', $info['info']['api_type']);
		}
	}

	/**
	* Add Or Update API Key
	* for a value
	*
	* @param string $provider
	* @param string $apikey
	*
	*
	* @since 1.0
	*/
	public static function update_provider_apikey($provider, $apikey)
	{
		$api_keys = get_option('sbr_apikeys', []);
		$old_google = $provider === 'google' && is_array($api_keys) ? ($api_keys['google'] ?? null) : null;
		if ($apikey !== null && $apikey !== 'null') {
			$api_keys = !is_array($api_keys) ? [] : $api_keys;
			$api_keys[$provider] = $apikey;
		}
		if (empty($apikey) && isset($api_keys[$provider])) {
			unset($api_keys[$provider]);
			if ($provider === 'google') {
				unset($api_keys['googleApiType']);
			}
		}

		update_option('sbr_apikeys', $api_keys);

		// SMASH-2888: when a Google key arrives, so a source imported after it sends no `since`.
		if ($provider === 'google') {
			\SmashBalloon\Reviews\Common\RemoteRequest::record_google_key($old_google, is_array($api_keys) ? ($api_keys['google'] ?? null) : null);
		}
	}
	/**
	 * Determines what table and sanitization should be used
	 * when handling feed setting data.
	 *
	 * TODO: Add settings that need something other than sanitize_text_field
	 *
	 * @param string $key
	 *
	 * @return array
	 *
	 * @since 1.0
	 */
	public static function get_data_type($key)
	{
		switch ($key) {
			case 'sources':
				$return = array(
					'table'        => 'feed_settings',
					'sanitization' => 'sanitize_text_field',
				);
				break;
			case 'feed_title':
				$return = array(
					'table'        => 'feeds',
					'sanitization' => 'sanitize_text_field',
				);
				break;
			case 'feed_name':
				$return = array(
					'table'        => 'feeds',
					'sanitization' => 'sanitize_text_field',
				);
				break;
			case 'status':
				$return = array(
					'table'        => 'feeds',
					'sanitization' => 'sanitize_text_field',
				);
				break;
			case 'author':
				$return = array(
					'table'        => 'feeds',
					'sanitization' => 'int',
				);
				break;
			default:
				$return = array(
					'table'        => 'feed_settings',
					'sanitization' => 'sanitize_text_field',
				);
				break;
		}

		return $return;
	}

	/**
	 * Check if boolean
	 * for a value
	 *
	 * @param int|string $value
	 *
	 * @return  boolean
	 *
	 * @since 1.0
	 */
	public static function is_boolean($value)
	{
		return ($value === 'true' || $value === 'false' || is_bool($value)) ? true : false;
	}

	/**
	 * Get Place or Page ID from URL
	 *
	 * @param string $place_url
	 *
	 * @return string
	 *
	 * @since 1.0
	*/
	public static function get_place_id($place_url)
	{
		$res = explode('/', $place_url);
		return end($res);
	}

	/**
	 * Read the source error code out of a relay `sources/*` response.
	 *
	 * Two shapes are in the wild: `info.error` as the code itself, and `info.error` as
	 * an object holding the code under `info.error.error` next to `info.errorId`. The
	 * object arrives with HTTP 200 and `success: true` at the envelope level, so the
	 * only signal is inside `info`.
	 *
	 * @param  mixed $info Decoded relay response.
	 * @return string|null  Error code, or null when the response has none.
	 */
	public static function get_source_error_code($info)
	{
		if (!is_array($info) || !isset($info['info']) || !is_array($info['info'])) {
			return null;
		}

		$error = isset($info['info']['error']) ? $info['info']['error'] : null;

		if (is_string($error) && $error !== '') {
			return $error;
		}

		if (is_array($error) && !empty($error['error']) && is_string($error['error'])) {
			return $error['error'];
		}

		// Deliberately no errorId fallback. An errorId is evidence of failure but not
		// evidence of WHICH failure, and the caller feeds this into the gate that
		// decides whether to store the submitted key — an opaque code is not equal to
		// 'invalidKey', so returning it here persisted bad keys as valid. Callers pair
		// this with get_source_error_id() to detect failure.
		return null;
	}

	/**
	 * The relay's opaque failure marker, when it sent one.
	 *
	 * Separate from get_source_error_code() on purpose: this says "something failed",
	 * that one says "this specific thing failed". Only the latter may inform whether a
	 * submitted API key is worth storing.
	 *
	 * @param  mixed $info Decoded relay response.
	 * @return string|null
	 */
	public static function get_source_error_id($info)
	{
		if (!is_array($info) || !isset($info['info']) || !is_array($info['info'])) {
			return null;
		}

		return !empty($info['info']['errorId']) && is_string($info['info']['errorId'])
			? $info['info']['errorId']
			: null;
	}

	/**
	 * Human-readable message for a source error, falling back to a generic line when
	 * the relay sends only a code.
	 *
	 * @param  mixed $info Decoded relay response.
	 * @return string
	 */
	public static function get_source_error_message($info)
	{
		$info  = is_array($info) ? $info : [];
		$nested = isset($info['info']) && is_array($info['info']) ? $info['info'] : [];
		$error = isset($nested['error']) ? $nested['error'] : null;

		if (is_array($error) && !empty($error['message']) && is_string($error['message'])) {
			return $error['message'];
		}

		if (!empty($info['message']) && is_string($info['message'])) {
			return $info['message'];
		}

		return __('Could not connect this source, please make sure you have provided the right info.', 'reviews-feed');
	}

	public static function get_place_id_tripadvisor($place_url)
	{
		// Trailing slashes are dropped like whitespace, so "2422991/" is the bare id (SMASH-2268).
		$place_url = rtrim(trim((string) $place_url), '/');

		// The TripAdvisor location id is the "-d<digits>" token, present in every
		// listing URL form: Attraction_Review / Hotel_Review / Restaurant_Review,
		// short or long, any TLD (.com/.ca/.co.uk), with or without a trailing
		// "-Reviews-...html". "g" is the geo id, "d" is the location id — only "d".
		// Match this FIRST so scheme-less pastes (e.g. "tripadvisor.com/...") still resolve to the id.
		// Any digit count: older listings carry short ids (SMASH-1706 measured `-d123`).
		if (preg_match('/-d(\d+)/i', $place_url, $matches)) {
			return $matches[1];
		}

		// No location token: the last path segment, for a bare id too ("2422991", "/2422991/").
		// sb-customizer #264 makes isResolvableTripAdvisorInput() accept the same (SMASH-2268).
		$broken_up = explode('/', $place_url);
		return end($broken_up);
	}

	/**
	 * Why a TripAdvisor add-source input cannot resolve to a location, or null if it can.
	 *
	 * Resolvable means get_place_id_tripadvisor() yields a numeric id: the `-d<digits>`
	 * token, a bare id, or a URL whose last segment is the id. Enforced here regardless of
	 * any client-side check, since an older customizer bundle sends the input unchecked.
	 *
	 * @param mixed $place_url Raw or esc_url_raw()'d input (a bare id arrives as `http://2422991`).
	 * @return string|null Translated reason, or null when the input is usable.
	 */
	public static function get_tripadvisor_input_error($place_url): ?string
	{
		$place_url = is_scalar($place_url) ? trim((string) $place_url) : '';

		if ($place_url === '') {
			// Same words as the customizer's empty-field notice (AddSourceModal.js), shared by every provider.
			return __('Enter a listing URL or ID first.', 'reviews-feed');
		}

		// Checked first: a member handle can itself contain "-d<digits>".
		// A Profile or legacy members-* path segment, in the path only; it may open a domain-less paste (SMASH-2268).
		if (preg_match('#^(?:[^?\#]*/)?(?:Profile|members(?:-[a-z]+)?)(?:[/?\#]|$)#i', $place_url) === 1) {
			return __('This TripAdvisor link is a member profile, not a business. Open the business on TripAdvisor and copy the URL of its own page.', 'reviews-feed');
		}

		// Judge what would actually be sent as place_id, not the input's shape.
		if (preg_match('/^\d+$/', self::get_place_id_tripadvisor($place_url)) === 1) {
			return null;
		}

		if (preg_match('/-g\d+/i', $place_url) === 1) {
			return __('This TripAdvisor link is a category page (a destination or a list of places), not a single listing. Open the individual business and copy the URL of its own page.', 'reviews-feed');
		}

		// The customizer's notice for this case, with its example link as plain text (AddSourceModal.js).
		return __('We could not find a TripAdvisor location ID in that. Paste the listing URL (it contains "-d" followed by numbers) or the numeric location ID. Example: https://www.tripadvisor.com/Attraction_Review-g123456-d1234567-Reviews-Business_Name.html', 'reviews-feed');
	}

	/**
	 * WordPress Org Theme/Plugin Source.
	 *
	 * Both callers can hand this a value that is not a string: the refresh path
	 * reads a stored `info['url']` that is absent on a source row whose info was
	 * never populated (RemoteRequest.php:190), and the key probe reads a
	 * `providerIdUrl` the Settings modal never sends. `null` reached `trim()` and
	 * `strpos()` and raised two PHP 8 deprecations per call.
	 *
	 * Return shape is unchanged, and an unusable url still yields an empty slug,
	 * so callers behave exactly as before — this removes the diagnostics, not a
	 * behaviour. `parse_url()` also returns null for a path-less url, which the
	 * old `explode()` passed straight in.
	 *
	 * @param mixed $place_url Listing URL, or anything a caller happened to have.
	 * @return array{type:string,slug:string}
	 */
	public static function get_place_id_wordpressorg($place_url)
	{
		$place_url = is_string($place_url) ? $place_url : '';
		$path      = parse_url(trim($place_url, '/'), PHP_URL_PATH);
		$broken_up = explode('/', is_string($path) ? $path : '');

		$slug = $broken_up[count($broken_up) - 1];
		$type = strpos($place_url, 'theme') !== false ? 'theme' : 'plugin';
		return [
			'type' => $type,
			'slug' => $slug
		];
	}


	public static function cast_boolean($value)
	{
		if ($value === 'true' || $value === true || $value === 'on') {
			return true;
		}
		return false;
	}

	/**
	 * Uses the appropriate sanitization function and returns the result
	 * for a value
	 *
	 * @param string $type
	 * @param int|string $value
	 *
	 * @return int|string
	 *
	 * @since 1.0
	 */
	public static function sanitize($type, $value)
	{
		switch ($type) {
			case 'int':
				$return = intval($value);
				break;
			case 'boolean':
				$return = self::cast_boolean($value);
				break;
			default:
				$return = sanitize_text_field($value);
				break;
		}

		return $return;
	}

	public static function import_feed($json)
	{
		$feed_json = json_decode($json, true);
		$return = ['success' => false];

		if (empty($feed_json['sourcesList'])) {
			$return['message'] = __('No feed source is included. Cannot upload feed.', 'reviews-feed');
			return $return;
		}

		$settings_data = $feed_json['settings'];

		$feed_saver = new SBR_Feed_Saver(false);
		$feed_saver->set_data($settings_data);

		if ($feed_saver->update_or_insert()) {
			$return = array(
				'success' => true,
				'message' => __('Feed settings imported successfully.', 'reviews-feed'),
				'feed_id' => $feed_saver->get_feed_id(),
			);
			return $return;
		} else {
			$return['message'] = __('Could not import feed. Please try again', 'reviews-feed');
		}
		return $return;
	}


	/**
	 * Clear All Feeds Caches
	 *
	 * @return int|string
	 *
	 * @since 1.0
	 */
	public static function clear_all_caches()
	{
		check_ajax_referer('sbr-admin', 'nonce');

		if (!sbr_current_user_can('manage_reviews_feed_options')) {
			wp_send_json_error();
		}

		self::clear_plugin_cache();

		// NOTE: relay source reconciliation was REMOVED in this release (SMASH-1585
		// follow-up). An empty keep-list made the relay "remove all", risking
		// deletion of every relay-side source for a paying customer on a routine
		// Clear All Caches. It was non-essential — the migration fix is the
		// bearer-aware register rebind, and per-source delete already syncs the relay.

		// Reset bulk update states to allow re-fetching of new reviews
		self::reset_bulk_update_states();

		// SMASH-1614: lift the relay's per-source weekly update cap for THIS
		// site's sources so the immediate refresh below can actually refetch.
		// Without this, Clear All Caches empties the local cache but the relay
		// refuses the refetch (once-per-week Pro limit), leaving the feed empty
		// for up to 7 days. The relay endpoint is bearer-scoped + non-destructive
		// (it only nulls last_fetched_at). Best-effort and filtered so support
		// can disable without a redeploy. Runs BEFORE the refresh so the cron
		// fetches that follow find the window already cleared.
		if (apply_filters('sbr_reset_relay_fetch_window_on_clear', true)) {
			self::reset_relay_fetch_window();
		}

		// Companion to the relay window reset above. The relay lifts the SERVER
		// weekly cap, but the plugin also keeps a LOCAL "already fetched" belt
		// (FreeRetriever::limit_review_api_call -> already_fetched / _week) that
		// still skips the keyless relay call for a Google/Yelp source that
		// already has cached reviews (the belt only applies to google/yelp;
		// other providers short-circuit earlier in check_api_call). Clear All
		// Caches keeps those rows (it only blanks the feed cache), so without
		// this the immediate refresh below would still skip keyless Google/Yelp
		// sources and the feed would never refetch. Set a short-lived flag the
		// belt honours so the refresh can refetch during a brief window. The
		// flag is TTL-bounded, NOT consumed per call; the relay's weekly window
		// re-closes per source after the first fetch, which bounds the cost.
		// Non-destructive: existing reviews stay until the refetch succeeds.
		// Set AFTER clear_plugin_cache() (which purges `_transient_sbr_%`) and
		// the flag uses the `sbreviews_` prefix so it is not swept by that purge.
		// Note: a no-op for genuine free users — the relay still 429s them and
		// doesn't reset the free fetched_count; it only helps Pro/keyed flows.
		if (apply_filters('sbr_force_keyless_refetch_on_clear', true)) {
			set_transient(
				\SmashBalloon\Reviews\Common\Utils\FreeRetriever::FORCE_REFETCH_FLAG,
				1,
				5 * MINUTE_IN_SECONDS
			);
		}

		// Trigger an immediate cache refresh so users don't have to wait for
		// either the hourly cron or the next frontend visit. Two steps:
		//  1. Backdate `last_updated` on the rows we just emptied so the cron
		//     query (`last_updated < now - update_interval()` in FeedCacheUpdateService) picks
		//     them up — clear_plugin_cache only nulls cache_value.
		//  2. Enqueue an immediate single event + spawn_cron loopback so the
		//     refresh runs within ~1-2s, non-blocking for this AJAX response.
		// Gated by a filter so support can disable via mu-plugin if a customer
		// hits a runaway-fetch / quota incident without needing a redeploy.
		if (apply_filters('sbr_enable_immediate_refresh_on_clear', true)) {
			self::trigger_immediate_refresh();
		}

		echo wp_json_encode([
			'success' => true
		]);

		wp_die();
	}

	/**
	 * Ask the relay to clear the per-source weekly fetch window for this site,
	 * so a user-initiated Clear All Caches can refetch immediately instead of
	 * waiting up to 7 days for the Pro weekly update cap (SMASH-1614).
	 *
	 * Best-effort: a relay hiccup must never block Clear All Caches, so every
	 * failure is swallowed — the hourly cron still catches up later. The relay
	 * side is bearer-scoped and only nulls `last_fetched_at` (non-destructive).
	 *
	 * Note: like every authenticated relay call, this routes through
	 * SBRelay::call() → check_token_validity(), so on a migrated/cloned site
	 * (url_mismatch → invalidToken) it can trigger the existing silent
	 * re-registration recovery. That's benign/self-healing (the destructive
	 * relay reconciliation was removed in SMASH-1585), not new behavior unique
	 * to this path — but worth knowing it isn't strictly side-effect-free.
	 *
	 * @since 2.6.5
	 */
	private static function reset_relay_fetch_window(): void
	{
		try {
			$relay = new SBRelay(new SettingsManagerService());
			// SBRelay::call() returns a decoded array (it never throws on an
			// error body — those are already logged via SBR_Error_Handler), so
			// this catch only fires on an unexpected throw (e.g. construction).
			$relay->call('source/reset-fetch-window', [], 'POST', true);
		} catch (\Throwable $e) {
			// Best-effort: never block Clear All Caches. Log so a silently
			// failing cap-lift (feed stays empty up to 7 days) is diagnosable.
			error_log('SBR: reset_relay_fetch_window failed — ' . $e->getMessage());
		}
	}

	/**
	 * Trigger an immediate cron-driven refresh of just-cleared feed caches.
	 *
	 * Scoped to the admin AJAX path (NOT inside clear_plugin_cache) so the
	 * 4 bulk-update finalizers that also call clear_plugin_cache stay
	 * unchanged — they immediately rewrite their own rows and would only
	 * waste a cron tick if backdated here.
	 *
	 * @since 2.5.6
	 */
	private static function trigger_immediate_refresh(): void
	{
		global $wpdb;

		// Backdate `last_updated` so the cron query picks the cleared rows up.
		// This is idempotent — repeated clicks just re-write the same epoch
		// sentinel. Safe to do even when the cron-trigger guard below skips
		// the schedule + spawn_cron — the hourly cron will catch up.
		$cache_table = $wpdb->prefix . 'sbr_feed_caches';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query(
			"UPDATE $cache_table
			 SET last_updated = '1970-01-01 00:00:00'
			 WHERE cache_key NOT IN ('posts_backup', 'header_backup')"
		);

		// Application-level dedup: if a refresh was already triggered within
		// the last 60s, skip scheduling a second cron + spawn_cron loopback.
		// WP's wp_schedule_single_event dedup window is 10 minutes, but the
		// loopback removes the event from the queue as soon as cron PHP starts
		// (before upstream completes), so a 2nd click ~1s later could schedule
		// a fresh event and double-fetch. This transient locks at our layer.
		$trigger_guard = 'sbreviews_immediate_refresh_in_progress';
		if (false !== get_transient($trigger_guard)) {
			return;
		}
		set_transient($trigger_guard, 1, 60);

		if (function_exists('wp_schedule_single_event')) {
			wp_schedule_single_event(time(), \SmashBalloon\Reviews\Common\Services\FeedCacheUpdateService::CRON_JOB_NAME);
		}

		if (function_exists('spawn_cron')) {
			spawn_cron();
		}
	}

	/**
	 * Reset bulk update states for all providers
	 *
	 * This triggers a full resync of reviews from all sources:
	 * - Google + Yelp: Drop the per-source bulk-history option so the
	 *   "Unable to retrieve reviews history" warning clears, and reschedule
	 *   bulk-history for any source whose provider has an API key configured
	 * - External providers (Airbnb, Booking, AliExpress): Re-fetch from relay API
	 * - WooCommerce: Resync from wp_comments table
	 *
	 * WooCommerce is included to provide users a "nuclear option" for full refresh.
	 * For ongoing changes, event-driven hooks handle individual review updates.
	 *
	 * @see documentation/WOOCOMMERCE_EVENT_DRIVEN_CACHE_ARCHITECTURE.md
	 *
	 * @since 2.3.0
	 */
	private static function reset_bulk_update_states(): void
	{
		// Google + Yelp: drop the per-source bulk-history state so the source
		// list warning clears, then reschedule bulk-history for any provider
		// with an API key configured. Same gating as BulkHistoryRoutine — keyless
		// customers stay keyless, but they no longer see a permanent warning
		// rooted in a stale option (regression-pin: pre-fix Bulk_Reviews_Update
		// could leave entries at {retry: true, is_done: false} indefinitely with
		// no UI path to clear them).
		if (Util::sbr_is_pro() && class_exists(Bulk_Reviews_Update::class)) {
			delete_option('sbr_bulk_sources');
			// Clear any in-flight bulk-cron events before rescheduling so a
			// repeated "Clear All Caches" click doesn't enqueue a backlog.
			// schedule_task uses wp_schedule_single_event which dedupes within
			// 10 minutes for identical args, but Clear All Caches is on a manual
			// click cadence — defensive cleanup is the safer contract.
			if (function_exists('wp_clear_scheduled_hook')) {
				wp_clear_scheduled_hook('sbr_reviews_bulk_cron');
			}
			Bulk_Reviews_Update::schedule_needed_sources_history();
		}

		// External providers (Airbnb, Booking, AliExpress): Reset and schedule background fetch
		if (Util::sbr_is_pro() && class_exists(Bulk_External_Reviews_Update::class)) {
			Bulk_External_Reviews_Update::reset_all_sources(true);
		}

		// WooCommerce: Resync all reviews from wp_comments table
		// This provides users a way to force a full refresh if needed
		if (Util::sbr_is_pro() && class_exists(Bulk_WooCommerce_Reviews_Update::class)) {
			Bulk_WooCommerce_Reviews_Update::reset_all_sources(true);
		}
	}

	/**
	 * Clear All Plugin Caches
	 *
	 * @return void
	 *
	 * @since 1.0
	 */
	public static function clear_plugin_cache()
	{
		global $wpdb;

		$cache_table_name = $wpdb->prefix . 'sbr_feed_caches';

		$sql = "
		UPDATE $cache_table_name
		SET cache_value = ''
		WHERE cache_key NOT IN ('posts_backup', 'header_backup');";
		$wpdb->query($sql);

		$posts_table_name = $wpdb->prefix . 'sbr_reviews_posts';

		$sql_posts = "
		UPDATE $posts_table_name
		SET images_done = 0";
		$wpdb->query($sql_posts);

		$table_name = $wpdb->prefix . "options";
		$wpdb->query("
			DELETE
			FROM $table_name
			WHERE `option_name` LIKE ('%\_transient\_sbr\_%')
			");
		$wpdb->query("
			DELETE
			FROM $table_name
			WHERE `option_name` LIKE ('%\_transient\_sbr\_ej\_%')
			");
		$wpdb->query("
			DELETE
			FROM $table_name
			WHERE `option_name` LIKE ('%\_transient\_sbr\_tle\_%')
			");
		$wpdb->query("
			DELETE
			FROM $table_name
			WHERE `option_name` LIKE ('%\_transient\_sbr\_album\_%')
			");
		$wpdb->query("
			DELETE
			FROM $table_name
			WHERE `option_name` LIKE ('%\_transient\_timeout\_sbr\_%')
			");

		// SMASH-2663: the sweep above misses a persistent object cache; a new generation does not.
		RelayResponseCache::flush();

		self::flush_third_party_caches();
	}

	/**
	 * Empty only the caches a source's new reviews can appear in: every feed whose settings name the source (the same
	 * match "Used in" counts with) and its badge aggregate, plus the source-set badge and Review Alerts caches, which are
	 * keyed by a hash of their sources.
	 * A bulk-history page used to call clear_plugin_cache(), so every feed on the site refetched all of its sources on
	 * its next view (SMASH-2901). An unusable id falls back to the full clear.
	 *
	 * @param mixed $provider   Source provider (google, yelp, ...).
	 * @param mixed $account_id Source account id (place id).
	 * @return void
	 */
	public static function clear_caches_for_source($provider, $account_id)
	{
		if (! is_scalar($provider) || ! is_scalar($account_id) || (string) $account_id === '') {
			self::clear_plugin_cache();
			return;
		}

		global $wpdb;
		$feeds_table = $wpdb->prefix . SBR_FEEDS_TABLE;
		$cache_table = $wpdb->prefix . FeedCache::CACHES_TABLE_NAME;

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names are the plugin's own constants
		$feed_ids = $wpdb->get_col(
			$wpdb->prepare("SELECT id FROM $feeds_table WHERE settings LIKE %s", '%' . $wpdb->esc_like((string) $account_id) . '%')
		);
		$cache_ids = $wpdb->get_col("SELECT DISTINCT feed_id FROM $cache_table");
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		$wanted  = array_flip(array_map('intval', is_array($feed_ids) ? $feed_ids : array()));
		$targets = array();
		foreach (is_array($cache_ids) ? $cache_ids : array() as $cache_id) {
			$cache_id = (string) $cache_id;
			// `5`, `5_fr` and `5_CUSTOMIZER` are feed 5; anything else (sbr_badge_*, review_alert_*) can hold any source.
			if (preg_match('/^(\d+)/', $cache_id, $match) !== 1 || isset($wanted[ (int) $match[1] ])) {
				$targets[] = $cache_id;
			}
		}

		if ($targets !== array()) {
			$placeholders = implode(', ', array_fill(0, count($targets), '%s'));
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- table name is the plugin's own constant; placeholders are built from count()
			$wpdb->query(
				$wpdb->prepare(
					"UPDATE $cache_table SET cache_value = '' WHERE cache_key NOT IN ('posts_backup', 'header_backup') AND feed_id IN ($placeholders)",
					$targets
				)
			);
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
			// FeedCache reads the object cache first (FeedCache::query_feed_caches()).
			foreach ($targets as $cache_id) {
				wp_cache_delete(FeedCache::CACHE_KEY . $cache_id . '_');
			}
		}

		// A badge's rating and count live in their own transient, salted by a per-feed version.
		foreach (array_keys($wanted) as $feed_id) {
			SBR_Badge_Renderer::clear_cache($feed_id);
		}

		RelayResponseCache::forget_source($provider, $account_id);
		self::flush_third_party_caches();
	}

	/**
	 * Purge known 3rd-party page-cache plugins (WP Rocket, W3TC, LiteSpeed, etc).
	 *
	 * Called twice per Clear-All-Caches cycle:
	 *  1. Inside clear_plugin_cache() — clears stale HTML right after the feed
	 *     cache is emptied.
	 *  2. After the async cron refresh completes (via `sbr_after_cron_refresh`
	 *     handler in register()) — re-flushes so page caches that rebaked the
	 *     empty-feed render during the 5-30s warm-up window are evicted and
	 *     the next visitor gets a fresh render off the now-warm feed cache.
	 *
	 * @since 2.5.6
	 */
	public static function flush_third_party_caches(): void
	{
		// Clear cache of major caching plugins.
		if (isset($GLOBALS['wp_fastest_cache']) && method_exists($GLOBALS['wp_fastest_cache'], 'deleteCache')) {
			$GLOBALS['wp_fastest_cache']->deleteCache();
		}
		// WP Super Cache.
		if (function_exists('wp_cache_clear_cache')) {
			wp_cache_clear_cache();
		}
		// W3 Total Cache.
		if (function_exists('w3tc_flush_all')) {
			w3tc_flush_all();
		}
		if (function_exists('sg_cachepress_purge_cache')) {
			sg_cachepress_purge_cache();
		}

		if (class_exists('W3_Plugin_TotalCacheAdmin')) {
			$plugin_totalcacheadmin = & w3_instance('W3_Plugin_TotalCacheAdmin');
			$plugin_totalcacheadmin->flush_all();
		}
		if (function_exists('rocket_clean_domain')) {
			rocket_clean_domain();
		}

		if (has_action('litespeed_purge_all')) {
			do_action('litespeed_purge_all');
		}
	}

	public static function sanitize_settings($raw_settings)
	{
		$sanitized_values = array();
		foreach ($raw_settings as $key => $value) {
			if (is_bool($value)) {
				// already a safe value
				$sanitized_values[$key] = $value;
			} elseif (is_int($value)) {
				// already a safe value
				$sanitized_values[$key] = $value;
			} elseif (is_array($value)) {
				if (empty($value)) {
					$sanitized_values[$key] = array();
				} else {
					foreach ($value as $key2 => $item) {
						if (is_bool($item)) {
							// already a safe value
							$sanitized_values[$key][$key2] = $item;
						} elseif (is_int($item)) {
							// already a safe value
							$sanitized_values[$key][$key2] = $item;
						} else {
							$sanitized_values[$key][$key2] = sanitize_text_field($item);
						}
					}
				}
			} else {
				$sanitized_values[$key] = sanitize_text_field($value);
			}
		}

		return $sanitized_values;
	}


	/**
	 * Get a list of feeds with a limit and offset like a page
	 *
	 * @since 1.1
	 */
	public static function get_feed_list_page()
	{
		check_ajax_referer('sbr-admin', 'nonce');

		if (!sbr_current_user_can('manage_reviews_feed_options')) {
			wp_send_json_error();
		}

		$args = array(
			'page' => isset($_POST['page']) ? (int) sanitize_text_field(wp_unslash($_POST['page'])) : 1
		);

		// Add search parameter if provided
		if (!empty($_POST['search'])) {
			$args['search'] = sanitize_text_field(wp_unslash($_POST['search']));
		}

		$feeds_data = DB::get_feeds_list($args);
		$total_count = DB::feeds_list_count($args);
		$per_page = DB::RESULTS_PER_PAGE;

		echo wp_json_encode([
			'feeds' => $feeds_data,
			'total' => $total_count,
			'page' => $args['page'],
			'perPage' => $per_page,
			'totalPages' => ceil($total_count / $per_page)
		]);
		wp_die();
	}

	 /**
	 * Cache Single Posts form Posts List
	 *
	 * @since 1..1
	 */
	public static function cache_single_posts_from_set($posts, $provider, $lang = null)
	{
		$settings = wp_parse_args(get_option('sbr_settings', []), sbr_plugin_settings_defaults());
		// Tag cached reviews with the SAME mapped language the on-demand path uses
		// (Feed::get_db_lang -> apiCallLanguage), not the raw 'localization'. On a
		// WPML auto site the raw value is the sentinel 'wpml'; tagging bulk-fetched
		// reviews 'wpml' while the on-demand page tags 'es-419' split them across
		// two lang-keyed rows (SinglePostCache dedup keys on lang) (SMASH-1631).
		//
		// When the caller already knows the exact language it fetched in (the
		// per-language bulk-history loop, SMASH-1631), it passes $lang so every
		// batch is tagged with its own language — re-resolving here would mis-tag
		// every batch as the cron's default language.
		$lang = ($lang !== null) ? $lang : Util::get_api_call_language($settings);
		$providers_no_media = sbr_get_no_media_providers();
		$providers_lang = sbr_get_lang_providers();


		foreach ($posts as $single_review) {
			self::cache_single_review(
				$single_review,
				$provider,
				$lang,
				$providers_no_media,
				$providers_lang
			);
		}
	}


	public static function cache_single_review(
		$single_review,
		$provider,
		$lang,
		$providers_no_media,
		$providers_lang
	) {
		// Malformed upstream payloads can hand us a scalar instead of a review
		// array; the `$single_review['source'] = $provider` write below would
		// fatal on a string offset (SMASH-1578). Bail out on non-array input.
		if (! is_array($single_review)) {
			return;
		}
		// Decode HTML entities in review text and reviewer name (fixes Danish characters, emojis, etc.)
		//
		// Do NOT narrow the body with wp_kses() here. It was tried (SMASH-1795) and removed:
		// this is a WRITE path, so anything kses drops is gone from the database for good,
		// and kses deletes from a `<` to the next `>` when what sits between them is not an
		// allowed tag. Measured on real WordPress with the br/em/strong list, after the
		// decode above:
		//
		//   "Great value 5 &lt; 10 and 20 &gt; 15" -> stored "Great value 5  15"
		//   "Price &lt; $10 &gt; shipping"          -> stored "Price  shipping"
		//   "Loved it &lt;b&gt;so much&lt;/b&gt;"    -> stored "Loved it so much"
		//
		// The first two are ordinary customer prose about price, and the deletion happened
		// on every keyed/bulk fetch.
		//
		// Be precise about what this buys, because it is narrower than it looks:
		// sbr_kses_review_text() deletes "5 < 10 and 20 > 15" at render exactly the same
		// way, so what the visitor SEES is unchanged. What changes is that the database
		// keeps the customer's actual words, so the display side stays fixable. Filtering
		// on read is reversible; filtering on write is not.
		//
		// Nothing is lost defensively either. The render allowlist is the layer that
		// protects, and it is deliberately the layer that also covers rows already stored
		// plus the writers that never reach this function (Woo/EDD comment_content, the
		// bulk updaters, the review form). Full sink list for the stored body, so the next
		// audit does not have to rebuild it:
		//   - feed templates + shortcode atts — sbr_kses_review_text() (5 sites)
		//   - Review Alerts frontend — inline config via wp_json_encode() with
		//     JSON_HEX_TAG, consumed by textContent/escapeHTML() in sbr-review-alerts.js
		//   - Review Alerts BUILDER PREVIEW — SBR_Review_Alert_Service::get_preview_reviews()
		//     (:1347) returns the body unfiltered over ajax_preview_reviews, and it is the
		//     one sink with neither the allowlist nor JSON_HEX_TAG. Safe because the
		//     consumer is React: customizer ReviewAlertPreview.js:733 and :844 interpolate
		//     it as a JSX text child, which React escapes. The only
		//     dangerouslySetInnerHTML in that component (:311-312) takes the static
		//     PROS_ICON/CONS_ICON constants, not review data. Verified in the customizer
		//     source; if that ever becomes dangerouslySetInnerHTML, this sink needs the
		//     allowlist before anything else changes.
		//   - JSON-LD — SBR_Schema_Service, escaped per path (JSON_HEX_TAG /
		//     escape_markup_for_aioseo()).
		if (isset($single_review['text'])) {
			$single_review['text'] = html_entity_decode($single_review['text'], ENT_QUOTES | ENT_HTML5, 'UTF-8');
		}
		if (isset($single_review['reviewer']['name'])) {
			$single_review['reviewer']['name'] = html_entity_decode($single_review['reviewer']['name'], ENT_QUOTES | ENT_HTML5, 'UTF-8');
		}

		$single_review['source'] = $provider;
		$single_post_cache = Util::sbr_is_pro() ?
							new \SmashBalloon\Reviews\Pro\SinglePostCache($single_review, new \SmashBalloon\Reviews\Pro\MediaFinder($single_review['source'])) :
							new \SmashBalloon\Reviews\Common\SinglePostCache($single_review);

		$single_post_cache->set_provider_id($provider['id']);

		if (in_array($provider['provider'], $providers_lang, true)) {
			$single_post_cache->set_lang($lang);
		}

		if (
			Util::sbr_is_pro()
			&& method_exists($single_post_cache, 'check_api_media')
		) {
			$single_post_cache->check_api_media();
		}

		if (! $single_post_cache->db_record_exists()) {
			$single_post_cache->resize_avatar(150);
			if (in_array($provider['provider'], $providers_no_media, true)) {
				$single_post_cache->set_storage_data('images_done', 1);
			}
			$single_post_cache->store();
		} else {
			$single_post_cache->update_single();
		}
	}


	/**
	 * Create Or Update Collection Review
	 *
	 * @since 1.3
	 */
	public static function create_new_collection()
	{
		check_ajax_referer('sbr-admin', 'nonce');

		if (!sbr_current_user_can('manage_reviews_feed_options')) {
			wp_send_json_error();
		}

		if (isset($_POST['collection_name']) && !empty($_POST['collection_name'])) {
			$id = 'collection-' . time() . wp_rand();
			$collection_name = sanitize_text_field($_POST['collection_name']);
			$collection_info = [
				'id'    => $id,
				'account_id'    => $id,
				'name'          => $collection_name,
				'provider'      => 'collection',
				'rating'        =>  0,
				'total_rating'  => 0,
			];
			SBR_Sources::update_or_insert($collection_info);
			$collection_info['info'] = $collection_info;
			echo sbr_json_encode(
				[
					'newCollection' => $collection_info,
					'sourcesCount' => SBR_Sources::get_sources_count(),
					'sourcesList'   => SBR_Sources::get_sources_list()
				]
			);
		}

		wp_die();
	}

	/**
	 * Create Or Update Collection Review
	 *
	 * @since 1.3
	 */
	public static function create_update_collection_review()
	{
		check_ajax_referer('sbr-admin', 'nonce');
		if (!sbr_current_user_can('manage_reviews_feed_options')) {
			wp_send_json_error();
		}

		$review = json_decode(stripslashes($_POST['reviewContent']), true);

		if (!isset($review['provider_id']) || empty($review['provider_id'])) {
			wp_send_json_error(
				[
					"message" => __("Please make sure the collection exists", "reviews-feed")
				]
			);
		}
		$is_duplicate 	= isset($_POST['is_duplicate']) && $_POST['is_duplicate'];
		$is_new 		= (isset($review['new']) && $review['new'] === true) || $is_duplicate;
		$provider_id = sanitize_text_field($review['provider_id']);
		$page_number = absint($_POST['page_number']);
		$review_id 	= $is_new ? $provider_id . time() . wp_rand() : sanitize_text_field($review['review_id']);
		$time = isset($review['time']) ? sanitize_text_field($review['time']) : '';
		$sanitized_review = [
			'time' 			=> empty($time) ? time() : (($is_new && !$is_duplicate) || !is_numeric($time) ? strtotime($time) : $time),
			'rating' 		=> absint($review['rating']),
			'provider_id' 	=> $provider_id,
			'review_id'		=> $review_id,
			'text' 			=> sanitize_text_field($review['text']),
			'title' 		=> sanitize_text_field($review['title']),
			'reviewer'		=> [
				'name' 			=> sanitize_text_field($review['reviewer']['first_name']) . ' ' . sanitize_text_field($review['reviewer']['last_name']),
				'first_name' 	=> sanitize_text_field($review['reviewer']['first_name']),
				'last_name' 	=> sanitize_text_field($review['reviewer']['last_name']),
				'avatar' 		=> sanitize_text_field($review['reviewer']['avatar'])
			],
			'provider'		=> [
				'name' 	=> sanitize_text_field($review['provider']['name'])
			],
			'source'		=> [
				'id' 	=> $provider_id,
				'url' 	=> sanitize_text_field($review['source']['url'])
			]
		];

		if (isset($review['media']) && is_array($review['media'])) {
			$sanitized_review['media'] = self::sanitize_review_media($review['media']);
		}
		//JSON Data
		$sanitized_review['json_data'] = $sanitized_review;
		$single_post_cache = new \SmashBalloon\Reviews\Pro\SinglePostCache($sanitized_review, new \SmashBalloon\Reviews\Pro\MediaFinder($sanitized_review['source']));
		$single_post_cache->set_provider_id($provider_id);


		if ($is_new) {
			$single_post_cache->store();
		} else {
			$single_post_cache->update_single();
		}

		if (isset($sanitized_review['media']) && Util::should_store_local_images()) {
			$aggregator = new PostAggregator();
			$single_post_cache->resize_images(array(640, 150));
			$single_post_data = $single_post_cache->get_post_data();
			$single_post_storage_data = $single_post_cache->get_storage_data();
			$single_post_data = $aggregator->add_local_image_urls($single_post_data, $single_post_storage_data);
			$single_post_cache->update(
				[
					array('images_done', 1, '%d'),
					array('json_data', wp_json_encode($single_post_data), '%s')
				]
			);
		}



		SBR_Sources::update_collection_ratings($provider_id);
		echo sbr_json_encode(
			[
				'postsList'   => PostAggregator::get_source_posts_list($provider_id, $page_number)
			]
		);

		wp_die();
	}

	/**
	 * Update Collection Name
	 *
	 * @since 1.3
	 */
	public static function update_collection_name()
	{
		check_ajax_referer('sbr-admin', 'nonce');
		if (!sbr_current_user_can('manage_reviews_feed_options')) {
			wp_send_json_error();
		}

		if (
				isset($_POST['id'], $_POST['collection_name'], $_POST['provider_id'], $_POST['provider'])
				&& !empty($_POST['collection_name'])
				&& !empty($_POST['provider_id'])
				&& !empty($_POST['provider'])
				&& !empty($_POST['id'])
		) {
			$id = sanitize_text_field($_POST['id']);
			$provider = sanitize_text_field($_POST['provider']);
			$provider_id = sanitize_text_field($_POST['provider_id']);
			$collection_name = sanitize_text_field($_POST['collection_name']);

			$collection_info_search = [
				'id'    		=> $provider_id,
				'provider' 		=> $provider
			];
			$db = new DB();
			$results = $db->get_single_source($collection_info_search);
			if (sizeof($results) === 0) {
				wp_send_json_error(
					[
						"message" => __("Please make sure the collection exists", "reviews-feed")
					]
				);
			}
			$collection_db = $results[0];
			$collection_db['name'] = $collection_name;
			/** @phpstan-ignore-next-line info key exists in database results */
			unset($collection_db['info']);
			$collection_db['last_updated'] = date('Y-m-d H:i:s');
			$collection_db['id'] = $provider_id;
			$collection_db['info'] = wp_json_encode($collection_db);
			SBR_Sources::update($collection_db);

			echo sbr_json_encode(
				[
					'newCollectionData' => $collection_db,
					'sourcesCount' => SBR_Sources::get_sources_count(),
					'sourcesList'   => SBR_Sources::get_sources_list()
				]
			);
		}
		wp_die();
	}


	/**
	 * Update Source Provider Posts List
	 *
	 * @since 1.4
	 */
	public static function get_source_posts()
	{
		check_ajax_referer('sbr-admin', 'nonce');
		if (!sbr_current_user_can('manage_reviews_feed_options')) {
			wp_send_json_error();
		}

		if (
			isset($_POST['provider_id'], $_POST['provider'], $_POST['page_number'])
			&& !empty($_POST['provider_id'])
			&& !empty($_POST['provider'])
			&& !empty($_POST['page_number'])
		) {
			$provider = sanitize_text_field($_POST['provider']);
			$provider_id = sanitize_text_field($_POST['provider_id']);
			$page_number = absint($_POST['page_number']);
			echo sbr_json_encode(
				[
					'postsList'   => PostAggregator::get_source_posts_list($provider_id, $page_number)
				]
			);
		}
		wp_die();
	}


	/**
	 * Delete Review from a Collection
	 *
	 * @since 1.4
	 */
	public static function delete_review_from_collection()
	{
		check_ajax_referer('sbr-admin', 'nonce');
		if (!sbr_current_user_can('manage_reviews_feed_options')) {
			wp_send_json_error();
		}
		if (
			isset($_POST['review_id'], $_POST['provider_id'], $_POST['provider'], $_POST['page_number'])
			&& !empty($_POST['review_id'])
			&& !empty($_POST['provider_id'])
			&& !empty($_POST['provider'])
			&& !empty($_POST['page_number'])
		) {
			$provider = sanitize_text_field($_POST['provider']);
			$review_id = sanitize_text_field($_POST['review_id']);
			$provider_id = sanitize_text_field($_POST['provider_id']);
			$page_number = absint($_POST['page_number']);

			PostAggregator::delete_review($provider_id, $review_id, $provider);
			SBR_Sources::update_collection_ratings($provider_id);

			echo sbr_json_encode(
				[
					'postsList'   => PostAggregator::get_source_posts_list($provider_id, $page_number)
				]
			);
		}
		wp_die();
	}

	/**
	 * Add Multiple Selected Reviews to a Collection
	 *
	 * @since 1.4
	 */
	public static function add_multiple_reviews_collection()
	{
		check_ajax_referer('sbr-admin', 'nonce');
		if (!sbr_current_user_can('manage_reviews_feed_options')) {
			wp_send_json_error();
		}
		if (
			isset($_POST['provider_id'], $_POST['selected_reviews'])
			&& !empty($_POST['provider_id'])
			&& !empty($_POST['selected_reviews'])
		) {
			$provider_id = sanitize_text_field($_POST['provider_id']);
			$selected_reviews = json_decode(stripslashes($_POST['selected_reviews']));
			PostAggregator::insert_multiple_reviews($provider_id, $selected_reviews);

			echo sbr_json_encode(
				[
					'postsList'   => PostAggregator::get_source_posts_list($provider_id, 1)
				]
			);
			wp_die();
		}
	}

	/**
	 * Advanced Reviews Search
	 *
	 * @since 1.4
	 */
	public static function advanced_search_reviews()
	{
		check_ajax_referer('sbr-admin', 'nonce');
		if (!sbr_current_user_can('manage_reviews_feed_options')) {
			wp_send_json_error();
		}
		if (
			isset($_POST['provider_id'], $_POST['search_text'])
			&& !empty($_POST['provider_id'])
			&& !empty($_POST['search_text'])
		) {
			$provider_id = sanitize_text_field($_POST['provider_id']);
			$search_text = sanitize_text_field($_POST['search_text']);

			echo sbr_json_encode(
				[
					'postsList'   => PostAggregator::search_source_posts_list($provider_id, $search_text)
				]
			);
			wp_die();
		}
	}


	/**
	 * Duplicate Collection
	 *
	 * @since 1.4
	 */
	public static function duplicate_collection()
	{
		check_ajax_referer('sbr-admin', 'nonce');
		if (!sbr_current_user_can('manage_reviews_feed_options')) {
			wp_send_json_error();
		}
		if (!empty($_POST['collection_id'])) {
			$collection_id = sanitize_text_field($_POST['collection_id']);

			$db = new DB();
			$args = [
				'id' => $collection_id,
				'provider' => 'collection'
			];
			$results = $db->get_single_source($args);
			if (!isset($results[0])) {
				wp_send_json_error(
					[
						'message' => __('Cannot duplicate Collection, something went wrong!', 'reviews-feed')
					]
				);
			}
			$collection = $results[0];
			$collection_info = json_decode($collection['info'], true);


			$id = 'collection-' . time() . wp_rand();
			$collection_insert = [
				'id'   			=> $id,
				'account_id'    => $id,
				'name'          => $collection['name'] . ' (copy)',
				'provider'      => 'collection',
				'rating'        => $collection_info['rating'],
				'total_rating'  => $collection_info['total_rating']
			];


			SBR_Sources::update_or_insert($collection_insert);

			$collection_reviews = PostAggregator::get_source_all_posts($collection_id);
			$encryption         = new Data_Encryption();
			$skipped_count      = 0;

			foreach ($collection_reviews as $s_review) {
				// SMASH-2480: Facebook rows are stored encrypted (SinglePostCache::should_encrypt()); undecrypted,
				// decode_review_json() returned null and the copy dropped every Facebook review.
				if (($s_review['provider'] ?? '') === 'facebook' && isset($s_review['json_data']) && is_string($s_review['json_data'])) {
					$s_review['json_data'] = $encryption->maybe_decrypt($s_review['json_data']);
				}
				// SMASH-2028: this reads the same table as SMASH-2024, so the same
				// non-review row arrives here. normalize_review_shape() returns a
				// non-array untouched, so it reached the reads below as a scalar —
				// "Cannot access offset of type string on string" on PHP 8. Skip
				// the row instead of copying it.
				$review_json = Util::decode_review_json($s_review['json_data'] ?? null);
				if ($review_json === null) {
					// SMASH-2487: counted, so the response can say the copy is short.
					++$skipped_count;
					continue;
				}
				// SMASH-1587: old json_data may store 'provider' as a scalar slug;
				// the $review_json['provider']['name'] read below fatals on PHP 8 without this.
				$review_json = Util::normalize_review_shape($review_json);
				$review_id 	= $id . time() . wp_rand();

				$sanitized_review = [
					'time' 			=> absint($review_json['time']),
					// SMASH-2480: json_data keeps Facebook's 'positive'/'negative'; absint() made them 0.
					'rating' 		=> absint(Util::facebook_collection_rating(['rating' => $review_json['rating'] ?? 0])),
					'provider_id' 	=> $id,
					'review_id'		=> $review_id,
					'text' 			=> sanitize_text_field($review_json['text']),
					'title' 		=> sanitize_text_field($review_json['title']),
					'reviewer'		=> [
						'name' 			=> sanitize_text_field($review_json['reviewer']['name']),
						'first_name' 	=> isset($review_json['reviewer']['first_name']) ? sanitize_text_field($review_json['reviewer']['first_name']) : '',
						'last_name' 	=> isset($review_json['reviewer']['last_name']) ? sanitize_text_field($review_json['reviewer']['last_name']) : '',
						'avatar' 		=> sanitize_text_field($review_json['reviewer']['avatar'])
					],
					'provider'		=> [
						'name' 	=> sanitize_text_field($review_json['provider']['name'])
					],
					'source'		=> [
						'id' 	=> $id,
						'url' 	=> sanitize_text_field($review_json['source']['url'])
					]
				];

				// SMASH-1033 — was `isset($review['media'])`, but this scope only
				// defines $review_json (:2299), so the guard never passed and media
				// was dropped on every collection duplication.
				if (isset($review_json['media']) && is_array($review_json['media'])) {
					$sanitized_review['media'] = self::sanitize_review_media($review_json['media']);
				}
				//JSON Data
				$sanitized_review['json_data'] = $sanitized_review;
				$single_post_cache = new \SmashBalloon\Reviews\Pro\SinglePostCache($sanitized_review, new \SmashBalloon\Reviews\Pro\MediaFinder($sanitized_review['source']));
				$single_post_cache->set_provider_id($id);
				// Stored with images_done = 0: the feed's batched sbr_check_media pass resizes them
				// (Pro\Feed::find_and_resize_media(), 150 rows a call), not this one request.
				// SMASH-2487: a row that decodes but fails to insert is left out of the copy too.
				if (false === $single_post_cache->store()) {
					++$skipped_count;
				}
			}
			// SMASH-2477: recalculate the copy from its own rows (rating, total_rating, rated_count), as import does.
			SBR_Sources::update_collection_ratings($id);
			$response = [
				'sourcesCount' => SBR_Sources::get_sources_count(),
				'sourcesList'  => SBR_Sources::get_sources_list(),
				'skippedCount' => $skipped_count,
			];
			if ($skipped_count > 0) {
				$response['message'] = sprintf(
					/* translators: %s: number of reviews left out of the duplicated collection. */
					_n(
						"Collection duplicated, but %s review couldn't be copied. The original collection is unchanged.",
						"Collection duplicated, but %s reviews couldn't be copied. The original collection is unchanged.",
						$skipped_count,
						'reviews-feed'
					),
					number_format_i18n($skipped_count)
				);
			}
			echo sbr_json_encode($response);
			wp_die();
		}
	}

	/**
	 * Load More Sources
	 *
	 * @since 1.4
	 */
	public static function load_more_sources()
	{
		check_ajax_referer('sbr-admin', 'nonce');
		if (!sbr_current_user_can('manage_reviews_feed_options')) {
			wp_send_json_error();
		}

		$args = array(
			'page' => isset($_POST['sources_page']) ? absint($_POST['sources_page']) : 1
		);

		// Add search parameter if provided
		if (!empty($_POST['search'])) {
			$args['search'] = sanitize_text_field(wp_unslash($_POST['search']));
		}

		$sources_list = SBR_Sources::get_sources_list($args);
		$total_count = SBR_Sources::get_sources_count($args);
		$per_page = DB::SOURCES_PER_PAGE;

		echo sbr_json_encode([
			'sourcesList' => $sources_list,
			'sourcesCount' => $total_count,
			'page' => $args['page'],
			'perPage' => $per_page,
			'totalPages' => ceil($total_count / $per_page)
		]);
		wp_die();
	}

	/**
	 * One page of collections for the Collections screen.
	 *
	 * Mirrors load_more_sources() — same nonce, same capability, same response
	 * keys — so the front end pages both lists the same way. It is a separate
	 * action because it pages a different set: load_more_sources() walks ALL
	 * providers, and filtering its page down to collections client-side is the
	 * bug this fixes (SMASH-1599).
	 *
	 * @since SMASH-1599
	 */
	public static function load_more_collections(): void
	{
		check_ajax_referer('sbr-admin', 'nonce');
		if (!sbr_current_user_can('manage_reviews_feed_options')) {
			wp_send_json_error();
		}

		$page = isset($_POST['collections_page']) ? absint($_POST['collections_page']) : 1;
		// absint(0) and absint('abc') are both 0, and page 0 would ask for a
		// negative offset. The query floors it too; doing it here as well keeps
		// the `page` echoed back honest, because the front end uses that value
		// to highlight the active pager button.
		$page = max(1, $page);

		$collections_list = DB::get_collections_page($page);
		$total_count      = DB::get_collections_count();
		$per_page         = DB::COLLECTIONS_PER_PAGE;

		echo sbr_json_encode([
			'collectionsList'  => $collections_list,
			'collectionsCount' => $total_count,
			'page'             => $page,
			'perPage'          => $per_page,
			'totalPages'       => (int) max(1, ceil($total_count / $per_page))
		]);
		wp_die();
	}

	/**
	 * Export Single Collection Reviews
	 *
	 * @since 1.4
	 */
	public static function export_collection()
	{
		check_ajax_referer('sbr-admin', 'nonce');
		if (!sbr_current_user_can('manage_reviews_feed_options')) {
			wp_send_json_error();
		}

		if (!empty($_POST['collection_id'])) {
			$collection_id = sanitize_text_field($_POST['collection_id']);
			$collection_data = DB::get_collections_reviews($collection_id);
			//Will Return Collection Data + The Reviews List
			echo sbr_json_encode(
				[
					'collection' => $collection_data
				]
			);
		}
		wp_die();
	}


	/**
	 * IMport Full Collection Data
	 *
	 *
	 * @since 1.0
	 */
	public static function import_full_collection()
	{
		check_ajax_referer('sbr-admin', 'nonce');
		if (!sbr_current_user_can('manage_reviews_feed_options')) {
			wp_send_json_error();
		}

		$collection_json = self::parse_collection_json();
		$info = json_decode($collection_json['info'], true);

		if (!empty($info)) {
			$collection_info = [
				'id'   			=> sanitize_text_field($collection_json['account_id']),
				'account_id'    => sanitize_text_field($collection_json['account_id']),
				'name'          => sanitize_text_field($collection_json['name']),
				'provider'      => 'collection',
				'rating'        =>  absint($info['rating']),
				'total_rating'  =>  absint($info['total_rating']),
			];
			SBR_Sources::update_or_insert($collection_info);

			foreach ($collection_json['reviewsList'] as $single_review) {
				$single_review = self::imported_collection_review($single_review);
				if ($single_review === null) {
					continue;
				}
				if (!empty($single_review)) {
					// An imported review need not carry a review_id; '' is what the
					// undefined-key read resolved to before, minus the notice.
					$review_store = Util::parse_single_review($single_review, $collection_json['account_id'], $single_review['review_id'] ?? '');
					self::carry_review_media($review_store, $single_review);
					$review_store['json_data'] = $review_store;

					$single_post_cache = new \SmashBalloon\Reviews\Pro\SinglePostCache($review_store, new \SmashBalloon\Reviews\Pro\MediaFinder($review_store['source']));
					$single_post_cache->set_provider_id($collection_json['account_id']);
					$single_post_cache->store();
				}
			}
			// SMASH-1685: the export's rating went through absint() above (4.6 -> 4); recompute from the imported rows.
			SBR_Sources::update_collection_ratings($collection_info['account_id']);
		}

		echo sbr_json_encode(
			[
				'message' => __("Collection imported successfully", "reviews-feed")
			]
		);
		wp_die();
	}


	/**
	 * Import Only reviews to Collection
	 *
	 *
	 * @since 1.0
	 */
	public static function import_reviews_collection()
	{
		check_ajax_referer('sbr-admin', 'nonce');
		if (!sbr_current_user_can('manage_reviews_feed_options')) {
			wp_send_json_error();
		}

		if (!empty($_POST['collection_id'])) {
			$collection_json = self::parse_collection_json();
			$collection_id = sanitize_text_field($_POST['collection_id']);
			foreach ($collection_json['reviewsList'] as $single_review) {
				$single_review = self::imported_collection_review($single_review);
				if ($single_review === null) {
					continue;
				}
				if (!empty($single_review)) {
					$single_review['review_id'] = $collection_id . time() . wp_rand();
					$single_review['retimeview_id'] = time();

					$review_store = Util::parse_single_review($single_review, $collection_id, $single_review['review_id']);
					self::carry_review_media($review_store, $single_review);
					$review_store['json_data'] = $review_store;

					$single_post_cache = new \SmashBalloon\Reviews\Pro\SinglePostCache($review_store, new \SmashBalloon\Reviews\Pro\MediaFinder($review_store['source']));
					$single_post_cache->set_provider_id($collection_id);
					// Same as duplicate_collection(): images_done = 0 hands the resize to the batched feed pass.
					$single_post_cache->store();
				}
			}

			SBR_Sources::update_collection_ratings($collection_id);
			echo sbr_json_encode(
				[
					'postsList'   => PostAggregator::get_source_posts_list($collection_id, 1)
				]
			);
		}

		wp_die();
	}


	/**
	 * Carry a review's media onto the parsed store row.
	 *
	 * Util::parse_single_review() (Util.php:1835) builds a fixed shape with no
	 * `media` key, so every import path has to put it back or the local-image
	 * guard downstream is in scope and permanently false — the same SMASH-1033
	 * bug in a better disguise. Shared by the two import handlers,
	 * import_full_collection() and import_reviews_collection(); the first had
	 * no copy of this step at all.
	 *
	 * Takes $review_store by reference: returning a fresh array<string,mixed>
	 * erased the shape phpstan had inferred for it, which surfaced as
	 * "Offset 'source' might not exist" at both call sites.
	 *
	 * @param  array<string,mixed> $review_store  parsed row, modified in place
	 * @param  array<string,mixed> $single_review decoded source review, still has media
	 */
	private static function carry_review_media(array &$review_store, array $single_review): void
	{
		if (isset($single_review['media']) && is_array($single_review['media'])) {
			$review_store['media'] = self::sanitize_review_media($single_review['media']);
		}
	}

	/**
	 * Review media from a request or a file, reduced to what the plugin itself writes.
	 *
	 * Every producer writes `['type' => 'image', 'url' => …]` (relay, form integrations,
	 * CollectionReviewForm.js) and the resize and customizer preview read only images
	 * (Pro\SinglePostCache::resize_images(), sb-customizer Feed/PostMedia.js). An item keeps
	 * `type`, `url` and the plugin's own `local` size map (present in exports); every URL
	 * must be absolute http(s). Valid input comes back unchanged. Used by the manual
	 * review save, the duplicate, both imports and form submissions.
	 *
	 * Public for CollectionSubmissionReviews::transform_and_store_review(), which
	 * writes the same media into collections from another class.
	 *
	 * @param  array<mixed> $media  media list from a request, a stored row, or an uploaded file
	 * @return list<array<string,mixed>>
	 */
	public static function sanitize_review_media(array $media): array
	{
		$clean = [];
		foreach ($media as $item) {
			if (!is_array($item) || ($item['type'] ?? null) !== 'image') {
				continue;
			}
			$url = self::safe_media_url($item['url'] ?? null);
			if ($url === '') {
				continue;
			}
			$kept  = ['type' => 'image', 'url' => $url];
			$local = isset($item['local']) && is_array($item['local']) ? self::sanitize_local_sizes($item['local']) : [];
			if (!empty($local)) {
				$kept['local'] = $local;
			}
			$clean[] = $kept;
		}
		return $clean;
	}

	/**
	 * A media item's `local` map: numeric size => http(s) or root-relative URL, the rest dropped.
	 *
	 * Root-relative is kept here only: a filtered `sbr_resize_url` produces it, Parser::css_url()
	 * renders it, and nothing fetches a `local` entry (resize_images() reads `url`).
	 *
	 * @param  array<mixed> $local
	 * @return array<int,string>
	 */
	private static function sanitize_local_sizes(array $local): array
	{
		$clean = [];
		foreach ($local as $size => $local_url) {
			$safe = self::safe_media_url($local_url, true);
			if (is_numeric($size) && $safe !== '') {
				$clean[(int) $size] = $safe;
			}
		}
		return $clean;
	}

	/**
	 * An absolute http(s) URL passed through esc_url_raw(), or '' for anything else.
	 *
	 * esc_url_raw() keeps `(`, `)` and `'`, so a URL could still close a CSS url() in a
	 * style attribute: those are percent-encoded, and the image still loads. It already
	 * strips `"`, `\` and control characters and encodes spaces. A protocol-relative `//cdn`
	 * URL gets `https:`, as Parser::css_url() does at the sink.
	 *
	 * @param  mixed $url
	 * @param  bool  $allow_root_relative  `/path` kept too (the `local` map only; see sanitize_local_sizes()).
	 */
	private static function safe_media_url($url, bool $allow_root_relative = false): string
	{
		if (!is_string($url) || $url === '') {
			return '';
		}
		$clean = strtr(esc_url_raw($url), ['(' => '%28', ')' => '%29', "'" => '%27']);
		if (strpos($clean, '//') === 0) {
			$clean = 'https:' . $clean;
		}
		$scheme = wp_parse_url($clean, PHP_URL_SCHEME);
		if ($allow_root_relative && !is_string($scheme) && strpos($clean, '/') === 0) {
			return $clean;
		}
		return is_string($scheme) && in_array(strtolower($scheme), ['http', 'https'], true) ? $clean : '';
	}

	/**
	 * One entry of an imported collection file to its review array, or null.
	 *
	 * The entry is file content, so it need not be an array at all. It used to
	 * start with `unset($entry['id'])`, which on a string is
	 * `Error: Cannot unset string offsets` — thrown before `json_data` was even
	 * read. That unset was also dead: the very next line overwrote the variable
	 * with the decoded column, so removing it changes nothing for a valid entry
	 * and removes the only thing it could do to an invalid one.
	 *
	 * The column itself then goes through the same gate as every other reader,
	 * so a non-review decodes to null and the caller skips it (SMASH-2028).
	 *
	 * @param  mixed $entry Raw entry from the uploaded `reviewsList`.
	 * @return array<string,mixed>|null Decoded review, or null when it is not one.
	 */
	public static function imported_collection_review($entry)
	{
		if (!is_array($entry)) {
			return null;
		}

		return Util::decode_review_json($entry['json_data'] ?? null);
	}

	/**
	 * Parse Collections JSON file
	 *
	 *
	 * @since 1.0
	 */
	public static function parse_collection_json()
	{
		check_ajax_referer('sbr-admin', 'nonce');
		if (!sbr_current_user_can('manage_reviews_feed_options')) {
			wp_send_json_error();
		}

		if (empty($_FILES['feedFile'])) {
			wp_send_json_error(
				[
					'message' => __('JSON file needed. Your file is not in the correct format.', 'reviews-feed')
				]
			);
		}
		$filename = $_FILES['feedFile']['name'];
		$ext = pathinfo($filename, PATHINFO_EXTENSION);
		if ('json' !== $ext) {
			wp_send_json_error(
				[
					'message' => __('JSON file needed. Your file is not in the correct format.', 'reviews-feed')
				]
			);
		}

		$imported_file = file_get_contents($_FILES['feedFile']['tmp_name']);
		if (empty($imported_file)) {
			wp_send_json_error(
				[
					"message" => __("JSON file needed. Your file is not in the correct format.", "reviews-feed")
				]
			);
		}
		$collection_json = json_decode($imported_file, true);

		// A non-empty scalar `reviewsList` passes empty() and then both import
		// loops foreach over a string (SMASH-2028). Same message as a file with
		// no reviewsList at all — from the caller's side it is the same problem.
		if (empty($collection_json['reviewsList']) || !is_array($collection_json['reviewsList'])) {
			wp_send_json_error(
				[
					"message" => __("Something went wrong. This doesn't look like a collections import file.", "reviews-feed")
				]
			);
		}
		return $collection_json;
	}
}
