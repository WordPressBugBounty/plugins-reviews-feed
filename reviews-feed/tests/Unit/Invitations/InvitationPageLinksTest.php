<?php

namespace SmashBalloon\Reviews\Tests\Unit\Invitations;

require_once __DIR__ . '/InvitationsDbTestCase.php';

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use SmashBalloon\Reviews\Pro\Integrations\Invitations\InvitationSender;
use SmashBalloon\Reviews\Pro\Integrations\Invitations\InvitationsRepository;
use SmashBalloon\Reviews\Pro\Integrations\Invitations\InviteTarget;

/**
 * An order with several products sent to their own pages (WooCommerce product pages, EDD download pages):
 * the email lists each product with its own review link, and a product gone since no longer stops the mail.
 */
class InvitationPageLinksTest extends InvitationsDbTestCase
{
	/**
	 * @return InvitationsRepository&object{statuses: array<int, array{0: string, 1: string}>}
	 */
	private function repository()
	{
		return new class extends InvitationsRepository {
			/** @var array<int, array{0: string, 1: string}> */
			public $statuses = array();

			public function claim($id)
			{
				return true;
			}

			public function has_opted_out($email_hash)
			{
				return false;
			}

			public function set_status($id, $status, $reason = '')
			{
				$this->statuses[] = array( $status, $reason );

				return true;
			}
		};
	}

	/**
	 * @param string                           $type  'product' (WooCommerce) or 'platform' (EDD download page).
	 * @param array<int, array{0: int, 1: string}> $items
	 *
	 * @return array{sent: bool, repository: InvitationsRepository&object{statuses: array<int, array{0: string, 1: string}>}, mail: array<string, mixed>|null}
	 */
	private function send($type, array $items)
	{
		$GLOBALS['sbr_test_mail_log'] = array();
		$repository                   = $this->repository();
		$sent                         = ( new InvitationSender($repository) )->send(array(
			'id'          => 3,
			'order_ref'   => $type === 'product' ? 'woo:12' : 'edd:12',
			'email'       => 'buyer@example.com',
			'email_hash'  => InvitationsRepository::hash_email('buyer@example.com'),
			'target_type' => $type,
			'product_id'  => $items[0][0],
			'target_url'  => 'https://shop.example/?p=' . $items[0][0] . '#reviews',
			'item_name'   => $items[0][1],
			'items'       => wp_json_encode(array_map(static function ($i) {
				return array( 'id' => $i[0], 'name' => $i[1] );
			}, $items)),
		));

		return array( 'sent' => $sent, 'repository' => $repository, 'mail' => $GLOBALS['sbr_test_mail_log'][0] ?? null );
	}

	/**
	 * @param string $html
	 *
	 * @return \DOMXPath
	 */
	private function dom($html)
	{
		$doc = new \DOMDocument();
		@$doc->loadHTML('<?xml encoding="UTF-8">' . $html); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Email markup DOMDocument half-knows.

		return new \DOMXPath($doc);
	}

