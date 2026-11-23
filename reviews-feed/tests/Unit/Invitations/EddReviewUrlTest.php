<?php

namespace SmashBalloon\Reviews\Tests\Unit\Invitations;

use PHPUnit\Framework\TestCase;
use SmashBalloon\Reviews\Pro\Integrations\Invitations\Platforms;

/**
 * An EDD download-page invitation only links where edd-reviews renders a form: a download
 * with reviews closed or disabled gets '' so the scheduler falls back to the review form.
 */
class EddReviewUrlTest extends TestCase
{
	/** @var mixed */
	private $meta_before;

	protected function setUp(): void
	{
		global $wp_postmeta_mock;

		$this->meta_before = $wp_postmeta_mock;
		$wp_postmeta_mock  = array();
	}

	protected function tearDown(): void
	{
		global $wp_postmeta_mock;

		$wp_postmeta_mock = $this->meta_before;
	}

	public function test_an_open_download_links_to_its_review_form()
	{
		$this->assertSame('https://shop.example/?p=42#edd-reviews-respond', Platforms::edd_review_url(42));
	}

	public function test_closed_or_disabled_reviews_give_no_link()
	{
		global $wp_postmeta_mock;

		foreach (array( 'closed', 'disabled' ) as $status) {
			$wp_postmeta_mock = array( 42 => array( 'edd_reviews_status' => $status ) );

			$this->assertSame('', Platforms::edd_review_url(42), $status);
		}
	}
}
