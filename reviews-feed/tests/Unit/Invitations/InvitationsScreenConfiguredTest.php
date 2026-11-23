<?php

namespace SmashBalloon\Reviews\Tests\Unit\Invitations;

require_once __DIR__ . '/InvitationsDbTestCase.php';

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use SmashBalloon\Reviews\Pro\Integrations\Invitations\Admin\InvitationsBuilder;
use SmashBalloon\Reviews\Pro\Integrations\Invitations\InvitationSettings;

/**
 * SBR-157 redesign: the Elite screen tells the "not set up" empty state apart from a
 * configured one (setup finished), through screen_data()['configured'].
 */
class InvitationsScreenConfiguredTest extends InvitationsDbTestCase
{
	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	public function test_the_unlocked_screen_reports_whether_settings_were_ever_saved()
	{
		require_once __DIR__ . '/fixtures/elite.php';
		require_once __DIR__ . '/fixtures/woo-only.php';
		sbr_test_set_tier(3);
		// Separate process: these WordPress functions exist only for this test.
		if (! function_exists('wp_get_current_user')) {
			eval('function wp_get_current_user() { return (object) array( "user_email" => "admin@example.com" ); }');
		}

		$data = ( new InvitationsBuilder() )->screen_data();
		$this->assertFalse($data['locked']);
		$this->assertFalse($data['configured']);
		$this->assertArrayHasKey('settings', $data, 'existing keys stay');

		InvitationSettings::update(array( 'setup_step' => InvitationSettings::SETUP_STEPS ));

		$this->assertTrue(( new InvitationsBuilder() )->screen_data()['configured']);

		// The fields show what the owner typed, not what sanitize_text_field() stored ("&lt;").
		$GLOBALS['wp_options_mock'][ InvitationSettings::OPTION ] = array( 'setup_step' => InvitationSettings::SETUP_STEPS, 'heading' => 'Hi &lt;3' );
		$this->assertSame('Hi <3', ( new InvitationsBuilder() )->screen_data()['settings']['heading']);
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	public function test_a_site_that_lost_elite_after_setup_keeps_its_history_on_the_locked_screen()
	{
		require_once __DIR__ . '/fixtures/elite.php';
		require_once __DIR__ . '/fixtures/woo-only.php';
		sbr_test_set_tier(2);
		if (! function_exists('wp_get_current_user')) {
			eval('function wp_get_current_user() { return (object) array( "user_email" => "admin@example.com" ); }');
		}

		$fresh = ( new InvitationsBuilder() )->screen_data();
		$this->assertTrue($fresh['locked']);
		$this->assertArrayNotHasKey('lapsed', $fresh, 'never set up: the plain upsell');

		$GLOBALS['wp_options_mock'][ InvitationSettings::OPTION ] = array( 'enabled' => true, 'setup_step' => InvitationSettings::SETUP_STEPS );
		$lapsed = ( new InvitationsBuilder() )->screen_data();

		$this->assertTrue($lapsed['locked']);
		$this->assertTrue($lapsed['lapsed']);
		$this->assertArrayHasKey('activityTab', $lapsed);
		$this->assertArrayHasKey('counts', $lapsed);

		// Its read-only Settings draw the saved values: without these the fields read blank and a "no listing" notice lies.
		foreach (array( 'sources', 'collections', 'formCollection', 'emailDefaults', 'adminEmail', 'siteName', 'defaults', 'targets' ) as $key) {
			$this->assertArrayHasKey($key, $lapsed, $key);
		}
	}
}
