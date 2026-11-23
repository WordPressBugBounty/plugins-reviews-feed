<?php

namespace SmashBalloon\Reviews\Tests\Unit\Invitations;

require_once __DIR__ . '/InvitationsDbTestCase.php';

use SmashBalloon\Reviews\Pro\Integrations\Invitations\InvitationSender;
use SmashBalloon\Reviews\Pro\Integrations\Invitations\InvitationSettings;
use SmashBalloon\Reviews\Pro\Integrations\Invitations\InvitationsRepository;

/**
 * InvitationSender: a row it cannot claim, a mail plugin that throws, and header injection.
 */
class InvitationSenderTest extends InvitationsDbTestCase
{
	public function test_the_sender_neither_mails_nor_writes_a_row_it_could_not_claim()
	{
		$repository = new class extends InvitationsRepository {
			/** @var array<int, string> */
			public $writes = array();

			public function claim($id)
			{
				return false;
			}

			public function has_opted_out($email_hash)
			{
				return true;
			}

			public function set_status($id, $status, $reason = '')
			{
				$this->writes[] = $status;

				return true;
			}
		};
		$mailed = 0;
		$GLOBALS['sbr_test_mail_spy'] = static function () use (&$mailed) {
			$mailed++;

			return true;
		};

		$sent = ( new InvitationSender($repository) )->send(array( 'id' => 5, 'email' => 'buyer@example.com', 'email_hash' => 'h' ));

		$this->assertFalse($sent);
		$this->assertSame(0, $mailed);
		$this->assertSame(array(), $repository->writes, 'a row another sender holds is left alone');
	}

	public function test_a_mail_plugin_that_throws_is_recorded_as_a_failed_attempt()
	{
		$repository = new class extends InvitationsRepository {
			/** @var array<int, array{0: int, 1: int, 2: string}> */
			public $failures = array();

			public function claim($id)
			{
				return true;
			}

			public function has_opted_out($email_hash)
			{
				return false;
			}

			public function record_failure($id, $attempts, $error)
			{
				$this->failures[] = array( $id, $attempts, $error );

				return true;
			}
		};
		$GLOBALS['sbr_test_mail_spy'] = static function () {
			throw new \RuntimeException('SMTP plugin crashed for buyer@example.com');
		};

		$sent = ( new InvitationSender($repository) )->send(array(
			'id'          => 9,
			'email'       => 'buyer@example.com',
			'email_hash'  => InvitationsRepository::hash_email('buyer@example.com'),
			'target_type' => 'product',
			'target_url'  => 'https://shop.example/product/mug/#reviews',
			'attempts'    => 1,
		));

		$this->assertFalse($sent);
		$this->assertCount(1, $repository->failures, 'the attempt is counted, so MAX_ATTEMPTS can end the retries');
		$this->assertSame(2, $repository->failures[0][1]);
		$this->assertStringNotContainsString('buyer@example.com', $repository->failures[0][2]);
	}

	/**
	 * Calls headers() directly with raw CR/LF, so the guard is tested on its own rather than
	 * through the settings sanitiser, which would already have removed them.
	 */
	public function test_no_header_value_can_start_a_new_header()
	{
		$headers = $this->call_private(
			new InvitationSender(),
			'headers',
			array(
				'from_name'  => "Shop\r\nBcc: victim@example.com",
				'from_email' => "shop@example.com\r\nBcc: victim2@example.com",
				'reply_to'   => "help@example.com\nBcc: victim3@example.com",
			),
			'https://shop.example/optout'
		);

		foreach ($headers as $header) {
			$this->assertStringNotContainsString("\r", $header);
			$this->assertStringNotContainsString("\n", $header);
			$this->assertStringStartsNotWith('Bcc:', $header);
		}
	}

	public function test_the_admin_test_email_offers_no_one_click_unsubscribe()
	{
		$sender = new InvitationSender();
		$test   = $sender->compose(array( 'id' => 0, 'email_hash' => '', 'target_url' => 'https://shop.example/' ), array());
		$real   = $sender->compose(array( 'id' => 1, 'email_hash' => InvitationsRepository::hash_email('b@example.com'), 'target_url' => 'https://shop.example/' ), array());

		$this->assertStringNotContainsString('List-Unsubscribe', implode("\n", $test['headers']), 'no header a mailbox could act on for the admin');
		$this->assertStringContainsString('List-Unsubscribe-Post: List-Unsubscribe=One-Click', implode("\n", $real['headers']));
	}

