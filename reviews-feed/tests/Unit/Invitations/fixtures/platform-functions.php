<?php

/**
 * WooCommerce and EDD functions for the trigger mapping tests. Loaded only inside a separate
 * test process (PurchaseTriggerTest): once defined they make every later test see both
 * platforms as active.
 */

class SbrTestWooOrder
{
	/** @var array<string, mixed> */
	private $data;

	/**
	 * @param array<string, mixed> $data
	 */
	public function __construct(array $data)
	{
		$this->data = $data;
	}

	/**
	 * @param string $key
	 * @param bool   $single
	 *
	 * @return mixed
	 */
	public function get_meta($key, $single = true)
	{
		return $this->data[ $key ] ?? '';
	}

	/**
	 * @param string       $name
	 * @param array<mixed> $args
	 *
	 * @return mixed
	 */
	public function __call($name, $args)
	{
		if ($name === 'get_items') {
			return array();
		}

		return $this->data[ substr($name, 4) ] ?? '';
	}
}

if (! function_exists('wc_get_order')) {
	/**
	 * @param int $id
	 *
	 * @return object|null
	 */
	function wc_get_order($id)
	{
		return $GLOBALS['sbr_test_woo_order'] ?? null;
	}
}

if (! function_exists('edd_get_payment_user_email')) {
	/**
	 * @param int $id
	 *
	 * @return string
	 */
	function edd_get_payment_user_email($id)
	{
		return $GLOBALS['sbr_test_edd']['email'] ?? '';
	}

	/**
	 * @param int $id
	 *
	 * @return int
	 */
	function edd_get_payment_user_id($id)
	{
		return $GLOBALS['sbr_test_edd']['user_id'] ?? 0;
	}

	/**
	 * @param int $id
	 *
	 * @return array<string, string>
	 */
	function edd_get_payment_meta_user_info($id)
	{
		return $GLOBALS['sbr_test_edd']['info'] ?? array();
	}

	/**
	 * @param int $id
	 *
	 * @return array<int, mixed>
	 */
	function edd_get_payment_meta_cart_details($id)
	{
		return array();
	}

	/**
	 * @param int    $id
	 * @param string $key
	 * @param bool   $single
	 *
	 * @return mixed
	 */
	function edd_get_order_meta($id, $key, $single = true)
	{
		// Per key: the consent answer under Platforms::CONSENT_META, any other key from 'meta'.
		if ($key === \SmashBalloon\Reviews\Pro\Integrations\Invitations\Platforms::CONSENT_META) {
			return $GLOBALS['sbr_test_edd']['consent'] ?? '';
		}

		return $GLOBALS['sbr_test_edd']['meta'][ $key ] ?? '';
	}
}
