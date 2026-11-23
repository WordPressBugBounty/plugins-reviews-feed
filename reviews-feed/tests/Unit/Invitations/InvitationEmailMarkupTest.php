<?php

namespace SmashBalloon\Reviews\Tests\Unit\Invitations;

require_once __DIR__ . '/InvitationsDbTestCase.php';

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use SmashBalloon\Reviews\Pro\Integrations\Invitations\InvitationSender;
use SmashBalloon\Reviews\Pro\Integrations\Invitations\InvitationsRepository;

/**
 * SBR-157 browser QA: the owner's line breaks reach the email, its star images use the site's
 * scheme, the product image has alt text, and the several-items tile draws in Outlook too.
 */
class InvitationEmailMarkupTest extends InvitationsDbTestCase
{
	protected function tearDown(): void
	{
		unset($GLOBALS['wp_home_url_mock']);
		parent::tearDown();
	}

	/**
	 * @param array<string, mixed> $invitation
	 * @param array<string, mixed> $settings
	 *
	 * @return string
	 */
	private function html(array $invitation = array(), array $settings = array())
	{
		return ( new InvitationSender(new InvitationsRepository()) )->compose(
			array_merge(array( 'id' => 0, 'email_hash' => '', 'target_url' => 'https://shop.example/r', 'target_type' => 'form', 'item_name' => 'Mug', 'product_id' => 4 ), $invitation),
			$settings
		)['html'];
	}

	public function test_the_messages_line_breaks_are_kept_and_its_markup_is_not()
	{
		$html = $this->html(array(), array( 'intro' => "Thanks for your order.\nIt helps <b>a lot</b>." ));

		$this->assertStringContainsString("Thanks for your order.<br />\nIt helps a lot.", $html, 'tags go at save (Value::textarea), the break stays');
		$this->assertStringNotContainsString('<b>a lot', $html);
	}

	public function test_the_star_images_follow_the_sites_scheme_not_the_plugin_urls()
	{
		$GLOBALS['wp_home_url_mock'] = 'http://shop.example';

		$this->assertStringContainsString('src="http://example.test/wp-content/plugins/reviews-feed-pro/assets/images/invitations/star.png"', $this->html());
		$this->assertStringNotContainsString('https://example.test/wp-content/plugins/reviews-feed-pro/assets/images/invitations/star.png', $this->html());
	}

	public function test_the_test_email_unsubscribe_opens_the_preview_page_and_a_real_one_is_signed()
	{
		$this->assertStringContainsString('h=preview', $this->html(array( 'email_hash' => '' )));

		$hash = InvitationsRepository::hash_email('b@example.com');
		$real = $this->html(array( 'email_hash' => $hash ));
		$this->assertStringContainsString('h=' . $hash, $real);
		$this->assertStringNotContainsString('h=preview', $real);
	}

	public function test_the_test_email_greets_a_sample_buyer_not_the_admin_sending_it()
	{
		$GLOBALS['wp_current_user_mock'] = (object) array( 'ID' => 1, 'display_name' => 'Site Admin', 'user_email' => 'admin@example.com' );
		$sample = new \ReflectionMethod(\SmashBalloon\Reviews\Pro\Integrations\Invitations\Admin\InvitationsAjax::class, 'sample_invitation');
		$sample->setAccessible(true);
		$row = $sample->invoke(new \SmashBalloon\Reviews\Pro\Integrations\Invitations\Admin\InvitationsAjax());
		unset($GLOBALS['wp_current_user_mock']);

		$this->assertSame('Alex Morgan', $row['customer_name']);
		$this->assertSame('', $row['email_hash']);
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	public function test_the_product_image_is_named_and_the_several_items_tile_has_an_outlook_fallback()
	{
		require_once __DIR__ . '/fixtures/product-thumbnail.php';

		$this->assertStringContainsString('src="https://shop.example/img/4.jpg" width="56" height="56" alt="Mug"', $this->html());

		$several = $this->html(array( 'items' => '[{"id":4,"name":"Mug"},{"id":5,"name":"Tea"}]' ));
		$this->assertStringContainsString('<!--[if gte mso 9]><v:rect xmlns:v="urn:schemas-microsoft-com:vml" fill="true" stroke="false" style="width:42pt;height:42pt;"><v:fill type="frame" src="https://shop.example/img/4.jpg"', $several);
		$this->assertSame(substr_count($several, '<v:rect'), substr_count($several, '</v:rect>'), 'every VML rect is closed');
	}
}
