<?php

namespace SmashBalloon\Reviews\Tests\Unit;

require_once __DIR__ . '/Doubles/FeedSaverClassExistsDouble.php';

use PHPUnit\Framework\TestCase;
use SmashBalloon\Reviews\Pro\Services\BulkUpdate\Bulk_EDD_Reviews_Update;
use SmashBalloon\Reviews\Pro\Services\BulkUpdate\Bulk_External_Reviews_Update;
use SmashBalloon\Reviews\Pro\Services\BulkUpdate\Bulk_Reviews_Update;
use SmashBalloon\Reviews\Pro\Services\BulkUpdate\Bulk_WooCommerce_Reviews_Update;
use SmashBalloon\Reviews\Pro\Services\Upgrade\Routines\ForgetDeletedSourcesHistoryRoutine;

/**
 * SMASH-2716: a source deleted before 2.16.1 kept its `is_done` bulk entry, so re-adding it imported no
 * history. The upgrade forgets every entry whose source is gone, once, and nothing else.
 *
 * @group bulk-history
 * @group smash-2716
 */
class Smash2716ForgetDeletedSourcesHistoryTest extends TestCase
{
	/** @var mixed */
	private $saved_wpdb;

	/** @var array<string, mixed> Process-wide globals delete_source() needs, saved in setUp(). */
	private $saved_globals = [];

	private const HARNESS_GLOBALS = ['_POST', 'sbr_test_nonce_ok', 'sbr_test_user_can', 'wp_http_response_code_mock', 'wp_http_body_mock', 'sbr_test_absent_classes'];

	protected function setUp(): void
	{
		parent::setUp();
		global $wp_options_mock, $wp_cleared_hooks_mock, $wpdb;
		$wp_options_mock       = [];
		$wp_cleared_hooks_mock = [];
		$this->saved_wpdb      = $wpdb ?? null;
		foreach (self::HARNESS_GLOBALS as $name) {
			if (array_key_exists($name, $GLOBALS)) {
				$this->saved_globals[ $name ] = $GLOBALS[ $name ];
			}
		}
	}

	protected function tearDown(): void
	{
		global $wp_options_mock, $wp_cleared_hooks_mock, $wpdb;
		$wpdb                  = $this->saved_wpdb;
		foreach (self::HARNESS_GLOBALS as $name) {
			if (array_key_exists($name, $this->saved_globals)) {
				$GLOBALS[ $name ] = $this->saved_globals[ $name ];
			} else {
				unset($GLOBALS[ $name ]);
			}
		}
		$wp_options_mock       = [];
		$wp_cleared_hooks_mock = [];
		parent::tearDown();
	}

	/**
	 * @param array<int, array<string, string>> $rows  What the sources table holds.
	 * @param string                            $error last_error after the read.
	 */
	private function sources(array $rows, string $error = ''): void
	{
		$GLOBALS['wpdb'] = new class ($rows, $error) {
			/** @var string */
			public $prefix = 'wp_';
			/** @var string */
			public $last_error;
			/** @var list<string> Every query get_results() received. */
			public $queries = [];
			/** @var array<int, array<string, string>> */
			private $rows;

			public function __construct(array $rows, string $error)
			{
				$this->rows       = $rows;
				$this->last_error = $error;
			}

			public function prepare($sql, ...$args)
			{
				return $sql;
			}

			public function get_results($sql, $output = 'OBJECT')
			{
				$this->queries[] = (string) $sql;
				// A failed ARRAY_A read answers array(), as wpdb::get_results() does.
				return $this->last_error !== '' ? [] : $this->rows;
			}
		};
	}

	private function done(string $provider): array
	{
		return ['provider' => $provider, 'retry' => false, 'is_done' => true, 'page' => 3];
	}

	private function seed(): void
	{
		global $wp_options_mock;
		$wp_options_mock['sbr_bulk_sources'] = [
			'ChIJ_live'    => $this->done('google'),
			'ChIJ_deleted' => $this->done('google'),
			'yelp-gone'    => $this->done('yelp'),
			'ChIJ_running' => ['provider' => 'google', 'retry' => false, 'is_done' => false, 'page' => 2],
		];
		$wp_options_mock['sbr_bulk_external'] = [
			'airbnb_123' => ['is_done' => true],
			'booking_77' => ['is_done' => true],
		];
	}

