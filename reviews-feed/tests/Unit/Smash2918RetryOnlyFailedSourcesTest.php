<?php

namespace SmashBalloon\Reviews\Tests\Unit;

require_once __DIR__ . '/Doubles/FailedSourceRetryWpdbDouble.php';

use PHPUnit\Framework\TestCase;
use SmashBalloon\Reviews\Common\Feed as CommonFeed;
use SmashBalloon\Reviews\Common\RemoteRequest;
use SmashBalloon\Reviews\Common\Services\FailedSourceRetry;
use SmashBalloon\Reviews\Common\Services\FeedCacheUpdateService;
use SmashBalloon\Reviews\Common\Utils\SourceFetchOutcome;
use SmashBalloon\Reviews\Tests\Unit\Doubles\FailedSourceRetryWpdbDouble;

/**
 * SMASH-2918: a failed source's retry refetched its whole feed, so on a site with its own Google key every healthy
 * source of a multi-location feed was billed again on each retry. The retry now names the failing sources, and
 * Feed::api_request() calls the relay for those only; the others keep their stored reviews and header info.
 * Relay calls are counted at the WP HTTP boundary (tests/bootstrap.php records every wp_remote_get/post).
 */
class Smash2918RetryOnlyFailedSourcesTest extends TestCase
{
	/** @var mixed */
	private $saved_wpdb;

	/** @var mixed */
	private $saved_body;

	/** @var mixed */
	private $saved_code;

	/** @var mixed */
	private $saved_error;

	/** @var mixed */
	private $saved_options;

	protected function setUp(): void
	{
		parent::setUp();
		global $wp_http_body_mock, $wp_http_response_code_mock, $wp_options_mock;
		$this->saved_wpdb             = $GLOBALS['wpdb'] ?? null;
		$this->saved_body             = $wp_http_body_mock;
		$this->saved_code             = $wp_http_response_code_mock;
		$this->saved_error            = $GLOBALS['wp_http_error_mock'] ?? null;
		$GLOBALS['sbr_test_http_gets']  = array();
		$GLOBALS['sbr_test_http_posts'] = array();
		$this->saved_options          = $wp_options_mock;
		$wp_options_mock              = array();
		$this->reset_memo();
		$this->reset_run_record();
	}

	protected function tearDown(): void
	{
		global $wp_http_body_mock, $wp_http_response_code_mock, $wp_options_mock;
		$wp_options_mock            = $this->saved_options;
		$GLOBALS['wpdb']            = $this->saved_wpdb;
		$wp_http_body_mock          = $this->saved_body;
		$wp_http_response_code_mock = $this->saved_code;
		$GLOBALS['wp_http_error_mock'] = $this->saved_error;
		unset($GLOBALS['sbr_test_http_gets'], $GLOBALS['sbr_test_http_posts']);
		$this->reset_memo();
		$this->reset_run_record();
		parent::tearDown();
	}

	private function reset_memo(): void
	{
		$memo = new \ReflectionProperty(RemoteRequest::class, 'memo');
		$memo->setAccessible(true);
		$memo->setValue(null, array());
	}

	private function relay_calls(): int
	{
		return count($GLOBALS['sbr_test_http_gets'] ?? array()) + count($GLOBALS['sbr_test_http_posts'] ?? array());
	}

	/** Trustpilot reaches the relay with no key cap or free-tier gate (same choice as Smash2408SourceFetchStateTest). */
	private static function source(string $account, bool $stored_info = true): array
	{
		return array(
			'id'         => crc32($account),
			'provider'   => 'trustpilot',
			'account_id' => $account,
			'name'       => 'Location ' . $account,
			'business'   => $account,
			'info'       => $stored_info ? array('id' => $account, 'name' => 'Stored ' . $account, 'total_rating' => 10) : array(),
			'error'      => '',
		);
	}

	private function feed(): CommonFeed
	{
		global $wp_http_body_mock, $wp_http_response_code_mock;
		$wp_http_body_mock          = '{"success":true,"data":{"info":{"id":"fresh","name":"Fresh"},"reviews":[]}}';
		$wp_http_response_code_mock = 200;
		$GLOBALS['wpdb']            = new class {
			/** @var string */
			public $prefix = 'wp_';

			public function update($table, $data, $where, $format = null, $where_format = null)
			{
				return 1;
			}

			public function query($sql)
			{
				return 0;
			}

			public function get_results($sql, $output = null)
			{
				return array();
			}

			public function get_var($sql)
			{
				return null;
			}

			public function get_row($sql, $output = null)
			{
				return null;
			}

			public function prepare($query, ...$args)
			{
				return $query;
			}
		};

		$feed = new class extends CommonFeed {
			public function __construct()
			{
			}
		};
		$set = static function (string $name, $value) use ($feed): void {
			$prop = new \ReflectionProperty(CommonFeed::class, $name);
			$prop->setAccessible(true);
			$prop->setValue($feed, $value);
		};
		$set('settings', array('sources' => array(), 'apiCallLanguage' => ''));
		$set('statuses', array('from_cache' => false, 'post_found_before_filter' => false, 'errors' => array()));
		$set('feed_id', 7);
		$set('providers_languages', array('facebook', 'google'));
		$set('providers_no_media', array());

		return $feed;
	}

