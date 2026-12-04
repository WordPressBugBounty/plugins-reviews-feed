<?php

namespace SmashBalloon\Reviews\Tests\Unit;

use PHPUnit\Framework\TestCase;
use SmashBalloon\Reviews\Common\Badges\SBR_Badge_Renderer;
use SmashBalloon\Reviews\Common\Builder\SBR_Feed_Saver_Manager;
use SmashBalloon\Reviews\Common\FeedCache;
use SmashBalloon\Reviews\Common\RelayResponseCache;
use SmashBalloon\Reviews\Common\RemoteRequest;
use SmashBalloon\Reviews\Pro\Services\BulkUpdate\Bulk_Reviews_Update;

/**
 * SMASH-2901: on a site with its own Google key every relay call is a billed Google request. A new rating must not
 * restart a source's history import, an import page must not wipe every feed's cache, and a source shared by several
 * feeds must be fetched once per background refresh.
 */
class Smash2901OwnKeyGoogleCallsTest extends TestCase
{
	private const PLACE = 'ChIJ_2901';

	/** @var array<string, mixed> */
	private $saved = [];

	protected function setUp(): void
	{
		parent::setUp();
		foreach (['wpdb', 'wp_options_mock', 'wp_transients_mock', 'wp_http_body_mock', 'wp_http_response_code_mock', 'wp_http_error_mock', 'sbr_test_http_gets', 'wp_home_url_mock', 'wp_current_blog_id_mock', 'wp_filter_mock', 'wp_single_events_mock', 'sbr_test_cache_deletes'] as $global) {
			$this->saved[ $global ] = $GLOBALS[ $global ] ?? null;
		}
		$GLOBALS['wp_options_mock']         = [
			'sbr_settings' => ['access_token' => 'token-a', 'license_key' => 'licence-a'],
			'sbr_apikeys'  => ['google' => 'KEY'],
		];
		$GLOBALS['wp_transients_mock']      = [];
		$GLOBALS['wp_http_error_mock']      = null;
		$GLOBALS['sbr_test_http_gets']      = [];
		$GLOBALS['wp_home_url_mock']        = 'https://site-a.test';
		$GLOBALS['wp_current_blog_id_mock'] = 1;
		$GLOBALS['wp_filter_mock']          = [];
		$GLOBALS['wp_single_events_mock']   = [];
		$GLOBALS['sbr_test_cache_deletes']  = [];
		RemoteRequest::flush_memo();
	}

	protected function tearDown(): void
	{
		foreach ($this->saved as $global => $value) {
			$GLOBALS[ $global ] = $value;
		}
		RemoteRequest::flush_memo();
		parent::tearDown();
	}

	// ---- A: re-arm only on growth a refresh doesn't carry, at most once a day ----

	/** @param array<string, mixed> $entry */
	private function seed_done_source(array $entry = []): void
	{
		$GLOBALS['wp_options_mock']['sbr_bulk_sources'] = [
			self::PLACE => array_merge(['account_id' => self::PLACE, 'provider' => 'google', 'is_done' => true, 'page' => 3, 'retry' => false, 'last_total' => 100], $entry),
		];
	}

	/** @return array<string, mixed> */
	private function bulk_state(): array
	{
		return $GLOBALS['wp_options_mock']['sbr_bulk_sources'][ self::PLACE ];
	}

	private function bulk_tasks(): int
	{
		return count(array_filter($GLOBALS['wp_single_events_mock'], fn ($event) => $event['hook'] === 'sbr_reviews_bulk_cron'));
	}

	/**
	 * @dataProvider small_growth
	 */
	public function test_growth_the_refresh_carries_moves_the_baseline_without_an_import(int $current): void
	{
		$this->seed_done_source();

		$this->assertFalse(Bulk_Reviews_Update::maybe_rearm_source('google', self::PLACE, $current));
		$this->assertSame(0, $this->bulk_tasks());
		$this->assertTrue($this->bulk_state()['is_done']);
		$this->assertSame($current, $this->bulk_state()['last_total'], 'The baseline moves, so small steps never add up to an import.');
	}

	/** @return array<string, array{0: int}> */
	public static function small_growth(): array
	{
		return ['one new rating' => [101], 'five, the newest a refresh returns' => [105]];
	}

