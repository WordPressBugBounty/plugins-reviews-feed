<?php

namespace SmashBalloon\Reviews\Tests\Unit\Invitations;

use PHPUnit\Framework\TestCase;
use SmashBalloon\Reviews\Pro\Integrations\Forms\FormProviders\EddReviews;
use SmashBalloon\Reviews\Pro\Integrations\Forms\FormProviders\FormidableForms;
use SmashBalloon\Reviews\Pro\Integrations\Forms\FormProviders\WpForms;
use SmashBalloon\Reviews\Pro\Integrations\Forms\FormsManager;
use SmashBalloon\Reviews\Pro\Integrations\Invitations\Form\InvitationForm;

/**
 * BC (Rule 6): the Collections "Connect a form" modal lists the same three form plugins
 * it did before SBR-157. The invitation form is registered for its listener and the
 * submissions pipeline, but must not appear there — with it listed, an Elite site with no
 * form plugin lost the WPForms CTA and "Create from Template" opened a dead URL.
 */
class FormsManagerUserFacingFormsTest extends TestCase
{
	public function test_the_connect_a_form_list_is_unchanged_for_existing_callers()
	{
		$this->assertSame(
			array( WpForms::class, FormidableForms::class, EddReviews::class ),
			( new FormsManager() )->user_facing_forms()
		);
	}

	public function test_the_invitation_form_is_still_registered_for_the_pipeline()
	{
		$this->assertContains(InvitationForm::class, ( new FormsManager() )->forms);
	}
}