	private function option(string $name): array
	{
		global $wp_options_mock;

		return $wp_options_mock[ $name ] ?? [];
	}

	public function test_only_entries_whose_source_is_gone_are_forgotten(): void
	{
		$this->seed();
		$this->sources([
			['account_id' => 'ChIJ_live', 'provider' => 'google'],
			['account_id' => 'ChIJ_running', 'provider' => 'google'],
			['account_id' => '123', 'provider' => 'airbnb'],
		]);

		( new ForgetDeletedSourcesHistoryRoutine() )->register();

		$this->assertSame(['ChIJ_live', 'ChIJ_running'], array_keys($this->option('sbr_bulk_sources')), 'live and in-progress sources keep their state');
		$this->assertSame(['airbnb_123'], array_keys($this->option('sbr_bulk_external')));
		$this->assertNotFalse(get_option(ForgetDeletedSourcesHistoryRoutine::DONE_OPTION));
	}

	public function test_each_forgotten_source_has_its_own_pending_event_cleared(): void
	{
		global $wp_cleared_hooks_mock;
		$this->seed();
		$this->sources([['account_id' => 'ChIJ_live', 'provider' => 'google'], ['account_id' => 'ChIJ_running', 'provider' => 'google'], ['account_id' => '123', 'provider' => 'airbnb']]);

		( new ForgetDeletedSourcesHistoryRoutine() )->register();

		$this->assertContains(['hook' => 'sbr_reviews_bulk_cron', 'args' => [['source_account_id' => 'ChIJ_deleted', 'source_provider' => 'google']]], $wp_cleared_hooks_mock);
		$this->assertContains(['hook' => 'sbr_reviews_bulk_cron', 'args' => [['source_account_id' => 'yelp-gone', 'source_provider' => 'yelp']]], $wp_cleared_hooks_mock);
		$this->assertContains(['hook' => 'sbr_external_reviews_bulk_cron', 'args' => [['source_id' => '77', 'provider' => 'booking']]], $wp_cleared_hooks_mock);
		$this->assertCount(3, $wp_cleared_hooks_mock, 'no event is cleared for a source that still exists');
	}

	public function test_a_re_added_source_imports_its_history_again(): void
	{
		$this->seed();
		$this->sources([['account_id' => 'ChIJ_live', 'provider' => 'google'], ['account_id' => '123', 'provider' => 'airbnb']]);

		( new ForgetDeletedSourcesHistoryRoutine() )->register();

		$task                  = new Bulk_Reviews_Update();
		$task->account_id       = 'ChIJ_deleted';
		$task->account_provider = 'google';
		$this->assertTrue($task->should_make_call(), 'the WPSA 102751 shape: delete before 2.16.1, then re-add');
		$this->assertTrue(( new Bulk_External_Reviews_Update() )->check_source_needs_update('77', 'booking'), 'the gate maybe_schedule_bulk_update() asks on re-add');
		$this->assertFalse(( new Bulk_External_Reviews_Update() )->check_source_needs_update('123', 'airbnb'), 'a live external source stays done');
	}

	public function test_an_entry_without_a_provider_clears_the_event_for_each_history_provider(): void
	{
		global $wp_options_mock, $wp_cleared_hooks_mock;
		$wp_options_mock['sbr_bulk_sources'] = ['legacy-id' => ['is_done' => true]];
		$this->sources([]);

		( new ForgetDeletedSourcesHistoryRoutine() )->register();

		$this->assertSame([], $this->option('sbr_bulk_sources'));
		$this->assertSame(['google', 'yelp'], array_map(static function ($cleared) {
			return $cleared['args'][0]['source_provider'];
		}, $wp_cleared_hooks_mock));
	}

