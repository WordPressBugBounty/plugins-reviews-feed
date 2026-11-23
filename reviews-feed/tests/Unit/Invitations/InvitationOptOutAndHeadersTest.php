<?php

namespace SmashBalloon\Reviews\Tests\Unit\Invitations;

use PHPUnit\Framework\TestCase;
use SmashBalloon\Reviews\Pro\Integrations\Invitations\InvitationSender;
use SmashBalloon\Reviews\Pro\Integrations\Invitations\InvitationsRepository;
use SmashBalloon\Reviews\Pro\Integrations\Invitations\OptOut;

/**
 * The unsubscribe signature, and the headers every invitation carries.
 */
class InvitationOptOutAndHeadersTest extends TestCase
{
	/** @var mixed */
	private $options_before;

	/** @var mixed */
	private $bloginfo_before;

	protected function setUp(): void
	{
		global $wp_options_mock, $wp_bloginfo_mock;

		$this->options_before  = $wp_options_mock;
		$this->bloginfo_before = $wp_bloginfo_mock ?? null;
		$wp_options_mock      = array( 'sbr_invitations_optout_key' => str_repeat('a', 64) );
	}

	protected function tearDown(): void
	{
		global $wp_options_mock, $wp_bloginfo_mock;

		$wp_options_mock  = $this->options_before;
		$wp_bloginfo_mock = $this->bloginfo_before;
	}

	public function test_only_the_signature_for_this_hash_is_accepted()
	{
		$optout = new OptOut();
		$hash   = InvitationsRepository::hash_email('Buyer@Example.com');
		$other  = InvitationsRepository::hash_email('someone-else@example.com');

		$this->assertTrue($optout->is_valid($hash, OptOut::token($hash)));
		$this->assertFalse($optout->is_valid($hash, OptOut::token($other)), 'a signature for another address');
		$this->assertFalse($optout->is_valid($hash, ''), 'no signature');
		$this->assertFalse($optout->is_valid(strtoupper($hash), OptOut::token(strtoupper($hash))), 'not a stored hash shape');
		$this->assertFalse($optout->is_valid('', OptOut::token('')));
	}

	public function test_the_hash_ignores_case_and_surrounding_space()
	{
		$this->assertSame(InvitationsRepository::hash_email('buyer@example.com'), InvitationsRepository::hash_email('  Buyer@Example.COM '));
	}

	public function test_every_invitation_carries_one_click_unsubscribe_headers()
	{
		$hash    = InvitationsRepository::hash_email('buyer@example.com');
		$message = ( new InvitationSender() )->compose($this->invitation($hash), array());
		$headers = implode("\n", $message['headers']);

		$this->assertStringContainsString('List-Unsubscribe: <' . OptOut::url($hash) . '>', $headers);
		$this->assertStringContainsString('List-Unsubscribe-Post: List-Unsubscribe=One-Click', $headers);
		$this->assertStringContainsString('Content-Type: text/html; charset=utf-8', $headers);
	}

	public function test_the_sender_defaults_to_the_store_and_reply_to_only_when_set_and_neither_can_inject_headers()
	{
		$hash = InvitationsRepository::hash_email('buyer@example.com');

		// No sender fields: the store's name at wp_mail()'s own address (prototype p-setup-email), no Reply-To.
		$plain  = ( new InvitationSender() )->compose($this->invitation($hash), array());
		$joined = implode("\n", $plain['headers']);
		$this->assertStringContainsString('From: "' . get_bloginfo('name') . '" <' . InvitationSender::default_from_email() . '>', $joined);
		$this->assertStringNotContainsString('Reply-To:', $joined);

		$custom = ( new InvitationSender() )->compose(
			$this->invitation($hash),
			array(
				'from_name'  => "Shop\r\nBcc: victim@example.com",
				'from_email' => 'shop@example.com',
				'reply_to'   => 'help@example.com',
			)
		);

		foreach ($custom['headers'] as $header) {
			$this->assertStringNotContainsString("\n", $header);
			$this->assertStringNotContainsString("\r", $header);
		}

		$joined = implode("\n", $custom['headers']);
		$this->assertStringContainsString('<shop@example.com>', $joined);
		$this->assertStringContainsString('Reply-To: <help@example.com>', $joined);
	}

