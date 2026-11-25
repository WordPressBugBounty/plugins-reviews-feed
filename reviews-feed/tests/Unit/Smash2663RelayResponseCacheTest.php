<?php

namespace SmashBalloon\Reviews\Tests\Unit;

use PHPUnit\Framework\TestCase;
use SmashBalloon\Reviews\Common\Builder\SBR_Feed_Saver_Manager;
use SmashBalloon\Reviews\Common\Builder\SBR_Sources;
use SmashBalloon\Reviews\Common\RelayResponseCache;
use SmashBalloon\Reviews\Common\RemoteRequest;
use SmashBalloon\Reviews\Common\Services\FeedCacheUpdateService;

/**
 * SMASH-2663: relay GETs from RemoteRequest::fetch() are cached across PHP requests for a few minutes, so the feed
 * builder stops re-fetching every earlier source each time one is added.
 *
 * "A new PHP request" is played by RemoteRequest::flush_memo(): the per-request memo is the only state a real request
 * boundary resets, so a second relay GET after it proves the cross-request cache missed.
 *
 * @group SMASH-2663
 */
class Smash2663RelayResponseCacheTest extends TestCase
{
	private const PLACE = 'ChIJ_2663';

	/** @var array<string, mixed> */
	private $saved = [];

	protected function setUp(): void
	{
		parent::setUp();
		foreach (['wpdb', 'wp_options_mock', 'wp_transients_mock', 'wp_http_body_mock', 'wp_http_response_code_mock', 'wp_http_error_mock', 'sbr_test_http_gets', 'sbr_test_http_posts', 'wp_home_url_mock', 'wp_current_blog_id_mock', 'wp_filter_mock', 'sbr_test_nonce_ok', 'sbr_test_user_can', '_POST'] as $global) {
			$this->saved[ $global ] = $GLOBALS[ $global ] ?? null;
		}
		$GLOBALS['wp_options_mock']         = ['sbr_settings' => ['access_token' => 'token-a', 'license_key' => 'licence-a']];
		$GLOBALS['wp_transients_mock']      = [];
		$GLOBALS['wp_http_error_mock']      = null;
		$GLOBALS['sbr_test_http_gets']      = [];
		$GLOBALS['sbr_test_http_posts']     = [];
		$GLOBALS['wp_home_url_mock']        = 'https://site-a.test';
		$GLOBALS['wp_current_blog_id_mock'] = 1;
		$GLOBALS['wp_filter_mock']          = [];
		$this->relay_answers(['reviews' => [['id' => 'r1', 'rating' => 5, 'text' => 'Great']]]);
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

	/** @param mixed $data */
	private function relay_answers($data, bool $success = true, int $status = 200): void
	{
		$GLOBALS['wp_http_body_mock']          = (string) wp_json_encode(['success' => $success, 'data' => $data]);
		$GLOBALS['wp_http_response_code_mock'] = $status;
	}

	/** One fetch in a fresh "PHP request". @return mixed */
	private function fetch_in_new_request(string $endpoint = 'reviews', ?int $relay_source_id = null, string $provider = 'google', string $place = self::PLACE)
	{
		RemoteRequest::flush_memo();
		$args = ['business' => $place, 'account_id' => $place, 'info' => $relay_source_id !== null ? ['relay_source_id' => $relay_source_id] : []];

		return (new RemoteRequest($provider, $args, $endpoint))->fetch();
	}

	private function relay_gets(): int
	{
		return count($GLOBALS['sbr_test_http_gets']);
	}

	// ---- Hit and miss ----

	public function test_a_second_request_for_the_same_source_is_served_without_a_relay_call(): void
	{
		$first  = $this->fetch_in_new_request();
		$second = $this->fetch_in_new_request();

		$this->assertSame(1, $this->relay_gets(), 'The second PHP request must not call the relay again.');
		$this->assertSame($first, $second, 'A hit returns the same envelope the relay sent.');
		$this->assertSame('r1', $second['data']['reviews'][0]['id']);
	}

	public function test_with_and_without_source_id_share_one_entry(): void
	{
		$this->fetch_in_new_request('reviews', 42);
		$this->fetch_in_new_request('reviews', null);

		$this->assertSame(1, $this->relay_gets(), 'source_id is plugin-side tracking, exactly as the SMASH-1360 memo treats it.');
	}

	public function test_endpoints_providers_and_places_never_share_an_entry(): void
	{
		$this->fetch_in_new_request('reviews');
		$this->relay_answers(['info' => ['id' => self::PLACE, 'name' => 'Biz', 'rating' => 4.5]]);
		$this->fetch_in_new_request('sources');
		$this->relay_answers(['reviews' => [['id' => 'r2']]]);
		$this->fetch_in_new_request('reviews', null, 'yelp');
		$this->fetch_in_new_request('reviews', null, 'google', 'ChIJ_OTHER');

		$this->assertSame(4, $this->relay_gets());
	}

	public function test_an_entry_older_than_the_ttl_is_a_miss(): void
	{
		$this->fetch_in_new_request();
		// Age every stored variant past the default TTL, as a later request would find it.
		foreach ($GLOBALS['wp_transients_mock'] as $name => $entry) {
			foreach ($entry['v'] as $variant => $stored) {
				$GLOBALS['wp_transients_mock'][ $name ]['v'][ $variant ]['t'] = time() - RelayResponseCache::DEFAULT_TTL - 1;
			}
		}

		$this->fetch_in_new_request();

		$this->assertSame(2, $this->relay_gets());
	}

	public function test_a_zero_ttl_turns_the_cache_off(): void
	{
		$GLOBALS['wp_filter_mock']['sbr_relay_response_cache_ttl'] = 0;

		$this->fetch_in_new_request();
		$this->fetch_in_new_request();

		$this->assertSame(2, $this->relay_gets());
		$this->assertSame([], array_filter((array) $GLOBALS['wp_transients_mock']), 'Nothing is written when the TTL is 0.');
	}

	// ---- Tenant scope ----

	public function test_another_site_url_never_reads_this_sites_entry(): void
	{
		$this->fetch_in_new_request();
		$GLOBALS['wp_home_url_mock'] = 'https://site-b.test';

		$this->fetch_in_new_request();

		$this->assertSame(2, $this->relay_gets());
	}

	public function test_another_blog_on_the_network_never_reads_this_blogs_entry(): void
	{
		$this->fetch_in_new_request();
		$GLOBALS['wp_current_blog_id_mock'] = 2;

		$this->fetch_in_new_request();

		$this->assertSame(2, $this->relay_gets());
	}

	public function test_another_licence_never_reads_this_licences_entry(): void
	{
		$this->fetch_in_new_request();
		$GLOBALS['wp_options_mock']['sbr_settings']['license_key'] = 'licence-b';

		$this->fetch_in_new_request();

		$this->assertSame(2, $this->relay_gets());
	}

	public function test_another_relay_token_never_reads_this_tokens_entry(): void
	{
		$this->fetch_in_new_request();
		$GLOBALS['wp_options_mock']['sbr_settings']['access_token'] = 'token-b';

		$this->fetch_in_new_request();

		$this->assertSame(2, $this->relay_gets());
	}

	public function test_a_site_with_no_relay_token_caches_nothing(): void
	{
		$GLOBALS['wp_options_mock']['sbr_settings'] = [];

		$this->fetch_in_new_request();
		$this->fetch_in_new_request();

		$this->assertSame(2, $this->relay_gets());
		$this->assertSame([], array_filter((array) $GLOBALS['wp_transients_mock']));
	}

	// ---- Refusals and errors are never cached ----

	/** @return array<string, array{0: string, 1: mixed, 2: bool, 3: int}> */
	public static function uncacheable_answers(): array
	{
		return [
			'licence refusal'          => ['reviews', ['id' => 'reviewsLicenseNotValid'], false, 403],
			'quota refusal'            => ['reviews', ['id' => 'proWeeklyUpdateLimit'], false, 429],
			'relay 5xx with no body'   => ['reviews', null, false, 502],
			'data.error'               => ['reviews', ['error' => 'boom'], true, 200],
			'error map as reviews'     => ['reviews', ['reviews' => ['errorId' => 'x', 'error' => 'scrape failed']], true, 200],
			'empty reviews list'       => ['reviews', ['reviews' => []], true, 200],
			'sources with no info'     => ['sources', ['source_id' => 7], true, 200],
			'sources with data.error'  => ['sources', ['error' => 'invalidLocation', 'info' => ['id' => self::PLACE]], true, 200],
		];
	}

	/**
	 * @dataProvider uncacheable_answers
	 * @param mixed $data
	 */
	public function test_a_refusal_or_error_is_never_cached(string $endpoint, $data, bool $success, int $status): void
	{
		if ($data === null) {
			$GLOBALS['wp_http_body_mock']          = '<html>Bad gateway</html>';
			$GLOBALS['wp_http_response_code_mock'] = $status;
		} else {
			$this->relay_answers($data, $success, $status);
		}

		$this->fetch_in_new_request($endpoint);
		$this->fetch_in_new_request($endpoint);

		$this->assertSame(2, $this->relay_gets(), 'The next request must ask the relay again.');
	}

	public function test_only_an_explicit_success_with_no_http_status_is_cacheable(): void
	{
		$reviews = ['reviews' => [['id' => 'r1']]];

		$this->assertTrue(RelayResponseCache::is_cacheable('reviews', ['success' => true, 'data' => $reviews]));
		// SBRelay::call() never hands these over today; the guard holds if a future shape does.
		$this->assertFalse(RelayResponseCache::is_cacheable('reviews', ['success' => false, 'data' => $reviews]));
		$this->assertFalse(RelayResponseCache::is_cacheable('reviews', ['data' => $reviews]));
		$this->assertFalse(RelayResponseCache::is_cacheable('reviews', ['success' => true, 'http_status' => 429, 'data' => $reviews]));
		$this->assertFalse(RelayResponseCache::is_cacheable('sources', ['success' => true, 'http_status' => 503, 'data' => ['info' => ['id' => self::PLACE]]]));
		$this->assertTrue(RelayResponseCache::is_cacheable('sources', ['success' => true, 'data' => ['info' => ['id' => self::PLACE]]]));
		$this->assertFalse(RelayResponseCache::is_cacheable('auth/license', ['success' => true, 'data' => $reviews]), 'Only reviews and sources are cached.');
	}

	public function test_an_unreachable_relay_is_never_cached(): void
	{
		$GLOBALS['wp_http_error_mock'] = new \WP_Error('http_request_failed', 'timeout');

		$this->fetch_in_new_request();
		$GLOBALS['wp_http_error_mock'] = null;
		$second = $this->fetch_in_new_request();

		$this->assertSame(2, $this->relay_gets());
		$this->assertTrue($second['success']);
	}

	public function test_after_a_flush_a_refusal_reaches_the_feed_instead_of_the_cached_success(): void
	{
		$this->fetch_in_new_request();
		RelayResponseCache::flush();
		$this->relay_answers(['id' => 'reviewsLicenseNotValid'], false, 403);

		$refused = $this->fetch_in_new_request();

		$this->assertSame(2, $this->relay_gets());
		$this->assertSame('reviewsLicenseNotValid', $refused['id'] ?? null, 'Once flushed, the relay\'s own answer reaches the feed.');
		$this->assertArrayNotHasKey('data', $refused);
	}

	// ---- Invalidation triggers ----

	public function test_flush_makes_every_entry_a_miss(): void
	{
		$this->fetch_in_new_request();
		RelayResponseCache::flush();

		$this->fetch_in_new_request();

		$this->assertSame(2, $this->relay_gets());
	}

	public function test_clear_all_caches_purge_flushes_the_cache(): void
	{
		$this->install_wpdb();
		$this->fetch_in_new_request();

		SBR_Feed_Saver_Manager::clear_plugin_cache();
		$this->fetch_in_new_request();

		$this->assertSame(2, $this->relay_gets());
	}

	public function test_the_cron_refresh_asks_the_relay_and_its_answer_replaces_the_stored_one(): void
	{
		$this->install_wpdb();
		$this->fetch_in_new_request();

		// The cron's own request: it starts the refresh, then fetches the source.
		RemoteRequest::flush_memo();
		(new FeedCacheUpdateService())->do_updates();
		$this->relay_answers(['reviews' => [['id' => 'r-cron', 'rating' => 4]]]);
		$cron = (new RemoteRequest('google', ['business' => self::PLACE, 'account_id' => self::PLACE, 'info' => []], 'reviews'))->fetch();

		$this->assertSame(2, $this->relay_gets(), 'The cron refresh must not be served from the cache.');
		$this->assertSame('r-cron', $cron['data']['reviews'][0]['id']);

		$next = $this->fetch_in_new_request();
		$this->assertSame(2, $this->relay_gets(), 'The next request reads what the cron fetched.');
		$this->assertSame('r-cron', $next['data']['reviews'][0]['id']);
	}

	public function test_the_cron_refresh_does_not_rotate_the_generation(): void
	{
		$this->install_wpdb();
		(new FeedCacheUpdateService())->do_updates();

		$this->assertArrayNotHasKey(RelayResponseCache::GENERATION_OPTION, $GLOBALS['wp_options_mock'], 'A rotation per tick would orphan every source\'s transient each hour.');
	}

	public function test_an_answer_in_flight_during_a_flush_lands_under_the_old_generation(): void
	{
		$slot = RelayResponseCache::slot('google', self::PLACE);
		RelayResponseCache::flush();
		RelayResponseCache::put($slot, 'google', 'variant', 'reviews', ['success' => true, 'data' => ['reviews' => [['id' => 'old']]]]);

		$this->assertNull(RelayResponseCache::get(RelayResponseCache::slot('google', self::PLACE), 'google', 'variant'));
	}

	public function test_a_google_api_type_change_is_a_miss(): void
	{
		$GLOBALS['wp_options_mock']['sbr_apikeys'] = ['googleApiType' => 'places'];
		$this->fetch_in_new_request();
		$GLOBALS['wp_options_mock']['sbr_apikeys'] = ['googleApiType' => 'places_new'];

		$this->fetch_in_new_request();

		$this->assertSame(2, $this->relay_gets(), 'SBRelay sends api_type to the relay, so it shapes the answer.');
	}

	public function test_adding_or_editing_a_source_forgets_only_that_source(): void
	{
		$this->install_wpdb();
		$this->fetch_in_new_request('reviews', null, 'google', self::PLACE);
		$this->fetch_in_new_request('reviews', null, 'google', 'ChIJ_OTHER');

		SBR_Sources::update_or_insert(['id' => self::PLACE, 'provider' => 'google', 'name' => 'Biz']);
		$this->fetch_in_new_request('reviews', null, 'google', self::PLACE);
		$this->fetch_in_new_request('reviews', null, 'google', 'ChIJ_OTHER');

		$this->assertSame(3, $this->relay_gets(), 'Only the re-added source goes back to the relay; the other stays cached.');
	}

	public function test_deleting_a_source_forgets_it(): void
	{
		$this->install_wpdb();
		$this->fetch_in_new_request('reviews', null, 'google', self::PLACE);
		$this->fetch_in_new_request('reviews', null, 'google', 'ChIJ_OTHER');

		$GLOBALS['sbr_test_nonce_ok'] = true;
		$GLOBALS['sbr_test_user_can'] = true;
		$_POST = ['nonce' => 'n', 'sourceID' => '5', 'sourceAccountID' => self::PLACE, 'sourceProvider' => 'google'];
		$this->relay_answers(['removed' => true]);
		ob_start();
		try {
			SBR_Feed_Saver_Manager::delete_source();
			$this->fail('delete_source() ends the request.');
		} catch (\SBR_Test_Halt $halt) {
			$this->assertSame('wp_die', $halt->getMessage());
		} finally {
			ob_end_clean();
		}

		$this->relay_answers(['reviews' => [['id' => 'r1']]]);
		$this->fetch_in_new_request('reviews', null, 'google', self::PLACE);
		$this->fetch_in_new_request('reviews', null, 'google', 'ChIJ_OTHER');

		$this->assertSame(3, $this->relay_gets(), 'The deleted source misses; the other stays cached.');
	}

	public function test_forget_source_with_no_tenant_scope_is_a_no_op(): void
	{
		$GLOBALS['wp_options_mock']['sbr_settings'] = [];

		RelayResponseCache::forget_source('google', self::PLACE);

		$this->assertSame([], array_filter((array) $GLOBALS['wp_transients_mock']));
	}

	// ---- BC: what the feed receives ----

	public function test_a_hit_hands_the_feed_the_same_shape_as_a_relay_call(): void
	{
		$this->relay_answers(['info' => ['id' => self::PLACE, 'name' => 'Biz', 'rating' => 4.5, 'total_rating' => 12]]);
		$live = $this->fetch_in_new_request('sources');
		$hit  = $this->fetch_in_new_request('sources');

		$this->assertSame(1, $this->relay_gets());
		$this->assertSame(['success' => true, 'data' => ['info' => ['id' => self::PLACE, 'name' => 'Biz', 'rating' => 4.5, 'total_rating' => 12]]], $live);
		$this->assertSame($live, $hit);
	}

	public function test_a_source_with_no_business_id_still_returns_an_empty_string(): void
	{
		$this->assertSame('', (new RemoteRequest('google', ['business' => ''], 'reviews'))->fetch());
		$this->assertSame(0, $this->relay_gets());
	}

	private function install_wpdb(): void
	{
		$GLOBALS['wpdb'] = new class () {
			public $prefix = 'wp_';

			public function prepare($query, ...$args)
			{
				return $query;
			}

			public function esc_like($text)
			{
				return (string) $text;
			}

			public function get_results($sql, $output = 'OBJECT')
			{
				return [];
			}

			public function get_var($sql)
			{
				return null;
			}

			public function query($sql)
			{
				return 1;
			}

			public function insert($table, $data, $format = null)
			{
				return 1;
			}

			public function update($table, $data, $where, $format = null, $where_format = null)
			{
				return 1;
			}
		};
	}
}