	/** @return list<array<string, mixed>> */
	private static function three_locations(): array
	{
		return array(self::source('loc-a'), self::source('loc-b'), self::source('loc-c'));
	}

	public function test_a_retry_asks_the_relay_for_the_failing_source_only(): void
	{
		$feed = $this->feed();
		$feed->set_only_sources(array('loc-b'));

		$feed->api_request(self::three_locations(), 'reviews');
		$this->assertSame(1, $this->relay_calls(), 'reviews: the healthy loc-a and loc-c make no relay call');

		$header = $feed->api_request(self::three_locations(), 'sources');
		$this->assertSame(2, $this->relay_calls(), 'header: again loc-b only');
		$this->assertSame(
			array('Stored loc-a', 'Fresh', 'Stored loc-c'),
			array_map(static fn ($entry) => $entry['info']['name'] ?? null, $header),
			'the header still lists every source, the healthy ones from their stored info'
		);
	}

	public function test_a_normal_refresh_still_asks_for_every_source(): void
	{
		$feed = $this->feed();

		$feed->api_request(self::three_locations(), 'reviews');
		$feed->api_request(self::three_locations(), 'sources');

		$this->assertSame(6, $this->relay_calls());
	}

	public function test_a_source_with_no_stored_header_is_fetched_even_on_a_retry(): void
	{
		$feed = $this->feed();
		$feed->set_only_sources(array('loc-b'));

		$header = $feed->api_request(array(self::source('loc-a', false), self::source('loc-b')), 'sources');

		$this->assertSame(2, $this->relay_calls(), 'loc-a has nothing stored to show, so it is fetched');
		$this->assertCount(2, $header);
	}

	/*
	|--------------------------------------------------------------------------
	| A retry is not a refresh: the feed keeps its place in the refresh queue
	|--------------------------------------------------------------------------
	*/

	/** @return object A wpdb double holding one existing posts row, recording each update(). */
	private function cache_db(): object
	{
		$db = new class {
			/** @var string */
			public $prefix = 'wp_';

			/** @var list<array<string, mixed>> */
			public $updates = array();

			public function prepare($query, ...$args)
			{
				return $query;
			}

			public function get_results($sql, $output = null)
			{
				return array(array('feed_id' => '7', 'cache_key' => 'posts', 'last_updated' => '2026-11-27 08:00:00'));
			}

			public function update($table, $data, $where, $format = null, $where_format = null)
			{
				$this->updates[] = $data;

				return 1;
			}

			public function insert($table, $data, $format = null)
			{
				return 1;
			}

			public function query($sql)
			{
				return 0;
			}

			public function get_var($sql)
			{
				return null;
			}
		};
		$GLOBALS['wpdb'] = $db;

		return $db;
	}

	public function test_a_retry_write_keeps_the_rows_last_updated_and_a_refresh_moves_it(): void
	{
		$db    = $this->cache_db();
		$cache = new \SmashBalloon\Reviews\Common\FeedCache('7', 0);

		$cache->update_or_insert('posts', '[]', true, true, true);
		$cache->update_or_insert('posts', '[]');

		$this->assertArrayNotHasKey('last_updated', $db->updates[0], 'a retry of some sources must not reset the 12-hour clock');
		$this->assertArrayHasKey('last_updated', $db->updates[1], 'a regular refresh still does');
	}

	public function test_the_feed_writes_a_retry_with_the_clock_kept(): void
	{
		$db   = $this->cache_db();
		$feed = $this->feed();
		$GLOBALS['wpdb'] = $db;
		$prop = new \ReflectionProperty(CommonFeed::class, 'feed_cache');
		$prop->setAccessible(true);
		$prop->setValue($feed, new \SmashBalloon\Reviews\Common\FeedCache('7', 0));

		$feed->set_only_sources(array('loc-b'));
		$feed->update_cache(array());

		$this->assertArrayNotHasKey('last_updated', $db->updates[0]);
	}

