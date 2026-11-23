<?php

namespace SmashBalloon\Reviews\Tests\Unit\Invitations;

use PHPUnit\Framework\TestCase;
use SmashBalloon\Reviews\Pro\Integrations\Invitations\Form\ReviewFormEndpoint;
use SmashBalloon\Reviews\Pro\Integrations\Invitations\InviteTarget;

/**
 * The first-party form's server-side rules, and the form target's reviewability.
 */
class ReviewFormValidationTest extends TestCase
{
	/**
	 * @param array<string, mixed> $override
	 *
	 * @return array<string, mixed>
	 */
	private function valid(array $override = array())
	{
		return array_merge(
			array(
				'rating' => 4,
				'title'  => 'Good',
				'text'   => 'Exactly what I needed for the shop.',
				'name'   => 'Eddie',
			),
			$override
		);
	}

	public function test_a_complete_review_passes()
	{
		$this->assertSame(array(), ReviewFormEndpoint::validate($this->valid()));
	}

	public function test_rating_must_be_one_to_five()
	{
		foreach (array( 0, 6, -1 ) as $rating) {
			$this->assertArrayHasKey('rating', ReviewFormEndpoint::validate($this->valid(array( 'rating' => $rating ))), "rating {$rating}");
		}

		foreach (array( 1, 5 ) as $rating) {
			$this->assertArrayNotHasKey('rating', ReviewFormEndpoint::validate($this->valid(array( 'rating' => $rating ))), "rating {$rating}");
		}
	}

	public function test_text_length_has_a_floor_and_a_ceiling()
	{
		$this->assertArrayHasKey('text', ReviewFormEndpoint::validate($this->valid(array( 'text' => 'short' ))));
		$this->assertArrayHasKey('text', ReviewFormEndpoint::validate($this->valid(array( 'text' => '         ' ))), 'whitespace is not a review');
		$this->assertArrayHasKey('text', ReviewFormEndpoint::validate($this->valid(array( 'text' => str_repeat('a', ReviewFormEndpoint::TEXT_MAX + 1) ))));
		$this->assertArrayNotHasKey('text', ReviewFormEndpoint::validate($this->valid(array( 'text' => str_repeat('a', ReviewFormEndpoint::TEXT_MIN) ))));
	}

	public function test_title_is_optional_but_bounded()
	{
		$this->assertArrayNotHasKey('title', ReviewFormEndpoint::validate($this->valid(array( 'title' => '' ))));
		$this->assertArrayHasKey('title', ReviewFormEndpoint::validate($this->valid(array( 'title' => str_repeat('t', ReviewFormEndpoint::TITLE_MAX + 1) ))));
	}

	public function test_name_is_required_and_bounded()
	{
		$this->assertArrayHasKey('name', ReviewFormEndpoint::validate($this->valid(array( 'name' => '  ' ))));
		$this->assertArrayHasKey('name', ReviewFormEndpoint::validate($this->valid(array( 'name' => str_repeat('n', ReviewFormEndpoint::NAME_MAX + 1) ))));
	}

	public function test_the_form_target_is_reviewable_without_a_url()
	{
		$target = InviteTarget::form();

		$this->assertTrue($target->is_reviewable());
		$this->assertSame('', $target->url());
		$this->assertSame(InviteTarget::TYPE_FORM, $target->type());
	}

	public function test_a_refusal_is_never_reviewable()
	{
		foreach (array( InviteTarget::REASON_NO_CONSENT, InviteTarget::REASON_WOO_NATIVE, InviteTarget::REASON_FORM_NOT_READY ) as $reason) {
			$target = InviteTarget::refused($reason);

			$this->assertFalse($target->is_reviewable(), $reason);
			$this->assertSame($reason, $target->reason());
		}
	}
}
