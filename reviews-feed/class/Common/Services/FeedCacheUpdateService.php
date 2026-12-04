<?php

/**
 * Feed Cache Update Service
 */

namespace SmashBalloon\Reviews\Common\Services;

if (! defined('ABSPATH')) {
	exit;
}

use SmashBalloon\Reviews\Common\AuthorizationStatusCheck;
use SmashBalloon\Reviews\Common\FeedCacheUpdater;
use SmashBalloon\Reviews\Common\RelayResponseCache;
use Smashballoon\Stubs\Services\ServiceProvider;


class FeedCacheUpdateService extends ServiceProvider {
	public const CACHES_TABLE_NAME = 'sbr_feed_caches';

	public const CRON_JOB_ADDITIONAL_BATCH = 'sbr_cron_additional_batch';

	public const CRON_JOB_NAME = 'sbr_feed_update';

	const RESULTS_PER_PAGE = 20;

	const RESULTS_PER_CRON_UPDATE = 10;

	/** Upper bound for the `sbr_feed_update_batch_size` filter, so one tick can't fan out into a burst of upstream calls. */
	const MAX_RESULTS_PER_CRON_UPDATE = 25;

	/** Upper bound for the `sbr_feed_update_interval` filter. */
	const MAX_UPDATE_INTERVAL = 30 * DAY_IN_SECONDS;

	/**
	 * A feed counts as stale this much before its interval ends. `last_updated` is written during a tick (follow-up
	 * batches run minutes later), so without it the tick exactly one interval later skips the feed for another hour.
	 * It covers the first ~6 follow-up batches (60 feeds at the default size); a feed written later in a run refreshes
	 * an hour late once, then sorts first (oldest-first query).
	 */
	const STALENESS_TOLERANCE = 30 * MINUTE_IN_SECONDS;

	/**
	 * @var AuthorizationStatusCheck
	 */
	private $auth_check;

	/**
	 * The batch size do_updates() read for this run, so the query uses the same one; null outside a run.
	 *
	 * @var int|null
	 */
	private $run_size = null;

	public function register()
	{
		add_shortcode('reviews-feed-cron-simulator', array( $this, 'init' ));
		add_action(self::CRON_JOB_NAME, array( $this, 'init' ));
		add_action(self::CRON_JOB_ADDITIONAL_BATCH, array( $this, 'init_additional_batch' ));

		add_action('sbr_before_shortcode_render', array( $this, 'maybe_check_cron_schedule' ));
	}

	public function init()
	{
		$this->auth_check = new AuthorizationStatusCheck();
		if ($this->should_do_updates()) {
			$this->auth_check->update_status(
				[ 'last_cron_update' => time() ]
			);
			$this->do_updates();
		}
	}

	public function init_additional_batch()
	{
		$this->do_updates();
	}

	/**
	 * Every hourly tick runs: each feed's own staleness (update_interval(), in feed_caches_query()) is the cadence.
	 * A run-level gate on the same interval would leave a feed refreshed late in one run short of stale at the next.
	 *
	 * @return bool
	 */
	public function should_do_updates(): bool
	{
		return true;
	}

	/**
	 * Seconds a feed's cache stays fresh for the background refresh: the licence tier's frequency (24h, 12h on
	 * Elite), which is what Settings → Manage Caching tells the site owner (SMASH-1986).
	 *
	 * @return int
	 */
	public static function update_interval()
	{
		$default = (int) (new AuthorizationStatusCheck())->get_update_frequency();

		/**
		 * Filter how long, in seconds, a feed's reviews stay fresh before the background refresh fetches them again.
		 * Each refresh asks the review server once per source, so on a site using its own Google API key a shorter
		 * interval means more billed Google requests. Values under an hour are raised to an hour (the cron is hourly),
		 * values over 30 days lowered to 30 days. Above two days, a visitor's page load refreshes the feed first (its
		 * own 2-day cache, ShortcodeService).
		 *
		 * @param int $interval Default 86400, or 43200 on Elite.
		 *
		 * @since 2.20.0
		 */
		$interval = apply_filters('sbr_feed_update_interval', $default);
		if (! is_numeric($interval) || (int) $interval <= 0) {
			return $default;
		}

		// The bound keeps the query's threshold a valid DATETIME; a huge value would make gmdate() write a negative year.
		return min(self::MAX_UPDATE_INTERVAL, max(HOUR_IN_SECONDS, (int) $interval));
	}

	/**
	 * Feeds refreshed per cron tick, clamped to 1..MAX_RESULTS_PER_CRON_UPDATE.
	 *
	 * @return int
	 */
	public static function batch_size()
	{
		/**
		 * Filter how many feeds one background refresh tick updates. Ticks repeat every 5 minutes until no stale
		 * feed is left, so this paces the refresh; it does not change how often each feed refreshes.
		 *
		 * @param int $size Default 10, at most 25.
		 *
		 * @since 2.20.0
		 */
		$size = apply_filters('sbr_feed_update_batch_size', self::RESULTS_PER_CRON_UPDATE);
		if (! is_numeric($size) || (int) $size <= 0) {
			return self::RESULTS_PER_CRON_UPDATE;
		}

		return min(self::MAX_RESULTS_PER_CRON_UPDATE, (int) $size);
	}