	public function test_growth_past_the_ceiling_rearms_and_records_when(): void
	{
		$this->seed_done_source();

		$this->assertTrue(Bulk_Reviews_Update::maybe_rearm_source('google', self::PLACE, 106));
		$this->assertSame(1, $this->bulk_tasks());
		$this->assertFalse($this->bulk_state()['is_done']);
		$this->assertSame(1, $this->bulk_state()['page']);
		$this->assertEqualsWithDelta(time(), $this->bulk_state()['rearmed_at'], 5);
	}

	public function test_a_second_big_jump_within_a_day_waits_and_keeps_its_growth(): void
	{
		$this->seed_done_source(['rearmed_at' => time() - HOUR_IN_SECONDS]);

		$this->assertFalse(Bulk_Reviews_Update::maybe_rearm_source('google', self::PLACE, 120));
		$this->assertSame(0, $this->bulk_tasks());
		$this->assertSame(100, $this->bulk_state()['last_total'], 'Baseline unchanged, so the growth re-arms once the day is over.');
	}

	public function test_a_big_jump_after_the_cooldown_rearms(): void
	{
		$this->seed_done_source(['rearmed_at' => time() - DAY_IN_SECONDS - 1]);

		$this->assertTrue(Bulk_Reviews_Update::maybe_rearm_source('google', self::PLACE, 120));
		$this->assertSame(1, $this->bulk_tasks());
	}

	/** BC: a state written by 2.19.x has no `rearmed_at`; big growth re-arms as before. */
	public function test_a_state_without_rearmed_at_rearms_on_big_growth(): void
	{
		$this->seed_done_source();

		$this->assertTrue(Bulk_Reviews_Update::maybe_rearm_source('google', self::PLACE, 113));
	}

	/** BC: Yelp's refresh size isn't measured, so any growth still re-arms it, cooldown or not. */
	public function test_yelp_keeps_rearming_on_any_growth(): void
	{
		$GLOBALS['wp_options_mock']['sbr_apikeys'] = ['yelp' => 'KEY'];
		$this->seed_done_source(['provider' => 'yelp', 'rearmed_at' => time()]);

		$this->assertTrue(Bulk_Reviews_Update::maybe_rearm_source('yelp', self::PLACE, 101));
	}

	// ---- B: an import page clears only the feeds that show the source ----

	/** A wpdb double: feed 5 uses the source, feeds 7 and 57 don't. Records every statement. */
	private function install_wpdb(): object
	{
		$GLOBALS['wpdb'] = new class () {
			/** @var string */
			public $prefix = 'wp_';
			/** @var array<int, array{0: string, 1: array<int, mixed>}> */
			public $statements = [];
			/** @var array<int, mixed> */
			private $last_args = [];

			public function esc_like($text)
			{
				return addcslashes((string) $text, '_%\\');
			}

			/** @var array<int, array{0: string, 1: array<int, mixed>}> */
			public $prepared = [];

			public function prepare($query, ...$args)
			{
				$this->last_args  = isset($args[0]) && is_array($args[0]) ? $args[0] : $args;
				$this->prepared[] = [$query, $this->last_args];
				return $query;
			}

			public function get_col($sql)
			{
				if (strpos($sql, 'FROM wp_sbr_feeds ') !== false) {
					return ['5'];
				}
				if (strpos($sql, 'DISTINCT feed_id FROM wp_sbr_feed_caches') !== false) {
					return ['5', '5_fr', '5_CUSTOMIZER', '7', '57', 'sbr_badge_abc', 'review_alert_def'];
				}
				return [];
			}

			public function query($sql)
			{
				$this->statements[] = [$sql, $this->last_args];
				return 1;
			}

			public function get_results($sql, $output = null)
			{
				return [];
			}

			public function get_var($sql)
			{
				return null;
			}

			public function get_row($sql, $output = null)
			{
				return null;
			}

			/** @param array<int, mixed> $arguments */
			public function __call($name, $arguments)
			{
				return 0;
			}
		};

		return $GLOBALS['wpdb'];
	}

