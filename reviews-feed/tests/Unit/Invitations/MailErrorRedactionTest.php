<?php

namespace SmashBalloon\Reviews\Tests\Unit\Invitations;

use PHPUnit\Framework\TestCase;
use SmashBalloon\Reviews\Pro\Integrations\Invitations\InvitationsRepository;

/**
 * A stored send error never keeps the buyer's address: PHPMailer's SMTP errors quote it.
 */
class MailErrorRedactionTest extends TestCase
{
	public function test_addresses_in_a_mailer_error_are_redacted()
	{
		$error = 'SMTP Error: The following recipients failed: Buyer.Name+tag@Example.co.uk: 550 mailbox unavailable <buyer@example.com>';

		$clean = InvitationsRepository::redact($error);

		$this->assertStringNotContainsString('@', $clean);
		$this->assertStringContainsString('SMTP Error: The following recipients failed: [address]', $clean);
		$this->assertStringContainsString('550 mailbox unavailable <[address]>', $clean);
	}

	public function test_an_error_without_an_address_is_unchanged()
	{
		$this->assertSame('wp_mail_failed', InvitationsRepository::redact('wp_mail_failed'));
		$this->assertSame('Could not instantiate mail function.', InvitationsRepository::redact('Could not instantiate mail function.'));
	}
}