	public function test_a_live_source_keyed_with_html_entities_is_kept(): void
	{
		global $wp_options_mock;
		// SBR_Sources::insert() stores account_id decoded; an older bulk key may still be encoded.
		$wp_options_mock['sbr_bulk_sources']  = ['k&oslash;benhavn-cafe' => $this->done('yelp')];
		$wp_options_mock['sbr_bulk_external'] = ['booking_h&aelig;r' => ['is_done' => true]];
		$this->sources([['account_id' => 'københavn-cafe', 'provider' => 'yelp'], ['account_id' => 'hær', 'provider' => 'booking']]);

		( new ForgetDeletedSourcesHistoryRoutine() )->register();

		$this->assertSame(['k&oslash;benhavn-cafe'], array_keys($this->option('sbr_bulk_sources')));
		$this->assertSame(['booking_h&aelig;r'], array_keys($this->option('sbr_bulk_external')));
	}

	public function test_running_it_again_changes_nothing(): void
	{
		global $wp_options_mock, $wp_cleared_hooks_mock;
		$this->seed();
		$this->sources([['account_id' => 'ChIJ_live', 'provider' => 'google'], ['account_id' => '123', 'provider' => 'airbnb']]);
		$routine = new ForgetDeletedSourcesHistoryRoutine();
		$routine->register();
		$after_first           = [$this->option('sbr_bulk_sources'), $this->option('sbr_bulk_external')];
		$wp_cleared_hooks_mock = [];

		unset($wp_options_mock[ ForgetDeletedSourcesHistoryRoutine::DONE_OPTION ]);
		$routine->register();

		$this->assertSame($after_first, [$this->option('sbr_bulk_sources'), $this->option('sbr_bulk_external')]);
		$this->assertSame([], $wp_cleared_hooks_mock, 'nothing left to forget, so no event is touched');
	}

	public function test_a_failed_sources_read_forgets_nothing_and_tries_again(): void
	{
		$this->seed();
		$this->sources([], 'Table wp_sbr_sources doesn\'t exist');

		( new ForgetDeletedSourcesHistoryRoutine() )->register();

		$this->assertCount(4, $this->option('sbr_bulk_sources'));
		$this->assertCount(2, $this->option('sbr_bulk_external'));
		$this->assertFalse(get_option(ForgetDeletedSourcesHistoryRoutine::DONE_OPTION, false), 'not marked done, so a later load runs it');
	}

	public function test_it_runs_once(): void
	{
		global $wp_options_mock;
		$this->seed();
		$wp_options_mock[ ForgetDeletedSourcesHistoryRoutine::DONE_OPTION ] = 1700000000;
		$this->sources([]);

		( new ForgetDeletedSourcesHistoryRoutine() )->register();

		$this->assertCount(4, $this->option('sbr_bulk_sources'), 'already done: nothing touched');
	}

	public function test_no_sources_left_means_every_entry_is_forgotten(): void
	{
		$this->seed();
		$this->sources([]);

		( new ForgetDeletedSourcesHistoryRoutine() )->register();

		$this->assertSame([], $this->option('sbr_bulk_sources'));
		$this->assertSame([], $this->option('sbr_bulk_external'));
	}

	public function test_the_pro_routine_manager_registers_it(): void
	{
		$routines = new \ReflectionProperty(\SmashBalloon\Reviews\Pro\Services\Upgrade\RoutineManagerService::class, 'routines');
		$routines->setAccessible(true);

		$this->assertContains(ForgetDeletedSourcesHistoryRoutine::class, $routines->getValue(new \SmashBalloon\Reviews\Pro\Services\Upgrade\RoutineManagerService()));
	}

	/**
	 * @param array<string, mixed> $item
	 */
	private function event(int $timestamp, string $hook, array $item): void
	{
		global $wp_options_mock;
		$args = [$item];
		$wp_options_mock['cron'][ $timestamp ][ $hook ][ md5(serialize($args)) ] = ['schedule' => false, 'args' => $args];
	}

	/** @return list<string> "hook:first arg" for every pending event. */
	private function pending(): array
	{
		$left = [];
		foreach (_get_cron_array() as $hooks) {
			foreach ($hooks as $hook => $events) {
				foreach ($events as $event) {
					$left[] = $hook . ':' . (string) wp_json_encode($event['args'][0]);
				}
			}
		}
		sort($left);

		return $left;
	}