	public function do_updates()
	{
		// SMASH-2663: the refresh asks the relay itself, and its answers replace what a builder session stored.
		RelayResponseCache::refresh_only();

		// Read once: the query's LIMIT, the retry budget and the follow-up check must agree even if the filter doesn't.
		$size           = self::batch_size();
		$this->run_size = $size;
		$caches         = $this->get_caches();
		$this->run_size = null;

		$this->updater($this->batch_with_retries($caches, new FailedSourceRetry(), $size))->do_updates();

		// The stale batch alone decides whether another one is needed.
		$num = count($caches);
		if ($num === $size) {
			// Schedule another batch in 5 minutes if needed
			wp_schedule_single_event(time() + 300, self::CRON_JOB_ADDITIONAL_BATCH);
		}
	}

	/**
	 * The stale batch plus the feeds holding a failed source that are due by their backoff (SMASH-2409): at most what
	 * is left of batch_size() (at least one), never a feed already in the batch.
	 *
	 * @param array<int, array<string, mixed>> $caches feed_caches_query() rows.
	 * @param int|null                         $size   This run's batch_size(); read again when not given.
	 * @return array<int, array<string, mixed>>
	 */
	public function batch_with_retries(array $caches, FailedSourceRetry $retry, ?int $size = null)
	{
		$size = $size ?? self::batch_size();
		$batch = $caches;
		// A WPML-suffixed row (`5_fr`) is feed 5: never refetch it twice in one run.
		$stale_ids = array_map(fn ($id) => preg_match('/^(\d+)/', is_scalar($id) ? (string) $id : '', $m) === 1 ? (int) $m[1] : 0, array_column($caches, 'feed_id'));
		// Within the cron's own per-tick budget; at least one, so retries never starve behind a full stale batch.
		$limit = max(1, $size - count($caches));
		$due  = $retry->schedule_retries($stale_ids, $limit);
		$only = $retry->retry_sources();
		foreach ($due as $feed_id) {
			// A retry refetches the failing sources only; the feed's healthy sources keep what they have (SMASH-2918).
			$batch[] = empty($only[ $feed_id ]) ? array('feed_id' => $feed_id) : array('feed_id' => $feed_id, 'only_sources' => $only[ $feed_id ]);
		}

		return $batch;
	}

	/**
	 * @param array<int, array<string, mixed>> $batch
	 * @return FeedCacheUpdater
	 */
	protected function updater(array $batch)
	{
		return new FeedCacheUpdater($batch);
	}

	public function get_caches()
	{
		return $this->feed_caches_query(array( 'cron_update' => true ));
	}

	public function feed_caches_query($args)
	{
		global $wpdb;
		$feed_cache_table_name = $wpdb->prefix . self::CACHES_TABLE_NAME;

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared -- Table name is safely constructed from $wpdb->prefix
		if (! isset($args['cron_update'])) {
			$sql = "
			SELECT * FROM $feed_cache_table_name;";
		} else {
			// Group by feed_id so each unique feed contributes ONE batch entry
			// instead of one entry per cache_type. `update_or_insert()` flags
			// both 'posts' and 'header' rows with `cron_update = 'yes'`, so a
			// feed with both rows stale was previously yielding two batch
			// entries, and FeedCacheUpdater::do_updates triggered a full
			// Feed::get_set_cache() per entry — fetching reviews + header
			// for the same feed twice in the same cron cycle. Customer
			// Google Places API spend was 2x what it needed to be.
			//
			// MIN(id) / MIN(last_updated) make the query strict-mode safe
			// when sql_mode includes ONLY_FULL_GROUP_BY; the LIMIT
			// (`batch_size()`) budget now yields that many
			// unique feeds per cron tick instead of half as many feeds
			// (when both rows for the same feed were stale).
			//
			// FeedCacheUpdater::do_updates only reads `feed_id` from each row,
			// so collapsing duplicates is invisible to the caller — same feeds
			// processed, half the HTTP fetches, no behavior change downstream.
			$sql = $wpdb->prepare(
				"
				SELECT MIN(id) AS id, feed_id, MIN(last_updated) AS last_updated
				FROM $feed_cache_table_name
				WHERE cron_update = 'yes'
				AND last_updated < %s
				GROUP BY feed_id
				ORDER BY last_updated ASC
				LIMIT %d;",
				gmdate('Y-m-d H:i:s', time() - self::update_interval() + self::STALENESS_TOLERANCE),
				$this->run_size ?? self::batch_size()
			);
		}
		$results = $wpdb->get_results($sql, ARRAY_A);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared
		return $results;
	}

	public function maybe_check_cron_schedule()
	{
		if (! sbr_current_user_can('manage_reviews_feed_options')) {
			return;
		}

		self::schedule_cron_job();
	}

	public static function schedule_cron_job()
	{
		if (! wp_next_scheduled(self::CRON_JOB_NAME)) {
			wp_schedule_event(time(), 'hourly', self::CRON_JOB_NAME);
		}
	}

}
