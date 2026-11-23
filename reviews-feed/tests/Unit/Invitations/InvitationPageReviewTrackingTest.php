<?php

namespace SmashBalloon\Reviews\Tests\Unit\Invitations;

require_once __DIR__ . '/InvitationsDbTestCase.php';

use SmashBalloon\Reviews\Pro\Integrations\Invitations\Admin\ActivityStore;
use SmashBalloon\Reviews\Pro\Integrations\Invitations\Admin\InvitationsBuilder;
use SmashBalloon\Reviews\Tests\Unit\Doubles\InvitationsWpdbDouble;

/**
 * A review left on the product page (WooCommerce) or download page (EDD Reviews) an invitation
 * pointed to is matched back to it, so Activity reads "Reviewed" instead of "Not tracked".
 */
class InvitationPageReviewTrackingTest extends InvitationsDbTestCase
{
	/** @var array<int, array<string, mixed>> */
	private $invitations = array();

	/** @var array<int, array<string, mixed>> */
	private $comments = array();

	/** @var array<int, array<string, mixed>> */
	private $submissions = array();

	protected function setUp(): void
	{
		parent::setUp();
		$test            = $this;
		$GLOBALS['wpdb'] = new class ($test) extends InvitationsWpdbDouble {
			/** @var InvitationPageReviewTrackingTest */
			private $test;

			/**
			 * @param InvitationPageReviewTrackingTest $test
			 */
			public function __construct($test)
			{
				$this->test = $test;
			}

			public function get_results($sql, $output = 'OBJECT')
			{
				$this->last_get_results_sql = $sql;

				if (strpos($sql, 'comment_author_email') !== false) {
					return $this->test->comment_rows();
				}

				return strpos($sql, 'submission_id IN') !== false ? $this->test->submission_rows() : $this->test->invitation_rows();
			}
		};
	}

	/** @return array<int, array<string, mixed>> */
	public function comment_rows()
	{
		return $this->comments;
	}

	/** @return array<int, array<string, mixed>> */
	public function submission_rows()
	{
		return $this->submissions;
	}

	/** @return array<int, array<string, mixed>> */
	public function invitation_rows()
	{
		return $this->invitations;
	}

	/**
	 * @param array<string, mixed> $over
	 *
	 * @return array<string, mixed>
	 */
	private static function invitation(array $over = array())
	{
		return array_merge(array(
			'id' => 3, 'status' => 'sent', 'target_type' => 'product', 'email' => 'ben@example.com', 'sent_at' => '2026-11-12 10:00:00',
			'product_id' => 635, 'items' => '[{"id":635,"name":"Mug"},{"id":634,"name":"Backpack"}]', 'item_name' => 'Mug', 'source_id' => 0,
		), $over);
	}

	/**
	 * @param array<string, mixed> $over
	 *
	 * @return array<string, mixed>
	 */
	private static function comment(array $over = array())
	{
		return array_merge(array(
			'comment_ID' => 90, 'comment_post_ID' => 634, 'comment_author_email' => 'Ben@Example.com', 'comment_date_gmt' => '2026-11-12 11:00:00',
			'comment_content' => 'Keeps coffee hot &amp; looks great.', 'comment_approved' => '0', 'comment_type' => 'review', 'rating' => '5', 'title' => null, 'comment_parent' => 0,
		), $over);
	}

	public function test_a_woocommerce_review_by_the_buyer_on_any_ordered_product_after_the_send_counts()
	{
		$this->comments = array(
			self::comment(array( 'comment_ID' => 81, 'comment_author_email' => 'someone@example.com' )),
			self::comment(array( 'comment_ID' => 82, 'comment_date_gmt' => '2026-11-12 09:59:59' )),
			self::comment(array( 'comment_ID' => 83, 'comment_post_ID' => 999 )),
			self::comment(array( 'comment_ID' => 84, 'comment_type' => 'edd_review' )),
			self::comment(array( 'comment_ID' => 85, 'comment_approved' => 'spam' )),
			self::comment(array( 'comment_ID' => 86, 'comment_parent' => 12, 'rating' => null )), // A reply to another review.
			self::comment(),
		);

		$found = ( new ActivityStore() )->page_reviews_for(array( self::invitation() ));

		$this->assertSame(array( 'rating', 'title', 'text', 'date', 'url', 'approved' ), array_keys($found[3]));
		$this->assertSame(5, $found[3]['rating']);
		$this->assertSame('Keeps coffee hot & looks great.', $found[3]['text']);
		$this->assertStringEndsWith('comment.php?action=editcomment&c=90', $found[3]['url'], 'the matching one, not an earlier near-miss');
		$this->assertFalse($found[3]['approved'], 'waiting for approval still counts as reviewed');
		$this->assertStringContainsString("comment_approved IN ('0', '1') AND c.comment_parent = 0", $this->db()->last_get_results_sql);
	}

	public function test_an_edd_reviews_review_on_the_download_page_counts_with_its_title()
	{
		$this->comments = array( self::comment(array( 'comment_type' => 'edd_review', 'comment_post_ID' => 905, 'rating' => '4', 'title' => 'Saved me hours', 'comment_approved' => '1' )) );

		$found = ( new ActivityStore() )->page_reviews_for(array( self::invitation(array( 'target_type' => 'platform', 'items' => '[{"id":905,"name":"Bundle"}]', 'product_id' => 905 )) ));

		$this->assertSame(4, $found[3]['rating']);
		$this->assertSame('Saved me hours', $found[3]['title']);
		$this->assertTrue($found[3]['approved']);
	}