	public function test_woocommerce_and_edd_state_of_a_gone_source_is_forgotten_too(): void
	{
		global $wp_options_mock;
		$wp_options_mock['sbr_bulk_woocommerce'] = ['501' => ['is_done' => true], '777' => ['is_done' => true], 'wc_multi_gone' => ['is_done' => true]];
		$wp_options_mock['sbr_bulk_edd']         = ['9' => ['is_done' => true], '10' => ['is_done' => true]];
		// An Airbnb listing with the same bare id as the gone product doesn't keep the product's state.
		$this->sources([['account_id' => '777', 'provider' => 'woocommerce'], ['account_id' => '10', 'provider' => 'edd'], ['account_id' => '501', 'provider' => 'airbnb']]);

		( new ForgetDeletedSourcesHistoryRoutine() )->register();

		$this->assertSame([777], array_keys($this->option('sbr_bulk_woocommerce')), 'PHP stores a numeric id key as an int');
		$this->assertSame([10], array_keys($this->option('sbr_bulk_edd')));
		$this->assertTrue(( new Bulk_WooCommerce_Reviews_Update() )->check_product_option('501'), 'a re-added product imports past its first 20 again');
		$this->assertTrue(( new Bulk_EDD_Reviews_Update() )->check_download_option('9'));
		$this->assertFalse(( new Bulk_WooCommerce_Reviews_Update() )->check_product_option('777'), 'a live product stays done');
	}

	public function test_a_pending_event_of_a_gone_source_is_unscheduled_even_without_an_entry(): void
	{
		$this->event(1000, 'sbr_reviews_bulk_cron', ['source_account_id' => 'ChIJ_never_fired', 'source_provider' => 'google']);
		$this->event(1000, 'sbr_reviews_bulk_cron', ['source_account_id' => 'ChIJ_live', 'source_provider' => 'google']);
		$this->event(1060, 'sbr_external_reviews_bulk_cron', ['source_id' => '77', 'provider' => 'booking']);
		$this->event(1060, 'sbr_external_reviews_bulk_cron', ['source_id' => '123', 'provider' => 'airbnb']);
		$this->event(1060, 'sbr_woocommerce_bulk_cron', ['product_id' => '501']);
		$this->event(1060, 'sbr_woocommerce_bulk_cron', ['source_id' => 'wc_multi_gone', 'product_ids' => [1, 2], 'type' => 'multi_product']);
		$this->event(1060, 'sbr_woocommerce_bulk_cron', ['product_id' => '777']);
		$this->event(1120, 'sbr_edd_bulk_cron', ['download_id' => '9']);
		$this->event(1120, 'sbr_edd_bulk_cron', ['source_id' => 'edd_multi_live', 'download_ids' => [3], 'type' => 'multi_download']);
		$this->event(1120, 'sbr_feed_update', ['source_account_id' => 'ChIJ_never_fired']);
		$this->sources([
			['account_id' => 'ChIJ_live', 'provider' => 'google'],
			['account_id' => '123', 'provider' => 'airbnb'],
			['account_id' => '777', 'provider' => 'woocommerce'],
			['account_id' => 'edd_multi_live', 'provider' => 'edd'],
			['account_id' => '501', 'provider' => 'airbnb'],
		]);

		( new ForgetDeletedSourcesHistoryRoutine() )->register();

		$this->assertSame([
			'sbr_edd_bulk_cron:{"source_id":"edd_multi_live","download_ids":[3],"type":"multi_download"}',
			'sbr_external_reviews_bulk_cron:{"source_id":"123","provider":"airbnb"}',
			'sbr_feed_update:{"source_account_id":"ChIJ_never_fired"}',
			'sbr_reviews_bulk_cron:{"source_account_id":"ChIJ_live","source_provider":"google"}',
			'sbr_woocommerce_bulk_cron:{"product_id":"777"}',
		], $this->pending(), 'only events naming a gone source go; other hooks are never touched');
	}

