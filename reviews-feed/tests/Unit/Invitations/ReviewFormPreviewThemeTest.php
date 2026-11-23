<?php

namespace SmashBalloon\Reviews\Tests\Unit\Invitations;

require_once __DIR__ . '/InvitationsDbTestCase.php';

use SmashBalloon\Reviews\Pro\Integrations\Invitations\Form\ReviewFormEndpoint;

/**
 * Setup's "Preview in a new tab" opens the admin preview in the look picked but not saved yet.
 */
class ReviewFormPreviewThemeTest extends InvitationsDbTestCase
{
	protected function tearDown(): void
	{
		unset($_GET['theme']);
		parent::tearDown();
	}

	public function test_an_allowed_theme_in_the_url_wins_over_the_saved_one()
	{
		$_GET['theme'] = 'system';
		$this->assertSame('system', ReviewFormEndpoint::preview_theme('light'));

		$_GET['theme'] = 'dark';
		$this->assertSame('dark', ReviewFormEndpoint::preview_theme('light'));
	}

	public function test_anything_else_keeps_the_saved_theme()
	{
		$_GET['theme'] = 'neon" onload="x';
		$this->assertSame('dark', ReviewFormEndpoint::preview_theme('dark'));

		unset($_GET['theme']);
		$this->assertSame('light', ReviewFormEndpoint::preview_theme('light'));
	}
}