	public function test_a_blank_field_sends_the_default_copy_the_screen_shows_in_it()
	{
		$sender  = new InvitationSender(new InvitationsRepository());
		$message = $sender->compose(array( 'id' => 0, 'email_hash' => '', 'target_url' => 'https://shop.example/', 'customer_name' => 'Ana' ), array());
		$copy    = InvitationSender::default_copy(wp_specialchars_decode(get_bloginfo('name'), ENT_QUOTES));

		$this->assertSame($copy['subject'], $message['subject']);
		$this->assertStringContainsString($copy['button_label'], $message['html']);
		$this->assertStringContainsString(str_replace('{name}', 'Ana', $copy['heading']), $message['html']);
	}

	public function test_an_order_with_several_items_is_named_by_its_first_and_how_many_more()
	{
		$message = ( new InvitationSender(new InvitationsRepository()) )->compose(
			array( 'id' => 0, 'email_hash' => '', 'target_url' => 'https://shop.example/', 'item_name' => 'Ethiopia Guji', 'items' => '[{"id":1,"name":"Ethiopia Guji"},{"id":2,"name":"Grinder"},{"id":3,"name":"Mug"}]' ),
			array()
		);

		$this->assertSame('How was your Ethiopia Guji and 2 more?', $message['subject']);
		$this->assertStringContainsString('Ethiopia Guji and 2 more', $message['html']);
	}

	public function test_stars_pick_a_rating_only_on_the_form_and_only_the_form_names_several_items()
	{
		$items   = '[{"id":1,"name":"Guji"},{"id":2,"name":"Grinder"}]';
		$sender  = new InvitationSender(new InvitationsRepository());
		$form    = $sender->compose(array( 'id' => 0, 'email_hash' => '', 'target_type' => 'form', 'target_url' => 'https://shop.example/r', 'item_name' => 'Guji', 'items' => $items ), array());
		$product = $sender->compose(array( 'id' => 0, 'email_hash' => '', 'target_type' => 'product', 'target_url' => 'https://shop.example/p#reviews', 'item_name' => 'Guji', 'items' => $items ), array());

		$this->assertStringContainsString('https://shop.example/r#rating=5', $form['html']);
		$this->assertStringContainsString('and 1 more', $form['subject']);
		$this->assertStringNotContainsString('#rating=', $product['html'], 'a product page keeps its own #reviews anchor');
		$this->assertStringNotContainsString('more', $product['subject']);
	}

	public function test_several_items_without_a_name_never_reads_how_was_your_nothing()
	{
		$message = ( new InvitationSender(new InvitationsRepository()) )->compose(array( 'id' => 0, 'email_hash' => '', 'target_url' => 'https://shop.example/', 'item_name' => '', 'items' => '[{"id":1,"name":""},{"id":2,"name":"B"}]' ), array());

		$this->assertStringNotContainsString('your ?', $message['subject']);
	}

	public function test_activitys_subject_is_the_one_the_send_uses()
	{
		$sender = new InvitationSender(new InvitationsRepository());
		$site   = wp_specialchars_decode(get_bloginfo('name'), ENT_QUOTES);
		$items  = '[{"id":1,"name":"Guji"},{"id":2,"name":"Grinder"},{"id":3,"name":"Mug"}]';
		$cases  = array(
			array( array( 'target_type' => 'form', 'item_name' => 'Guji', 'items' => $items ), array() ),
			array( array( 'target_type' => 'product', 'item_name' => 'Guji', 'items' => $items ), array() ),
			array( array( 'target_type' => 'form', 'item_name' => '', 'items' => '' ), array() ),
			array( array( 'target_type' => 'form', 'item_name' => 'Guji', 'items' => $items ), array( 'subject' => 'Rate us' ) ),
		);

		foreach ($cases as $i => list( $row, $overrides )) {
			$row += array( 'id' => 0, 'email_hash' => '', 'target_url' => 'https://shop.example/' );
			$this->assertSame(
				$sender->compose($row, $overrides)['subject'],
				InvitationSender::subject_for($row, InvitationSettings::sanitize(array_merge(InvitationSettings::all(), $overrides)), $site),
				"case $i"
			);
		}
		$this->assertSame('How was your Guji and 2 more?', InvitationSender::subject_for($cases[0][0], InvitationSettings::all(), $site));
	}

	public function test_the_email_greets_the_buyer_by_first_name_like_the_thank_you_page()
	{
		$sender = new InvitationSender(new InvitationsRepository());
		$row    = array( 'id' => 0, 'email_hash' => '', 'target_url' => 'https://shop.example/', 'customer_name' => '  Sofia Alvarez ' );

		$this->assertStringContainsString('Thanks, Sofia!', $sender->compose($row, array())['text']);
		$this->assertStringNotContainsString('Alvarez', $sender->compose($row, array())['html']);
		$this->assertStringContainsString('Hi Sofia, how was it?', $sender->compose($row, array( 'heading' => 'Hi {name}, how was it?' ))['text']);
		$this->assertStringContainsString('Thanks for your order!', $sender->compose(array( 'customer_name' => '' ) + $row, array())['text']);
	}