	public function test_forgetting_a_woocommerce_or_edd_source_clears_its_pending_events_only(): void
	{
		global $wp_options_mock;
		$wp_options_mock['sbr_bulk_woocommerce'] = ['501' => ['is_done' => true], '502' => ['is_done' => true]];
		// Scheduled the way the add-source paths do (SBR_New_Providers_Manager), not hand-seeded.
		( new Bulk_WooCommerce_Reviews_Update() )->schedule_task(['product_id' => '501'], 1060);
		( new Bulk_WooCommerce_Reviews_Update() )->schedule_task(['product_id' => '502'], 1060);
		( new Bulk_EDD_Reviews_Update() )->schedule_task(['source_id' => 'edd_multi_x', 'download_ids' => [3], 'type' => 'multi_download'], 1120);
		$this->event(1180, 'sbr_woocommerce_bulk_cron', ['product_id' => '']);

		Bulk_WooCommerce_Reviews_Update::forget_source('501');
		Bulk_EDD_Reviews_Update::forget_source('edd_multi_x');
		Bulk_WooCommerce_Reviews_Update::forget_source('');

		$this->assertSame([502], array_keys($this->option('sbr_bulk_woocommerce')));
		$this->assertSame(['sbr_woocommerce_bulk_cron:{"product_id":""}', 'sbr_woocommerce_bulk_cron:{"product_id":"502"}'], $this->pending(), 'an empty id forgets nothing');
	}

	/**
	 * Runs the real Delete Source AJAX handler for one source, with the relay answering "removed".
	 */
	private function delete_source(string $account_id, string $provider): void
	{
		$GLOBALS['sbr_test_nonce_ok']          = true;
		$GLOBALS['sbr_test_user_can']          = true;
		$GLOBALS['wp_http_response_code_mock'] = 200;
		$GLOBALS['wp_http_body_mock']          = '{"success":true,"message":"Source removed."}';
		$_POST = ['nonce' => 'n', 'sourceID' => '7', 'sourceAccountID' => $account_id, 'sourceProvider' => $provider];
		$GLOBALS['wpdb'] = new class {
			/** @var string */
			public $prefix = 'wp_';
			/** @var string */
			public $last_error = '';

			/** @param array<int, mixed> $args */
			public function __call(string $name, array $args)
			{
				if ($name === 'prepare') {
					return $args[0] ?? '';
				}

				return in_array($name, ['get_results', 'get_col'], true) ? [] : null;
			}
		};

		ob_start();
		try {
			\SmashBalloon\Reviews\Common\Builder\SBR_Feed_Saver_Manager::delete_source();
			$this->fail('delete_source() ends in wp_die()');
		} catch (\SBR_Test_Halt $halt) {
			$this->assertSame('wp_die', $halt->getMessage(), 'it reached the end of the handler, past the relay gate');
		} finally {
			ob_end_clean();
		}
	}

	public function test_delete_source_forgets_woocommerce_state_and_events_for_that_provider_only(): void
	{
		global $wp_options_mock;
		$wp_options_mock['sbr_bulk_woocommerce'] = ['501' => ['is_done' => true], '502' => ['is_done' => true]];
		$wp_options_mock['sbr_bulk_edd']         = ['501' => ['is_done' => true]];
		( new Bulk_WooCommerce_Reviews_Update() )->schedule_task(['product_id' => '501'], 1060);
		( new Bulk_EDD_Reviews_Update() )->schedule_task(['download_id' => '501'], 1060);

		$this->delete_source('501', 'woocommerce');

		$this->assertSame([502], array_keys($this->option('sbr_bulk_woocommerce')));
		$this->assertSame([501], array_keys($this->option('sbr_bulk_edd')), 'an EDD download with the same bare id keeps its state');
		$this->assertSame(['sbr_edd_bulk_cron:{"download_id":"501"}'], $this->pending());
		$this->assertTrue(( new Bulk_WooCommerce_Reviews_Update() )->check_product_option('501'), 're-adding the product imports past its first 20 again');
	}

