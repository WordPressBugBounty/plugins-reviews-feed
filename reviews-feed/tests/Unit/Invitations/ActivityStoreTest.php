<?php

namespace SmashBalloon\Reviews\Tests\Unit\Invitations;

require_once __DIR__ . '/InvitationsDbTestCase.php';

use SmashBalloon\Reviews\Pro\Integrations\Invitations\Admin\ActivityStore;
use SmashBalloon\Reviews\Pro\Integrations\Invitations\Admin\InvitationsAjax;
use SmashBalloon\Reviews\Pro\Integrations\Invitations\Admin\InvitationsBuilder;
use SmashBalloon\Reviews\Pro\Integrations\Invitations\InvitationsRepository;

/**
 * The admin row actions only touch rows in the states they are meant for, so a row being
 * mailed (`sending`) or already finished is never cancelled or re-queued.
 */
class ActivityStoreTest extends InvitationsDbTestCase
{
	public function test_cancel_only_matches_a_waiting_row()
	{
		$this->assertTrue(( new ActivityStore() )->cancel(3));

		$this->assertSame(array( 'id' => 3, 'status' => 'scheduled' ), $this->db()->updates[0]['where']);
		$this->assertSame('cancelled', $this->db()->updates[0]['data']['status']);
	}

	public function test_send_now_only_matches_a_waiting_or_failed_row_and_needs_one()
	{
		$this->db()->query_returns = array( 1, 0 );
		$store                     = new ActivityStore();

		$this->assertTrue($store->send_now(3));
		$this->assertFalse($store->send_now(3), 'a row mid-send or finished is not re-queued');
		$this->assertStringContainsString('WHERE id = %d AND status IN (%s, %s)', $this->db()->queries[0]);
		$this->assertStringContainsString('"scheduled","failed"]', $this->db()->queries[0]);
	}

	public function test_the_scheduled_tab_holds_sending_rows_too_soonest_first()
	{
		( new ActivityStore() )->tab_page('scheduled', '', 1);

		$sql = $this->db()->last_get_results_sql;
		$this->assertStringContainsString('WHERE status IN (%s, %s) ORDER BY scheduled_for ASC', $sql);
		$this->assertStringContainsString('"scheduled","sending"', $sql);
	}

	public function test_not_sent_groups_three_statuses_and_search_matches_name_email_or_order()
	{
		( new ActivityStore() )->tab_page('notsent', '50%_off', 2);

		$sql = $this->db()->last_get_results_sql;
		$this->assertStringContainsString('status IN (%s, %s, %s) AND (customer_name LIKE %s OR email LIKE %s OR order_ref LIKE %s) ORDER BY id DESC', $sql);
		$this->assertStringContainsString('"suppressed","opted_out","cancelled"', $sql);
		$this->assertStringContainsString('"%50\\\\%\\\\_off%"', $sql, 'the search is LIKE-escaped');
		$this->assertStringContainsString(',20,20]', $sql, 'page 2 skips the first 20');
	}

	public function test_an_unknown_tab_reads_as_scheduled()
	{
		( new ActivityStore() )->tab_page('anything', '', 1);

		$this->assertStringContainsString('"scheduled","sending"', $this->db()->last_get_results_sql);
	}

	public function test_view_order_links_each_store_to_its_own_order_screen()
	{
		$this->assertStringContainsString('page=edd-payment-history&view=view-order-details&id=1046', InvitationsBuilder::order_url('edd:1046'));
		$this->assertStringContainsString('post.php?post=2081&action=edit', InvitationsBuilder::order_url('woo:2081'), 'without WooCommerce loaded: the posts screen');
		$this->assertSame('', InvitationsBuilder::order_url('woo:abc'));
		$this->assertSame('', InvitationsBuilder::order_url(''));
	}

	public function test_the_drawer_finds_each_invitations_review_by_its_submission_id()
	{
		$this->db()->rows = array(
			array( 'submission_id' => 'sbr-invitations-43', 'rating' => '5', 'content' => 'Clear and practical.', 'json_data' => '{"title":"Great guide"}' ),
		);

		$reviews = ( new ActivityStore() )->reviews_for(array( 43, 0, 50 ));

		$this->assertSame(array( 43 => array( 'rating' => 5, 'title' => 'Great guide', 'text' => 'Clear and practical.' ) ), $reviews);
		$this->assertStringContainsString('WHERE submission_id IN (%s, %s)', $this->db()->last_get_results_sql);
		$this->assertStringContainsString('"sbr-invitations-43","sbr-invitations-50"', $this->db()->last_get_results_sql);
		$this->assertSame(array(), ( new ActivityStore() )->reviews_for(array()), 'no query without ids');
	}

	public function test_a_stores_waiting_invitations_are_counted_on_their_own()
	{
		( new ActivityStore() )->scheduled_count('woo');

		$this->assertSame(array( 'woo', 'scheduled' ), $this->db()->last_args);
	}

	public function test_an_activity_row_carries_the_subject_its_email_goes_out_with()
	{
		$this->db()->rows = array(
			array( 'id' => 7, 'status' => 'sent', 'target_type' => 'form', 'item_name' => 'Guji', 'items' => '[{"id":1,"name":"Guji"},{"id":2,"name":"Mug"}]', 'source_id' => 0 ),
		);

		$tab = ( new InvitationsBuilder() )->activity_tab('sent', '', 1);

		$this->assertSame('How was your Guji and 1 more?', $tab['rows'][0]['subject']);
	}

	public function test_the_drawers_email_preview_never_carries_the_buyers_live_links()
	{
		$hash             = str_repeat('a', 64);
		$this->db()->row  = array( 'id' => 7, 'status' => 'sent', 'target_type' => 'form', 'target_url' => '', 'item_name' => 'Guji', 'items' => '', 'customer_name' => 'Sofia Alvarez', 'email_hash' => $hash, 'created_at' => '2026-11-01 10:00:00' );
		$html             = ( new InvitationsAjax() )->email_view_html(7);

		$this->assertStringContainsString('Thanks, Sofia!', $html);
		$this->assertStringNotContainsString($hash, $html, 'its unsubscribe link cannot opt the buyer out');
		$this->assertStringContainsString('sbr_review=preview', $html, 'a form link opens the preview, not the buyer’s token');

		$this->db()->row = null;
		$this->assertSame('', ( new InvitationsAjax() )->email_view_html(7));
		$this->assertSame('', ( new InvitationsAjax() )->email_view_html(0));
	}

	public function test_a_refused_send_now_fails_only_a_row_still_waiting_for_its_retry()
	{
		$this->db()->query_returns = array( 1, 0 );
		$repo                      = new InvitationsRepository();

		$this->assertTrue($repo->fail_retry_pending(7, 0));
		$this->assertFalse($repo->fail_retry_pending(7, 0), 'a sweep sent it meanwhile: untouched');
		$this->assertStringContainsString('WHERE id = %d AND status = %s AND attempts > %d', $this->db()->queries[0]);
		$this->assertStringContainsString('"failed"', $this->db()->queries[0]);
	}
}