	public function test_only_the_sources_feeds_and_the_badge_and_alert_caches_are_emptied(): void
	{
		$wpdb = $this->install_wpdb();

		SBR_Feed_Saver_Manager::clear_caches_for_source('google', self::PLACE);

		$updates = array_values(array_filter($wpdb->statements, fn ($s) => strpos($s[0], "SET cache_value = ''") !== false));
		$this->assertCount(1, $updates);
		$this->assertStringContainsString('feed_id IN', $updates[0][0], 'Never the unscoped clear_plugin_cache() UPDATE.');
		$this->assertSame(['5', '5_fr', '5_CUSTOMIZER', 'sbr_badge_abc', 'review_alert_def'], $updates[0][1]);
		$this->assertContains(FeedCache::CACHE_KEY . '5_', $GLOBALS['sbr_test_cache_deletes']);
		$this->assertNotContains(FeedCache::CACHE_KEY . '7_', $GLOBALS['sbr_test_cache_deletes']);
		$this->assertNotContains(FeedCache::CACHE_KEY . '57_', $GLOBALS['sbr_test_cache_deletes']);

		// The feeds lookup is the "Used in" match: the escaped id inside % wildcards.
		$feeds_lookup = array_values(array_filter($wpdb->prepared, fn ($p) => strpos($p[0], 'FROM wp_sbr_feeds ') !== false));
		$this->assertSame(['%' . addcslashes(self::PLACE, '_%\\') . '%'], $feeds_lookup[0][1]);
	}

	/** The badge rating lives in its own versioned transient; only feed 5's version moves. */
	public function test_the_sources_feed_badge_aggregate_is_invalidated(): void
	{
		$this->install_wpdb();

		SBR_Feed_Saver_Manager::clear_caches_for_source('google', self::PLACE);

		$this->assertSame(2, (int) ($GLOBALS['wp_options_mock'][ SBR_Badge_Renderer::VERSION_PREFIX . '5' ] ?? 0), 'Default version 1, bumped once.');
		$this->assertArrayNotHasKey(SBR_Badge_Renderer::VERSION_PREFIX . '7', $GLOBALS['wp_options_mock']);
	}

	public function test_the_sources_relay_answers_are_forgotten(): void
	{
		$this->install_wpdb();
		$slot = RelayResponseCache::slot('google', self::PLACE);
		$GLOBALS['wp_transients_mock'][ $slot ] = ['v' => []];

		SBR_Feed_Saver_Manager::clear_caches_for_source('google', self::PLACE);

		$this->assertArrayNotHasKey($slot, $GLOBALS['wp_transients_mock']);
	}

	public function test_a_bulk_page_with_reviews_clears_only_its_sources_feeds(): void
	{
		$wpdb = $this->install_wpdb();
		$GLOBALS['wp_options_mock']['sbr_bulk_sources'] = [
			self::PLACE => ['account_id' => self::PLACE, 'provider' => 'google', 'retry' => false, 'is_done' => false, 'page' => 1],
		];
		$bulk = new Bulk_Reviews_Update();
		$bulk->account_id       = self::PLACE;
		$bulk->account_provider = 'google';
		$bulk->should_make_call();
		$bulk->endpoint = 'reviews/google';
		$bulk->settings = ['localization' => 'default'];
		$bulk->provider = ['id' => self::PLACE, 'provider' => 'google', 'info' => '{"id":"' . self::PLACE . '"}'];
		$bulk->relay    = new class () {
			public function call($endpoint, $args, $method, $auth)
			{
				return ['success' => true, 'data' => ['reviews' => [['review_id' => 'r1', 'text' => 'Great', 'rating' => 5, 'time' => 1700000000, 'reviewer' => ['name' => 'A']]]]];
			}
		};

		$bulk->get_bulk_reviews();

		$clears = array_values(array_filter($wpdb->statements, fn ($s) => strpos($s[0], "SET cache_value = ''") !== false));
		$this->assertNotEmpty($clears);
		foreach ($clears as $clear) {
			$this->assertStringContainsString('feed_id IN', $clear[0], 'A bulk page must not run the site-wide clear.');
		}
	}

	/** An id the helper can't match falls back to the full clear rather than leaving stale feeds. */
	public function test_an_unusable_id_falls_back_to_the_full_clear(): void
	{
		$wpdb = $this->install_wpdb();

		SBR_Feed_Saver_Manager::clear_caches_for_source('google', '');

		$clears = array_values(array_filter($wpdb->statements, fn ($s) => strpos($s[0], "SET cache_value = ''") !== false));
		$this->assertNotEmpty($clears);
		$this->assertStringNotContainsString('feed_id IN', $clears[0][0]);
	}

