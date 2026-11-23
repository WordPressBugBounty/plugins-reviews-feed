<?php

namespace SmashBalloon\Reviews\Tests\Unit\Invitations;

require_once __DIR__ . '/InvitationsDbTestCase.php';

use SmashBalloon\Reviews\Pro\Integrations\Invitations\InvitationSender;
use SmashBalloon\Reviews\Pro\Integrations\Invitations\InvitationsManager;
use SmashBalloon\Reviews\Pro\Integrations\Invitations\InvitationsRepository;

/**
 * InvitationsManager::sweep() and the schedule check: the order of the steps, the batch loop,
 * the lock released whatever happens, and front-end requests leaving the schedule alone.
 */
class InvitationsSweepTest extends InvitationsDbTestCase
{
	/** @var array<int, string> */
	private $log = array();

	/**
	 * @param array<int, array<int, array<string, mixed>>> $batches What due() answers, call by call.
	 * @param callable|null                                 $send
	 * @param bool                                          $enabled
	 *
	 * @return InvitationsManager
	 */
	private function manager(array $batches, $send = null, $enabled = true)
	{
		$log  = &$this->log;
		$repo = new class ($batches, $log) extends InvitationsRepository {
			/** @var array<int, array<int, array<string, mixed>>> */
			private $batches;

			/** @var array<int, string> */
			private $log;

			/**
			 * @param array<int, array<int, array<string, mixed>>> $batches
			 * @param array<int, string>                            $log
			 */
			public function __construct(array $batches, array &$log)
			{
				$this->batches = $batches;
				$this->log     = &$log;
			}

			public function recover_interrupted()
			{
				$this->log[] = 'recover';

				return 0;
			}

			public function suppress_overdue()
			{
				$this->log[] = 'overdue';

				return 0;
			}

			public function due($limit = 50)
			{
				$this->log[] = 'due';

				return array_shift($this->batches) ?? array();
			}

			public function settle_stale($days)
			{
				$this->log[] = 'settle:' . $days;

				return 0;
			}

			public function prune($days)
			{
				$this->log[] = 'prune';

				return 0;
			}
		};

		return new class ($repo, $send, $log, $enabled) extends InvitationsManager {
			/** @var InvitationsRepository */
			private $repo;

			/** @var bool */
			private $on;

			/** @var callable|null */
			private $send;

			/** @var array<int, string> */
			private $log;

			/**
			 * @param InvitationsRepository $repo
			 * @param callable|null         $send
			 * @param array<int, string>    $log
			 * @param bool                  $on
			 */
			public function __construct($repo, $send, array &$log, $on)
			{
				$this->repo = $repo;
				$this->send = $send;
				$this->log  = &$log;
				$this->on   = $on;
			}

			protected function enabled()
			{
				return $this->on;
			}

			protected function acquire_lock()
			{
				$GLOBALS['wp_options_mock'][ self::LOCK ] = time();

				return true;
			}

			protected function release_lock()
			{
				unset($GLOBALS['wp_options_mock'][ self::LOCK ]);
			}

			protected function repository()
			{
				return $this->repo;
			}

			protected function sender(InvitationsRepository $repository)
			{
				$send = $this->send;
				$log  = &$this->log;

				return new class ($send, $log) extends InvitationSender {
					/** @var callable|null */
					private $fn;

					/** @var array<int, string> */
					private $log;

					/**
					 * @param callable|null      $fn
					 * @param array<int, string> $log
					 */
					public function __construct($fn, array &$log)
					{
						$this->fn  = $fn;
						$this->log = &$log;
					}

					public function send(array $invitation)
					{
						$this->log[] = 'send:' . $invitation['id'];

						return $this->fn ? (bool) call_user_func($this->fn, $invitation) : true;
					}
				};
			}
		};
	}

	public function test_interrupted_and_overdue_rows_are_settled_before_due_rows_are_read()
	{
		$this->manager(array( array( array( 'id' => 1 ) ) ))->sweep();

		// Retention moved to its own daily event (run_prune), so it no longer depends on the sweep running.
		$this->assertSame(array( 'recover', 'overdue', 'due', 'send:1' ), $this->log);
	}

	public function test_retention_runs_while_invitations_are_off()
	{
		$manager = $this->manager(array(), null, false);

		$this->assertSame(0, $manager->sweep(), 'Off: nothing is sent.');
		$this->assertSame(array(), $this->log);

		$manager->run_prune();

		// Settled first: prune() skips scheduled/sending rows, and with the sweep off nothing else would finish
		// them, so a queued buyer's name and email would outlive retention.
		$this->assertSame(array( 'settle:' . InvitationsManager::RETENTION_DAYS, 'prune' ), $this->log, 'Off: old queued rows are settled, then anonymised.');
	}

	public function test_full_batches_keep_the_loop_going_and_a_short_one_ends_it()
	{
		$full = array_map(static function ($i) {
			return array( 'id' => $i );
		}, range(1, InvitationsManager::BATCH));

		$this->manager(array( $full, array( array( 'id' => 999 ) ) ))->sweep();

		$this->assertSame(2, count(array_keys($this->log, 'due', true)));
		$this->assertContains('send:999', $this->log);
	}

	public function test_the_lock_is_released_even_when_a_send_throws()
	{
		$manager = $this->manager(array( array( array( 'id' => 1 ) ) ), static function () {
			throw new \RuntimeException('boom');
		});

		try {
			$manager->sweep();
			$this->fail('the exception reaches the cron runner');
		} catch (\RuntimeException $e) {
			$this->assertArrayNotHasKey(InvitationsManager::LOCK, $GLOBALS['wp_options_mock']);
		}
	}

	public function test_a_front_end_request_leaves_the_schedule_alone()
	{
		$GLOBALS['wp_scheduled_events_mock'] = array( InvitationsManager::SWEEP_HOOK => array( 'timestamp' => 123, 'recurrence' => 'hourly', 'args' => array() ) );
		$GLOBALS['sbr_test_is_admin']        = false;
		$GLOBALS['sbr_test_doing_cron']      = false;

		( new InvitationsManager() )->ensure_sweep_scheduled();
		$this->assertArrayHasKey(InvitationsManager::SWEEP_HOOK, $GLOBALS['wp_scheduled_events_mock'], 'front end: untouched');

		$GLOBALS['sbr_test_is_admin'] = true;
		( new InvitationsManager() )->ensure_sweep_scheduled();
		$this->assertArrayNotHasKey(InvitationsManager::SWEEP_HOOK, $GLOBALS['wp_scheduled_events_mock'], 'admin with invitations off: cleared');

		unset($GLOBALS['sbr_test_is_admin'], $GLOBALS['sbr_test_doing_cron'], $GLOBALS['wp_scheduled_events_mock']);
	}

	public function test_retention_is_scheduled_while_invitations_are_off()
	{
		$GLOBALS['wp_scheduled_events_mock'] = array();
		$GLOBALS['sbr_test_is_admin']        = true;

		try {
			( new InvitationsManager() )->ensure_sweep_scheduled();

			$this->assertArrayNotHasKey(InvitationsManager::SWEEP_HOOK, $GLOBALS['wp_scheduled_events_mock'], 'Off: no sweep.');
			$this->assertSame('daily', $GLOBALS['wp_scheduled_events_mock'][ InvitationsManager::PRUNE_HOOK ]['recurrence'] ?? null, 'Off: retention still runs.');
		} finally {
			unset($GLOBALS['sbr_test_is_admin'], $GLOBALS['wp_scheduled_events_mock']);
		}
	}
}