	/**
	 * @param \DOMXPath $x
	 *
	 * @return array<int, string>
	 */
	private function hrefs(\DOMXPath $x)
	{
		$out = array();
		foreach ($x->query('//a[@href]') as $a) {
			$out[] = $a instanceof \DOMElement ? $a->getAttribute('href') : '';
		}

		return $out;
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	public function test_a_woocommerce_order_with_two_products_lists_each_with_its_own_review_link()
	{
		require_once __DIR__ . '/fixtures/store-pages.php';
		$GLOBALS['sbr_test_woo_status']    = 'completed';
		$GLOBALS['sbr_test_post_status']   = array( 77 => 'publish', 78 => 'publish' );
		$GLOBALS['sbr_test_comments_open'] = array( 77 => true, 78 => true );

		$result = $this->send('product', array( array( 77, 'Mug' ), array( 78, 'Backpack' ) ));

		$this->assertTrue($result['sent']);
		$x     = $this->dom((string) $result['mail']['message']);
		$hrefs = $this->hrefs($x);
		$this->assertContains('https://shop.example/?p=77#reviews', $hrefs);
		$this->assertContains('https://shop.example/?p=78#reviews', $hrefs);
		$this->assertSame(array( 'Mug', 'Backpack' ), array_map(static function ($n) {
			return trim($n->textContent);
		}, iterator_to_array($x->query('//a[contains(@href,"#reviews")]/preceding-sibling::strong'))));
		$this->assertSame(0, $x->query('//img[contains(@src,"star.png")]')->length, 'one rating for two products would be ambiguous: no stars');
		$this->assertSame('How was your Mug and 1 more?', $result['mail']['subject']);
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	public function test_the_text_part_lists_each_product_with_its_link_once()
	{
		require_once __DIR__ . '/fixtures/store-pages.php';
		$GLOBALS['sbr_test_post_status']   = array( 77 => 'publish', 78 => 'publish' );
		$GLOBALS['sbr_test_comments_open'] = array( 77 => true, 78 => true );

		$text = ( new InvitationSender(new InvitationsRepository()) )->compose(array(
			'id' => 3, 'email_hash' => '', 'target_type' => 'product', 'product_id' => 77, 'target_url' => 'https://shop.example/?p=77#reviews',
			'item_name' => 'Mug', 'items' => '[{"id":77,"name":"Mug"},{"id":78,"name":"Backpack"}]',
		))['text'];

		$this->assertStringContainsString("Mug: https://shop.example/?p=77#reviews\nBackpack: https://shop.example/?p=78#reviews", $text);
		$this->assertStringNotContainsString('Mug and 1 more', $text, 'the list already names them');
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	public function test_an_edd_order_with_two_downloads_lists_each_download_page()
	{
		require_once __DIR__ . '/fixtures/store-pages.php';
		$GLOBALS['sbr_test_edd_status']  = 'complete';
		$GLOBALS['sbr_test_post_status'] = array( 77 => 'publish', 78 => 'publish' );
		$GLOBALS['wp_postmeta_mock']     = array();

		$result = $this->send('platform', array( array( 77, 'Course' ), array( 78, 'Guide (PDF)' ) ));

		$this->assertTrue($result['sent']);
		$hrefs = $this->hrefs($this->dom((string) $result['mail']['message']));
		$this->assertContains('https://shop.example/?p=77#edd-reviews-respond', $hrefs);
		$this->assertContains('https://shop.example/?p=78#edd-reviews-respond', $hrefs);
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	public function test_the_first_product_gone_sends_for_the_one_that_still_takes_a_review()
	{
		require_once __DIR__ . '/fixtures/store-pages.php';
		$GLOBALS['sbr_test_woo_status']    = 'completed';
		$GLOBALS['sbr_test_post_status']   = array( 78 => 'publish' ); // 77 force-deleted.
		$GLOBALS['sbr_test_comments_open'] = array( 78 => true );

		$result = $this->send('product', array( array( 77, 'Mug' ), array( 78, 'Backpack' ) ));

		$this->assertTrue($result['sent']);
		$this->assertSame(array( array( InvitationsRepository::STATUS_SENT, '' ) ), $result['repository']->statuses);
		$x = $this->dom((string) $result['mail']['message']);
		$this->assertNotContains('https://shop.example/?p=77#reviews', $this->hrefs($x));
		$this->assertContains('https://shop.example/?p=78#reviews', $this->hrefs($x));
		$this->assertSame('Backpack', trim((string) $x->query('//strong')->item(0)->textContent), 'the card names the product the link opens');
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	public function test_two_variations_of_one_product_are_one_link_and_the_single_item_email()
	{
		require_once __DIR__ . '/fixtures/store-pages.php';
		$GLOBALS['sbr_test_woo_status']    = 'completed';
		$GLOBALS['sbr_test_post_status']   = array( 77 => 'publish' );
		$GLOBALS['sbr_test_comments_open'] = array( 77 => true );

		$result = $this->send('product', array( array( 77, 'Shirt - Red' ), array( 77, 'Shirt - Blue' ) ));

		$x = $this->dom((string) $result['mail']['message']);
		$this->assertGreaterThan(0, $x->query('//img[contains(@src,"star.png")]')->length, 'one product: the stars stay');
		$this->assertSame('Shirt - Red', trim((string) $x->query('//strong')->item(0)->textContent), 'the first line of the order names it');
		$this->assertSame('How was your order from ' . get_bloginfo('name') . '?', $result['mail']['subject']);
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	public function test_every_product_gone_still_refuses_the_mail()
	{
		require_once __DIR__ . '/fixtures/store-pages.php';
		$GLOBALS['sbr_test_woo_status']  = 'completed';
		$GLOBALS['sbr_test_post_status'] = array();

		$result = $this->send('product', array( array( 77, 'Mug' ), array( 78, 'Backpack' ) ));

		$this->assertFalse($result['sent']);
		$this->assertNull($result['mail']);
		$this->assertSame(array( array( InvitationsRepository::STATUS_SUPPRESSED, InviteTarget::REASON_PRODUCT_GONE ) ), $result['repository']->statuses);
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	public function test_activity_shows_the_same_subject_the_email_has_for_a_page_order()
	{
		require_once __DIR__ . '/fixtures/store-pages.php';
		$GLOBALS['sbr_test_post_status']   = array( 77 => 'publish', 78 => 'publish' );
		$GLOBALS['sbr_test_comments_open'] = array( 77 => true, 78 => true );
		$row                               = array( 'target_type' => 'product', 'item_name' => 'Mug', 'customer_name' => 'Sofia Alvarez', 'items' => wp_json_encode(array( array( 'id' => 77, 'name' => 'Mug' ), array( 'id' => 78, 'name' => 'Backpack' ), array( 'id' => 77, 'name' => 'Mug' ) )) );

		$this->assertSame('How was your Mug and 1 more?', InvitationSender::subject_for($row, array( 'subject' => '' ), 'Northwind'));
		$this->assertSame('How was your order from Northwind?', InvitationSender::subject_for(array( 'target_type' => 'source:4' ) + $row, array( 'subject' => '' ), 'Northwind'));
	}

	/**
	 * @return array<int, array{0: int, 1: string}>
	 */
	private static function three_products()
	{
		return array( array( 77, 'Mug' ), array( 78, 'Backpack' ), array( 79, 'Lamp' ) );
	}

	/**
	 * @return array<string, mixed> The row send() was given, for subject_for().
	 */
	private static function three_product_row()
	{
		return array(
			'target_type' => 'product', 'item_name' => 'Mug', 'customer_name' => 'Sofia Alvarez', 'product_id' => 77,
			'items' => wp_json_encode(array_map(static function ($i) {
				return array( 'id' => $i[0], 'name' => $i[1] );
			}, self::three_products())),
		);
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	public function test_with_the_first_product_gone_the_subject_and_activity_lead_with_the_next_one()
	{
		require_once __DIR__ . '/fixtures/store-pages.php';
		$GLOBALS['sbr_test_woo_status']    = 'completed';
		$GLOBALS['sbr_test_post_status']   = array( 78 => 'publish', 79 => 'publish' ); // The Mug was deleted.
		$GLOBALS['sbr_test_comments_open'] = array( 78 => true, 79 => true );

		$result = $this->send('product', self::three_products());

		$this->assertSame('How was your Backpack and 1 more?', $result['mail']['subject']);
		$this->assertSame($result['mail']['subject'], InvitationSender::subject_for(self::three_product_row(), array( 'subject' => '' ), (string) get_bloginfo('name')), 'Activity shows the subject that went out');
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	public function test_with_one_product_left_taking_reviews_the_subject_and_activity_name_no_others()
	{
		require_once __DIR__ . '/fixtures/store-pages.php';
		$GLOBALS['sbr_test_woo_status']    = 'completed';
		$GLOBALS['sbr_test_post_status']   = array( 78 => 'publish', 79 => 'publish' );
		$GLOBALS['sbr_test_comments_open'] = array( 78 => false, 79 => true ); // Mug gone, Backpack closed to reviews.

		$result = $this->send('product', self::three_products());

		$this->assertSame('How was your order from ' . get_bloginfo('name') . '?', $result['mail']['subject']);
		$this->assertSame($result['mail']['subject'], InvitationSender::subject_for(self::three_product_row(), array( 'subject' => '' ), (string) get_bloginfo('name')));
		$this->assertContains('https://shop.example/?p=79#reviews', $this->hrefs($this->dom((string) $result['mail']['message'])));
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	public function test_an_order_of_twelve_open_products_lists_the_first_ten()
	{
		require_once __DIR__ . '/fixtures/store-pages.php';
		$GLOBALS['sbr_test_woo_status'] = 'completed';
		$items                          = array();
		for ($id = 201; $id <= 212; $id++) {
			$items[]                                   = array( $id, 'P' . $id );
			$GLOBALS['sbr_test_post_status'][ $id ]   = 'publish';
			$GLOBALS['sbr_test_comments_open'][ $id ] = true;
		}

		$result = $this->send('product', $items);

		$this->assertTrue($result['sent']);
		$x      = $this->dom((string) $result['mail']['message']);
		$listed = array_values(array_filter($this->hrefs($x), static function ($h) {
			return strpos($h, '#reviews') !== false;
		}));
		$this->assertSame(InvitationSender::MAX_PAGE_LINKS, count($listed));
		$this->assertSame('https://shop.example/?p=201#reviews', $listed[0], 'in order');
		$this->assertSame('https://shop.example/?p=210#reviews', $listed[9]);
		$this->assertNotContains('https://shop.example/?p=211#reviews', $listed);
		$this->assertSame('How was your P201 and 9 more?', $result['mail']['subject'], 'the subject counts what the email lists');
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	public function test_a_huge_order_of_closed_products_is_looked_at_only_up_to_the_cap()
	{
		require_once __DIR__ . '/fixtures/store-pages.php';
		$GLOBALS['sbr_test_woo_status']        = 'completed';
		$GLOBALS['sbr_test_post_status']       = array(); // All 40 deleted.
		$GLOBALS['sbr_test_post_status_calls'] = 0;
		$items                                 = array();
		for ($id = 101; $id <= 140; $id++) {
			$items[] = array( $id, 'P' . $id );
		}

		InvitationSender::page_links(array( 'target_type' => 'product', 'items' => wp_json_encode(array_map(static function ($i) {
			return array( 'id' => $i[0], 'name' => $i[1] );
		}, $items)) ));

		$this->assertSame(InvitationSender::MAX_PAGE_CHECKS, $GLOBALS['sbr_test_post_status_calls']);
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	public function test_the_subject_reads_no_product_images_and_the_email_does()
	{
		require_once __DIR__ . '/fixtures/store-pages.php';
		eval('function get_the_post_thumbnail_url($id = 0, $size = "post-thumbnail") { $GLOBALS["sbr_test_thumbs"] = ($GLOBALS["sbr_test_thumbs"] ?? 0) + 1; return "https://shop.example/" . (int) $id . ".png"; }'); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- Test-only counting stub.
		$GLOBALS['sbr_test_post_status']   = array( 77 => 'publish', 78 => 'publish', 79 => 'publish' );
		$GLOBALS['sbr_test_comments_open'] = array( 77 => true, 78 => true, 79 => true );
		$GLOBALS['sbr_test_thumbs']        = 0;

		InvitationSender::subject_for(self::three_product_row(), array( 'subject' => '' ), 'Northwind');
		$this->assertSame(0, $GLOBALS['sbr_test_thumbs'], 'Activity’s subject needs names and a count');

		$html = ( new InvitationSender(new InvitationsRepository()) )->compose(array( 'id' => 0, 'email_hash' => '', 'target_url' => '' ) + self::three_product_row())['html'];
		$this->assertGreaterThan(0, $GLOBALS['sbr_test_thumbs']);
		$this->assertStringContainsString('https://shop.example/79.png', $html, 'each listed product shows its picture');
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	public function test_activity_loads_every_rows_products_in_one_query()
	{
		require_once __DIR__ . '/fixtures/store-pages.php';
		$GLOBALS['sbr_test_primed'] = array();
		$this->db()->rows           = array(
			array( 'id' => 1, 'status' => 'sent', 'target_type' => 'product', 'item_name' => 'Mug', 'items' => '[{"id":77,"name":"Mug"},{"id":78,"name":"Backpack"}]', 'source_id' => 0 ),
			array( 'id' => 2, 'status' => 'sent', 'target_type' => 'product', 'item_name' => 'Lamp', 'items' => '[{"id":79,"name":"Lamp"},{"id":77,"name":"Mug"}]', 'source_id' => 0 ),
			array( 'id' => 3, 'status' => 'sent', 'target_type' => 'form', 'item_name' => 'Guide', 'items' => '[{"id":900,"name":"Guide"}]', 'source_id' => 0 ),
		);

		( new \SmashBalloon\Reviews\Pro\Integrations\Invitations\Admin\InvitationsBuilder() )->activity_tab('sent', '', 1);

		$this->assertSame(array( array( 77, 78, 79 ) ), $GLOBALS['sbr_test_primed'], 'one call, each product once, form rows left out');
	}
}
