<?php

namespace SmashBalloon\Reviews\Tests\Unit\Invitations;

require_once __DIR__ . '/InvitationsDbTestCase.php';

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use SmashBalloon\Reviews\Pro\Integrations\Invitations\Triggers\EddTrigger;
use SmashBalloon\Reviews\Pro\Integrations\Invitations\Triggers\PurchaseTrigger;
use SmashBalloon\Reviews\Pro\Integrations\Invitations\Triggers\WooCommerceTrigger;

/**
 * Purchase triggers: nothing thrown reaches the store's order completion, and each platform's
 * order maps to the purchase the scheduler expects.
 *
 * The mapping tests define WooCommerce/EDD functions, which would make every later test see the
 * platforms as active, so they run in a process of their own.
 */
class PurchaseTriggerTest extends InvitationsDbTestCase
{
	/**
	 * @param callable $should_run
	 * @param callable $purchase
	 *
	 * @return PurchaseTrigger
	 */
	private function trigger(callable $should_run, callable $purchase)
	{
		return new class ($should_run, $purchase) extends PurchaseTrigger {
			/** @var callable */
			private $run;

			/** @var callable */
			private $read;

			public function __construct(callable $run, callable $read)
			{
				$this->run  = $run;
				$this->read = $read;
			}

			protected function hook()
			{
				return 'test_order_completed';
			}

			protected function platform_is_active()
			{
				return true;
			}

			protected function should_run()
			{
				return (bool) call_user_func($this->run);
			}

			protected function purchase_from_order($order_id)
			{
				return call_user_func($this->read);
			}
		};
	}

	public function test_an_exception_while_scheduling_never_reaches_the_order_completion_hook()
	{
		$this->trigger(static function () {
			return true;
		}, static function () {
			throw new \RuntimeException('order read failed for buyer@example.com');
		})->on_purchase(42);

		$this->assertStringContainsString('Review invitation not scheduled', $this->log());
		$this->assertStringNotContainsString('buyer@example.com', $this->log());
	}

	public function test_an_exception_from_the_licence_or_platform_check_never_reaches_the_order_completion_hook()
	{
		$this->trigger(static function () {
			throw new \RuntimeException('a sbr_invitations_tier_allows filter failed');
		}, static function () {
			return null;
		})->on_purchase(42);

		$this->assertStringContainsString('Review invitation not scheduled', $this->log());
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	public function test_a_woocommerce_order_maps_to_its_purchase()
	{
		require_once __DIR__ . '/fixtures/platform-functions.php';
		$GLOBALS['sbr_test_woo_order'] = new \SbrTestWooOrder(
			array(
				'billing_email'       => 'buyer@example.com',
				'billing_first_name'  => '',
				'billing_last_name'   => '',
				'shipping_first_name' => 'Ana',
				'shipping_last_name'  => 'Pop',
				'customer_id'         => 7,
				'_sbr_review_consent' => 'yes',
			)
		);

		$purchase = $this->call_private(new WooCommerceTrigger(), 'purchase_from_order', 101);

		$this->assertSame('woo:101', $purchase['order_ref']);
		$this->assertSame('buyer@example.com', $purchase['email']);
		$this->assertSame('Ana Pop', $purchase['customer_name'], 'block checkout leaves billing empty: shipping name is used');
		$this->assertSame(7, $purchase['user_id']);
		$this->assertTrue($purchase['consent']);
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	public function test_a_woocommerce_order_without_an_email_is_not_a_purchase()
	{
		require_once __DIR__ . '/fixtures/platform-functions.php';
		$GLOBALS['sbr_test_woo_order'] = new \SbrTestWooOrder(array( 'billing_email' => '' ));

		$this->assertNull($this->call_private(new WooCommerceTrigger(), 'purchase_from_order', 102));
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	public function test_an_edd_payment_maps_to_its_purchase()
	{
		require_once __DIR__ . '/fixtures/platform-functions.php';
		$GLOBALS['sbr_test_edd'] = array(
			'email'   => 'buyer@example.com',
			'user_id' => 3,
			'info'    => array( 'first_name' => 'Dan', 'last_name' => 'Ilie' ),
			'consent' => 'no',
		);

		$purchase = $this->call_private(new EddTrigger(), 'purchase_from_order', 55);

		$this->assertSame('edd:55', $purchase['order_ref']);
		$this->assertSame('Dan Ilie', $purchase['customer_name']);
		$this->assertSame(3, $purchase['user_id']);
		$this->assertFalse($purchase['consent']);
		$this->assertFalse($purchase['renewal'], 'a first purchase');
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	public function test_an_edd_software_licensing_renewal_is_not_a_new_purchase()
	{
		require_once __DIR__ . '/fixtures/platform-functions.php';
		$GLOBALS['sbr_test_edd'] = array(
			'email' => 'buyer@example.com',
			'info'  => array( 'first_name' => 'Dan' ),
			'meta'  => array( '_edd_sl_is_renewal' => '1' ),
		);

		$this->assertTrue($this->call_private(new EddTrigger(), 'purchase_from_order', 57)['renewal']);
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	public function test_an_edd_payment_with_an_invalid_email_is_not_a_purchase()
	{
		require_once __DIR__ . '/fixtures/platform-functions.php';
		$GLOBALS['sbr_test_edd'] = array( 'email' => 'not-an-address' );

		$this->assertNull($this->call_private(new EddTrigger(), 'purchase_from_order', 56));
	}

	/**
	 * @param bool                      $run
	 * @param array<string, mixed>|null $purchase
	 * @param array<int, string>        $log
	 *
	 * @return PurchaseTrigger
	 */
	private function recording_trigger($run, $purchase, array &$log)
	{
		$trigger = $this->trigger(static function () use ($run, &$log) {
			$log[] = 'check';

			return $run;
		}, static function () use ($purchase, &$log) {
			$log[] = 'read';

			return $purchase;
		});
		$trigger->set_scheduler(new class ($log) extends \SmashBalloon\Reviews\Pro\Integrations\Invitations\InvitationScheduler {
			/** @var array<int, string> */
			private $l;

			/**
			 * @param array<int, string> $l
			 */
			public function __construct(array &$l)
			{
				$this->l = &$l;
			}

			public function schedule_for_purchase(array $purchase)
			{
				$this->l[] = 'schedule:' . $purchase['order_ref'];

				return 1;
			}
		});

		return $trigger;
	}

	public function test_a_disabled_feature_reads_no_order()
	{
		$log = array();
		$this->recording_trigger(false, array( 'order_ref' => 'woo:1' ), $log)->on_purchase(1);

		$this->assertSame(array( 'check' ), $log);
	}

	public function test_an_order_that_is_not_a_purchase_schedules_nothing()
	{
		$log = array();
		$this->recording_trigger(true, null, $log)->on_purchase(1);

		$this->assertSame(array( 'check', 'read' ), $log);
	}

	public function test_a_purchase_is_scheduled_once()
	{
		$log = array();
		$this->recording_trigger(true, array( 'order_ref' => 'woo:1' ), $log)->on_purchase(1);

		$this->assertSame(array( 'check', 'read', 'schedule:woo:1' ), $log);
	}
}
