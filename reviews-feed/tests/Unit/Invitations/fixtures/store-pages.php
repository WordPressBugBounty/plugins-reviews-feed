<?php

/**
 * A WooCommerce / EDD store whose product and download pages a test controls: orders from
 * order-status.php, get_post_status() / comments_open() from $GLOBALS. Separate process only.
 */

require_once __DIR__ . '/order-status.php';

if (! function_exists('get_post_status')) {
	/**
	 * @param int $id
	 *
	 * @return string|false
	 */
	function get_post_status($id = 0)
	{
		$GLOBALS['sbr_test_post_status_calls'] = ( $GLOBALS['sbr_test_post_status_calls'] ?? 0 ) + 1;

		return $GLOBALS['sbr_test_post_status'][ (int) $id ] ?? false;
	}
}

if (! function_exists('comments_open')) {
	/**
	 * @param int $id
	 *
	 * @return bool
	 */
	function comments_open($id = 0)
	{
		return (bool) ( $GLOBALS['sbr_test_comments_open'][ (int) $id ] ?? false );
	}
}
