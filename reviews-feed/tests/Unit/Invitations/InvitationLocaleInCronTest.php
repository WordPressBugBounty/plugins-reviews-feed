<?php

namespace SmashBalloon\Reviews\Tests\Unit\Invitations;

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use SmashBalloon\Reviews\Pro\Integrations\Invitations\InvitationSender;

/**
 * SBR-157: the sweep sends from WP-Cron, where WPML's wpml_active_languages filter can answer
 * nothing (SBR_WPML::get_active_google_languages()). The buyer's locale then comes from
 * SitePress itself, or the email went out in the site language while its link opened the form
 * in the buyer's.
 */
class InvitationLocaleInCronTest extends TestCase
{
	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	public function test_an_empty_wpml_filter_falls_back_to_sitepress_for_the_buyers_locale()
	{
		define('ICL_SITEPRESS_VERSION', '4.7.0');
		$GLOBALS['wp_filter_mock'] = array( 'wpml_active_languages' => array() );
		$GLOBALS['sitepress']      = new class {
			/**
			 * @return array<string, array<string, string>>
			 */
			public function get_active_languages()
			{
				return array( 'ro' => array( 'code' => 'ro', 'default_locale' => 'ro_RO' ) );
			}
		};

		$this->assertSame('ro_RO', InvitationSender::locale_for('ro'));
		$this->assertSame('', InvitationSender::locale_for('de'), 'a language the site does not have');
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	public function test_the_wpml_filter_still_wins_when_it_answers()
	{
		define('ICL_SITEPRESS_VERSION', '4.7.0');
		$GLOBALS['wp_filter_mock'] = array( 'wpml_active_languages' => array( 'ro' => array( 'default_locale' => 'ro_RO' ) ) );
		$GLOBALS['sitepress']      = new class {
			/**
			 * @return array<string, array<string, string>>
			 */
			public function get_active_languages()
			{
				return array( 'ro' => array( 'default_locale' => 'xx_XX' ) );
			}
		};

		$this->assertSame('ro_RO', InvitationSender::locale_for('ro'));
	}
}