	/**
	 * Source loc-x fails in feeds A and B; feed A already retries it, so feed B's retry fetches loc-y only. B's stored
	 * notice for loc-x must survive B's retry, or the admin stops seeing a source that is still failing.
	 */
	public function test_a_retry_keeps_the_stored_errors_of_the_sources_it_skipped(): void
	{
		$db   = $this->cache_db();
		$feed = $this->feed();
		$GLOBALS['wpdb'] = $db;
		$cache = new \SmashBalloon\Reviews\Common\FeedCache('7', 0);
		$cache->set('errors', (string) json_encode(array(
			array('message' => 'loc-x is failing', 'directions' => '', 'account_id' => 'loc-x'),
			array('message' => 'loc-y was failing', 'directions' => '', 'account_id' => 'loc-y'),
			array('message' => 'feed-level, stored', 'directions' => ''),
		)));
		$prop = new \ReflectionProperty(CommonFeed::class, 'feed_cache');
		$prop->setAccessible(true);
		$prop->setValue($feed, $cache);
		$feed->add_error('loc-y still failing', '');
		$errors = new \ReflectionMethod(CommonFeed::class, 'errors_to_store');
		$errors->setAccessible(true);

		$feed->set_only_sources(array('loc-y'));
		$this->assertSame(
			array('loc-x is failing', 'loc-y still failing'),
			array_column($errors->invoke($feed), 'message'),
			'loc-x (skipped) keeps its notice; loc-y (retried) and the feed-level one are the run\'s'
		);

		$prop2 = new \ReflectionProperty(CommonFeed::class, 'only_sources');
		$prop2->setAccessible(true);
		$prop2->setValue($feed, null);
		$this->assertSame(array('loc-y still failing'), array_column($errors->invoke($feed), 'message'), 'a full refresh redoes every error');
	}

	private function reset_run_record(): void
	{
		foreach (array('run_fetched', 'run_errored') as $name) {
			$prop = new \ReflectionProperty(CommonFeed::class, $name);
			$prop->setAccessible(true);
			$prop->setValue(null, array());
		}
	}

	/**
	 * Feed 1 fetches loc-x with this relay answer, as a retry earlier in the run would. Then feed 2, retrying loc-y,
	 * decides what to keep of its stored loc-x notice.
	 *
	 * @return list<mixed> The messages feed 2 would store.
	 */
	private function feed_two_keeps_after(string $body, int $code, string $type = 'reviews'): array
	{
		global $wp_http_body_mock, $wp_http_response_code_mock;
		$first = $this->feed();
		$wp_http_body_mock          = $body;
		$wp_http_response_code_mock = $code;
		$first->set_only_sources(array('loc-x'));
		$first->api_request(array(self::source('loc-x')), $type);

		$second = $this->feed();
		$cache  = new \SmashBalloon\Reviews\Common\FeedCache('8', 0);
		$cache->set('errors', (string) json_encode(array(array('message' => 'loc-x notice', 'directions' => '', 'account_id' => 'loc-x'))));
		$prop = new \ReflectionProperty(CommonFeed::class, 'feed_cache');
		$prop->setAccessible(true);
		$prop->setValue($second, $cache);
		$second->set_only_sources(array('loc-y'));
		$errors = new \ReflectionMethod(CommonFeed::class, 'errors_to_store');
		$errors->setAccessible(true);

		return array_column($errors->invoke($second), 'message');
	}

	/** loc-x was retried, and fixed, through another feed earlier in this run: its old notice must not stick here. */
	public function test_a_skipped_source_another_feed_fetched_this_run_loses_its_old_error(): void
	{
		$this->assertSame(array(), $this->feed_two_keeps_after('{"success":true,"data":{"reviews":[{"text":"ok","rating":5}]}}', 200));
	}

	/**
	 * An ambiguous answer clears the fetch state too, but proves nothing: the notice stays (commit review, round 4).
	 * Every ambiguous relay answer is shown, so it also records an error; the FETCHED-only mark is the second guard.
	 */
	public function test_an_ambiguous_answer_elsewhere_keeps_the_notice(): void
	{
		$this->assertSame(array('loc-x notice'), $this->feed_two_keeps_after('{"success":false,"data":{"id":"unknownError"}}', 404));
	}

	/** Never fetched this run (a licence refusal writes no state, a skipped source isn't refetched): kept. */
	public function test_a_skipped_source_not_fetched_this_run_keeps_its_notice(): void
	{
		$second = $this->feed();
		$cache  = new \SmashBalloon\Reviews\Common\FeedCache('8', 0);
		$cache->set('errors', (string) json_encode(array(array('message' => 'loc-x notice', 'directions' => '', 'account_id' => 'loc-x'))));
		$prop = new \ReflectionProperty(CommonFeed::class, 'feed_cache');
		$prop->setAccessible(true);
		$prop->setValue($second, $cache);
		$second->set_only_sources(array('loc-y'));
		$errors = new \ReflectionMethod(CommonFeed::class, 'errors_to_store');
		$errors->setAccessible(true);

		$this->assertSame(array('loc-x notice'), array_column($errors->invoke($second), 'message'));
	}

