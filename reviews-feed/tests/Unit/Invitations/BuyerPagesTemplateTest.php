<?php

namespace SmashBalloon\Reviews\Tests\Unit\Invitations;

require_once __DIR__ . '/InvitationsDbTestCase.php';

use SmashBalloon\Reviews\Pro\Integrations\Invitations\Form\ReviewFormEndpoint;

/**
 * SBR-157 redesign: the review page in the prototype's "Soft card" look, rendered through the
 * real template, asserted on the DOM the buyer gets.
 */
class BuyerPagesTemplateTest extends InvitationsDbTestCase
{
	/**
	 * The page's WordPress template tags, which the bootstrap doesn't stub; defined globally, minimal.
	 */
	public static function setUpBeforeClass(): void
	{
		parent::setUpBeforeClass();
		$stubs = array(
			'language_attributes' => 'function language_attributes() { echo \'lang="en-US"\'; }',
			'bloginfo'            => 'function bloginfo($show = "") { echo $show === "charset" ? "UTF-8" : ""; }',
			'checked'             => 'function checked($a, $b = true) { echo (string) $a === (string) $b ? " checked" : ""; }',
			'disabled'            => 'function disabled($a, $b = true) { echo (string) $a === (string) $b ? " disabled" : ""; }',
			'esc_textarea'        => 'function esc_textarea($t) { return htmlspecialchars((string) $t, ENT_QUOTES, "UTF-8"); }',
		);
		foreach ($stubs as $name => $code) {
			if (! function_exists($name)) {
				eval($code); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- Test-only global stubs.
			}
		}
	}

	/**
	 * @param array<string, mixed> $vars
	 *
	 * @return \DOMXPath
	 */
	private function page(array $vars)
	{
		ob_start();
		try {
			ReviewFormEndpoint::render_template(array_merge(array(
			'state' => 'ok', 'preview' => false, 'token' => 't', 'values' => array(), 'errors' => array(), 'theme' => 'light',
			'site_name' => 'Northwind', 'site_icon' => '', 'item_name' => 'Ethiopia Guji', 'item_image' => '', 'ordered' => 'Ordered 14 October',
			'home_url' => 'https://shop.test/', 'name' => 'Sofia Alvarez', 'action_url' => '#', 'action' => 'a', 'nonce' => 'n', 'styles' => array(),
			), $vars));
		} finally {
			$html = (string) ob_get_clean();
		}
		$doc = new \DOMDocument();
		@$doc->loadHTML('<?xml encoding="UTF-8">' . $html); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- HTML5 tags DOMDocument doesn't know.

		return new \DOMXPath($doc);
	}

	public function test_the_rating_words_come_from_the_page_not_the_stylesheet()
	{
		$hint = $this->page(array())->query('//span[contains(@class,"sbr-rf-hint")]')->item(0);

		$this->assertInstanceOf(\DOMElement::class, $hint);
		$this->assertSame('Tap a star', $hint->getAttribute('data-none'));
		$this->assertSame('Excellent', $hint->getAttribute('data-r5'));
		$this->assertSame('Poor', $hint->getAttribute('data-r1'));
	}

	public function test_the_order_card_shows_the_item_and_when_it_was_ordered()
	{
		$x = $this->page(array());

		$this->assertSame('Ethiopia Guji', trim((string) $x->query('//div[@class="sbr-rf-product"]//strong')->item(0)->textContent));
		$this->assertSame('Ordered 14 October', trim((string) $x->query('//span[@class="sbr-rf-eyebrow"]')->item(0)->textContent));
		$this->assertSame('How was your order?', trim((string) $x->query('//h1')->item(0)->textContent));
	}

	public function test_the_new_tab_preview_is_a_placeholder_with_a_polite_note_and_no_submit()
	{
		$x = $this->page(array( 'preview' => true, 'item_name' => 'Your product', 'site_icon' => 'https://shop.test/icon.png', 'errors' => array( 'form' => 'Preview only — this form cannot be submitted.' ) ));

		$this->assertSame('Product name and image', trim((string) $x->query('//span[@class="sbr-rf-eyebrow"]')->item(0)->textContent));
		$this->assertSame('https://shop.test/icon.png', $x->query('//div[@class="sbr-rf-product"]/img')->item(0)->getAttribute('src'), 'the site icon stands in for the missing picture');
		$this->assertSame('status', $x->query('//p[contains(@class,"sbr-rf-alert")]')->item(0)->getAttribute('role'), 'information, not an error');
		$this->assertTrue($x->query('//button[@type="submit"]')->item(0)->hasAttribute('disabled'));
	}

	public function test_setups_inline_preview_looks_live_but_never_posts()
	{
		$x = $this->page(array( 'preview' => true, 'inline' => true ));

		$this->assertSame('Ordered 14 October', trim((string) $x->query('//span[@class="sbr-rf-eyebrow"]')->item(0)->textContent));
		$this->assertFalse($x->query('//button[@type="submit"]')->item(0)->hasAttribute('disabled'), 'a working Submit, as the prototype shows');
		$this->assertSame('return false', $x->query('//form[@id="sbr-rf-form"]')->item(0)->getAttribute('onsubmit'));
		$this->assertSame(0, $x->query('//p[contains(@class,"sbr-rf-alert")]')->length);
	}