	public function test_a_quote_in_the_from_name_cannot_break_out_of_the_display_name()
	{
		$hash    = InvitationsRepository::hash_email('buyer@example.com');
		$message = ( new InvitationSender() )->compose(
			$this->invitation($hash),
			array(
				'from_name'  => 'Shop" <attacker@example.com>, "x',
				'from_email' => 'shop@example.com',
			)
		);

		$from = array_values(array_filter($message['headers'], static function ($header) {
			return strpos($header, 'From:') === 0;
		}));

		$this->assertCount(1, $from);
		$this->assertSame(2, substr_count($from[0], '"'), 'only the two quotes that wrap the display name');
		$this->assertStringEndsWith('<shop@example.com>', $from[0]);
	}

	public function test_a_saved_less_than_reaches_the_buyer_as_typed_not_as_an_entity()
	{
		$hash = InvitationsRepository::hash_email('buyer@example.com');
		// What sanitize_text_field() stores for "Bean <3 Coffee" (wp_pre_kses_less_than).
		$message = ( new InvitationSender() )->compose($this->invitation($hash), array( 'from_name' => 'Bean &lt;3 Coffee &amp; Co', 'subject' => 'We &lt;3 your order', 'from_email' => 'shop@example.com' ));

		$from = (string) current(array_filter($message['headers'], static function ($header) {
			return strpos($header, 'From:') === 0;
		}));
		$this->assertSame('From: "Bean 3 Coffee & Co" <shop@example.com>', $from, 'decoded, then the header-breaking "<" dropped');
		$this->assertSame('We <3 your order', $message['subject']);
	}

	public function test_the_text_part_and_the_settings_preview_read_the_same_decoded_values()
	{
		$hash    = InvitationsRepository::hash_email('buyer@example.com');
		$message = ( new InvitationSender() )->compose($this->invitation($hash), array( 'heading' => 'Hi &lt;3', 'intro' => 'A &lt; B &amp; C', 'button_label' => 'Go &gt;' ));

		$this->assertStringContainsString("Hi <3\n\nA < B & C", $message['text']);
		$this->assertStringContainsString('Go >: ', $message['text']);
		$this->assertStringContainsString('A &lt; B &amp; C', $message['html'], 'the HTML part escaped once, not twice');
		$this->assertStringNotContainsString('&amp;lt;', $message['html']);

		$this->assertSame('Bean 3 Coffee & Co', \SmashBalloon\Reviews\Pro\Integrations\Invitations\Admin\InvitationsAjax::preview_sender(array( 'from_name' => 'Bean &lt;3 Coffee &amp; Co' ))['name'], 'the preview shows what the From header sends');
	}

	public function test_an_angle_bracket_in_the_name_leaves_wp_mail_the_real_address()
	{
		$hash = InvitationsRepository::hash_email('buyer@example.com');

		foreach (array( array( 'from_name' => 'Bean <3 Coffee' ), array() ) as $settings) {
			// Put back by tearDown().
			$GLOBALS['wp_bloginfo_mock'] = array( 'name' => 'Bean <3 Coffee' );
			$message                     = ( new InvitationSender() )->compose($this->invitation($hash), $settings + array( 'from_email' => 'shop@example.com' ));

			$from = (string) current(array_filter($message['headers'], static function ($header) {
				return strpos($header, 'From:') === 0;
			}));
			// wp_mail(): the address is what follows the first "<" (pluggable.php's From parse).
			$content = trim(substr($from, strlen('From:')));
			$address = trim(str_replace('>', '', substr($content, (int) strpos($content, '<') + 1)));

			$this->assertSame('shop@example.com', $address, isset($settings['from_name']) ? 'typed name' : 'site name fallback');
			$this->assertSame(1, substr_count($from, '<'), 'only the bracket that opens the address');
		}
	}

	public function test_the_plain_text_part_has_the_link_and_the_unsubscribe()
	{
		$hash    = InvitationsRepository::hash_email('buyer@example.com');
		$message = ( new InvitationSender() )->compose($this->invitation($hash), array());

		$this->assertStringContainsString('https://shop.example/product/mug/#reviews', $message['text']);
		$this->assertStringContainsString(OptOut::url($hash), $message['text']);
		$this->assertStringContainsString('Thanks, Ana!', $message['text']);
	}

	public function test_the_heading_name_token_is_filled_in()
	{
		$hash    = InvitationsRepository::hash_email('buyer@example.com');
		$message = ( new InvitationSender() )->compose($this->invitation($hash), array( 'heading' => 'Hey {name}, how was it?' ));

		$this->assertStringContainsString('Hey Ana, how was it?', $message['html']);
		$this->assertStringNotContainsString('{name}', $message['html']);
	}

