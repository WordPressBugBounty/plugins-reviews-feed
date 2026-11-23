<?php

namespace SmashBalloon\Reviews\Tests\Unit\Invitations;

require_once __DIR__ . '/InvitationsDbTestCase.php';

use SmashBalloon\Reviews\Pro\Integrations\Invitations\InvitationsRepository;

/**
 * InvitationsRepository: the row claim, recovery of an interrupted send, the overdue
 * backlog, retention, and the insert a repeated order hook makes.
 */
class InvitationsRepositoryTest extends InvitationsDbTestCase
{
	public function test_a_row_is_claimed_only_when_the_update_changes_exactly_one_row()
	{
		$this->db()->query_returns = array( 1, 0 );
		$repository                = new InvitationsRepository();

		$this->assertTrue($repository->claim(7), 'first sender takes the row');
		$this->assertFalse($repository->claim(7), 'a second sender finds nothing left to take');
		$this->assertStringContainsString('SET status = %s, scheduled_for = %s WHERE id = %d AND status = %s AND scheduled_for <= %s', $this->db()->queries[0]);
		$this->assertStringContainsString('"sending"', $this->db()->queries[0], 'a claimed row is marked sending');
	}

	public function test_an_interrupted_send_counts_as_one_failed_attempt_and_stops_at_the_limit()
	{
		( new InvitationsRepository() )->recover_interrupted();

		$sql = $this->db()->queries[0];
		$this->assertStringContainsString('attempts = LEAST(attempts + 1, 255)', $sql);
		$this->assertStringContainsString('IF(attempts + 1 >= %d, %s, %s)', $sql);
		$this->assertStringContainsString('WHERE status = %s AND scheduled_for <= %s', $sql);
		$this->assertStringContainsString('[' . InvitationsRepository::MAX_ATTEMPTS . ',"failed","scheduled","interrupted","sending"', $sql);
	}

	public function test_a_backlog_past_the_overdue_window_is_skipped_with_a_reason()
	{
		( new InvitationsRepository() )->suppress_overdue();

		$sql = $this->db()->queries[0];
		$this->assertStringContainsString('SET status = %s, suppress_reason = %s WHERE status = %s AND scheduled_for < %s', $sql);
		$this->assertStringContainsString('["suppressed","overdue","scheduled"', $sql);
		$cutoff = gmdate('Y-m-d', time() - InvitationsRepository::OVERDUE_DAYS * DAY_IN_SECONDS);
		$this->assertStringContainsString($cutoff, $sql);
	}

	public function test_retention_anonymises_finished_rows_and_keeps_the_order_key()
	{
		( new InvitationsRepository() )->prune(180);

		$sql = $this->db()->queries[0];
		$this->assertStringStartsWith('UPDATE ', $sql, 'a pruned row must survive as the one-per-order record');
		$this->assertStringNotContainsString('DELETE', $sql);
		$this->assertStringNotContainsString('order_ref =', $sql);
		$this->assertStringContainsString("email = ''", $sql);
		$this->assertStringContainsString('status NOT IN (%s, %s)', $sql);
	}

	public function test_a_repeated_order_hook_is_refused_quietly_and_error_reporting_is_restored()
	{
		$this->db()->insert_return = false;
		$this->db()->insert_error  = "Duplicate entry 'woo:42-0' for key 'uniq_invite'";

		$this->assertFalse(( new InvitationsRepository() )->schedule(array( 'order_ref' => 'woo:42', 'email' => 'a@example.com' )));
		$this->assertSame(array( true, false ), $this->db()->suppress_calls);
		$this->assertSame('', $this->log());
	}

	public function test_any_other_insert_failure_is_still_logged_without_the_address()
	{
		$this->db()->insert_return = false;
		$this->db()->insert_error  = "Unknown column 'x' writing buyer@example.com";

		( new InvitationsRepository() )->schedule(array( 'order_ref' => 'woo:43', 'email' => 'buyer@example.com' ));

		$this->assertStringContainsString('Review invitation not stored', $this->log());
		$this->assertStringNotContainsString('buyer@example.com', $this->log());
	}

	public function test_a_handled_row_records_when_it_was_handled_not_the_claim_lease()
	{
		( new InvitationsRepository() )->set_status(4, InvitationsRepository::STATUS_SENT);
		( new InvitationsRepository() )->set_status(5, InvitationsRepository::STATUS_SUPPRESSED, 'no_url');

		foreach ($this->db()->updates as $update) {
			$this->assertSame(gmdate('Y-m-d H'), substr($update['data']['scheduled_for'], 0, 13), 'now, not an hour ahead');
		}
	}

	public function test_retention_and_erasure_blank_the_same_columns()
	{
		( new InvitationsRepository() )->prune(180);
		$m = new \ReflectionMethod(\SmashBalloon\Reviews\Pro\Integrations\Invitations\Privacy::class, 'anonymise_email');
		$m->setAccessible(true);
		$m->invoke(new \SmashBalloon\Reviews\Pro\Integrations\Invitations\Privacy(), 'buyer@example.com');

		$erase = $this->db()->queries[ count($this->db()->queries) - 1 ];
		foreach (InvitationsRepository::ANONYMISED as $column) {
			$this->assertStringContainsString($column . " = ''", $this->db()->queries[0], 'retention blanks ' . $column);
			$this->assertStringContainsString($column . " = ''", $erase, 'erasure blanks ' . $column);
		}
	}

	public function test_a_retry_waits_an_hour_and_a_final_failure_records_when_it_failed()
	{
		$repo = new InvitationsRepository();
		$repo->record_failure(4, 1, 'wp_mail_failed');
		$repo->record_failure(5, InvitationsRepository::MAX_ATTEMPTS, 'wp_mail_failed');

		$this->assertSame('scheduled', $this->db()->updates[0]['data']['status']);
		$this->assertGreaterThan(time() + 3000, strtotime($this->db()->updates[0]['data']['scheduled_for'] . ' UTC'));
		$this->assertSame('failed', $this->db()->updates[1]['data']['status']);
		$this->assertLessThanOrEqual(time() + 5, strtotime($this->db()->updates[1]['data']['scheduled_for'] . ' UTC'));
	}
}
