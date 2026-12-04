<?php

// phpcs:disable Generic.Metrics.CyclomaticComplexity.MaxExceeded,Generic.Metrics.CyclomaticComplexity.TooHigh
// Note: Legacy file with complex feed rendering logic. Refactoring planned.

/**
 * Class Feed
 *
 * @since 1.0
 */

namespace SmashBalloon\Reviews\Common;

use SmashBalloon\Reviews\Common\Builder\SBR_Feed_Saver_Manager;
use SmashBalloon\Reviews\Common\Builder\SBR_Sources;
use SmashBalloon\Reviews\Common\Helpers\Data_Encryption;
use SmashBalloon\Reviews\Common\Customizer\DB;
use SmashBalloon\Reviews\Common\Utils\SourceFetchOutcome;

class Feed
{
	protected $posts = array();

	protected $header_data = array();

	/**
	 * @var FeedCache
	 */
	protected $feed_cache;

	protected $statuses = array();

	protected $settings;

	protected $feed_id;
	private $feed_style;

	private $flag_media_check;
	private $providers_languages;

	/**
	 * Data_Encryption
	 */
	private $encryption;

	/**
	 * @var array|string[]
	 */
	protected $providers_no_media = [];

	/**
	 * Provider failures recorded but not shown to the client (SourceFetchOutcome::is_provider_failure()).
	 *
	 * @var int
	 */
	private $hidden_failures = 0;


	public function __construct($settings, $feed_id, FeedCache $feed_cache)
	{
		$this->feed_cache = $feed_cache;
		$this->feed_id = $feed_id;
		// Ensure settings is an array to prevent PHP 8.1+ deprecation warning
		$this->settings = is_array($settings) ? $settings : [];
		$this->settings['apiCallLanguage'] = Util::get_api_call_language($this->settings);
		$this->feed_style = is_array($settings) && isset($settings['feed_style']) ? $settings['feed_style'] : '';
		$this->statuses = array(
			'from_cache' => false,
			'post_found_before_filter' => false,
			'errors' => array()
		);

		$this->flag_media_check = false;

		$this->providers_languages = [
			'facebook',
			'google'
		];

		$this->providers_no_media = sbr_get_no_media_providers();
		$this->encryption = new Data_Encryption();
	}

	public function init()
	{
		if (empty($this->settings)) {
			$this->add_error(sprintf(__('No feed with the ID %d found.', 'reviews-feed'), $this->feed_id), sprintf(__('Please go to the %sReviews Feed%s settings page to create a feed.', 'reviews-feed'), '<a href="' . esc_url(admin_url('admin.php?page=sbr')) . '" target="_blank" rel="noopener noreferrer">', '</a>'));
			return;
		}
		if (empty($this->settings['sources']) && ! $this->is_single_manual_review()) {
			$this->add_error(sprintf(__('No sources available for this feed.', 'reviews-feed'), $this->feed_id), sprintf(__('Please go to the %sReviews Feed%s settings page to add sources for this feed to use.', 'reviews-feed'), '<a href="' . esc_url(admin_url('admin.php?page=sbr')) . '" target="_blank" rel="noopener noreferrer">', '</a>'));
			return;
		}
		if (! $this->is_single_manual_review()) {
			$this->hydrate_sources();
		}
	}

	public function get_settings()
	{
		return $this->settings;
	}

	public function get_errors()
	{
		return $this->statuses['errors'];
	}

	public function set_errors($errors_array)
	{
		$this->statuses['errors'] = $errors_array;
	}

	/**
	 * @param string $message      Error HTML shown to admins.
	 * @param string $instructions Directions HTML.
	 * @param string $error_id     Relay error id (e.g. `freeReviewsLimitExceeded`) when the error came from the relay.
	 * @param string $summary      Plain-text reason, for surfaces that don't render HTML (the feed editor).
	 */
	public function add_error($message, $instructions, $error_id = '', $summary = '')
	{
		$error = array(
			'message' => $message,
			'directions' => $instructions
		);
		if ($error_id !== '') {
			$error['error_id'] = $error_id;
			$error['summary'] = $summary;
		}
		$this->statuses['errors'][] = $error;
	}

	/**
	 * Errors the relay returned while fetching reviews (SMASH-1610), plain text, for the feed editor.
	 * Survives the feed cache because it is derived from the cached error list.
	 *
	 * No Settings link: whether an API key fixes a refusal depends on the provider too (several have no key field).
	 *
	 * @return array<int, array{id: string, message: string}>
	 */
	public function get_relay_errors()
	{
		$relay_errors = array();
		foreach ((array) $this->get_errors() as $error) {
			if (! is_array($error) || empty($error['error_id'])) {
				continue;
			}
			$relay_errors[] = array(
				'id' => self::clean_error_id($error['error_id']),
				'message' => wp_strip_all_tags((string) ($error['summary'] ?? '')),
			);
		}
		return $relay_errors;
	}

	public function get_feed_id()
	{
		return $this->feed_id;
	}

	public function get_feed_style()
	{
		return $this->feed_style;
	}

	public function set_posts($posts)
	{
		$this->posts = $posts;
	}

	public function get_posts()
	{
		return $this->posts;
	}

	public function should_check_media()
	{
		return $this->flag_media_check;
	}

	public function set_header_data($header_data)
	{
		$this->header_data = $header_data;
	}

	public function get_header_data()
	{
		return $this->header_data;
	}

	public function is_single_manual_review()
	{
		return isset($this->settings['singleManualReview']) && $this->settings['singleManualReview'] === true;
	}

	/**
	 * Limit this feed's next fetch to these sources (a failed-source retry, SMASH-2918). The others make no relay
	 * call: their stored reviews are read back as usual and the header keeps their stored info.
	 *
	 * @param list<string> $account_ids
	 */
	public function set_only_sources(array $account_ids): void
	{
		$this->only_sources = $account_ids;
	}

	/** @var list<string>|null Null fetches every source. See set_only_sources(). */
	private $only_sources = null;

	/**
	 * Sources this PHP run fetched with a FETCHED outcome, and sources it recorded any error for (SMASH-2918). The
	 * cron updates its feeds one after another in one request, so a later feed sees what an earlier feed's retry got.
	 *
	 * @var array<string, true>
	 */
	private static $run_fetched = array();

	/** @var array<string, true> See $run_fetched. */
	private static $run_errored = array();

	public function get_set_cache()
	{
		if (! $this->is_single_manual_review()) {
			$this->feed_cache->retrieve_and_set();

			if ($this->feed_cache->is_expired()) {
				$posts = $this->update_posts_cache();
				$header_data = $this->update_header_cache();
			} else {
				$this->statuses['from_cache'] = true;
				$posts = json_decode($this->feed_cache->get('posts'), true);
				$header_data = $this->feed_cache->get('header') !== null ? json_decode($this->feed_cache->get('header'), true) : $this->update_header_cache_from_source();
				$error_cache = $this->feed_cache->get('errors');
				if (is_string($error_cache)) {
					$error_cache = json_decode($error_cache, true);
				}
				$this->set_errors($error_cache);
			}

			$posts = PostAggregator::remove_duplicated_posts_list($posts, 'json');

			if (empty($header_data)) {
				$header_data = $this->update_header_cache_from_source();
			}


			$this->set_posts($posts);
			$this->set_header_data($header_data);
		}
	}

