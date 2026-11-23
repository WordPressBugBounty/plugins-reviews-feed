<?php

namespace SmashBalloon\Reviews\Tests\Unit\Invitations;

require_once __DIR__ . '/InvitationsDbTestCase.php';

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use SmashBalloon\Reviews\Pro\Integrations\Invitations\Tier;

/**
 * The Elite gate itself: tier 3 and up is allowed, a valid lower tier is not, an invalid
 * licence never is, and the filter can widen it. Each test runs in its own process because
 * the licence fixture defines a constant and a function.
 */
class InvitationTierTest extends InvitationsDbTestCase
{
	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	public function test_elite_is_allowed_and_plus_is_not()
	{
		require_once __DIR__ . '/fixtures/elite.php';

		sbr_test_set_tier(3);
		$this->assertTrue(Tier::allows());

		sbr_test_set_tier(2);
		$this->assertFalse(Tier::allows());
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	public function test_an_invalid_licence_is_never_allowed()
	{
		require_once __DIR__ . '/fixtures/elite.php';
		sbr_test_set_tier(3, false);

		$this->assertFalse(Tier::allows());
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	public function test_the_filter_can_widen_the_gate()
	{
		require_once __DIR__ . '/fixtures/elite.php';
		sbr_test_set_tier(2);
		$GLOBALS['wp_filter_mock']['sbr_invitations_tier_allows'] = true;

		$this->assertTrue(Tier::allows());
	}
}
