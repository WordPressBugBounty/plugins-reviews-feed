<?php

/**
 * WooCommerce active, EDD not: Platforms::woo_active() checks for wc_get_order().
 * Loaded only in a separate test process.
 */

if (! function_exists('wc_get_order')) {
	/**
	 * @param int $id
	 *
	 * @return null
	 */
	function wc_get_order($id)
	{
		return null;
	}
}
