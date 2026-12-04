<?php

namespace SmashBalloon\Reviews\Tests\Unit;

require_once __DIR__ . '/Doubles/FeedCacheWpdbDouble.php';

use PHPUnit\Framework\TestCase;
use SmashBalloon\Reviews\Common\FeedCacheUpdater;
use SmashBalloon\Reviews\Common\Services\FeedCacheUpdateService;
use SmashBalloon\Reviews\Tests\Unit\Doubles\FeedCacheWpdbDouble;

/**
 * SMASH-1986: the background refresh honours the licence tier's frequency (24h, 12h on Elite) instead of a
 * hard-coded 12h floor, and the interval and per-tick batch can be filtered within bounds.
 */
class Smash1986FeedRefreshCadenceTest extends TestCase
{
	/** @var mixed */
	private $previous_wpdb;

	/** @var mixed */
	private $previous_options;

	/** @var mixed */
	private $previous_filters;

	/** @var mixed */
	private $previous_events;

	/** @var mixed */
	private $previous_single_events;

	protected function setUp(): void
	{
		parent::setUp();
		global $wpdb, $wp_options_mock, $wp_filter_mock, $wp_scheduled_events_mock;
		$this->previous_wpdb          = $wpdb;
		$this->previous_options       = $wp_options_mock;
		$this->previous_filters       = $wp_filter_mock;
		$this->previous_events        = $wp_scheduled_events_mock;
		$this->previous_single_events = $GLOBALS['wp_single_events_mock'] ?? null;

		$wpdb                             = new FeedCacheWpdbDouble();
		$wp_options_mock                  = [];
		$wp_filter_mock                   = [];
		$wp_scheduled_events_mock         = [];
		$GLOBALS['wp_single_events_mock'] = [];
	}

	protected function tearDown(): void
	{
		global $wpdb, $wp_options_mock, $wp_filter_mock, $wp_scheduled_events_mock;
		$wpdb                             = $this->previous_wpdb;
		$wp_options_mock                  = $this->previous_options;
		$wp_filter_mock                   = $this->previous_filters;
		$wp_scheduled_events_mock         = $this->previous_events;
		$GLOBALS['wp_single_events_mock'] = $this->previous_single_events;
		// do_updates() switches the process-wide cache into refresh-only mode.
		\SmashBalloon\Reviews\Common\RelayResponseCache::reset_request_state();

		parent::tearDown();
	}

	private function set_tier(int $tier): void
	{
		global $wp_options_mock;
		$wp_options_mock['sbr_statuses'] = ['license_tier' => $tier];
	}

	/** Seconds between now and the `last_updated <` threshold the cron query was bound with. */
	private function bound_staleness(): int
	{
		global $wpdb;
		( new FeedCacheUpdateService() )->feed_caches_query(['cron_update' => true]);

		return time() - (int) strtotime($wpdb->last_prepared_args[0] . ' UTC');
	}

	public function test_non_elite_feed_is_stale_after_24_hours_not_12(): void
	{
		$this->set_tier(1);

		$this->assertEqualsWithDelta(DAY_IN_SECONDS - FeedCacheUpdateService::STALENESS_TOLERANCE, $this->bound_staleness(), 5);
	}

	/**
	 * A feed written ten minutes into one tick (a follow-up batch) is picked up by the tick one interval later,
	 * not an hour after it.
	 */
	public function test_a_feed_refreshed_during_a_tick_is_due_on_the_tick_one_interval_later(): void
	{
		$this->set_tier(1);
		$threshold    = time() - $this->bound_staleness();
		$last_updated = time() - DAY_IN_SECONDS + 10 * MINUTE_IN_SECONDS;

		$this->assertTrue($last_updated < $threshold);
	}

	public function test_a_13_hour_old_feed_is_not_selected_below_elite(): void
	{
		$this->set_tier(2);
		$threshold = time() - $this->bound_staleness();

		$this->assertFalse(time() - 13 * HOUR_IN_SECONDS < $threshold, '13h old must not be older than the threshold');
		$this->assertTrue(time() - 25 * HOUR_IN_SECONDS < $threshold, '25h old must be selected');
	}

