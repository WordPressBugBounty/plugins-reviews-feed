<?php

namespace SmashBalloon\Reviews\Tests\Unit\Invitations;

require_once __DIR__ . '/InvitationsDbTestCase.php';

use SmashBalloon\Reviews\Pro\Integrations\Invitations\Form\ReviewFormEndpoint;

/**
 * SBR-157: a retried send (wp_mail reported false although the mail went out, or a lost status write)
 * must mail the same form link, or the link in the first email stops working.
 */
class ReviewFormStableLinkTest extends InvitationsDbTestCase
{
	public function test_a_retry_mails_the_same_link_and_another_invitation_a_different_one()
	{
		$first  = ReviewFormEndpoint::create_link(42, '2026-11-01 10:00:00');
		$retry  = ReviewFormEndpoint::create_link(42, '2026-11-01 10:00:00');
		$reused = ReviewFormEndpoint::create_link(42, '2026-11-09 08:00:00');
		$other  = ReviewFormEndpoint::create_link(43, '2026-11-01 10:00:00');

		$this->assertNotSame('', $first);
		$this->assertSame($first, $retry);
		$this->assertNotSame($first, $reused, 'a reinstall reusing id 42 gets its own link');
		$this->assertNotSame($first, $other);
		$this->assertMatchesRegularExpression('/sbr_review=[A-Za-z0-9_-]{43}$/', $first, 'the 43-char token lookup() accepts');
		$this->assertSame(hash('sha256', $this->token($first)), $this->db()->updates[1]['data']['form_token_hash'], 'the retry stores the same hash');
	}

	public function test_without_created_at_the_token_is_random_as_before()
	{
		$this->assertNotSame(ReviewFormEndpoint::create_link(42), ReviewFormEndpoint::create_link(42));
	}

	/**
	 * @param string $url
	 *
	 * @return string
	 */
	private function token($url)
	{
		return rawurldecode((string) substr((string) strstr($url, 'sbr_review='), strlen('sbr_review=')));
	}

	public function test_a_retry_after_the_link_was_used_never_reopens_it()
	{
		$first = ReviewFormEndpoint::create_link(42, '2026-11-01 10:00:00');
		$hash  = $this->db()->updates[0]['data']['form_token_hash'];
		$this->db()->row = array( 'id' => 42, 'form_token_hash' => $hash, 'form_used_at' => '2026-11-02 09:00:00' );
		$writes          = count($this->db()->updates);

		$this->assertSame($first, ReviewFormEndpoint::create_link(42, '2026-11-01 10:00:00'), 'the same link is mailed again');
		$this->assertCount($writes, $this->db()->updates, 'form_used_at is not cleared, so the buyer cannot review twice');
	}

	public function test_a_retry_of_an_unused_link_only_moves_its_expiry()
	{
		ReviewFormEndpoint::create_link(42, '2026-11-01 10:00:00');
		$hash = $this->db()->updates[0]['data']['form_token_hash'];
		$this->db()->row = array( 'id' => 42, 'form_token_hash' => $hash, 'form_used_at' => null );

		ReviewFormEndpoint::create_link(42, '2026-11-01 10:00:00');

		$this->assertSame(array( 'form_expires_at' ), array_keys(end($this->db()->updates)['data']));
	}

	public function test_a_retry_that_changes_no_row_still_counts_as_stored()
	{
		$first = ReviewFormEndpoint::create_link(42, '2026-11-01 10:00:00');
		$hash  = $this->db()->updates[0]['data']['form_token_hash'];
		// MySQL: the same hash and expiry again is 0 changed rows; the row is found by its hash.
		$this->db()->update_returns = array( 0, 0 );
		$this->db()->row            = array( 'id' => 42, 'form_token_hash' => $hash );

		$this->assertSame($first, ReviewFormEndpoint::create_link(42, '2026-11-01 10:00:00'));

		$this->db()->row = array( 'id' => 7, 'form_token_hash' => $hash );
		$this->assertSame('', ReviewFormEndpoint::create_link(42, '2026-11-01 10:00:00'), 'no row of its own: not stored');
	}
}