	public function test_only_sent_page_invitations_with_an_address_are_looked_up()
	{
		$this->comments = array( self::comment() );
		$store          = new ActivityStore();

		$this->assertSame(array(), $store->page_reviews_for(array( self::invitation(array( 'status' => 'scheduled' )) )));
		$this->assertSame(array(), $store->page_reviews_for(array( self::invitation(array( 'target_type' => 'form' )) )));
		$this->assertSame(array(), $store->page_reviews_for(array( self::invitation(array( 'target_type' => 'source:4' )) )));
		$this->assertSame(array(), $store->page_reviews_for(array( self::invitation(array( 'email' => '' )) )), 'an erased row');
		$this->assertSame('', $this->db()->last_get_results_sql, 'nothing to match: no query');
	}

	public function test_activity_marks_the_row_reviewed_with_the_review_and_its_link()
	{
		$this->invitations = array( self::invitation() );
		$this->comments    = array( self::comment() );

		$row = ( new InvitationsBuilder() )->activity_tab('sent', '', 1)['rows'][0];

		$this->assertTrue($row['reviewed']);
		$this->assertSame(array( 'rating' => 5, 'title' => '', 'text' => 'Keeps coffee hot & looks great.' ), $row['review']);
		$this->assertStringEndsWith('c=90', $row['reviewURL']);
		$this->assertTrue($row['reviewPending']);
		$this->assertSame('2026-11-12 11:00:00', $row['reviewedAt']);
	}

	public function test_activity_leaves_an_unreviewed_page_invitation_unreviewed()
	{
		$this->invitations = array( self::invitation() );

		$row = ( new InvitationsBuilder() )->activity_tab('sent', '', 1)['rows'][0];

		$this->assertFalse($row['reviewed']);
		$this->assertNull($row['review']);
		$this->assertSame('', $row['reviewURL']);
	}

	public function test_a_form_invitations_row_reads_as_it_did_before_page_reviews_were_tracked()
	{
		// BC: the fields Activity already had for a form row, from the form submission and form_used_at.
		$this->invitations = array( self::invitation(array( 'id' => 43, 'target_type' => 'form', 'form_used_at' => '2026-11-12 12:30:00' )) );
		$this->submissions = array( array( 'submission_id' => 'sbr-invitations-43', 'rating' => '4', 'content' => 'Clear.', 'json_data' => '{"title":"Good"}' ) );
		// A matching comment on one of the products must not turn a form row into a page review.
		$this->comments = array( self::comment() );

		$row = ( new InvitationsBuilder() )->activity_tab('sent', '', 1)['rows'][0];

		$this->assertTrue($row['reviewed']);
		$this->assertSame(array( 'rating' => 4, 'title' => 'Good', 'text' => 'Clear.' ), $row['review']);
		$this->assertSame('2026-11-12 12:30:00', $row['reviewedAt']);
		$this->assertSame('', $row['reviewURL'], 'Activity sends a form review to Collections');
		$this->assertFalse($row['reviewPending']);
	}

	public function test_a_listing_row_names_its_source_and_provider_and_keeps_the_old_label()
	{
		// BC: sourceLabel reads as before; sourceName and sourceProvider let the screen say "Google listing".
		$this->invitations   = array( self::invitation(array( 'target_type' => 'source', 'source_id' => 4 )) );
		$GLOBALS['wpdb']->row = array( 'id' => 4, 'name' => 'Sydney - Pirrama Road', 'provider' => 'google' );

		$row = ( new InvitationsBuilder() )->activity_tab('sent', '', 1)['rows'][0];

		$this->assertSame('Sydney - Pirrama Road (google)', $row['sourceLabel']);
		$this->assertSame('Sydney - Pirrama Road', $row['sourceName']);
		$this->assertSame('google', $row['sourceProvider']);
	}

	public function test_a_row_whose_source_was_removed_names_nothing()
	{
		$this->invitations   = array( self::invitation(array( 'target_type' => 'source', 'source_id' => 4 )) );
		$GLOBALS['wpdb']->row = null;

		$row = ( new InvitationsBuilder() )->activity_tab('sent', '', 1)['rows'][0];

		$this->assertSame('', $row['sourceLabel']);
		$this->assertSame('', $row['sourceName']);
		$this->assertSame('', $row['sourceProvider']);
	}

	public function test_a_used_form_link_whose_submission_is_gone_is_still_reviewed_with_no_review_text()
	{
		$this->invitations = array( self::invitation(array( 'id' => 44, 'target_type' => 'form', 'form_used_at' => '2026-11-12 12:30:00' )) );

		$row = ( new InvitationsBuilder() )->activity_tab('sent', '', 1)['rows'][0];

		$this->assertTrue($row['reviewed']);
		$this->assertNull($row['review'], 'as before: the drawer says it waits in its collection');
		$this->assertSame('2026-11-12 12:30:00', $row['reviewedAt']);
	}
}