	public function test_a_custom_heading_without_a_buyer_name_never_reads_hi_space_bang()
	{
		$sender = new InvitationSender(new InvitationsRepository());
		$row    = array( 'id' => 0, 'email_hash' => '', 'target_url' => 'https://shop.example/', 'customer_name' => '' );
		$cases  = array(
			'Hi {name}!'                      => 'Hi!',
			'Thanks for your order, {name}!'  => 'Thanks for your order!',
			'{name}, thanks for ordering'     => 'Thanks for ordering',
			'{name}!'                         => 'Thanks for your order!',
			'rate your order'                 => 'rate your order',
		);

		foreach ($cases as $heading => $want) {
			$this->assertStringContainsString($want, $sender->compose($row, array( 'heading' => $heading ))['text'], $heading);
			$this->assertStringNotContainsString('{name}', $sender->compose($row, array( 'heading' => $heading ))['html'], $heading);
		}
		$this->assertStringContainsString('Hi Ana!', $sender->compose(array( 'customer_name' => 'Ana Lee' ) + $row, array( 'heading' => 'Hi {name}!' ))['text']);
	}

	public function test_the_email_is_built_for_outlook_too_and_titled_by_its_subject()
	{
		$message = ( new InvitationSender(new InvitationsRepository()) )->compose(array( 'id' => 0, 'email_hash' => '', 'target_url' => 'https://shop.example/r', 'customer_name' => 'Sofia' ), array( 'subject' => 'Rate us, {name}' ));
		$html    = $message['html'];

		$this->assertStringContainsString('<title>Rate us, Sofia</title>', $html);
		$this->assertStringContainsString('<!--[if mso]><table role="presentation" width="600"', $html, 'Outlook ignores max-width');
		$this->assertStringContainsString('<!--[if mso]></td></tr></table><![endif]-->', $html, 'and the fixed table closes');
		$this->assertMatchesRegularExpression('/<v:roundrect[^>]+href="https:\/\/shop\.example\/r"/', $html, 'a VML button for Outlook');
		$this->assertStringContainsString('<!--[if !mso]><!--><a href="https://shop.example/r"', $html, 'and the link for every other client');
	}

	public function test_the_text_part_carries_the_order_date_and_why_the_mail_came()
	{
		$text = ( new InvitationSender(new InvitationsRepository()) )->compose(array( 'id' => 0, 'email_hash' => '', 'target_url' => 'https://shop.example/', 'item_name' => 'Guji', 'created_at' => '2026-10-14 10:00:00' ), array())['text'];
		$site = wp_specialchars_decode(get_bloginfo('name'), ENT_QUOTES);

		$this->assertMatchesRegularExpression('/Guji\nOrdered /', $text);
		$this->assertStringContainsString('You’re getting this because you ordered from ' . $site . '.', $text);
	}

	public function test_a_custom_subject_fills_in_name_like_the_heading_and_never_sends_the_placeholder()
	{
		$sender = new InvitationSender(new InvitationsRepository());
		$row    = array( 'id' => 0, 'email_hash' => '', 'target_url' => 'https://shop.example/', 'customer_name' => 'Sofia Alvarez' );
		$site   = wp_specialchars_decode(get_bloginfo('name'), ENT_QUOTES);

		$this->assertSame('Quick question, Sofia', $sender->compose($row, array( 'subject' => 'Quick question, {name}' ))['subject']);
		$this->assertSame('Quick question', $sender->compose(array( 'customer_name' => '' ) + $row, array( 'subject' => 'Quick question, {name}' ))['subject'], 'no name: the placeholder goes with its comma');
		$this->assertSame(
			InvitationSender::default_copy($site)['subject'],
			$sender->compose(array( 'customer_name' => '' ) + $row, array( 'subject' => '{name}' ))['subject'],
			'nothing left: the default subject, never an empty one'
		);
		$this->assertSame('Quick question, Sofia', InvitationSender::subject_for($row, array( 'subject' => 'Quick question, {name}' ), $site), 'Activity\'s drawer shows the same line');
		$this->assertDoesNotMatchRegularExpression('/[\r\n]/', InvitationSender::subject_for(array( 'customer_name' => "Sofia\r\nBcc: x@evil.test" ) + $row, array( 'subject' => 'Hi {name}' ), $site), 'a CR or LF in the order\'s name never reaches the header');
	}
}
