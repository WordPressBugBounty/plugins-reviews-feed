<?php

namespace SmashBalloon\Reviews\Tests\Unit\Invitations;

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use SmashBalloon\Reviews\Pro\Integrations\Invitations\Consent;

/**
 * Checkout consent as stored by the classic and the block WooCommerce checkout.
 */
class InvitationConsentTest extends TestCase
{
	/**
	 * @param array<string, mixed> $meta
	 *
	 * @return object A WooCommerce order stand-in answering get_meta().
	 */
	private function woo_order(array $meta)
	{
		return new class ($meta) {
			/** @var array<string, mixed> */
			private $meta;

			/**
			 * @param array<string, mixed> $meta
			 */
			public function __construct(array $meta)
			{
				$this->meta = $meta;
			}

			/**
			 * @param string $key
			 * @param bool   $single
			 *
			 * @return mixed
			 */
			public function get_meta($key, $single = true)
			{
				return $this->meta[$key] ?? '';
			}
		};
	}

	public function test_woo_consent_reads_the_classic_field_then_the_block_field()
	{
		$block = '_wc_other/' . Consent::BLOCK_FIELD_ID;

		$this->assertTrue(Consent::from_woo_order($this->woo_order(array( '_sbr_review_consent' => 'yes' ))));
		$this->assertFalse(Consent::from_woo_order($this->woo_order(array( '_sbr_review_consent' => 'no' ))));
		$this->assertTrue(Consent::from_woo_order($this->woo_order(array( $block => '1' ))), 'block checkout: only its own field is written');
		$this->assertFalse(Consent::from_woo_order($this->woo_order(array( $block => '0' ))));
		$this->assertNull(Consent::from_woo_order($this->woo_order(array())), 'no consent field at all is "unknown", not "no"');
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	public function test_the_block_checkout_shows_the_label_as_typed_without_woocommerces_optional_suffix()
	{
		require_once __DIR__ . '/fixtures/elite.php';
		sbr_test_set_tier(3);
		$GLOBALS['wp_options_mock']['sbr_invitations_settings'] = array( 'enabled' => true, 'consent_required' => true, 'consent_label' => 'Ask me for a review' );
		$GLOBALS['sbr_test_block_fields'] = array();
		eval('function woocommerce_register_additional_checkout_field($o) { $GLOBALS["sbr_test_block_fields"][] = $o; }');

		( new Consent() )->register_block_field();

		$this->assertCount(1, $GLOBALS['sbr_test_block_fields']);
		$this->assertSame('Ask me for a review', $GLOBALS['sbr_test_block_fields'][0]['label']);
		$this->assertSame('Ask me for a review', $GLOBALS['sbr_test_block_fields'][0]['optionalLabel'], 'else WooCommerce shows "Ask me for a review (optional)"');
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	public function test_the_checkout_label_shows_a_less_than_as_typed_not_as_an_entity()
	{
		require_once __DIR__ . '/fixtures/elite.php';
		sbr_test_set_tier(3);
		// What sanitize_text_field() stored for "Yes, ask me <3".
		$GLOBALS['wp_options_mock']['sbr_invitations_settings'] = array( 'enabled' => true, 'consent_required' => true, 'consent_label' => 'Yes, ask me &lt;3 &amp; thanks' );
		$GLOBALS['sbr_test_block_fields'] = array();
		eval('function woocommerce_register_additional_checkout_field($o) { $GLOBALS["sbr_test_block_fields"][] = $o; }');

		( new Consent() )->register_block_field();

		$this->assertSame('Yes, ask me <3 & thanks', $GLOBALS['sbr_test_block_fields'][0]['label']);
	}
}
