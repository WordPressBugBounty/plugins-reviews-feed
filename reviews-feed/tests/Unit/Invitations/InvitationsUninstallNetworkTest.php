<?php

namespace SmashBalloon\Reviews\Tests\Unit\Invitations;

require_once __DIR__ . '/InvitationsDbTestCase.php';

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;

/**
 * SBR-157: on a network, uninstall.php also removes the other sites' invitation tables and options,
 * each site honouring its own "preserve settings".
 */
class InvitationsUninstallNetworkTest extends InvitationsDbTestCase
{
	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	public function test_every_other_site_loses_its_invitation_data_unless_it_preserves_settings()
	{
		global $wpdb;

		// Site 1 runs the uninstall and preserves its settings; site 2 doesn't; site 3 does.
		$GLOBALS['sbr_test_sites']          = array(
			1 => array( 'sbr_settings' => array( 'preserve_settings' => true ), 'sbr_invitations_settings' => array( 'enabled' => true ) ),
			2 => array( 'sbr_invitations_settings' => array( 'enabled' => true ), 'sbr_invitations_optout_key' => 'k2' ),
			3 => array( 'sbr_settings' => array( 'preserve_settings' => true ), 'sbr_invitations_settings' => array( 'enabled' => true ) ),
		);
		$GLOBALS['sbr_test_blog_stack']     = array();
		$GLOBALS['wp_current_blog_id_mock'] = 1;
		$GLOBALS['wp_options_mock']         = &$GLOBALS['sbr_test_sites'][1];

		if (! function_exists('is_multisite')) {
			eval('function is_multisite() { return true; }'); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- Test-only global stubs.
		}
		if (! function_exists('get_sites')) {
			eval('function get_sites($args = array()) { return array_keys($GLOBALS["sbr_test_sites"]); }'); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- Test-only global stubs.
		}
		if (! function_exists('switch_to_blog')) {
			// phpcs:ignore Squiz.PHP.Eval.Discouraged -- Test-only global stubs.
			eval('function switch_to_blog($id) { $GLOBALS["sbr_test_blog_stack"][] = $GLOBALS["wp_current_blog_id_mock"]; $GLOBALS["wp_current_blog_id_mock"] = $id; $GLOBALS["wp_options_mock"] = &$GLOBALS["sbr_test_sites"][$id]; $GLOBALS["wpdb"]->prefix = $id === 1 ? "wp_" : "wp_" . $id . "_"; return true; }');
		}
		if (! function_exists('restore_current_blog')) {
			// phpcs:ignore Squiz.PHP.Eval.Discouraged -- Test-only global stubs.
			eval('function restore_current_blog() { $id = array_pop($GLOBALS["sbr_test_blog_stack"]); $GLOBALS["wp_current_blog_id_mock"] = $id; $GLOBALS["wp_options_mock"] = &$GLOBALS["sbr_test_sites"][$id]; $GLOBALS["wpdb"]->prefix = $id === 1 ? "wp_" : "wp_" . $id . "_"; return true; }');
		}
		if (! defined('WP_UNINSTALL_PLUGIN')) {
			define('WP_UNINSTALL_PLUGIN', 'sb-reviews/sb-reviews.php');
		}

		include SBR_PLUGIN_DIR . 'uninstall.php';

		$queries = implode("\n", $wpdb->queries);
		$this->assertStringContainsString('DROP TABLE IF EXISTS wp_2_sbr_review_invitations', $queries);
		$this->assertStringContainsString('DROP TABLE IF EXISTS wp_2_sbr_review_invitation_optouts', $queries);
		$this->assertStringNotContainsString('wp_3_sbr_review_invitations', $queries, 'site 3 preserves its settings');
		$this->assertStringNotContainsString('DROP TABLE IF EXISTS wp_sbr_review_invitations', $queries, 'the current site preserves its settings');
		$this->assertArrayNotHasKey('sbr_invitations_settings', $GLOBALS['sbr_test_sites'][2]);
		$this->assertArrayNotHasKey('sbr_invitations_optout_key', $GLOBALS['sbr_test_sites'][2]);
		$this->assertArrayHasKey('sbr_invitations_settings', $GLOBALS['sbr_test_sites'][3]);
		$this->assertSame(1, $GLOBALS['wp_current_blog_id_mock'], 'back on the site that ran it');
		$this->assertSame('wp_', $wpdb->prefix);
	}
}