	// ---- D: the background refresh fetches a shared source once per cycle ----

	private function relay_answers(string $review_id): void
	{
		$GLOBALS['wp_http_body_mock']          = (string) wp_json_encode(['success' => true, 'data' => ['reviews' => [['id' => $review_id, 'rating' => 5, 'text' => 'Great']]]]);
		$GLOBALS['wp_http_response_code_mock'] = 200;
	}

	/** One cron batch: a fresh PHP request that starts the refresh, then fetches the source. @return mixed */
	private function cron_batch_fetch()
	{
		RemoteRequest::flush_memo();
		RelayResponseCache::refresh_only();

		return (new RemoteRequest('google', ['business' => self::PLACE, 'account_id' => self::PLACE, 'info' => []], 'reviews'))->fetch();
	}

	public function test_a_later_batch_of_the_same_refresh_reuses_the_answer(): void
	{
		$this->relay_answers('r-first');
		$this->cron_batch_fetch();
		$this->relay_answers('r-second');
		$second = $this->cron_batch_fetch();

		$this->assertCount(1, $GLOBALS['sbr_test_http_gets'], 'The second feed using the source must not call the relay again.');
		$this->assertSame('r-first', $second['data']['reviews'][0]['id']);
	}

	public function test_the_refresh_still_skips_an_answer_the_builder_stored(): void
	{
		$this->relay_answers('r-builder');
		RemoteRequest::flush_memo();
		(new RemoteRequest('google', ['business' => self::PLACE, 'account_id' => self::PLACE, 'info' => []], 'reviews'))->fetch();

		$this->relay_answers('r-cron');
		$cron = $this->cron_batch_fetch();

		$this->assertCount(2, $GLOBALS['sbr_test_http_gets'], 'SMASH-2663: the refresh asks the relay past a builder answer.');
		$this->assertSame('r-cron', $cron['data']['reviews'][0]['id']);
	}

	public function test_a_refresh_answer_older_than_the_reuse_window_is_fetched_again(): void
	{
		$this->relay_answers('r-old');
		$this->cron_batch_fetch();
		$slot = (string) RelayResponseCache::slot('google', self::PLACE);
		foreach ($GLOBALS['wp_transients_mock'][ $slot ]['v'] as $key => $entry) {
			$GLOBALS['wp_transients_mock'][ $slot ]['v'][ $key ]['t'] = time() - RelayResponseCache::REFRESH_REUSE_SECONDS - 1;
		}

		$this->relay_answers('r-new');
		$fresh = $this->cron_batch_fetch();

		$this->assertCount(2, $GLOBALS['sbr_test_http_gets']);
		$this->assertSame('r-new', $fresh['data']['reviews'][0]['id']);
	}

	/** The next hourly run must refetch: the reuse window ends before it. */
	public function test_the_next_hourly_run_does_not_reuse_the_answer(): void
	{
		$this->assertLessThan(HOUR_IN_SECONDS, RelayResponseCache::REFRESH_REUSE_SECONDS);

		$this->relay_answers('r-run-1');
		$this->cron_batch_fetch();
		$slot = (string) RelayResponseCache::slot('google', self::PLACE);
		foreach ($GLOBALS['wp_transients_mock'][ $slot ]['v'] as $key => $entry) {
			$GLOBALS['wp_transients_mock'][ $slot ]['v'][ $key ]['t'] = time() - HOUR_IN_SECONDS + 10;
		}

		$this->relay_answers('r-run-2');
		$next_run = $this->cron_batch_fetch();

		$this->assertSame('r-run-2', $next_run['data']['reviews'][0]['id']);
	}

	public function test_turning_the_cache_off_turns_the_reuse_off(): void
	{
		$GLOBALS['wp_filter_mock']['sbr_relay_response_cache_ttl'] = 0;
		$this->relay_answers('r1');
		$this->cron_batch_fetch();
		$this->cron_batch_fetch();

		$this->assertCount(2, $GLOBALS['sbr_test_http_gets']);
	}
}