	public function test_a_real_form_never_carries_the_preview_guard()
	{
		$x = $this->page(array());

		$this->assertFalse($x->query('//form[@id="sbr-rf-form"]')->item(0)->hasAttribute('onsubmit'));
		$this->assertFalse($x->query('//button[@type="submit"]')->item(0)->hasAttribute('disabled'));
	}

	public function test_without_an_item_there_is_no_order_card()
	{
		$x = $this->page(array( 'item_name' => '' ));

		$this->assertSame(0, $x->query('//div[@class="sbr-rf-product"]')->length);
		$this->assertSame('How was your purchase?', trim((string) $x->query('//h1')->item(0)->textContent));
	}

	public function test_thanks_greets_by_first_name_and_shows_the_stars_given()
	{
		$x = $this->page(array( 'state' => 'thanks', 'values' => array( 'rating' => 4 ) ));

		$this->assertSame('Thank you, Sofia', trim((string) $x->query('//h1')->item(0)->textContent));
		$given = $x->query('//div[@class="sbr-rf-given"]')->item(0);
		$this->assertInstanceOf(\DOMElement::class, $given);
		$this->assertSame('You rated it 4 out of 5', $given->getAttribute('aria-label'));
		$this->assertSame(4, $x->query('//div[@class="sbr-rf-given"]/*[local-name()="svg"]')->length);
		$this->assertSame('https://shop.test/', $x->query('//a[@class="sbr-rf-submit"]')->item(0)->getAttribute('href'));
	}

	public function test_a_hostile_item_name_is_text()
	{
		$x = $this->page(array( 'item_name' => '<img src=x onerror=alert(1)>' ));

		$this->assertSame(0, $x->query('//div[@class="sbr-rf-product"]//img[@onerror]')->length);
	}

	public function test_an_invalid_link_offers_no_way_back_to_the_store()
	{
		$this->assertSame(0, $this->page(array( 'state' => 'invalid' ))->query('//a[@class="sbr-rf-submit"]')->length);
	}

	public function test_a_link_that_can_never_save_does_not_ask_the_buyer_to_try_again_later()
	{
		$page = $this->page(array( 'state' => 'blocked' ));
		$h1   = $page->query('//h1')->item(0);

		$this->assertSame('This link can’t take a review', $h1 !== null ? trim($h1->textContent) : '');
		$this->assertStringNotContainsString('try again later', (string) $page->document->textContent);
		$this->assertStringContainsString('try again later', (string) $this->page(array( 'state' => 'paused' ))->document->textContent, 'paused still does');
	}

	public function test_only_a_product_of_this_order_can_be_picked()
	{
		$row = array( 'product_id' => 11, 'item_name' => 'Mug', 'items' => '[{"id":11,"name":"Mug"},{"id":12,"name":"Beans"}]' );

		$this->assertSame('Beans', ReviewFormEndpoint::pick_item($row, 12)['item_name']);
		$this->assertSame(11, ReviewFormEndpoint::pick_item($row, 99)['product_id'], 'another product of the shop is ignored');
		$this->assertSame(11, ReviewFormEndpoint::pick_item($row, 0)['product_id']);
	}

	public function test_an_order_with_several_items_gets_the_switcher()
	{
		$items = array( array( 'id' => 11, 'name' => 'Mug', 'image' => '' ), array( 'id' => 12, 'name' => 'Beans', 'image' => '' ), array( 'id' => 13, 'name' => 'Grinder', 'image' => '' ) );
		$x     = $this->page(array( 'items' => $items, 'item_id' => 12 ));

		$this->assertSame(3, $x->query('//input[@name="product_id" and @form="sbr-rf-form"]')->length);
		$this->assertSame('12', $x->query('//input[@name="product_id" and @checked]')->item(0)->getAttribute('value'));
		$this->assertSame('2 of 3 items', trim((string) $x->query('//button[@class="sbr-rf-items-btn"]//span[@class="sbr-rf-eyebrow"]')->item(0)->textContent));
		$this->assertSame(1, $x->query('//button[@class="sbr-rf-items-btn"]/img[@hidden and not(@src)]')->length, 'no picture: the img is there for the switcher, hidden');
		$this->assertSame(0, $this->page(array())->query('//button[@class="sbr-rf-items-btn"]')->length, 'one item: no switcher');
	}

	public function test_each_unsubscribe_state_has_its_own_honest_heading()
	{
		$want = array(
			'confirm' => 'Stop review invitations?',
			'done'    => 'You’re unsubscribed',
			'invalid' => 'This link is incomplete',
			'error'   => 'We couldn’t unsubscribe you',
		);

		foreach ($want as $state => $title) {
			$sbr_optout = array( 'state' => $state, 'action_url' => '#', 'site_name' => 'Northwind', 'site_icon' => '', 'home_url' => 'https://shop.test/', 'theme' => 'light', 'styles' => array() );
			ob_start();
			try {
				include SBR_PLUGIN_DIR . 'templates/frontend/invitation-unsubscribe.php';
			} finally {
				$html = (string) ob_get_clean();
			}
			$doc = new \DOMDocument();
			@$doc->loadHTML('<?xml encoding="UTF-8">' . $html); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- HTML5 tags DOMDocument doesn't know.
			$x = new \DOMXPath($doc);

			$this->assertSame($title, trim((string) $x->query('//h1')->item(0)->textContent), $state);
			$this->assertSame($state === 'confirm' ? 1 : 0, $x->query('//form')->length, $state . ': only the confirm page posts');
		}
	}
}