	public function test_elite_feed_is_stale_after_12_hours(): void
	{
		$this->set_tier(3);
		$threshold = time() - $this->bound_staleness();

		$this->assertEqualsWithDelta(12 * HOUR_IN_SECONDS - FeedCacheUpdateService::STALENESS_TOLERANCE, time() - $threshold, 5);
		$this->assertTrue(time() - 13 * HOUR_IN_SECONDS < $threshold, '13h old is selected on Elite');
	}

	public function test_interval_filter_sets_the_threshold(): void
	{
		global $wp_filter_mock;
		$this->set_tier(1);
		$wp_filter_mock['sbr_feed_update_interval'] = 2 * DAY_IN_SECONDS;

		$this->assertSame(2 * DAY_IN_SECONDS, FeedCacheUpdateService::update_interval());
		$this->assertEqualsWithDelta(2 * DAY_IN_SECONDS - FeedCacheUpdateService::STALENESS_TOLERANCE, $this->bound_staleness(), 5);
	}

	/** A huge value would make gmdate() write a negative-year threshold; it is held at 30 days. */
	public function test_interval_filter_above_30_days_is_lowered_to_30_days(): void
	{
		global $wp_filter_mock;
		$wp_filter_mock['sbr_feed_update_interval'] = PHP_INT_MAX;

		$this->assertSame(30 * DAY_IN_SECONDS, FeedCacheUpdateService::update_interval());
		$this->assertMatchesRegularExpression('/^\d{4}-/', (string) ( function () {
			global $wpdb;
			( new FeedCacheUpdateService() )->feed_caches_query(['cron_update' => true]);
			return $wpdb->last_prepared_args[0];
		} )());
	}

	public function test_interval_filter_below_an_hour_is_raised_to_an_hour(): void
	{
		global $wp_filter_mock;
		$wp_filter_mock['sbr_feed_update_interval'] = 60;

		$this->assertSame(HOUR_IN_SECONDS, FeedCacheUpdateService::update_interval());
	}

	/**
	 * @dataProvider invalid_values
	 * @param mixed $value
	 */
	public function test_invalid_interval_falls_back_to_the_tier_default($value): void
	{
		global $wp_filter_mock;
		$this->set_tier(1);
		$wp_filter_mock['sbr_feed_update_interval'] = $value;

		$this->assertSame(DAY_IN_SECONDS, FeedCacheUpdateService::update_interval());
	}

	/** @return array<string, array<int, mixed>> */
	public static function invalid_values(): array
	{
		return [
			'zero'       => [0],
			'negative'   => [-5],
			'string'     => ['daily'],
			'array'      => [[3600]],
		];
	}

	public function test_batch_size_filter_is_bound_into_the_query(): void
	{
		global $wpdb, $wp_filter_mock;
		$wp_filter_mock['sbr_feed_update_batch_size'] = 4;

		( new FeedCacheUpdateService() )->feed_caches_query(['cron_update' => true]);

		$this->assertSame(4, $wpdb->last_prepared_args[1]);
	}

	public function test_batch_size_is_clamped_to_the_maximum(): void
	{
		global $wp_filter_mock;
		$wp_filter_mock['sbr_feed_update_batch_size'] = 500;

		$this->assertSame(FeedCacheUpdateService::MAX_RESULTS_PER_CRON_UPDATE, FeedCacheUpdateService::batch_size());
	}

	/**
	 * @dataProvider invalid_values
	 * @param mixed $value
	 */
	public function test_invalid_batch_size_falls_back_to_the_default($value): void
	{
		global $wp_filter_mock;
		$wp_filter_mock['sbr_feed_update_batch_size'] = $value;

		$this->assertSame(FeedCacheUpdateService::RESULTS_PER_CRON_UPDATE, FeedCacheUpdateService::batch_size());
	}

