<?php

namespace SmashBalloon\Reviews\Tests\Unit;

use PHPUnit\Framework\TestCase;
use SmashBalloon\Reviews\Common\Builder\SBR_Feed_Saver_Manager;
use SmashBalloon\Reviews\Common\RemoteRequest;
use SmashBalloon\Reviews\Common\Services\Upgrade\Routines\RecordGoogleKeyBaselineRoutine;

/**
 * SMASH-2888: a keyed Google fetch sends SMASH-1161's `since` only for a source whose first import came before the
 * current key, since only then is there a keyless gap to fill. Every relay walk it skips is up to 200 paid units.
 */
class Smash2888GoogleSinceKeylessOnlyTest extends TestCase
{
	private const PLACE = 'ChIJ_PLACE';
	private const KEY   = 'customer-key';

	/** Key set 2026-06-01 00:00 UTC. */
	private const KEY_AT = 1780272000;

	/** @var array<string, mixed> */
	private $saved = [];

	/** @var list<string> */
	public $queries = [];

	protected function setUp(): void
	{
		parent::setUp();
		foreach (['wpdb', 'wp_options_mock'] as $global) {
			$this->saved[ $global ] = $GLOBALS[ $global ] ?? null;
		}
		$GLOBALS['wp_options_mock'] = ['sbr_apikeys' => ['google' => self::KEY], 'sbr_settings' => ['access_token' => 'x']];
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

	/** A $wpdb answering the first-import newest (MAX time_stamp) and first-row (created_on) queries. */
	private function install_wpdb(?string $newest, ?string $first_created): void
	{
		$test            = $this;
		$GLOBALS['wpdb'] = new class ($newest, $first_created, $test) {
			public $prefix = 'wp_';
			private $newest;
			private $first;
			private $test;

			public function __construct(?string $newest, ?string $first, $test)
			{
				$this->newest = $newest;
				$this->first  = $first;
				$this->test   = $test;
			}

			public function prepare($query, ...$args)
			{
				foreach ($args as $arg) {
					$query = preg_replace('/%[sd]/', "'" . addslashes((string) $arg) . "'", $query, 1);
				}

				return $query;
			}

			public function get_var($sql)
			{
				$this->test->queries[] = $sql;
				if (strpos($sql, 'MAX(time_stamp)') !== false) {
					return $this->newest;
				}
				if (strpos($sql, 'COUNT(created_on)') !== false) {
					return $this->first;
				}

				return null;
			}
		};
	}

	private function key_state(?string $key = self::KEY, int $at = self::KEY_AT): void
	{
		$GLOBALS['wp_options_mock'][ RemoteRequest::GOOGLE_KEY_OPTION ] = ['at' => $at, 'key' => RemoteRequest::google_key_hash($key)];
	}

	/** @return array<string, mixed> */
	private function sent_args(array $args = []): array
	{
		$request = new RemoteRequest('google', $args + ['business' => self::PLACE, 'account_id' => self::PLACE], 'reviews');
		$method  = new \ReflectionMethod(RemoteRequest::class, 'buildBaseArgs');
		$method->setAccessible(true);
		$sent = $method->invoke($request);
		$this->assertIsArray($sent);

		return $sent;
	}

	public function test_a_source_first_imported_with_the_key_set_sends_no_since(): void
	{
		$this->key_state();
		$this->install_wpdb('2026-07-01 10:00:00', '2026-07-01 09:00:00');

		$this->assertArrayNotHasKey('since', $this->sent_args());
	}

	public function test_a_source_imported_keyless_before_the_key_still_sends_since(): void
	{
		$this->key_state();
		$this->install_wpdb('2026-03-01 10:00:00', '2026-03-01 09:00:00');

		$this->assertSame(gmmktime(10, 0, 0, 3, 1, 2026), $this->sent_args()['since'] ?? null);
	}

	public function test_first_row_stored_in_the_same_second_as_the_key_counts_as_keyed(): void
	{
		$this->key_state();
		$this->install_wpdb('2026-06-01 00:00:00', '2026-06-01 00:00:00');

		$this->assertArrayNotHasKey('since', $this->sent_args());
	}

	/** BC: a site with no recorded state (routine not run yet) sends `since` exactly as before SMASH-2888. */
	public function test_no_recorded_state_keeps_the_old_behaviour_and_reads_no_new_query(): void
	{
		$this->install_wpdb('2026-07-01 10:00:00', '2026-07-01 09:00:00');

		$this->assertSame(gmmktime(10, 0, 0, 7, 1, 2026), $this->sent_args()['since'] ?? null);
		$this->assertCount(1, $this->queries, 'only SMASH-1161\'s first-import query, as before');
	}

	/** A key changed by a build that doesn't record it (a downgrade): the recorded time can't be trusted. */
	public function test_a_key_that_no_longer_matches_the_record_keeps_sending_since(): void
	{
		$this->key_state('the-old-key');
		$this->install_wpdb('2026-07-01 10:00:00', '2026-07-01 09:00:00');

		$this->assertSame(gmmktime(10, 0, 0, 7, 1, 2026), $this->sent_args()['since'] ?? null);
	}

	public function test_rows_older_than_created_on_keep_sending_since(): void
	{
		$this->key_state();
		$this->install_wpdb('2026-07-01 10:00:00', null);

		$this->assertSame(gmmktime(10, 0, 0, 7, 1, 2026), $this->sent_args()['since'] ?? null);
	}

	public function test_a_source_with_no_rows_sends_no_since_and_skips_the_new_query(): void
	{
		$this->key_state();
		$this->install_wpdb(null, null);

		$this->assertArrayNotHasKey('since', $this->sent_args());
		$this->assertCount(1, $this->queries);
	}

	public function test_a_closed_gap_still_sends_nothing_and_queries_nothing(): void
	{
		$this->key_state();
		$GLOBALS['wp_options_mock'][ RemoteRequest::GAP_OPTION ] = [self::PLACE => RemoteRequest::GAP_CLOSED];
		$this->install_wpdb('2026-03-01 10:00:00', '2026-03-01 09:00:00');

		$this->assertArrayNotHasKey('since', $this->sent_args());
		$this->assertCount(0, $this->queries);
	}

	public function test_the_first_record_stamps_now_and_the_key(): void
	{
		$before = time();
		RemoteRequest::record_google_key(null, self::KEY);
		$state = $GLOBALS['wp_options_mock'][ RemoteRequest::GOOGLE_KEY_OPTION ];

		$this->assertGreaterThanOrEqual($before, $state['at']);
		$this->assertSame(RemoteRequest::google_key_hash(self::KEY), $state['key']);
	}

	public function test_a_key_swap_or_removal_keeps_the_time_and_a_new_key_after_none_moves_it(): void
	{
		$this->key_state();

		RemoteRequest::record_google_key(self::KEY, 'another-key');
		$this->assertSame(self::KEY_AT, $GLOBALS['wp_options_mock'][ RemoteRequest::GOOGLE_KEY_OPTION ]['at'], 'swap');
		$this->assertSame(RemoteRequest::google_key_hash('another-key'), $GLOBALS['wp_options_mock'][ RemoteRequest::GOOGLE_KEY_OPTION ]['key']);

		RemoteRequest::record_google_key('another-key', null);
		$this->assertSame(self::KEY_AT, $GLOBALS['wp_options_mock'][ RemoteRequest::GOOGLE_KEY_OPTION ]['at'], 'removal');
		$this->assertSame('', $GLOBALS['wp_options_mock'][ RemoteRequest::GOOGLE_KEY_OPTION ]['key']);

		$before = time();
		RemoteRequest::record_google_key(null, self::KEY);
		$this->assertGreaterThanOrEqual($before, $GLOBALS['wp_options_mock'][ RemoteRequest::GOOGLE_KEY_OPTION ]['at'], 'key after none');
	}

	/** The call site: the key's only writer records a Google save, and only a Google one. */
	public function test_saving_a_google_key_records_it_and_other_providers_do_not(): void
	{
		$GLOBALS['wp_options_mock']['sbr_apikeys'] = [];

		SBR_Feed_Saver_Manager::update_provider_apikey('tripadvisor', 'ta-key');
		SBR_Feed_Saver_Manager::update_provider_apikey('googleApiType', 'new');
		$this->assertArrayNotHasKey(RemoteRequest::GOOGLE_KEY_OPTION, $GLOBALS['wp_options_mock']);

		SBR_Feed_Saver_Manager::update_provider_apikey('google', self::KEY);
		$this->assertSame(RemoteRequest::google_key_hash(self::KEY), $GLOBALS['wp_options_mock'][ RemoteRequest::GOOGLE_KEY_OPTION ]['key']);

		SBR_Feed_Saver_Manager::update_provider_apikey('google', '');
		$this->assertSame('', $GLOBALS['wp_options_mock'][ RemoteRequest::GOOGLE_KEY_OPTION ]['key']);
	}

	public function test_the_routine_records_the_current_key_once(): void
	{
		$before = time();
		(new RecordGoogleKeyBaselineRoutine())->register();
		$state = $GLOBALS['wp_options_mock'][ RemoteRequest::GOOGLE_KEY_OPTION ];
		$this->assertGreaterThanOrEqual($before, $state['at']);
		$this->assertSame(RemoteRequest::google_key_hash(self::KEY), $state['key']);

		$this->key_state();
		(new RecordGoogleKeyBaselineRoutine())->register();
		$this->assertSame(self::KEY_AT, $GLOBALS['wp_options_mock'][ RemoteRequest::GOOGLE_KEY_OPTION ]['at'], 'never runs again');
	}

	public function test_a_site_with_no_key_at_upgrade_records_an_empty_key(): void
	{
		$GLOBALS['wp_options_mock']['sbr_apikeys'] = [];
		(new RecordGoogleKeyBaselineRoutine())->register();

		$this->assertSame('', $GLOBALS['wp_options_mock'][ RemoteRequest::GOOGLE_KEY_OPTION ]['key']);
	}
}
