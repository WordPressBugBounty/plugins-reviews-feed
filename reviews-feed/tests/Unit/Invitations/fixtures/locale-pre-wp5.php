<?php

/**
 * WordPress 4.7 to 4.9: switch_to_locale() exists, determine_locale() (5.0) does not.
 * Loaded only in a separate test process.
 */

if (! function_exists('get_locale')) {
	/**
	 * @return string
	 */
	function get_locale()
	{
		return 'en_US';
	}
}

if (! function_exists('switch_to_locale')) {
	/**
	 * @param string $locale
	 *
	 * @return bool
	 */
	function switch_to_locale($locale)
	{
		$GLOBALS['sbr_test_switched_to'][] = $locale;

		return true;
	}
}