	public function test_unsubscribe_headers_are_dropped_when_mail_would_encode_them()
	{
		$mailer = $this->phpmailer();
		$mailer->isMail();
		$this->add_headers($mailer);

		( new InvitationSender() )->drop_mangled_unsubscribe_headers($mailer);

		$names = array_column($mailer->getCustomHeaders(), 0);
		$this->assertNotContains('List-Unsubscribe', $names);
		$this->assertNotContains('List-Unsubscribe-Post', $names);
		$this->assertContains('Auto-Submitted', $names, 'other headers survive');
	}

	public function test_unsubscribe_headers_are_kept_when_the_transport_sends_them_raw()
	{
		$mailer = $this->phpmailer();
		$mailer->isSMTP();
		$this->add_headers($mailer);

		( new InvitationSender() )->drop_mangled_unsubscribe_headers($mailer);

		$headers = array_column($mailer->getCustomHeaders(), 1, 0);
		$this->assertSame('<' . OptOut::url(str_repeat('a', 64)) . '>', $headers['List-Unsubscribe']);
		$this->assertSame('List-Unsubscribe=One-Click', $headers['List-Unsubscribe-Post']);
	}

	public function test_deliver_guards_headers_only_while_sending_even_when_mail_throws()
	{
		$sender   = new InvitationSender();
		$guard    = array( $sender, 'drop_mangled_unsubscribe_headers' );
		$hooked   = static function () use ($guard) {
			foreach ($GLOBALS['sbr_test_actions']['phpmailer_init'] ?? array() as $action) {
				if ($action['callback'] === $guard && $action['priority'] === PHP_INT_MAX) {
					return true;
				}
			}

			return false;
		};
		$message  = $sender->compose($this->invitation(InvitationsRepository::hash_email('buyer@example.com')), array());
		$during   = null;
		$previous = $GLOBALS['sbr_test_mail_spy'] ?? null;

		try {
			$GLOBALS['sbr_test_mail_spy'] = static function () use (&$during, $hooked) {
				$during = $hooked();

				return true;
			};
			$this->assertTrue($sender->deliver('buyer@example.com', $message)['sent']);
			$this->assertTrue($during, 'the header guard runs at PHP_INT_MAX during the send');
			$this->assertFalse($hooked(), 'and is removed after it');

			$GLOBALS['sbr_test_mail_spy'] = static function () {
				throw new \RuntimeException('phpmailer_init callback failed');
			};

			$result = $sender->deliver('buyer@example.com', $message);
			$this->assertFalse($result['sent'], 'a throwing mail plugin is a failed send, not an escaped exception');
			$this->assertSame('phpmailer_init callback failed', $result['error']);
			$this->assertFalse($hooked(), 'a throwing send still unhooks the guard');
		} finally {
			$GLOBALS['sbr_test_mail_spy'] = $previous;
		}
	}

	/**
	 * The real class: the behaviour under test is PHPMailer's own header encoding.
	 *
	 * @return \PHPMailer\PHPMailer\PHPMailer
	 */
	private function phpmailer()
	{
		$dir = dirname(__DIR__, 6) . '/wp-includes/PHPMailer/';

		if (! class_exists('\PHPMailer\PHPMailer\PHPMailer') && ! is_readable($dir . 'PHPMailer.php')) {
			$this->markTestSkipped('WordPress core PHPMailer is not available.');
		}

		if (! class_exists('\PHPMailer\PHPMailer\PHPMailer')) {
			require_once $dir . 'Exception.php';
			require_once $dir . 'PHPMailer.php';
		}

		return new \PHPMailer\PHPMailer\PHPMailer();
	}

	/**
	 * @param \PHPMailer\PHPMailer\PHPMailer $mailer
	 *
	 * @return void
	 */
	private function add_headers($mailer)
	{
		$mailer->addCustomHeader('List-Unsubscribe', '<' . OptOut::url(str_repeat('a', 64)) . '>');
		$mailer->addCustomHeader('List-Unsubscribe-Post', 'List-Unsubscribe=One-Click');
		$mailer->addCustomHeader('Auto-Submitted', 'auto-generated');
	}

	/**
	 * @param string $hash
	 *
	 * @return array<string, mixed>
	 */
	private function invitation($hash)
	{
		return array(
			'id'            => 1,
			'customer_name' => 'Ana',
			'item_name'     => 'Mug',
			'target_url'    => 'https://shop.example/product/mug/#reviews',
			'email_hash'    => $hash,
		);
	}
}
