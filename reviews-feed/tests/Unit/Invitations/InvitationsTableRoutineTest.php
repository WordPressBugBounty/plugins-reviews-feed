<?php

namespace SmashBalloon\Reviews\Tests\Unit\Invitations;

require_once __DIR__ . '/InvitationsDbTestCase.php';

use SmashBalloon\Reviews\Pro\Services\Upgrade\Routines\InvitationsTableRoutine;

/**
 * The Review Invitations schema routine.
 */
class InvitationsTableRoutineTest extends InvitationsDbTestCase
{
	public function test_the_routine_is_not_done_while_the_one_per_order_key_is_missing()
	{
		$routine = new InvitationsTableRoutine();

		$this->db()->index_columns = 0;
		$this->assertFalse($routine->run(), 'dbDelta failed to add uniq_invite');

		$this->db()->index_columns = 2;
		$this->assertTrue($routine->run());
	}

	public function test_prototype_rows_that_would_collide_are_removed_before_the_key_changes()
	{
		$this->db()->index_columns = 3;

		( new InvitationsTableRoutine() )->run();

		$queries = implode("\n", $this->db()->queries);
		$delete  = strpos($queries, 'DELETE newer FROM');
		$drop    = strpos($queries, 'DROP INDEX `uniq_invite`');
		$this->assertNotFalse($delete, 'duplicates on (order_ref, item_id) are removed');
		$this->assertNotFalse($drop);
		$this->assertLessThan($drop, $delete, 'and before the old key goes');
		$this->assertStringContainsString('newer.id > older.id', $queries, 'the oldest row of each order is kept');
	}

	public function test_duplicates_are_removed_when_the_old_key_was_already_dropped()
	{
		// A run stopped after the DROP: no key at all, and a duplicate would block ADD UNIQUE forever.
		$this->db()->index_columns = 0;

		( new InvitationsTableRoutine() )->run();

		$queries = implode("\n", $this->db()->queries);
		$this->assertStringContainsString('DELETE newer FROM', $queries);
		$this->assertStringNotContainsString('DROP INDEX', $queries, 'there is no key to drop');
	}

	public function test_the_routine_is_not_done_until_the_items_column_exists()
	{
		$this->db()->missing_columns = array( 'items' );
		$this->assertFalse(( new InvitationsTableRoutine() )->run(), 'version 3 needs the items column');

		$this->db()->missing_columns = array();
		$this->assertTrue(( new InvitationsTableRoutine() )->run());
	}

	public function test_new_ids_continue_past_the_highest_review_a_form_ever_stored()
	{
		$this->db()->max_review_id     = 41;
		$this->db()->max_invitation_id = 0;

		( new InvitationsTableRoutine() )->run();

		$this->assertContains('ALTER TABLE `wp_sbr_review_invitations` AUTO_INCREMENT = 42', $this->db()->queries, 'a recreated table never reuses review id 41');
	}

	public function test_ids_already_past_the_stored_reviews_are_left_alone()
	{
		$this->db()->max_review_id     = 41;
		$this->db()->max_invitation_id = 90;

		( new InvitationsTableRoutine() )->run();

		$this->assertStringNotContainsString('AUTO_INCREMENT', implode("\n", $this->db()->queries));
	}

	public function test_an_up_to_date_key_is_left_alone()
	{
		$this->db()->index_columns = 2;

		( new InvitationsTableRoutine() )->run();

		$this->assertStringNotContainsString('DELETE', implode("\n", $this->db()->queries));
	}

	public function test_a_failed_run_waits_an_hour_before_trying_again()
	{
		$routine = new class extends InvitationsTableRoutine {
			/** @var int */
			public $runs = 0;

			public function run()
			{
				$this->runs++;

				return false;
			}
		};

		$routine->register();
		$routine->register();

		$this->assertSame(1, $routine->runs);
		$this->assertNotFalse(get_transient(InvitationsTableRoutine::RETRY_TRANSIENT));
		$this->assertArrayNotHasKey(InvitationsTableRoutine::VERSION_OPTION, $GLOBALS['wp_options_mock']);
	}

	public function test_an_up_to_date_schema_never_reads_the_retry_transient()
	{
		global $wp_transient_reads;
		$wp_transient_reads = array();
		$GLOBALS['wp_options_mock'][ InvitationsTableRoutine::VERSION_OPTION ] = InvitationsTableRoutine::VERSION;

		$routine = new class extends InvitationsTableRoutine {
			public function run()
			{
				throw new \LogicException('must not run on an up-to-date schema');
			}
		};
		$routine->register();

		$this->assertArrayNotHasKey(InvitationsTableRoutine::RETRY_TRANSIENT, $wp_transient_reads, 'no extra query on every request');
	}
}
