<?php

/**
 * WooCommerce 10.8's own review request, on: the beta feature (FeaturesUtil) and its email.
 * Platforms::woo_native_request_active() reads both. Separate process only.
 */

namespace Automattic\WooCommerce\Utilities;

if (! class_exists(FeaturesUtil::class)) {
	class FeaturesUtil
	{
		/**
		 * @param string $feature
		 *
		 * @return bool
		 */
		public static function feature_is_enabled($feature)
		{
			return $feature === 'customer_review_request';
		}
	}
}

$GLOBALS['wp_options_mock']['woocommerce_customer_review_request_settings'] = array( 'enabled' => 'yes' );
