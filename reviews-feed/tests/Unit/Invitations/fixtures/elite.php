<?php

/**
 * A licensed Pro site whose tier the test sets. SBR_PRO is a constant, so this loads only in a
 * separate test process; the licence goes through the plugin's real check_license_valid()
 * (sbr-functions.php), which reads sbr_settings.
 */

if (! defined('SBR_PRO')) {
	define('SBR_PRO', true);
}

/**
 * @param int  $tier  0-3, as sbr_statuses.license_tier.
 * @param bool $valid Whether the licence key is active.
 *
 * @return void
 */
function sbr_test_set_tier($tier, $valid = true)
{
	$GLOBALS['wp_options_mock']['sbr_statuses'] = array( 'license_tier' => (int) $tier );
	$GLOBALS['wp_options_mock']['sbr_settings'] = $valid
		? array( 'license_key' => 'test-key', 'license_status' => 'valid' )
		: array( 'license_key' => 'test-key', 'license_status' => 'invalid' );
}
