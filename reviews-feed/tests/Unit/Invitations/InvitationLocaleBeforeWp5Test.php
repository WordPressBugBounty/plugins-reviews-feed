<?php

namespace SmashBalloon\Reviews\Tests\Unit\Invitations;

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use SmashBalloon\Reviews\Pro\Integrations\Invitations\Admin\InvitationsAjax;
use SmashBalloon\Reviews\Pro\Integrations\Invitations\InvitationSender;

/**
 * SBR-157: readme.txt declares WordPress 4.1. On 4.7-4.9 switch_to_locale() exists and
 * determine_locale() does not, so the send must compare against get_locale() instead of fataling.
 */
class InvitationLocaleBeforeWp5Test extends TestCase
{
	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	public function test_switching_the_buyer_locale_works_without_determine_locale()
	{
		require_once __DIR__ . '/fixtures/locale-pre-wp5.php';
		$this->assertFalse(function_exists('determine_locale'), 'this process stands in for WordPress 4.7-4.9');

		$switch = new \ReflectionMethod(InvitationSender::class, 'switch_to');
		$switch->setAccessible(true);

		$this->assertTrue($switch->invoke(null, 'ro_RO'));
		$this->assertSame(array( 'ro_RO' ), $GLOBALS['sbr_test_switched_to']);
		$this->assertFalse($switch->invoke(null, 'en_US'), 'the site locale already applies');
		$this->assertSame(array( 'ro_RO' ), $GLOBALS['sbr_test_switched_to']);
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	public function test_in_admin_the_loaded_locale_is_the_users_as_core_did_before_5_0()
	{
		require_once __DIR__ . '/fixtures/locale-pre-wp5.php';
		$GLOBALS['wp_user_locale_mock'] = 'de_DE';

		$this->assertSame('en_US', InvitationSender::loaded_locale(), 'front end: the site locale');

		$GLOBALS['sbr_test_is_admin'] = true;
		$this->assertSame('de_DE', InvitationSender::loaded_locale(), 'admin: the user locale (WP 4.9 l10n.php:666)');

		// An admin-triggered send to an en_US buyer has to leave the admin's de_DE.
		$switch = new \ReflectionMethod(InvitationSender::class, 'switch_to');
		$switch->setAccessible(true);
		$this->assertTrue($switch->invoke(null, 'en_US'));
		$this->assertSame(array( 'en_US' ), $GLOBALS['sbr_test_switched_to']);
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	public function test_the_test_email_leaves_the_admins_locale_for_the_sites()
	{
		require_once __DIR__ . '/fixtures/locale-pre-wp5.php';
		$GLOBALS['wp_user_locale_mock'] = 'de_DE';
		$GLOBALS['sbr_test_is_admin']   = true;

		$switch = new \ReflectionMethod(InvitationsAjax::class, 'switch_to_site_locale');
		$switch->setAccessible(true);

		$this->assertTrue($switch->invoke(null));
		$this->assertSame(array( 'en_US' ), $GLOBALS['sbr_test_switched_to']);

		$GLOBALS['wp_user_locale_mock'] = 'en_US';
		$this->assertFalse($switch->invoke(null), 'an admin already in the site language stays');
	}
}