	/**
	 * Acquire a per-feed single-flight refresh lock: only one worker gets it (SMASH-2437). The take is an INSERT IGNORE
	 * that must insert exactly one row, not add_option(), which upserts (INSERT … ON DUPLICATE KEY UPDATE,
	 * wp-includes/option.php:1142) and so answers true to two racing workers. The lock holds `time()`; once it is older
	 * than $ttl it's a crashed worker's, and a takeover is a conditional UPDATE on the value just read, so only one of
	 * two workers seeing the same stale lock wins. The table is read directly, never through an object-cache copy.
	 *
	 * @param string $lock_key  Unique key per feed_id + cache_type.
	 * @param int    $ttl       Seconds after which a held lock is considered stale.
	 * @return bool             True if the caller now owns the lock.
	 *
	 * @since 2.5.6
	 */
	private function acquire_refresh_lock(string $lock_key, int $ttl): bool
	{
		global $wpdb;
		$now = (string) time();

		$inserted = $wpdb->query($wpdb->prepare("INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", $lock_key, $now));
		if ($inserted === 1) {
			return true;
		}

		$held = $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $lock_key));
		if (!is_string($held)) {
			// Released between the two statements; the next render takes it.
			return false;
		}
		$held_since = (int) $held;
		if ($held_since > 0 && (time() - $held_since) < $ttl) {
			return false;
		}

		$taken = $wpdb->query($wpdb->prepare("UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s", $now, $lock_key, $held));
		return $taken === 1;
	}

	/**
	 * Release the single-flight refresh lock acquired by acquire_refresh_lock().
	 *
	 * @param string $lock_key
	 *
	 * @since 2.5.6
	 */
	private function release_refresh_lock(string $lock_key): void
	{
		delete_option($lock_key);
	}

	public function update_posts_cache()
	{
		$settings = $this->get_settings();

		if (empty($settings['sources'])) {
			return array();
		}

		// Single-flight: if another worker (cron or another visitor render)
		// is already fetching upstream for this feed, skip the duplicate HTTP
		// round-trip and return whatever's locally available. The lock holder
		// will populate the cache and the next render will see warm data.
		//
		// The TTL is sized to the feed (Utils\RefreshLockTtl, SMASH-2434): api_request()
		// calls each source in turn, each up to its own timeout, so a slow-but-alive
		// lock holder isn't mistaken for stale and double-fetched. On lock-held,
		// returns posts_from_db() which reads
		// `wp_sbr_reviews_posts` (review rows preserved across clear_plugin_cache,
		// only the images_done flag is reset, so the lock-loser still serves real
		// review text/ratings).
		$lock_key = 'sbr_refresh_lock_posts_' . $this->feed_id;
		if (! $this->acquire_refresh_lock($lock_key, Utils\RefreshLockTtl::for_sources($settings['sources'], 'reviews'))) {
			return $this->posts_from_db();
		}

		try {
			$refused_before = count($this->get_relay_errors()) + $this->hidden_failures;
			$remote_posts   = $this->get_remote_posts($settings);

			foreach ($remote_posts as $provider_remote_posts) {
				// Only dispatch when the reviews payload is actually a list. An
				// error-shaped relay response can leave 'reviews' as a scalar,
				// which would otherwise foreach-warn / fatal downstream (SMASH-1578).
				if (isset($provider_remote_posts['data']['reviews']) && is_array($provider_remote_posts['data']['reviews'])) {
					$this->cache_single_posts_from_set($provider_remote_posts['data']['reviews'], $provider_remote_posts['provider_id']);
				}
			}

			$posts = $this->posts_from_db();
			// Every source refused (SMASH-1610) is not "no reviews": those errors are already recorded.
			// A mixed feed keeps the generic reason, since its other sources' emptiness is otherwise unexplained.
			$refused = count($this->get_relay_errors()) + $this->hidden_failures - $refused_before;
			if (empty($posts) && ! ( $refused > 0 && $refused >= count($settings['sources']) )) {
				$no_posts_found = __('No Posts Found.', 'reviews-feed');
				if ($this->statuses['post_found_before_filter']) {
					$this->add_error($no_posts_found, sprintf(__('There were no posts that fit your filters. Try modifying the filters set or add more sources with reviews that fit the filter by %sediting your feed%s', 'reviews-feed'), '<a href="' . esc_url(admin_url('admin.php?page=sbr')) . '" target="_blank" rel="noopener noreferrer">', '</a>'));
				} else {
					$this->add_error($no_posts_found, sprintf(__('There were no posts found for the sources selected. Make sure reviews are available for this source or change the source by %sediting your feed%s', 'reviews-feed'), '<a href="' . esc_url(admin_url('admin.php?page=sbr')) . '" target="_blank" rel="noopener noreferrer">', '</a>'));
				}
			}

			$posts = $this->maybe_encrypt_cached_posts($posts);
			$this->update_cache($posts);

			return $posts;
		} finally {
			$this->release_refresh_lock($lock_key);
		}
	}


	/**
	 * Used to filter Posts and check Facebook that should be encrypted
	 *
	 * @param $posts posts list
	 *
	 *  @return array
	 *
	 */
	public function maybe_encrypt_cached_posts($posts)
	{
		foreach ($posts as $key => $s_post) {
			if (isset($s_post['provider']['name']) && $s_post['provider']['name'] === 'facebook') {
				$posts[$key] = $this->encryption->maybe_encrypt(wp_json_encode($s_post));
			}
		}
		return $posts;
	}

	public function posts_from_db()
	{
		$settings = $this->get_settings();
		$aggregator = new PostAggregator();
		// Pass limit from settings (default 150 for backward compatibility)
		$limit = isset($settings['numPostDesktop']) ? max(150, (int) $settings['numPostDesktop']) : 150;
		// SMASH-2407: a Google source with no row in the feed's language reads its newest stored language instead of
		// going blank until the next allowed fetch (up to 7 days on Pro, until Clear All Caches on Free).
		$read_sources = $this->db_read_sources($aggregator);
		$posts = $aggregator->db_post_set($read_sources, $this->settings['apiCallLanguage'], $limit);
		$posts = $aggregator->normalize_db_post_set($posts);
		if ($aggregator->missing_media_found()) {
			$this->flag_media_check = true;
		}

		$aggregator->update_last_requested($read_sources);

		if (! empty($posts)) {
			$this->statuses['post_found_before_filter'] = true;
		}

		return $this->filter_posts($posts, $settings, true);
	}

	/**
	 * The sources every DB read of this feed uses — posts_from_db(), moderation and the Pro media pass, so they agree
	 * on what is shown. A Google source with no row in its language is swapped to the newest language it has rows in;
	 * decided per source, with a raw probe (before dedup), and one language only: the display dedup keys on
	 * md5(text), so reading every language would show each translation of a review as its own card (SMASH-2407).
	 *
	 * @param PostAggregator $aggregator
	 * @return array
	 */
	protected function db_read_sources($aggregator)
	{
		$settings = $this->get_settings();
		$sources  = is_array($settings) && isset($settings['sources']) && is_array($settings['sources']) ? $settings['sources'] : [];

		foreach ($sources as $key => $source) {
			// Only Google sources carry `lang` (hydrate_sources); '' is the default language, so it is checked too.
			if (!is_array($source) || !isset($source['lang']) || !is_string($source['lang']) || !isset($source['account_id'])) {
				continue;
			}
			if ($aggregator->has_rows_in_lang($source['account_id'], $source['lang'])) {
				continue;
			}
			$stored = $aggregator->newest_stored_lang($source['account_id']);
			if ($stored !== null) {
				$sources[ $key ]['lang'] = $stored;
			}
		}

		return $sources;
	}

	public function update_cache($posts)
	{
		// A retry of some sources (SMASH-2918) keeps the feed's place in the refresh queue.
		$this->feed_cache->update_or_insert('posts', json_encode($posts), true, true, $this->only_sources !== null);
		$errors = $this->errors_to_store();
		$this->feed_cache->clear('errors');
		$this->feed_cache->update_or_insert('errors', json_encode($errors));
	}

	public function update_header_cache()
	{
		$settings = $this->get_settings();
		if (empty($settings['sources'])) {
			return array();
		}

		// Single-flight: see update_posts_cache(); the header call is per source too (get_remote_header_data()).
		$lock_key = 'sbr_refresh_lock_header_' . $this->feed_id;
		if (! $this->acquire_refresh_lock($lock_key, Utils\RefreshLockTtl::for_sources($settings['sources'], 'sources'))) {
			return $this->update_header_cache_from_source();
		}

		try {
			$remote_header_data = $this->get_remote_header_data($settings);

			// SMASH-1412: same dedup'd feed aggregate as update_header_cache_from_source().
			// Both paths persist the header cache, so both must stamp the aggregate.
			$feed_aggregate = $this->compute_feed_level_aggregate($settings['sources']);
			if ($feed_aggregate !== null && !empty($remote_header_data)) {
				foreach ($remote_header_data as $key => $entry) {
					$remote_header_data[$key]['info']['feed_total_review_count'] = $feed_aggregate['count'];
					$remote_header_data[$key]['info']['feed_average_rating']     = $feed_aggregate['rating'];
					$remote_header_data[$key]['info']['feed_rated_count']        = $feed_aggregate['rated'];
					$remote_header_data[$key]['info']['feed_aggregated']         = true;
				}
			}

			if (!empty($remote_header_data) && isset($remote_header_data[0]) && isset($remote_header_data[0]['info']) && isset($remote_header_data[0]['info']['id'])) {
				// Use get_provider_for_source to match the correct provider for the first header entry
				$first_header_id = $remote_header_data[0]['info']['id'];
				$first_header_provider = $this->get_provider_for_source($first_header_id, $settings['sources']);
				$persistent_business_data_cache = new BusinessDataCache();
				$persistent_business_data_cache->update_data($first_header_provider ?: ($settings['sources'][0]['provider'] ?? ''), $first_header_id, $remote_header_data);
				$this->feed_cache->update_or_insert('header', json_encode($remote_header_data), true, true, $this->only_sources !== null);

				// Update ALL sources in DB, not just the first one
				foreach ($remote_header_data as $index => $source_data) {
					if (empty($source_data['info']['id'])) {
						continue;
					}
					$provider = $this->get_provider_for_source($source_data['info']['id'], $settings['sources']);
					// Fall back to index-based provider when ID lookup fails (e.g., type mismatch)
					if (empty($provider) && isset($settings['sources'][$index]['provider'])) {
						$provider = $settings['sources'][$index]['provider'];
					}
					if (empty($provider)) {
						continue;
					}
					$source_to_update = [
						'id'           => $source_data['info']['id'],
						'provider'     => $provider,
						'last_updated' => date('Y-m-d H:i:s'),
						'info'         => json_encode($source_data['info'])
					];
					SBR_Sources::update($source_to_update);
					// SMASH-1634: re-open this source's paginated backfill when its upstream
					// review count grows, so new review batches load without a manual reset.
					// Pro-only: the bulk backfill lives in the Pro plugin. Guard on
					// sbr_is_pro() too — the Pro classes share this directory and stay
					// autoloadable when only the Free plugin is active, so class_exists()
					// alone would run this in Free (matches the convention below).
					if (Util::sbr_is_pro() && class_exists('\\SmashBalloon\\Reviews\\Pro\\Services\\BulkUpdate\\Bulk_Reviews_Update')) {
						\SmashBalloon\Reviews\Pro\Services\BulkUpdate\Bulk_Reviews_Update::maybe_rearm_source(
							$provider,
							$source_data['info']['id'],
							isset($source_data['info']['total_rating']) ? $source_data['info']['total_rating'] : 0
						);
					}
				}
			}
			return $remote_header_data;
		} finally {
			$this->release_refresh_lock($lock_key);
		}
	}

	/**
	 * Get the provider name for a source ID from the sources settings array
	 *
	 * @param string $source_id
	 * @param array  $sources
	 *
	 * @return string
	 */
	private function get_provider_for_source($source_id, $sources)
	{
		foreach ($sources as $source) {
			$info = $source['info'] ?? [];
			if (is_string($info)) {
				$info = json_decode($info, true) ?: [];
			}
			$info_id = $info['id'] ?? $source['account_id'] ?? '';
			if ($info_id === $source_id || ($source['account_id'] ?? '') === $source_id) {
				return $source['provider'] ?? '';
			}
		}
		return '';
	}

	public function update_header_cache_from_source()
	{
		$settings = $this->get_settings();

		if (empty($settings['sources'])) {
			return array();
		}

		// Decode info field if it's a JSON string
		foreach ($settings['sources'] as $key => $source) {
			if (isset($source['info']) && is_string($source['info'])) {
				$decoded = json_decode($source['info'], true);
				// Handle malformed JSON by setting empty array to prevent null access errors
				$settings['sources'][$key]['info'] = is_array($decoded) ? $decoded : [];
			}
		}

		// Build per-source header data so Parser can iterate each source correctly
		$remote_header_data = [];
		foreach ($settings['sources'] as $s_source) {
			$source_info = $s_source['info'] ?? [];
			if (empty($source_info)) {
				continue;
			}
			$entry = [
				'info' => [
					'id'           => $source_info['id'] ?? $s_source['account_id'] ?? '',
					'name'         => $source_info['name'] ?? $source_info['source_name'] ?? $s_source['name'] ?? 'Unknown',
					'rating'       => $source_info['rating'] ?? $source_info['average_rating'] ?? 0,
					'total_rating' => $source_info['total_rating'] ?? $source_info['review_count'] ?? 0,
					'url'          => $source_info['url'] ?? ''
				]
			];
			// SMASH-2477: keep the count the rating covers, or this path weights the header differently.
			if (isset($source_info['rated_count'])) {
				$entry['info']['rated_count'] = (int) $source_info['rated_count'];
			}
			$remote_header_data[] = $entry;
		}

		// SMASH-1412: per-source counts double-count when two EDD (or Woo) sources
		// overlap on the same underlying download/product. Compute a dedup'd feed
		// aggregate here so the customizer reads one correct number instead of
		// summing per-source. For providers without overlap semantics (Yelp,
		// Google, Trustpilot, TripAdvisor, WP.org) the helper returns null and
		// the customizer falls back to summing — which is correct because each
		// source represents an independent business.
		$feed_aggregate = $this->compute_feed_level_aggregate($settings['sources']);
		if ($feed_aggregate !== null && !empty($remote_header_data)) {
			foreach ($remote_header_data as $key => $entry) {
				$remote_header_data[$key]['info']['feed_total_review_count'] = $feed_aggregate['count'];
				$remote_header_data[$key]['info']['feed_average_rating']     = $feed_aggregate['rating'];
				$remote_header_data[$key]['info']['feed_rated_count']        = $feed_aggregate['rated'];
				$remote_header_data[$key]['info']['feed_aggregated']         = true;
			}
		}

		if (!empty($remote_header_data)) {
			$first_source = $remote_header_data[0]['info'] ?? [];
			$first_source_id = $first_source['id'] ?? '';
			$first_provider = !empty($first_source_id)
				? $this->get_provider_for_source($first_source_id, $settings['sources'])
				: '';
			if (empty($first_provider)) {
				$first_provider = $settings['sources'][0]['provider'] ?? '';
			}
			$persistent_business_data_cache = new BusinessDataCache();
			$persistent_business_data_cache->update_data($first_provider, $first_source_id, $remote_header_data);
			$this->feed_cache->update_or_insert('header', json_encode($remote_header_data));
		}

		return $remote_header_data;
	}

	/**
	 * Compute a deduplicated feed-level review-count + weighted average rating
	 * across all sources in the feed. Groups sources by provider so each
	 * provider's class can dedup its own entity space (EDD = downloads,
	 * Woo = products). Sums totals across provider groups at the end since
	 * different providers represent independent business surfaces.
	 *
	 * Returns null when there's nothing to aggregate (no sources / no
	 * recognised providers / no review data) — the caller treats null as
	 * "let the customizer fall back to its existing per-source sum".
	 *
	 * @since SMASH-1412
	 * @param array $sources Sources array from feed settings
	 * @return array{count:int,rating:float,rated:int}|null
	 */
	private function compute_feed_level_aggregate(array $sources)
	{
		if (empty($sources)) {
			return null;
		}

		$by_provider = [];
		foreach ($sources as $src) {
			$provider = $src['provider'] ?? '';
			if (empty($provider)) {
				continue;
			}
			$by_provider[$provider][] = $src;
		}
		if (empty($by_provider)) {
			return null;
		}

		$total_count = 0;
		$weighted_sum = 0.0;
		$weighted_n = 0;
		$any_dedup = false;

		foreach ($by_provider as $provider => $provider_sources) {
			$agg = self::compute_provider_aggregate($provider, $provider_sources);
			if ($agg === null) {
				// No dedup available — sum per-source (correct for independent
				// businesses: Yelp, Google, Trustpilot, TripAdvisor, WP.org).
				foreach ($provider_sources as $src) {
					$info = $src['info'] ?? [];
					if (is_string($info)) {
						$info = json_decode($info, true) ?: [];
					}
					$count  = (int) ($info['review_count'] ?? $info['total_rating'] ?? 0);
					$rating = (float) ($info['rating'] ?? $info['average_rating'] ?? 0);
					$total_count  += $count;
					// SMASH-2477: weight by the reviews the average covers; an unrated source adds none.
					if ($rating > 0) {
						$weight        = (int) ($info['rated_count'] ?? $count);
						$weighted_sum += $rating * $weight;
						$weighted_n   += $weight;
					}
				}
			} else {
				$any_dedup = true;
				$total_count  += $agg['count'];
				$weight        = (int) ($agg['rated'] ?? $agg['count']);
				$weighted_sum += $agg['rating'] * $weight;
				$weighted_n   += $weight;
			}
		}

		// Only return an aggregate when at least one provider actually deduped
		// something. Otherwise let the customizer use its existing per-source
		// sum so we don't pay the BC cost on non-EDD/Woo feeds.
		if (! $any_dedup) {
			return null;
		}

		return [
			'count'  => $total_count,
			'rating' => $weighted_n > 0 ? round($weighted_sum / $weighted_n, 1) : 0.0,
			'rated'  => $weighted_n,
		];
	}

	/**
	 * Provider-specific deduplicated aggregate. Returns null when the provider
	 * doesn't expose a dedup hook (treated as "use per-source sum" by the
	 * caller). EDD + WooCommerce dedup over the union of download / product
	 * IDs respectively. Other providers (Google / Yelp / Trustpilot /
	 * TripAdvisor / WP.org) return null on purpose because each source is its
	 * own business — summing is mathematically correct there.
	 *
	 * @since SMASH-1412
	 * @param string $provider Provider name (edd, woocommerce, …)
	 * @param array  $sources  Subset of feed sources matching this provider
	 * @return array{count:int,rating:float,rated?:int}|null   rated: the reviews the rating covers (SMASH-2477)
	 */
	public static function compute_provider_aggregate(string $provider, array $sources)
	{
		if ($provider === 'edd') {
			$download_ids = [];
			foreach ($sources as $src) {
				$info = $src['info'] ?? [];
				if (is_string($info)) {
					$info = json_decode($info, true) ?: [];
				}
				$downloads = $info['downloads'] ?? $info['direct_downloads'] ?? [];
				foreach ($downloads as $d) {
					if (! empty($d['id'])) {
						$download_ids[(int) $d['id']] = true;
					}
				}
			}
			$download_ids = array_keys($download_ids);
			if (empty($download_ids)) {
				return null;
			}
			$class = '\\SmashBalloon\\Reviews\\Pro\\Integrations\\Providers\\EDD';
			if (! class_exists($class)) {
				return null;
			}
			$edd = new $class();
			if (! method_exists($edd, 'get_multi_source_info')) {
				return null;
			}
			$info = $edd->get_multi_source_info($download_ids, 'feed_aggregate', []);
			return [
				'count'  => (int) ($info['review_count'] ?? 0),
				'rating' => (float) ($info['average_rating'] ?? $info['rating'] ?? 0),
			];
		}

		if ($provider === 'woocommerce') {
			$product_ids = [];
			foreach ($sources as $src) {
				$info = $src['info'] ?? [];
				if (is_string($info)) {
					$info = json_decode($info, true) ?: [];
				}
				$products = $info['products'] ?? $info['direct_products'] ?? $info['downloads'] ?? [];
				foreach ($products as $p) {
					if (! empty($p['id'])) {
						$product_ids[(int) $p['id']] = true;
					}
				}
			}
			$product_ids = array_keys($product_ids);
			if (empty($product_ids)) {
				return null;
			}
			$class = '\\SmashBalloon\\Reviews\\Pro\\Integrations\\Providers\\WooCommerce';
			if (! class_exists($class)) {
				return null;
			}
			// WooCommerce inactive: nothing to read, so no aggregate; the header keeps the per-source stored sums.
			if (! function_exists('wc_get_product')) {
				return null;
			}
			$woo = new $class();
			if (! method_exists($woo, 'get_multi_source_info')) {
				return null;
			}
			$info = $woo->get_multi_source_info($product_ids, 'feed_aggregate', []);
			return [
				'count'  => (int) ($info['review_count'] ?? 0),
				'rating' => (float) ($info['average_rating'] ?? $info['rating'] ?? 0),
				'rated'  => (int) ($info['rated_count'] ?? $info['review_count'] ?? 0),
			];
		}

		return null;
	}


	public function get_remote_posts($settings)
	{
		if (empty($settings['sources'])) {
			return array();
		}
		return $this->api_request($settings['sources']);
	}

	public function get_remote_header_data_old($settings)
	{
		if (empty($settings['sources'])) {
			return array();
		}
		$needed = array($settings['sources'][0]);
		return $this->api_request($needed, 'sources');
	}

	public function get_remote_header_data($settings)
	{
		if (empty($settings['sources'])) {
			return array();
		}
		$needed = $settings['sources'];
		return $this->api_request($needed, 'sources');
	}

	public function cache_single_posts_from_set($posts, $provider_id)
	{
		foreach ($posts as $single_review) {
			// Skip scalar entries from a malformed upstream payload (SMASH-1578);
			// downstream caching assumes an associative review array.
			if (! is_array($single_review)) {
				continue;
			}
			$single_post_cache = new SinglePostCache($single_review);
			$single_post_cache->set_provider_id($provider_id);

			$single_post_cache->set_lang($this->get_db_lang($provider_id));

			if (Util::sbr_is_pro() && method_exists($single_post_cache, 'check_api_media')) {
				$single_post_cache->check_api_media();
			}

			if (! $single_post_cache->db_record_exists()) {
				$single_post_cache->resize_avatar(150);
				if (in_array($this->provider_for_provider_id($provider_id), $this->providers_no_media, true)) {
					$single_post_cache->set_storage_data('images_done', 1);
				}
				$single_post_cache->store();
			} else {
				// SMASH-1785 — rebuild a localized avatar whose file has gone missing
				// (Clear Local Images, a migration, host cleanup). Only brand-new
				// reviews were ever resized, so a cleared avatar stayed dead forever.
				// This is the fetch path, so the work is bounded by the refresh
				// cadence, not per page view.
				if (
					Util::should_store_local_images()
					&& $single_post_cache->localized_avatar_missing()
				) {
					$single_post_cache->resize_avatar(150);
				}
				$single_post_cache->update_single();
			}
		}
	}



	/**
	 * Push a source's stored `info` into the header results so the source is
	 * still counted when its fresh remote fetch is skipped (API key limit or
	 * free-tier per-provider call cap). Without this, a rate-limited source
	 * vanishes from the multi-source header total — the front-end then
	 * under-reports the combined review count versus the Feed Builder preview,
	 * which always aggregates every source's stored info (SMASH-1583 parity).
	 *
	 * No-op for review requests and for sources with no stored info.
	 *
	 * @param array  $data    Results accumulator (by reference).
	 * @param mixed  $request The hydrated source request.
	 * @param string $type    'sources' or 'reviews'.
	 * @return void
	 */
	private function push_stored_source_info(&$data, $request, $type)
	{
		if ($type !== 'sources' || empty($request['info'])) {
			return;
		}
		$info = is_string($request['info']) ? json_decode($request['info'], true) : $request['info'];
		if (!empty($info) && is_array($info)) {
			$data[] = ['info' => $info];
		}
	}

	public function api_request($requests_needed, $type = 'reviews')
	{
		$data = array();

		foreach ($requests_needed as $request) {
			// Handle collections separately
			if ($request['provider'] === 'collection') {
				if ($type === 'sources') {
					$collection = SBR_Sources::update_collection_ratings($request['account_id']);
					$info = isset($collection['info']) ? json_decode($collection['info'], true) : [];
					$data[] = [
						'info' => $info
					];
				}
				continue;
			}

			// A retry fetches only the failing sources (SMASH-2918). A source with no stored header info is fetched anyway.
			if ($this->only_sources !== null && ! in_array((string) $request['account_id'], $this->only_sources, true)) {
				if ($type === 'reviews') {
					continue;
				}
				if (! empty($request['info'])) {
					$this->push_stored_source_info($data, $request, $type);
					continue;
				}
			}

			// Apply Trustpilot-specific settings
			if ($type === 'reviews' && $request['provider'] === 'trustpilot') {
				$request['language'] = !empty($this->settings['trustpilotLanguage'])
					? $this->settings['trustpilotLanguage']
					: 'default';
				$request['starsFilter'] = !empty($this->settings['includedStarFilters'])
					? implode(',', $this->settings['includedStarFilters'])
					: '';
			}

			// Skip if API limit reached for this provider. For header (sources)
			// requests still count the source via its stored info so a
			// rate-limited source isn't dropped from the multi-source header
			// count — the admin preview always aggregates every source, so the
			// front-end must too (SMASH-1583 front-end parity).
			if (SBR_Feed_Saver_Manager::check_api_limit($request['provider'])) {
				$this->push_stored_source_info($data, $request, $type);
				continue;
			}

			// Skip if provider call limit reached — same stored-info fallback,
			// otherwise a free-tier per-provider call cap silently removes the
			// source from the header total (SMASH-1583).
			if (SBR_Feed_Saver_Manager::limit_provider_api_calls($request['provider'], $request['account_id'])) {
				$this->push_stored_source_info($data, $request, $type);
				continue;
			}

			// Apply language settings if applicable
			if (in_array($request['provider'], $this->providers_languages)) {
				$request['language'] = Util::get_api_call_language($this->settings);
			}

			// Fetch data from the appropriate provider
			$new_data = null;
			if ($request['provider'] === 'facebook') {
				// Check if Pro version is active (Facebook provider is Pro-only)
				if (!Util::sbr_is_pro() || !class_exists('\SmashBalloon\Reviews\Pro\Integrations\Providers\Facebook')) {
					$new_data = [
						'data' => [
							'error' => __('Facebook sources require Reviews Feed Pro.', 'reviews-feed')
						],
						'message' => __('Please upgrade to Reviews Feed Pro to display Facebook reviews.', 'reviews-feed')
					];
				} else {
					$new_data = \SmashBalloon\Reviews\Pro\Integrations\Providers\Facebook::get_facebook_info($type, $request);
				}
			} elseif ($request['provider'] === 'woocommerce') {
				// Check if Pro version is active (WooCommerce provider is Pro-only)
				if (!Util::sbr_is_pro() || !class_exists('\SmashBalloon\Reviews\Pro\Integrations\Providers\WooCommerce')) {
					$new_data = [
						'data' => [
							'error' => __('WooCommerce sources require Reviews Feed Pro.', 'reviews-feed')
						],
						'message' => __('Please upgrade to Reviews Feed Pro to display WooCommerce reviews.', 'reviews-feed')
					];
				} elseif (!function_exists('wc_get_product')) {
					// Check if WooCommerce plugin is active
					$new_data = [
						'data' => [
							'error' => __('WooCommerce plugin is not active.', 'reviews-feed')
						],
						'message' => __('Please activate WooCommerce to display reviews from this source.', 'reviews-feed')
					];
				} else {
					// WooCommerce is a local provider, fetch reviews directly from database
					$woocommerce = new \SmashBalloon\Reviews\Pro\Integrations\Providers\WooCommerce();
					$is_multi_product = strpos($request['account_id'], 'wc_multi_') === 0;

					if ($type === 'reviews') {
						if ($is_multi_product) {
							// Multi-product source: extract product IDs from info
							$product_ids = [];
							if (!empty($request['info']['products']) && is_array($request['info']['products'])) {
								foreach ($request['info']['products'] as $product_info) {
									if (!empty($product_info['id'])) {
										$product_ids[] = absint($product_info['id']);
									}
								}
							}

							if (!empty($product_ids)) {
								$reviews = $woocommerce->fetch_reviews_multi($product_ids);
								$normalized_reviews = $woocommerce->normalize_reviews_multi($reviews);
								$new_data = [
								'data' => [
									'reviews' => $normalized_reviews
								]
								];
							} else {
								$new_data = [
								'data' => [
									'error' => __('No valid products found in WooCommerce multi-product source.', 'reviews-feed')
								],
								'message' => __('The WooCommerce source has no valid products configured.', 'reviews-feed')
								];
							}
						} else {
							// Single product source
							$product = wc_get_product($request['account_id']);
							if ($product) {
								$reviews = $woocommerce->fetch_reviews($request['account_id']);
								$normalized_reviews = $woocommerce->normalize_reviews($reviews, $product);
								$new_data = [
								'data' => [
									'reviews' => $normalized_reviews
								]
								];
							} else {
								// Product not found or deleted
								$new_data = [
								'data' => [
									'error' => __('WooCommerce product not found or has been deleted.', 'reviews-feed')
								],
								'message' => sprintf(
									/* translators: %s: product ID */
									__('The WooCommerce product (ID: %s) no longer exists. Please update or remove this source.', 'reviews-feed'),
									esc_html($request['account_id'])
								)
								];
							}
						}
					} elseif ($type === 'sources') {
						if ($is_multi_product) {
							// Multi-product source: aggregate info from all products
							$product_ids = [];
							if (!empty($request['info']['products']) && is_array($request['info']['products'])) {
								foreach ($request['info']['products'] as $product_info) {
									if (!empty($product_info['id'])) {
										$product_ids[] = absint($product_info['id']);
									}
								}
							}

							if (!empty($product_ids)) {
								$new_data = [
								'data' => [
									'info' => $woocommerce->get_multi_source_info($product_ids, $request['account_id'], $request['info'])
								]
								];
							}
						} else {
							// Single product source
							$product = wc_get_product($request['account_id']);
							if ($product) {
								$new_data = [
								'data' => [
									'info' => $woocommerce->get_source_info($product)
								]
								];
							}
						}
					}
				}
			} elseif ($request['provider'] === 'edd') {
				// Check if Pro version is active (EDD provider is Pro-only)
				if (!Util::sbr_is_pro() || !class_exists('\SmashBalloon\Reviews\Pro\Integrations\Providers\EDD')) {
					$new_data = [
						'data' => [
							'error' => __('EDD sources require Reviews Feed Pro.', 'reviews-feed')
						],
						'message' => __('Please upgrade to Reviews Feed Pro to display EDD reviews.', 'reviews-feed')
					];
				} else {
					// EDD is a local provider, fetch reviews directly from database
					$edd_provider = new \SmashBalloon\Reviews\Pro\Integrations\Providers\EDD();

					// Check if EDD with reviews capability is active
					if (!$edd_provider->is_edd_active()) {
						// Provide specific error based on what's missing
						if ($edd_provider->is_edd_core_only_active()) {
							// EDD core is active but Reviews extension is missing
							$new_data = [
								'data' => [
									'error' => __('EDD Reviews extension is not active.', 'reviews-feed')
								],
								'message' => __('Please install and activate the EDD Reviews extension to display download reviews.', 'reviews-feed')
							];
						} else {
							// EDD core is not active
							$new_data = [
								'data' => [
									'error' => __('Easy Digital Downloads plugin is not active.', 'reviews-feed')
								],
								'message' => __('Please activate Easy Digital Downloads to display reviews from this source.', 'reviews-feed')
							];
						}
					} else {
						// EDD is fully active - fetch reviews
						$is_multi_download = strpos($request['account_id'], 'edd_multi_') === 0;

						if ($type === 'reviews') {
							if ($is_multi_download) {
								// Multi-download source: extract download IDs from info
								$download_ids = [];
								if (!empty($request['info']['downloads']) && is_array($request['info']['downloads'])) {
									foreach ($request['info']['downloads'] as $download_info) {
										if (!empty($download_info['id'])) {
											$download_ids[] = absint($download_info['id']);
										}
									}
								}

								if (!empty($download_ids)) {
									$reviews = $edd_provider->fetch_reviews_multi($download_ids);
									$normalized_reviews = $edd_provider->normalize_reviews_multi($reviews);
									$new_data = [
										'data' => [
											'reviews' => $normalized_reviews
										]
									];
								} else {
									$new_data = [
										'data' => [
											'error' => __('No valid downloads found in EDD multi-download source.', 'reviews-feed')
										],
										'message' => __('The EDD source has no valid downloads configured.', 'reviews-feed')
									];
								}
							} else {
								// Single download source
								$download = get_post($request['account_id']);
								if ($download && $download->post_type === 'download') {
									$reviews = $edd_provider->fetch_reviews($request['account_id']);
									$normalized_reviews = $edd_provider->normalize_reviews($reviews, $download);
									$new_data = [
										'data' => [
											'reviews' => $normalized_reviews
										]
									];
								} else {
									// Download not found or deleted
									$new_data = [
										'data' => [
											'error' => __('EDD download not found or has been deleted.', 'reviews-feed')
										],
										'message' => sprintf(
											/* translators: %s: download ID */
											__('The EDD download (ID: %s) no longer exists. Please update or remove this source.', 'reviews-feed'),
											esc_html($request['account_id'])
										)
									];
								}
							}
						} elseif ($type === 'sources') {
							if ($is_multi_download) {
								// Multi-download source: aggregate info from all downloads
								$download_ids = [];
								if (!empty($request['info']['downloads']) && is_array($request['info']['downloads'])) {
									foreach ($request['info']['downloads'] as $download_info) {
										if (!empty($download_info['id'])) {
											$download_ids[] = absint($download_info['id']);
										}
									}
								}

								if (!empty($download_ids)) {
									$new_data = [
										'data' => [
											'info' => $edd_provider->get_multi_source_info($download_ids, $request['account_id'], $request['info'])
										]
									];
								}
							} else {
								// Single download source
								$download = get_post($request['account_id']);
								if ($download && $download->post_type === 'download') {
									$new_data = [
										'data' => [
											'info' => $edd_provider->get_source_info($download)
										]
									];
								}
							}
						}
					}
				}
			} else {
				$remote_request = new RemoteRequest($request['provider'], $request, $type);
				$new_data = $remote_request->fetch();
			}

			// SMASH-2408: one decision point for what this fetch means for the source. The shapes nothing below reports
			// (an empty or non-JSON 200, data with no reviews, a Facebook timeout) are provider failures: recorded, never shown.
			$hidden = false;
			if ($type === 'reviews') {
				$outcome = SourceFetchOutcome::classify($new_data, (string) ($request['provider'] ?? ''), Util::sbr_is_pro());
				$this->record_fetch_state($request, $outcome);
				// Recorded for the retry and the visitor-side empty state, never shown: we monitor providers ourselves.
				$hidden = SourceFetchOutcome::is_provider_failure($outcome);
				if ($hidden) {
					$this->hidden_failures++;
				} elseif ($outcome['outcome'] === SourceFetchOutcome::FAILED && $this->is_unreported_failure($new_data)) {
					$this->add_relay_error(array('id' => $outcome['id']), $request);
				}
			}

			// SMASH-1610: SBRelay::call() returns a refused request as the bare error envelope
			// (`id`, `success: false`, no `data` key), so the branch below used to drop it silently.
			if ($type === 'reviews' && $this->is_relay_error_envelope($new_data)) {
				if (!$hidden) {
					$this->add_relay_error($new_data, $request);
				}
				continue;
			}

			// If no data was returned, fall back to stored source info for header requests
			if (!isset($new_data['data'])) {
				if ($type === 'sources' && !empty($request['info'])) {
					$fallback_info = is_string($request['info']) ? json_decode($request['info'], true) : $request['info'];
					if (!empty($fallback_info) && is_array($fallback_info)) {
						array_push($data, ['info' => $fallback_info]);
					}
				}
				continue;
			}

			// Handle errors — for source requests, fall back to stored info
			if (! empty($new_data['data']['error'])) {
				$used_fallback = false;
				if ($type === 'sources' && !empty($request['info'])) {
					$fallback_info = is_string($request['info']) ? json_decode($request['info'], true) : $request['info'];
					if (!empty($fallback_info) && is_array($fallback_info)) {
						array_push($data, ['info' => $fallback_info]);
						$used_fallback = true;
					}
				}
				$message = ! empty(( $new_data['message'] )) ? wp_strip_all_tags($new_data['message']) : 'An error has occurred when fetching new reviews';
				if (is_array($new_data['data']['error'])) {
					$message .= '<br>';
					foreach ($new_data['data']['error'] as $key => $value) {
						$message .= '<br>' . $key . ': ' . wp_strip_all_tags($value);
					}
				}
				$message .= '<br><br>';
				$message .= self::source_affected_sentence(wp_strip_all_tags($request['name']), wp_strip_all_tags($request['provider']));
				$message .= '<br><br>';
				$this->add_error($message, self::troubleshoot_directions());
				$this->tag_last_error($request);
				// For source requests: always skip the normal data push after error handling
				// (error structures lack 'info' key and would break update_header_cache)
				// For review requests: preserve original fall-through behavior
				if ($type === 'sources') {
					continue;
				}
			}

			// Relay master sends error maps in data.reviews (a refused key, a WordPress.org scrape exception); cached, each became a blank review (SMASH-2382).
			if ($type === 'reviews' && SourceFetchOutcome::is_error_map($new_data)) {
				continue;
			}

			$new_data = $this->add_source_to_post_set($request, $new_data);
			$to_push = $type === 'reviews' ? [
				'provider_id' => $request['account_id'],
				'data' => $new_data['data']
			] : $new_data['data'];
			array_push($data, $to_push);
		}

		return $data;
	}

	/**
	 * Did one of this feed's sources fail? Only the classifier's FAILED counts — the state record_fetch_state()
	 * stored earlier or mirrored this request — never any relay error: `noReviewsFound` is a relay error that
	 * means an honestly empty source, and a quota refusal is about the site. FeedDisplay uses it to tell a broken
	 * empty feed from an honestly empty one. SMASH-2410.
	 *
	 * @return bool
	 */
	public function has_failed_source()
	{
		$sources = is_array($this->settings) && isset($this->settings['sources']) && is_array($this->settings['sources'])
			? $this->settings['sources']
			: array();
		foreach ($sources as $source) {
			$raw = is_array($source) && isset($source['error']) && is_string($source['error']) ? $source['error'] : '';
			if (SourceFetchOutcome::decode_state($raw) !== null) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Store a reviews fetch's outcome on the source row (`sources.error`), only when it changes. SMASH-2408.
	 *
	 * Shape: {id, scope, attempts, since}. `scope` is relay (the relay itself failed: the same for every source),
	 * config (a local provider not active / deleted, Pro required — never a reconnect) or source. No relay text is
	 * stored: it can echo request input (SMASH-2031). `since` survives repeated failures.
	 *
	 * @param array                                            $request Hydrated source.
	 * @param array{outcome: string, id: string, scope: string} $outcome SourceFetchOutcome::classify().
	 * @return void
	 */
	private function record_fetch_state(array $request, array $outcome)
	{
		if (empty($request['account_id']) || empty($request['provider'])) {
			return;
		}

		$raw    = isset($request['error']) && is_string($request['error']) ? $request['error'] : '';
		$stored = SourceFetchOutcome::decode_state($raw);
		$state  = $outcome['outcome'];

		if ($state === SourceFetchOutcome::FETCHED) {
			self::$run_fetched[ (string) $request['account_id'] ] = true;
		}
		if ($state === SourceFetchOutcome::FETCHED || $state === SourceFetchOutcome::AMBIGUOUS) {
			if ($raw !== '') {
				(new DB())->source_set_fetch_state($request['account_id'], $request['provider'], '');
				$this->remember_fetch_state($request, '');
			}
			return;
		}
		if ($state !== SourceFetchOutcome::FAILED) {
			return;
		}

		$scope = $outcome['scope'];
		if ($stored !== null && $stored['id'] === $outcome['id'] && $stored['scope'] === $scope) {
			return;
		}

		$error = wp_json_encode(array(
			'id'       => $outcome['id'],
			'scope'    => $scope,
			// Counted by the cron retry (FailedSourceRetry, SMASH-2409), not here: a repeat failure keeps it.
			'attempts' => $stored !== null ? $stored['attempts'] : 0,
			'since'    => $stored !== null ? $stored['since'] : time(),
		));
		(new DB())->source_set_fetch_state($request['account_id'], $request['provider'], (string) $error);
		$this->remember_fetch_state($request, (string) $error);
	}

	/**
	 * Mirror a written state onto this request's hydrated source, so the same render reads what was just found
	 * (FeedDisplay asks has_failed_source() after the fetch). SMASH-2410.
	 *
	 * @param array  $request Hydrated source.
	 * @param string $error   The value written.
	 * @return void
	 */
	private function remember_fetch_state(array $request, $error)
	{
		if (!is_array($this->settings) || !isset($this->settings['sources']) || !is_array($this->settings['sources'])) {
			return;
		}
		$account_id = $request['account_id'] ?? null;
		$provider   = $request['provider'] ?? null;
		foreach ($this->settings['sources'] as $key => $source) {
			if (is_array($source) && ($source['account_id'] ?? null) === $account_id && ($source['provider'] ?? null) === $provider) {
				$this->settings['sources'][ $key ]['error'] = $error;
			}
		}
	}

	/**
	 * A failed answer no other branch reports: not a relay envelope (add_relay_error) and no `data.error` (add_error).
	 *
	 * @param mixed $response
	 * @return bool
	 */
	private function is_unreported_failure($response)
	{
		if ($this->is_relay_error_envelope($response)) {
			return false;
		}

		return !(is_array($response) && isset($response['data']) && is_array($response['data']) && !empty($response['data']['error']));
	}

	/**
	 * Second sentence of a fetch error, shared by the relay-refusal and `data.error` branches. Not escaped.
	 *
	 * @param string $source_name
	 * @param string $provider
	 * @return string
	 */
	private static function source_affected_sentence($source_name, $provider)
	{
		/* translators: 1: source name, 2: provider name */
		return sprintf(__('This is affecting the source %s for %s. New reviews will not be fetched until this is resolved.', 'reviews-feed'), $source_name, $provider);
	}

	/**
	 * Directions HTML for a fetch error: the error message reference link.
	 *
	 * @return string
	 */
	private static function troubleshoot_directions()
	{
		/* translators: 1: opening link tag, 2: closing link tag */
		return sprintf(__('Troubleshoot by visiting %serror message reference page%s.', 'reviews-feed'), '<a href="https://smashballoon.com/doc/reviews-feed-error-message-reference/?reviews&utm_campaign=reviews-pro&utm_source=feed&utm_medium=apierror&utm_content=Error%20Message%20Reference" target="_blank" rel="noopener noreferrer">', '</a>');
	}

	/**
	 * Relay error ids are camelCase identifiers; keep the case, drop anything else.
	 *
	 * @param mixed $id
	 * @return string
	 */
	private static function clean_error_id($id)
	{
		return is_string($id) ? (string) preg_replace('/[^A-Za-z0-9_-]/', '', $id) : '';
	}

	/**
	 * A refused relay request as SBRelay::call() returns it: an `id`, no `data`, not successful.
	 *
	 * @param mixed $response
	 * @return bool
	 */
	private function is_relay_error_envelope($response)
	{
		return is_array($response)
			&& ! isset($response['data'])
			&& isset($response['id']) && is_string($response['id']) && $response['id'] !== ''
			&& ( $response['success'] ?? false ) !== true;
	}

	/**
	 * Our text for a provider refusing the client's own API key (SMASH-1686), or null. sb-relay's reviewsError carries the
	 * provider's error code as `status` (Reviews/Yelp.php); it is matched here, never echoed.
	 *
	 * @param string $provider The source's provider.
	 * @param mixed  $status   The envelope's `status`.
	 * @return string|null
	 */
	private static function provider_key_reason($provider, $status)
	{
		$reasons = array(
			'yelp' => array(
				'TRIAL_EXPIRED'             => __('Yelp stopped answering for this source because the free trial on your Yelp API key has ended. Upgrade your plan on Yelp, or add a key from a Yelp account with an active plan under Settings, Manage API Keys.', 'reviews-feed'),
				'UNAUTHORIZED_ACCESS_TOKEN' => __('Yelp no longer accepts your Yelp API key. Create a new key on Yelp and add it under Settings, Manage API Keys.', 'reviews-feed'),
			),
		);

		return is_string($status) ? ( $reasons[ $provider ][ $status ] ?? null ) : null;
	}

	/**
	 * What a licence refusal means and what to do (SMASH-1787 gap 1). Keyed by the relay's `licenseIssueCode`
	 * (SMASH-2794), else by its fixed `licenseIssue` strings for an older relay (sb-relay
	 * LimitReviewsRequest::limitReviewsLicense()); neither is ever shown.
	 * The relay refuses on the licence stored for the site, not the edition, so Free gets steps its Settings can do.
	 *
	 * @param mixed $issue The envelope's `licenseIssue`.
	 * @param mixed $code  The envelope's `licenseIssueCode`; absent on a relay that predates it.
	 * @return string
	 */
	private static function license_refusal_reason($issue, $code = null)
	{
		if (! Util::sbr_is_pro()) {
			return __("This site is still linked to a Reviews Feed Pro license that can't be used right now, so new reviews can't be fetched for this source. If that license has expired, renew it from your Smash Balloon account. Then go to Reviews Feed > Settings, enter the license key under License Key on the General tab, and click Install Pro. After that, open the Feeds tab and click Clear All Caches.", 'reviews-feed');
		}
		// Settings is only in the menu while check_license_valid() (SBR_Settings_Builder::__construct()); in that case
		// All Feeds shows the key field, prefilled with any saved key (DashboardScreen.js, LicenseFlowScreen.js).
		if (! check_license_valid()) {
			return __("Your license isn't active in the plugin on this site, so new reviews can't be fetched for this source. If it has expired, renew it from your Smash Balloon account first. Then go to Reviews Feed > All Feeds, check or paste your key under Activate your plugin to get started, and click Activate. After that, go to Reviews Feed > Settings, open the Feeds tab and click Clear All Caches.", 'reviews-feed');
		}
		$by_text = array(
			'License is expired'                      => 'expired',
			'License is deactivated for this website' => 'deactivated',
		);
		if (! in_array($code, array( 'expired', 'deactivated', 'unknown' ), true)) {
			$code = is_string($issue) ? ( $by_text[ $issue ] ?? 'unknown' ) : 'unknown';
		}
		if ($code === 'expired') {
			return __("Your Reviews Feed Pro license has expired, so new reviews can't be fetched for this source. Renew it from your Smash Balloon account. If you have already renewed, go to Reviews Feed > Settings. On the General tab, under License Key, click Deactivate if you see it, then Activate. After that, open the Feeds tab and click Clear All Caches.", 'reviews-feed');
		}
		if ($code === 'deactivated') {
			return __("Your license isn't active on this site, so new reviews can't be fetched for this source. Go to Reviews Feed > Settings. On the General tab, under License Key, click Deactivate if you see it, then Activate. After that, open the Feeds tab and click Clear All Caches.", 'reviews-feed');
		}

		return __("The reviews server couldn't confirm your license for this site, so new reviews can't be fetched for this source. Go to Reviews Feed > Settings. On the General tab, under License Key, click Deactivate if you see it, then Activate. After that, open the Feeds tab and click Clear All Caches.", 'reviews-feed');
	}

	/**
	 * Record a relay refusal as a feed error carrying its id (SMASH-1610).
	 *
	 * The text is ours, keyed by id, not the relay's `message`: relay strings can echo request input.
	 * relayUnreachable / relayServerError carry a message SBRelay itself wrote, so that one is reused.
	 *
	 * @param array $response Relay error envelope.
	 * @param array $request  Hydrated source.
	 * @return void
	 */
	private function add_relay_error(array $response, $request)
	{
		$error_id = self::clean_error_id($response['id'] ?? '');
		if ($error_id === '') {
			$error_id = 'relayError';
		}

		$key_reason = $error_id === 'reviewsError'
			? self::provider_key_reason((string) ($request['provider'] ?? ''), $response['status'] ?? null)
			: null;

		if ($error_id === 'reviewsLicenseNotValid') {
			$reason = self::license_refusal_reason($response['licenseIssue'] ?? null, $response['licenseIssueCode'] ?? null);
		} elseif ($error_id === 'freeReviewsLimitExceeded') {
			// Provider-neutral on purpose: this also fires for sources with no API-key field (Trustpilot, sb-relay LimitReviewsRequest).
			$reason = __("This source has reached the number of reviews the plugin can fetch on your current plan, so new reviews can't be fetched for it right now.", 'reviews-feed');
		} elseif ($key_reason !== null) {
			$reason = $key_reason;
		} elseif (in_array($error_id, array( 'relayUnreachable', 'relayServerError' ), true) && ! empty($response['message']) && is_string($response['message'])) {
			$reason = wp_strip_all_tags($response['message']);
		} else {
			/* translators: %s: error code returned by the reviews server */
			$reason = sprintf(__("The reviews server couldn't fetch reviews for this source (%s).", 'reviews-feed'), $error_id);
		}

		$source_name = wp_strip_all_tags((string) ($request['name'] ?? ''));
		$provider    = wp_strip_all_tags((string) ($request['provider'] ?? ''));

		$message  = esc_html($reason) . '<br><br>';
		$message .= esc_html(self::source_affected_sentence($source_name, $provider));
		$message .= '<br><br>';

		$this->add_error(
			$message,
			self::troubleshoot_directions(),
			$error_id,
			$source_name !== '' ? $source_name . ': ' . $reason : $reason
		);
		$this->tag_last_error($request);
	}

	/**
	 * Name the source an error is about, so a retry of other sources keeps it (SMASH-2918). Not rendered.
	 *
	 * @param mixed $request The hydrated source request.
	 */
	private function tag_last_error($request): void
	{
		$last = array_key_last($this->statuses['errors']);
		if ($last !== null && is_array($this->statuses['errors'][ $last ]) && is_array($request)) {
			$account                                         = (string) ($request['account_id'] ?? '');
			$this->statuses['errors'][ $last ]['account_id'] = $account;
			self::$run_errored[ $account ]                   = true;
		}
	}

	/**
	 * The errors to store after a fetch. A retry fetched only some sources (SMASH-2918), so a skipped source's stored
	 * error stands, except when this PHP run fetched that source with a FETCHED outcome and recorded no error for it:
	 * another feed's retry fixed it. A clear fetch state alone proves nothing (AMBIGUOUS clears it, a licence refusal
	 * never writes one, a header error is separate). A feed-level error, or one stored before errors named a source,
	 * is the run's to redo.
	 *
	 * @return array<int, mixed>
	 */
	private function errors_to_store(): array
	{
		$errors = is_array($this->get_errors()) ? $this->get_errors() : array();
		if ($this->only_sources === null) {
			return $errors;
		}
		$only   = $this->only_sources;
		$stored = $this->feed_cache->get('errors');
		$stored = is_string($stored) ? json_decode($stored, true) : $stored;
		$kept   = array_filter(
			is_array($stored) ? $stored : array(),
			function ($error) use ($only) {
				if (! is_array($error) || ! isset($error['account_id']) || $error['account_id'] === '') {
					return false;
				}
				$account = (string) $error['account_id'];
				$fixed   = isset(self::$run_fetched[ $account ]) && ! isset(self::$run_errored[ $account ]);

				return ! in_array($account, $only, true) && ! $fixed;
			}
		);

		return array_merge(array_values($kept), $errors);
	}

	public function add_source_to_post_set($source, $post_set)
	{
		// `reviews` must be a real list before we iterate. On an error-shaped
		// payload the container can itself be a scalar (e.g. 'reviews' => 'error
		// message'); `isset($reviews[0])` alone is fooled by string-offset
		// semantics (isset($str[0]) is true), which would make the foreach below
		// emit a "foreach() argument must be of type array|object" warning. Guard
		// that it's an array first (SMASH-1578 / PR #478 review).
		if (! is_array($post_set['data']['reviews'] ?? null) || ! isset($post_set['data']['reviews'][0])) {
			return $post_set;
		}
		foreach ($post_set['data']['reviews'] as $index => $review) {
			// Skip non-array entries from a malformed/error-shaped payload
			// (SMASH-1578): the write below assigns a 'source' offset, which on a
			// scalar (string) entry is a fatal TypeError on PHP 8.0+. This runs
			// upstream of cache_single_posts_from_set, so it must guard too.
			if (! is_array($review)) {
				continue;
			}
			$post_set['data']['reviews'][ $index ]['source'] = array(
				'id' => $source['info']['id'] ?? $source['account_id'] ?? '',
				'url' => $source['info']['url'] ?? '',
			);
		}

		return $post_set;
	}

	public function get_post_set_page($page = 1)
	{
		if ($this->is_single_manual_review()) {
			return [
				$this->hydrate_single_manual_review($this->settings['singleManualReviewContent'])
			];
		}

		$posts = $this->get_posts();
		$max = $this->settings['numPostDesktop'];
		if ($this->settings['numPostTablet'] > $this->settings['numPostDesktop']) {
			$max = $this->settings['numPostTablet'];
		}
		if ($this->settings['numPostMobile'] > $this->settings['numPostTablet']) {
			$max = $this->settings['numPostMobile'];
		}

		$offset = ($page - 1) * $max;
		return is_array($posts) ? array_slice($posts, $offset, $max) : [];
	}

	public function is_last_page($page)
	{
		$posts = $this->get_posts();
		$posts_counts = count($posts);
		$posts_per_page = $this->settings['numPostDesktop'];
		if ($this->settings['numPostTablet'] > $this->settings['numPostDesktop']) {
			$posts_per_page = $this->settings['numPostTablet'];
		}
		if ($this->settings['numPostMobile'] > $this->settings['numPostTablet']) {
			$posts_per_page = $this->settings['numPostMobile'];
		}
		$posts_per_page = (int) $posts_per_page;
		return $posts_counts <= ($page * $posts_per_page);
	}

	public function hydrate_sources()
	{

		if (!is_array($this->settings['sources'])) {
			$this->settings['sources'] = explode(',', $this->settings['sources']);
		}

		$db_sources = SBR_Sources::get_sources_list([
		  'id' => $this->settings['sources']
		]);

		$hydrated_sources = array();
		foreach ($this->settings['sources'] as $single_source) {
			foreach ($db_sources as $db_source) {
				if (
					!is_array($single_source)
					&& !empty($db_source['account_id'])
					&& (string) $db_source['account_id'] === $single_source
				) {
					$final_source = $db_source;
					$final_source['business'] = $db_source['account_id'];
					if (!empty($final_source['info'])) {
						$decoded = json_decode($final_source['info'], true);
						// Handle malformed JSON by setting empty array to prevent null access errors
						$final_source['info'] = is_array($decoded) ? $decoded : [];
					} else {
						// Ensure info is always an array even when empty/falsy
						$final_source['info'] = [];
					}
					if ($final_source['provider'] === 'google') {
						$final_source['lang'] = $this->settings['apiCallLanguage'];
					}
					$hydrated_sources[] = $final_source;
				}
			}
		}

		$this->settings['sources'] = $hydrated_sources;
	}

	protected function get_db_lang($provider_id)
	{
		$settings = $this->get_settings();
		if ('google' === $this->provider_for_provider_id($provider_id)) {
			return $settings['apiCallLanguage'];
		}

		return '';
	}


	protected function provider_for_provider_id($provider_id)
	{
		foreach ($this->settings['sources'] as $single_source) {
			if ($provider_id === $single_source['account_id']) {
				return $single_source['provider'];
			}
		}

		return '';
	}

	public function filter_posts($posts, $settings, $moderatePosts = false)
	{

		$filtered_posts = [];

		$is_star_filters = isset($settings['includedStarFilters']) && sizeof($settings['includedStarFilters']) > 0 ? true : false;
		$is_includeword = isset($settings['includeWords']) && !empty($settings['includeWords']) ? true : false;
		$is_excludeword = isset($settings['excludeWords']) && !empty($settings['excludeWords']) ? true : false;

		$is_sortbydate = isset($settings['sortByDateEnabled']) && !empty($settings['sortByDateEnabled']) && $settings['sortByDateEnabled'] == true ? true : false;
		$is_sortbyrating = isset($settings['sortByRatingEnabled']) && !empty($settings['sortByRatingEnabled']) && $settings['sortByRatingEnabled'] == true ? true : false;
		$is_randomize = isset($settings['sortRandomEnabled']) && !empty($settings['sortRandomEnabled']) && $settings['sortRandomEnabled'] == true ? true : false;

		$is_minchar = isset($settings['filterCharCountMin']) && !empty($settings['filterCharCountMin']) ? true : false;
		$is_maxchar = isset($settings['filterCharCountMax']) && !empty($settings['filterCharCountMax']) ? true : false;

		$sort_by_date = $settings['sortByDate'];
		$sort_by_rating = $settings['sortByRating'];

		$includewords = $is_includeword ? explode(',', $settings['includeWords']) : [];
		$excludewords = $is_excludeword ? explode(',', $settings['excludeWords']) : [];


		foreach ($posts as $post) {
			if (!is_null($post)) {
				$keep_post = false;
				//Work Around for facebook Positive / Negative Reviews
				if (!empty($post['provider']['name']) && $post['provider']['name'] === 'facebook') {
					if (in_array($post['rating'], [ 'positive', 'negative' ])) {
						$post['rating'] = $post['rating'] === 'positive' ? 5 : 1;
					}
				}

				$passes_star_filter = !$is_star_filters || ($is_star_filters && (isset($post['rating']) && in_array($post['rating'], $settings['includedStarFilters']))) ? true : false;
				$has_includeword = false;
				$has_excludeword = false;

				$passes_word_filter = false;
				$passes_moderation = true;


				if ($is_includeword && !empty($includewords)) {
					foreach ($includewords as $includeword) {
						if (strpos(strtolower($post['text']), strtolower($includeword)) !== false) {
							$has_includeword = true;
						}
					}
				}

				if ($is_excludeword && !empty($excludewords)) {
					foreach ($excludewords as $excludeword) {
						if (strpos(strtolower($post['text']), strtolower($excludeword)) !== false) {
							$has_excludeword = true;
						}
					}
				}

				if (!empty($excludewords) && !empty($includewords)) {
					$passes_word_filter = $has_includeword && !$has_excludeword;
				} elseif (!empty($includewords)) {
					$passes_word_filter = $has_includeword;
				} else {
					$passes_word_filter = !$has_excludeword;
				}


				if ($moderatePosts === true && isset($settings['moderationEnabled']) && $settings['moderationEnabled'] === true) {
					$moderation_ids = isset($settings['moderationType']) && $settings['moderationType'] === 'allow' ? $settings['moderationAllowList'] : $settings['moderationBlockList'];
					if ($settings['moderationType'] === 'allow') {
						$passes_moderation = in_array($post['review_id'], $moderation_ids);
					}
					if ($settings['moderationType'] === 'block') {
						$passes_moderation = !in_array($post['review_id'], $moderation_ids);
					}
				}

				//Max Length and Min Length checking
				$text_length = strlen($post['text']);
				$passes_minchar_filter = ( !$is_minchar || ( $is_minchar && $text_length >= intval($settings['filterCharCountMin']) ) ) ? true : false;
				$passes_maxchar_filter = ( !$is_maxchar || ( $is_maxchar && $text_length <= intval($settings['filterCharCountMax']) ) ) ? true : false;


				if ($passes_star_filter === true && $passes_word_filter && $passes_moderation && $passes_minchar_filter && $passes_maxchar_filter) {
					$keep_post = true;
				}

				// $keep_post = apply_filters( 'sbr_passes_filter', $keep_post, $post, $settings );
				if ($keep_post) {
					$filtered_posts[] = $post;
				}
			}
		}

		if (!$is_randomize) {
			if ($is_sortbydate && !$is_sortbyrating) {
				$filtered_posts = $this->sort_array_bydate($filtered_posts, $sort_by_date);
			}

			if ($is_sortbyrating && !$is_sortbydate) {
				$filtered_posts = $this->sort_array_byrating($filtered_posts, $sort_by_rating);
			}

			if ($is_sortbyrating && $is_sortbydate) {
				$filtered_posts = $this->sort_array_byrating_and_date($filtered_posts, $sort_by_rating, $sort_by_date);
			}
		}

		return $filtered_posts;
	}


	public function sort_array_bydate($posts, $type = 'latest')
	{
		usort($posts, function ($a, $b) use ($type) {
			return $type == 'latest' ? $b['time'] <=> $a['time'] : $a['time'] <=> $b['time'];
		});
		return $posts;
	}

	public function sort_array_byrating($posts, $type = 'lowest')
	{
		usort($posts, function ($a, $b) use ($type) {
			return $type == 'highest' ? $b['rating'] <=> $a['rating'] : $a['rating'] <=> $b['rating'];
		});
		return $posts;
	}

	public function sort_array_byrating_and_date($posts, $rating_type = 'lowest', $date_type = 'latest')
	{
		usort($posts, function ($a, $b) use ($rating_type, $date_type) {
			if ($a['rating'] === $b['rating']) {
				return $date_type == 'latest' ? $b['time'] <=> $a['time'] : $a['time'] <=> $b['time'];
			}
			return $rating_type == 'highest' ? $b['rating'] <=> $a['rating'] : $a['rating'] <=> $b['rating'];
		});
		return $posts;
	}

	public function get_posts_for_moderation()
	{
		$settings = $this->get_settings();
		$aggregator = new PostAggregator();
		// Pass limit from settings (default 150 for backward compatibility)
		$limit = isset($settings['numPostDesktop']) ? max(150, (int) $settings['numPostDesktop']) : 150;
		// SMASH-2407: the same sources posts_from_db() rendered from, so a feed shown in its stored language can be moderated.
		$posts = $aggregator->db_post_set($this->db_read_sources($aggregator), null, $limit);
		$posts = $aggregator->normalize_db_post_set($posts);
		$post_set = $this->filter_posts($posts, $settings);
		return $post_set;
	}

	public function hydrate_single_manual_review($review)
	{
		return [
			'review_id'		=> uniqid(),
			'text' 			=> $review['content'],
			'rating' 		=> $review['rating'],
			'time' 			=> $review['time'],
			'reviewer' 		=> [
					'name' 		=> $review['name'],
					'avatar' 	=> $review['avatar']
			],
			'provider'		=> [
				'name' => $review['provider']
			]
		];
	}

	public function is_init_wpml()
	{
		return false;
	}

}