	/** Reviews fetched but the header refused: an error was recorded for loc-x this run, so its notice stays. */
	public function test_a_source_with_an_error_this_run_keeps_its_notice(): void
	{
		global $wp_http_body_mock, $wp_http_response_code_mock;
		$first = $this->feed();
		$wp_http_body_mock          = '{"success":true,"data":{"reviews":[{"text":"ok","rating":5}]}}';
		$wp_http_response_code_mock = 200;
		$first->api_request(array(self::source('loc-x')), 'reviews');

		$this->assertSame(array('loc-x notice'), $this->feed_two_keeps_after('{"success":true,"data":{"error":"boom"},"message":"Boom"}', 200, 'sources'));
	}

	public function test_a_relay_refusal_names_its_source(): void
	{
		global $wp_http_body_mock, $wp_http_response_code_mock;
		$feed = $this->feed();
		$wp_http_body_mock          = '';
		$GLOBALS['wp_http_error_mock'] = new \WP_Error('http_request_failed', 'cURL error 28');

		$feed->api_request(array(self::source('loc-b')), 'reviews');

		$this->assertSame('relayUnreachable', $feed->get_errors()[0]['error_id'] ?? null, 'a shown relay refusal');
		$this->assertSame('loc-b', $feed->get_errors()[0]['account_id'] ?? null);
	}

	public function test_the_retry_write_stores_the_kept_errors(): void
	{
		$db   = $this->cache_db();
		$feed = $this->feed();
		$GLOBALS['wpdb'] = $db;
		$cache = new \SmashBalloon\Reviews\Common\FeedCache('7', 0);
		$cache->set('errors', (string) json_encode(array(array('message' => 'loc-x is failing', 'directions' => '', 'account_id' => 'loc-x'))));
		$prop = new \ReflectionProperty(CommonFeed::class, 'feed_cache');
		$prop->setAccessible(true);
		$prop->setValue($feed, $cache);

		$feed->set_only_sources(array('loc-y'));
		$feed->update_cache(array());

		$written = array_column($db->updates, 'cache_value');
		$this->assertStringContainsString('loc-x is failing', (string) end($written), 'the errors row keeps loc-x');
	}

	public function test_a_source_error_names_its_source(): void
	{
		global $wp_http_body_mock, $wp_http_response_code_mock;
		$feed = $this->feed();
		$wp_http_body_mock          = '{"success":true,"data":{"error":"boom"},"message":"Boom"}';
		$wp_http_response_code_mock = 200;

		$feed->api_request(array(self::source('loc-b')), 'sources');

		$this->assertSame('loc-b', $feed->get_errors()[0]['account_id'] ?? null);
	}

	/*
	|--------------------------------------------------------------------------
	| The retry names the failing sources and the cron batch carries them
	|--------------------------------------------------------------------------
	*/

	private function retry_db(): FailedSourceRetryWpdbDouble
	{
		$db = new FailedSourceRetryWpdbDouble();
		foreach (array('loc-a' => '', 'loc-b' => 'x', 'loc-c' => '') as $account => $failing) {
			$db->sources[] = array(
				'account_id' => $account,
				'provider'   => 'google',
				'error'      => $failing === '' ? '' : (string) json_encode(array('id' => 'providerError', 'scope' => SourceFetchOutcome::SCOPE_SOURCE, 'attempts' => 0, 'since' => 1700000000)),
			);
		}
		$db->feeds[]  = array('id' => '5', 'settings' => (string) json_encode(array('sources' => array('loc-a', 'loc-b', 'loc-c'))));
		$db->feeds[]  = array('id' => '6', 'settings' => (string) json_encode(array('sources' => array('loc-a'))));
		$db->caches[] = array('feed_id' => '5', 'cache_key' => 'posts', 'last_updated' => gmdate('Y-m-d H:i:s', time() - 2 * 3600));
		$GLOBALS['wpdb'] = $db;

		return $db;
	}

	public function test_the_retry_names_each_feeds_failing_sources(): void
	{
		$this->retry_db();
		$retry = new FailedSourceRetry();

		$this->assertSame(array(5), $retry->schedule_retries());
		$this->assertSame(array(5 => array('loc-b')), $retry->retry_sources());
	}

	public function test_the_cron_batch_carries_them_to_the_updater(): void
	{
		$this->retry_db();
		$service = new FeedCacheUpdateService();

		$batch = $service->batch_with_retries(array(array('id' => '1', 'feed_id' => '1')), new FailedSourceRetry());

		$this->assertSame(array(array('id' => '1', 'feed_id' => '1'), array('feed_id' => 5, 'only_sources' => array('loc-b'))), $batch);
	}
}