	/** A full filtered batch chains the 5-minute follow-up; the default size of 10 would not. */
	public function test_a_full_filtered_batch_schedules_the_follow_up(): void
	{
		global $wpdb, $wp_filter_mock;
		$wp_filter_mock['sbr_feed_update_batch_size'] = 3;
		$wpdb->next_results = [
			['id' => 1, 'feed_id' => 1, 'last_updated' => '2026-01-01 00:00:00'],
			['id' => 2, 'feed_id' => 2, 'last_updated' => '2026-01-01 00:00:00'],
			['id' => 3, 'feed_id' => 3, 'last_updated' => '2026-01-01 00:00:00'],
		];

		$service = new class () extends FeedCacheUpdateService {
			protected function updater(array $batch)
			{
				return new class ($batch) extends FeedCacheUpdater {
					public function do_updates()
					{
					}
				};
			}
		};
		$service->do_updates();

		$hooks = array_column($GLOBALS['wp_single_events_mock'], 'hook');
		$this->assertContains(FeedCacheUpdateService::CRON_JOB_ADDITIONAL_BATCH, $hooks);
	}

	/**
	 * A filter that answers 3 first and 7 after: the run must use 3 everywhere. Re-reading it would put 7 in the LIMIT
	 * and, with 3 stale rows, skip the follow-up (3 !== 7).
	 */
	public function test_one_run_reads_the_batch_size_once(): void
	{
		global $wpdb, $wp_filter_mock;
		$calls = 0;
		$wp_filter_mock['sbr_feed_update_batch_size'] = function () use (&$calls) {
			return ++$calls === 1 ? 3 : 7;
		};
		$wpdb->next_results = [
			['id' => 1, 'feed_id' => 1, 'last_updated' => '2026-01-01 00:00:00'],
			['id' => 2, 'feed_id' => 2, 'last_updated' => '2026-01-01 00:00:00'],
			['id' => 3, 'feed_id' => 3, 'last_updated' => '2026-01-01 00:00:00'],
		];

		$service = new class () extends FeedCacheUpdateService {
			protected function updater(array $batch)
			{
				return new class ($batch) extends FeedCacheUpdater {
					public function do_updates()
					{
					}
				};
			}
		};
		$service->do_updates();

		$this->assertSame(1, $calls, 'the filter is asked once per run');
		$this->assertSame(3, $wpdb->last_prepared_args[1], 'the query used the run\'s size');
		$this->assertContains(FeedCacheUpdateService::CRON_JOB_ADDITIONAL_BATCH, array_column($GLOBALS['wp_single_events_mock'], 'hook'));
	}

	/** batch_with_retries() keeps the size the run read, rather than asking the filter again. */
	public function test_retries_use_the_size_the_run_passed(): void
	{
		$retry = new class () extends \SmashBalloon\Reviews\Common\Services\FailedSourceRetry {
			/** @var int */
			public $limit_seen = -1;
			public function schedule_retries(array $already_due = array(), int $limit = PHP_INT_MAX): array
			{
				$this->limit_seen = $limit;
				return array();
			}
		};

		( new FeedCacheUpdateService() )->batch_with_retries(array(array('feed_id' => 1)), $retry, 4);

		$this->assertSame(3, $retry->limit_seen);
	}

	/** Each feed's staleness is the cadence, so every hourly tick looks for stale feeds. */
	public function test_every_hourly_tick_runs(): void
	{
		$this->set_tier(1);

		$this->assertTrue(( new FeedCacheUpdateService() )->should_do_updates());
	}

	/** BC: a site that rescheduled `sbr_feed_update` itself keeps its own recurrence. */
	public function test_an_existing_custom_schedule_is_left_alone(): void
	{
		global $wp_scheduled_events_mock;
		$wp_scheduled_events_mock[FeedCacheUpdateService::CRON_JOB_NAME] = ['timestamp' => 123, 'recurrence' => 'daily', 'args' => []];

		FeedCacheUpdateService::schedule_cron_job();

		$this->assertSame('daily', $wp_scheduled_events_mock[FeedCacheUpdateService::CRON_JOB_NAME]['recurrence']);
		$this->assertSame(123, $wp_scheduled_events_mock[FeedCacheUpdateService::CRON_JOB_NAME]['timestamp']);
	}
}