	public function test_delete_source_forgets_edd_state_and_events_for_that_provider_only(): void
	{
		global $wp_options_mock;
		$wp_options_mock['sbr_bulk_edd']         = ['9' => ['is_done' => true]];
		$wp_options_mock['sbr_bulk_woocommerce'] = ['9' => ['is_done' => true]];
		( new Bulk_EDD_Reviews_Update() )->schedule_task(['download_id' => '9'], 1060);
		( new Bulk_WooCommerce_Reviews_Update() )->schedule_task(['product_id' => '9'], 1060);

		$this->delete_source('9', 'edd');

		$this->assertSame([], $this->option('sbr_bulk_edd'));
		$this->assertSame([9], array_keys($this->option('sbr_bulk_woocommerce')));
		$this->assertSame(['sbr_woocommerce_bulk_cron:{"product_id":"9"}'], $this->pending());
	}

	public function test_the_sources_read_asks_only_for_the_two_columns_it_uses(): void
	{
		$this->seed();
		$this->sources([['account_id' => 'ChIJ_live', 'provider' => 'google']]);

		( new ForgetDeletedSourcesHistoryRoutine() )->register();

		$this->assertCount(1, $GLOBALS['wpdb']->queries);
		$this->assertStringStartsWith('SELECT account_id, provider FROM wp_sbr_sources WHERE provider IN (', $GLOBALS['wpdb']->queries[0], 'no `info` JSON per row');
	}

	public function test_a_re_added_google_source_gets_its_history_import_scheduled(): void
	{
		global $wp_options_mock;
		$this->seed();
		$wp_options_mock['sbr_apikeys'] = ['google' => 'key'];
		$this->sources([['account_id' => 'ChIJ_live', 'provider' => 'google'], ['account_id' => 'ChIJ_running', 'provider' => 'google']]);
		( new ForgetDeletedSourcesHistoryRoutine() )->register();

		// Re-added: the row is back, and the hourly history check schedules what has no done entry.
		$this->sources([['account_id' => 'ChIJ_live', 'provider' => 'google'], ['account_id' => 'ChIJ_deleted', 'provider' => 'google']]);
		Bulk_Reviews_Update::schedule_needed_sources_history();

		$this->assertSame(['sbr_reviews_bulk_cron:{"source_account_id":"ChIJ_deleted","source_provider":"google"}'], $this->pending(), 'the live, done source is not scheduled again');
	}

	public function test_a_delete_without_the_pro_bulk_classes_re_arms_the_routine_for_the_next_pro_load(): void
	{
		global $wp_options_mock;
		$wp_options_mock['sbr_bulk_sources'] = ['ChIJ_gone' => $this->done('google'), 'ChIJ_live' => $this->done('google')];
		$wp_options_mock[ ForgetDeletedSourcesHistoryRoutine::DONE_OPTION ] = 1700000000;
		$GLOBALS['sbr_test_absent_classes'] = [
			Bulk_Reviews_Update::class,
			Bulk_External_Reviews_Update::class,
			Bulk_WooCommerce_Reviews_Update::class,
			Bulk_EDD_Reviews_Update::class,
		];

		$this->delete_source('ChIJ_gone', 'google');

		$this->assertSame(['ChIJ_gone', 'ChIJ_live'], array_keys($this->option('sbr_bulk_sources')), 'Free cannot forget it itself');
		$this->assertFalse(get_option(ForgetDeletedSourcesHistoryRoutine::DONE_OPTION, false));

		// Pro is back: the routine runs again and forgets what the Free delete left.
		$GLOBALS['sbr_test_absent_classes'] = [];
		$this->sources([['account_id' => 'ChIJ_live', 'provider' => 'google']]);
		( new ForgetDeletedSourcesHistoryRoutine() )->register();

		$this->assertSame(['ChIJ_live'], array_keys($this->option('sbr_bulk_sources')));
	}

	public function test_a_delete_with_the_pro_bulk_classes_keeps_the_routine_done(): void
	{
		global $wp_options_mock;
		$wp_options_mock[ ForgetDeletedSourcesHistoryRoutine::DONE_OPTION ] = 1700000000;

		$this->delete_source('ChIJ_gone', 'google');

		$this->assertSame(1700000000, get_option(ForgetDeletedSourcesHistoryRoutine::DONE_OPTION, false), 'Delete Source forgot it already');
	}
}
