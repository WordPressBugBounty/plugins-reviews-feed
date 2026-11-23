<?php

namespace SmashBalloon\Reviews\Tests\Unit\Invitations;

require_once __DIR__ . '/InvitationsDbTestCase.php';

use SmashBalloon\Reviews\Pro\Integrations\Invitations\Consent;

/**
 * The consent callbacks run inside the store's checkout. A throw from the licence check (it
 * runs third-party filters) must be logged and must never abort the checkout.
 */
class InvitationConsentHooksTest extends InvitationsDbTestCase
{
	public function test_no_consent_callback_lets_a_throw_reach_the_checkout()
	{
		$consent = new class extends Consent {
			protected function active()
			{
				throw new \RuntimeException('a sbr_invitations_tier_allows filter failed for buyer@example.com');
			}
		};

		ob_start();
		$consent->register_block_field();
		$consent->render_checkbox();
		$consent->save_woo_classic(new \stdClass());
		$consent->save_edd(12);
		ob_end_clean();

		$this->assertSame(4, substr_count($this->log(), 'Review invitation consent skipped'));
		$this->assertStringNotContainsString('buyer@example.com', $this->log());
	}
}
