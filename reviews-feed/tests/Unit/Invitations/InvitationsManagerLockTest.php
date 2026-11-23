<?php

namespace SmashBalloon\Reviews\Tests\Unit\Invitations;

require_once __DIR__ . '/InvitationsDbTestCase.php';

use SmashBalloon\Reviews\Pro\Integrations\Invitations\InvitationsManager;

/**
 * The sweep lock: a fresh lock, a lock another sweep holds, and the stale-lock takeover,
 * which is a compare-and-swap on the old value so only one of two sweeps can win it.
 */
class InvitationsManagerLockTest extends InvitationsDbTestCase
{
	private function acquire(): bool
	{
		return (bool) $this->call_private(new InvitationsManager(), 'acquire_lock');
	}

	public function test_the_lock_is_taken_only_when_this_sweep_inserted_the_row()
	{
		$this->db()->query_returns = array( 1 );

		$this->assertTrue($this->acquire());
		$this->assertStringContainsString('INSERT IGNORE INTO wp_options', $this->db()->queries[0]);
	}

	public function test_a_lock_another_sweep_holds_is_not_taken()
	{
		$GLOBALS['wp_options_mock'][ InvitationsManager::LOCK ] = time() - 60;
		$this->db()->query_returns = array( 0 );

		$this->assertFalse($this->acquire());
		$this->assertSame(array(), $this->db()->updates, 'a live lock is never taken over');
	}

	public function test_a_stale_lock_is_taken_over_by_compare_and_swap_on_its_old_value()
	{
		$held = time() - 11 * MINUTE_IN_SECONDS;
		$GLOBALS['wp_options_mock'][ InvitationsManager::LOCK ] = $held;
		$this->db()->query_returns  = array( 0 );
		$this->db()->update_returns = array( 1 );

		$this->assertTrue($this->acquire());
		$this->assertCount(1, $this->db()->updates);
		$this->assertSame((string) $held, $this->db()->updates[0]['where']['option_value'], 'the swap matches the value it read');
	}

	public function test_the_sweep_that_loses_the_swap_does_not_run()
	{
		$GLOBALS['wp_options_mock'][ InvitationsManager::LOCK ] = time() - 11 * MINUTE_IN_SECONDS;
		$this->db()->query_returns  = array( 0 );
		$this->db()->update_returns = array( 0 );

		$this->assertFalse($this->acquire(), 'another sweep changed the value first');
	}

	public function test_a_sweep_releases_only_the_lock_it_wrote()
	{
		$this->db()->query_returns = array( 1, 1 );
		$manager                   = new InvitationsManager();

		$this->assertTrue((bool) $this->call_private($manager, 'acquire_lock'));
		$this->call_private($manager, 'release_lock');

		$delete = end($this->db()->queries);
		$this->assertStringContainsString('DELETE FROM wp_options WHERE option_name = %s AND option_value = %s', (string) $delete);
		$this->assertStringContainsString('"' . InvitationsManager::LOCK . '"', (string) $delete);
		$this->assertMatchesRegularExpression('/,"\d{10}"\]/', (string) $delete, 'bound to the value this sweep inserted');
	}
}
