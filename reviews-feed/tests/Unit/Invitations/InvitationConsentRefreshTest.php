<?php

namespace SmashBalloon\Reviews\Tests\Unit\Invitations;

require_once __DIR__ . '/InvitationsDbTestCase.php';

use SmashBalloon\Reviews\Pro\Integrations\Invitations\Consent;

/**
 * Woo classic checkout re-renders `#payment` on every update_order_review (WC_AJAX::update_order_review()),
 * posting the form as `post_data`. A ticked consent box must come back ticked.
 */
class InvitationConsentRefreshTest extends InvitationsDbTestCase
{
	/** @var array<string, mixed> */
	private $post_before = array();

	protected function setUp(): void
	{
		parent::setUp();
		$this->post_before = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Saved to restore in tearDown().
		$_POST             = array();
	}

	protected function tearDown(): void
	{
		$_POST = $this->post_before;
		parent::tearDown();
	}

	private function render(): string
	{
		$consent = new class extends Consent {
			protected function active()
			{
				return true;
			}
		};

		ob_start();
		$consent->render_checkbox();
		$html = (string) ob_get_clean();

		// guarded() prints nothing on a throw, so every "unticked" assertion first needs the box.
		$this->assertStringContainsString('name="' . Consent::FIELD . '"', $html);

		return $html;
	}

	public function test_a_fresh_checkout_prints_the_box_unticked()
	{
		$this->assertStringNotContainsString('checked', $this->render());
	}

	public function test_an_order_review_refresh_keeps_a_ticked_box_ticked()
	{
		$_POST['post_data'] = 'billing_email=buyer%40example.com&' . Consent::FIELD . '=1&terms=on';

		$this->assertStringContainsString('checked="checked"', $this->render());
	}

	public function test_an_order_review_refresh_keeps_an_unticked_box_unticked()
	{
		$_POST['post_data'] = 'billing_email=buyer%40example.com&terms=on';

		$this->assertStringNotContainsString('checked', $this->render());
	}

	public function test_a_reposted_checkout_keeps_a_ticked_box_ticked()
	{
		$_POST[ Consent::FIELD ] = '1';

		$this->assertStringContainsString('checked="checked"', $this->render());
	}

	public function test_a_malformed_post_data_prints_the_box_unticked_without_a_warning()
	{
		$_POST['post_data'] = array( Consent::FIELD => '1' );

		// An "Array to string conversion" warning becomes a throw, which guarded() turns into no box.
		set_error_handler(
			static function ($severity, $message) {
				throw new \ErrorException($message, 0, $severity);
			}
		);

		try {
			$html = $this->render();
		} finally {
			restore_error_handler();
		}

		$this->assertStringNotContainsString('checked', $html);
	}
}
