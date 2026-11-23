<?php

/**
 * WooCommerce and EDD orders whose status a test sets: $GLOBALS['sbr_test_woo_status'] (null = no
 * such order) and $GLOBALS['sbr_test_edd_status'] (false = no such payment). Separate process only.
 */

class SbrTestStatusOrder
{
	/**
	 * @return string
	 */
	public function get_status()
	{
		return (string) $GLOBALS['sbr_test_woo_status'];
	}

	/**
	 * @return string
	 */
	public function get_billing_first_name()
	{
		return (string) ( $GLOBALS['sbr_test_woo_first_name'] ?? '' );
	}
}

if (! function_exists('wc_get_order')) {
	/**
	 * @param int $id
	 *
	 * @return SbrTestStatusOrder|false
	 */
	function wc_get_order($id)
	{
		return isset($GLOBALS['sbr_test_woo_status']) ? new SbrTestStatusOrder() : false;
	}
}

if (! function_exists('edd_get_payment_status')) {
	/**
	 * @param int $id
	 *
	 * @return string|false
	 */
	function edd_get_payment_status($id)
	{
		return $GLOBALS['sbr_test_edd_status'] ?? false;
	}
}

if (! function_exists('edd_get_payment_user_email')) {
	/**
	 * Makes Platforms::edd_active() true.
	 *
	 * @return string
	 */
	function edd_get_payment_user_email($id)
	{
		return 'buyer@example.com';
	}
}
