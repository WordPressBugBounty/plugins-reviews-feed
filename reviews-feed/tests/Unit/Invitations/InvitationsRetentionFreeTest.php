<?php

namespace SmashBalloon\Reviews\Tests\Unit\Invitations;

require_once __DIR__ . '/InvitationsDbTestCase.php';

use SmashBalloon\Reviews\Common\Invitations\InvitationsData;
use SmashBalloon\Reviews\Common\Invitations\InvitationsRetention;
use SmashBalloon\Reviews\Common\Invitations\Privacy;

/**
 * SBR-157: a store that moved from Pro to Free keeps its invitation rows; Free has no class/Pro, so the
 * Common retention service must still anonymise them after 180 days.
 */
class InvitationsRetentionFreeTest extends InvitationsDbTestCase
{
	public function test_free_anonymises_finished_invitations_past_retention()
	{
		$this->db()->tables_exist  = true;
		$this->db()->query_returns = array( 0 );

		( new InvitationsRetention() )->run();

		// Rows Pro left queued first: Free never sends them, and prune() skips queued rows.
		$settle = (string) $this->db()->queries[0];
		$this->assertStringContainsString('UPDATE wp_sbr_review_invitations SET status = %s, suppress_reason = %s WHERE created_at < %s AND ( status = %s OR ( status = %s AND scheduled_for <= %s ) )', $settle);
		$this->assertStringContainsString('"suppressed","retention"', $settle, 'its own reason: these rows may be from a site that is on');
		$this->assertStringContainsString('"scheduled","sending"', $settle, 'both queued states, sending only past its lease');

		$prune = (string) $this->db()->queries[1];
		$this->assertStringContainsString('UPDATE wp_sbr_review_invitations SET ' . InvitationsData::anonymise_sql(), $prune);
		$this->assertStringContainsString('WHERE status NOT IN (%s, %s) AND created_at < %s', $prune);
		$this->assertStringContainsString('"scheduled","sending"', $prune, 'rows still to send are kept');
	}

	public function test_a_free_site_that_never_ran_pro_does_nothing()
	{
		$this->db()->tables_exist = false;

		( new InvitationsRetention() )->run();

		$this->assertSame(array(), $this->db()->queries);
	}

	public function test_anonymising_clears_the_order_items_once_the_column_exists()
	{
		$GLOBALS['wp_options_mock']['sbr_invitations_schema'] = 2;
		$this->assertStringNotContainsString('items', InvitationsData::anonymise_sql(), 'schema 2 has no items column');

		$GLOBALS['wp_options_mock']['sbr_invitations_schema'] = 3;
		$this->assertStringEndsWith(', items = NULL', InvitationsData::anonymise_sql());
	}

	public function test_privacy_on_a_site_without_invitation_tables_answers_empty_and_queries_nothing()
	{
		$this->db()->tables_exist = false;
		$privacy                  = new Privacy();

		$this->assertSame(array( 'data' => array(), 'done' => true ), $privacy->export('a@example.com'));
		$this->assertFalse($privacy->erase('a@example.com')['items_removed']);
		$privacy->prune_submissions(180);
		$this->assertSame(array(), $this->db()->queries);
		$this->assertStringNotContainsString('sbr_form_submissions', (string) $this->db()->last_get_results_sql);
	}

	public function test_reviews_left_after_an_uninstall_are_still_exported_erased_and_pruned()
	{
		// Uninstall drops the invitations tables but keeps form submissions.
		$this->db()->missing_tables = array( 'wp_sbr_review_invitations', 'wp_sbr_review_invitation_optouts' );
		$this->db()->rows           = array(
			array( 'id' => 4, 'submission_id' => 'sbr-invitations-9', 'content' => 'Great', 'rating' => 5, 'json_data' => '{"email":"a@example.com","order_ref":"edd:1","full_name":"Ana"}' ),
		);
		$privacy = new Privacy();

		$export = $privacy->export('a@example.com');
		$this->assertSame('sbr-review-sbr-invitations-9', $export['data'][0]['item_id'] ?? '', 'the review is exported');

		$erase = $privacy->erase('a@example.com');
		$this->assertTrue($erase['items_removed']);
		$stripped = json_decode((string) ( $this->db()->updates[0]['data']['json_data'] ?? '' ), true);
		$this->assertArrayNotHasKey('email', (array) $stripped);
		$this->assertArrayNotHasKey('order_ref', (array) $stripped);
		$this->assertStringNotContainsString('sbr_review_invitations', implode(' ', $this->db()->queries), 'the missing table is never queried');

		// Retention still prunes the leftover review: processing it ends in its published avatar's lookup.
		$this->db()->last_get_results_sql = '';
		( new InvitationsRetention() )->run();
		$this->assertStringContainsString('"sbr-invitations-9"', (string) $this->db()->last_get_results_sql, 'retention reached the leftover review');
	}

	public function test_free_looks_for_leftover_data_only_in_admin_and_at_most_once_a_day()
	{
		$admin  = $GLOBALS['sbr_test_is_admin'] ?? null;
		$events = $GLOBALS['wp_scheduled_events_mock'] ?? null;
		$GLOBALS['wp_scheduled_events_mock'] = array();

		try {
			$retention = new InvitationsRetention();

			$GLOBALS['sbr_test_is_admin'] = false;
			$retention->schedule();
			$this->assertSame(array(), $this->db()->queries, 'a front-end page view checks nothing');
			$this->assertFalse(wp_next_scheduled(InvitationsData::PRUNE_HOOK));

			$GLOBALS['sbr_test_is_admin']   = true;
			$this->db()->missing_tables     = array( 'wp_sbr_form_submissions' );
			$retention->schedule();
			$this->assertFalse(wp_next_scheduled(InvitationsData::PRUNE_HOOK), 'nothing Pro left: not scheduled');
			$this->assertNotEmpty(get_transient(InvitationsRetention::CHECKED_TRANSIENT), 'and not looked for again today');

			$this->db()->missing_tables = array();
			$retention->schedule();
			$this->assertFalse(wp_next_scheduled(InvitationsData::PRUNE_HOOK), 'the day is not up yet');

			delete_transient(InvitationsRetention::CHECKED_TRANSIENT);
			$retention->schedule();
			$this->assertNotFalse(wp_next_scheduled(InvitationsData::PRUNE_HOOK), 'leftover reviews: scheduled');
		} finally {
			$GLOBALS['sbr_test_is_admin']        = $admin;
			$GLOBALS['wp_scheduled_events_mock'] = $events;
		}
	}
}
