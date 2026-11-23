<?php

namespace SmashBalloon\Reviews\Tests\Unit\Invitations;

require_once __DIR__ . '/InvitationsDbTestCase.php';

use SmashBalloon\Reviews\Pro\Integrations\Invitations\Form\InvitationForm;
use SmashBalloon\Reviews\Pro\Integrations\Invitations\Form\ReviewFormEndpoint;

/**
 * SBR-157: a reinstall where the invitation ids restarted (no ALTER grant, so
 * InvitationsTableRoutine could not move AUTO_INCREMENT) must not save a new buyer's
 * review over an older one stored under the same `sbr-invitations-{id}`.
 */
class ReviewFormIdCollisionTest extends InvitationsDbTestCase
{
	/**
	 * @param string $created_at
	 *
	 * @return mixed
	 */
	private function store_for($created_at)
	{
		$endpoint = new class extends ReviewFormEndpoint {
		};

		return $this->call_private(
			$endpoint,
			'store',
			array(
				'id'         => 41,
				'product_id' => 7,
				'email'      => 'buyer@example.com',
				'created_at' => $created_at,
			),
			array(
				'name'   => 'Ana',
				'rating' => 5,
				'text'   => 'Great.',
			)
		);
	}

	/**
	 * @param string $created_at
	 *
	 * @return mixed
	 */
	private function taken($created_at)
	{
		$endpoint = new class extends ReviewFormEndpoint {
		};

		return $this->call_private($endpoint, 'id_taken_by_older_review', 'sbr-invitations-41', $created_at);
	}

	public function test_a_review_stored_before_the_invitation_existed_is_not_overwritten()
	{
		$this->db()->stored_review_date = '2026-03-01 09:00:00';

		$this->assertFalse($this->store_for('2026-11-10 12:00:00'));
		$this->assertSame(array( 'sbr-invitations-41' ), $this->db()->last_args, 'the read asks for this invitation\'s submission id');
		$this->assertStringContainsString('invitation 41 reuses the id of an older stored review', $this->log());
		$this->assertSame(array(), $this->db()->inserts);
		$this->assertSame(array(), $this->db()->updates);
		$this->assertTrue($this->taken('2026-11-10 12:00:00'));
	}

	public function test_the_invitations_own_earlier_save_is_not_a_collision()
	{
		// A retry after a save whose link was not consumed: the row is newer than the invitation.
		$this->db()->stored_review_date = '2026-11-10 12:05:00';

		$this->store_for('2026-11-10 12:00:00');

		$this->assertStringNotContainsString('reuses the id', $this->log());
		$this->assertFalse($this->taken('2026-11-10 12:00:00'), 'the guard lets it through, not only stays quiet');
	}

	public function test_a_row_from_the_same_second_as_the_invitation_is_not_a_collision()
	{
		// Only a row strictly older than the invitation can belong to another install.
		$this->db()->stored_review_date = '2026-11-10 12:00:00';

		$this->store_for('2026-11-10 12:00:00');

		$this->assertStringNotContainsString('reuses the id', $this->log());
		$this->assertFalse($this->taken('2026-11-10 12:00:00'), 'the guard lets it through, not only stays quiet');
	}

	public function test_no_stored_row_is_not_a_collision()
	{
		$this->store_for('2026-11-10 12:00:00');

		$this->assertStringNotContainsString('reuses the id', $this->log());
		$this->assertFalse($this->taken('2026-11-10 12:00:00'), 'the guard lets it through, not only stays quiet');
	}

	public function test_an_unreadable_invitation_date_is_not_treated_as_a_collision()
	{
		$this->db()->stored_review_date = '2026-03-01 09:00:00';

		$this->store_for('');

		$this->assertStringNotContainsString('reuses the id', $this->log());
		$this->assertFalse($this->taken(''), 'the guard lets it through, not only stays quiet');
	}

	public function test_the_id_helper_matches_the_id_a_saved_review_gets()
	{
		$review = InvitationForm::submission(41, 7, array( 'rating' => 5, 'text' => 'Great.' ));

		$this->assertSame($review['submission_id'], InvitationForm::submission_id(41));
		$this->assertSame('sbr-invitations-41', InvitationForm::submission_id(41));
	}
}
