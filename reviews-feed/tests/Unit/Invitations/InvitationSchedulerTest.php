<?php

namespace SmashBalloon\Reviews\Tests\Unit\Invitations;

require_once __DIR__ . '/InvitationsDbTestCase.php';

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use SmashBalloon\Reviews\Pro\Integrations\Invitations\InvitationScheduler;
use SmashBalloon\Reviews\Pro\Integrations\Invitations\InvitationsRepository;
use SmashBalloon\Reviews\Pro\Integrations\Invitations\InviteTarget;

/**
 * InvitationScheduler::schedule_for_purchase(): what row a completed order writes, and in
 * which order the gates apply (opt-out, then consent, then the destination). Runs as an
 * Elite site with invitations on, so each test needs its own process.
 */
class InvitationSchedulerTest extends InvitationsDbTestCase
{
	/**
	 * @param array<string, mixed> $settings
	 * @param bool                 $opted_out
	 *
	 * @return array{0: InvitationScheduler, 1: object}
	 */
	private function scheduler(array $settings, $opted_out = false)
	{
		require_once __DIR__ . '/fixtures/elite.php';
		sbr_test_set_tier(3);
		$GLOBALS['wp_options_mock']['sbr_invitations_settings'] = array_merge(array( 'enabled' => true, 'delay_days' => 2 ), $settings);

		$repository = new class ($opted_out) extends InvitationsRepository {
			/** @var bool */
			private $opted;

			/** @var array<int, array<string, mixed>> */
			public $rows = array();

			/** @var int */
			public $optout_checks = 0;

			/**
			 * @param bool $opted
			 */
			public function __construct($opted)
			{
				$this->opted = $opted;
			}

			public function has_opted_out($email_hash)
			{
				$this->optout_checks++;

				return $this->opted;
			}

			public function schedule(array $data)
			{
				$this->rows[] = $data;

				return count($this->rows);
			}
		};

		return array( new InvitationScheduler($repository), $repository );
	}

	/**
	 * @param array<string, mixed> $extra
	 *
	 * @return array<string, mixed>
	 */
	private function purchase(array $extra = array())
	{
		return array_merge(
			array(
				'platform'      => 'woo',
				'order_ref'     => 'woo:9',
				'email'         => 'buyer@example.com',
				'customer_name' => 'Ana',
				'user_id'       => 0,
				'items'         => array( array( 'id' => 11, 'name' => 'Mug' ) ),
				'consent'       => null,
			),
			$extra
		);
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	public function test_an_unsubscribed_address_is_recorded_as_opted_out_before_anything_else()
	{
		list( $scheduler, $repo ) = $this->scheduler(array( 'consent_required' => true ), true);

		$scheduler->schedule_for_purchase($this->purchase());

		$this->assertSame(InvitationsRepository::STATUS_OPTED_OUT, $repo->rows[0]['status']);
		$this->assertSame('opted_out', $repo->rows[0]['suppress_reason'], 'opt-out wins over the missing consent');
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	public function test_without_consent_the_invitation_is_suppressed_when_consent_is_required()
	{
		list( $scheduler, $repo ) = $this->scheduler(array( 'consent_required' => true ));

		$scheduler->schedule_for_purchase($this->purchase(array( 'consent' => false )));
		$scheduler->schedule_for_purchase($this->purchase(array( 'order_ref' => 'woo:10', 'consent' => null )));

		$this->assertSame(InviteTarget::REASON_NO_CONSENT, $repo->rows[0]['suppress_reason']);
		$this->assertSame(InviteTarget::REASON_NO_CONSENT, $repo->rows[1]['suppress_reason'], 'unknown consent is not consent');
		// Decided at checkout: dated today, not when it would have sent (delay_days 2 in scheduler()).
		$this->assertEqualsWithDelta(time(), strtotime($repo->rows[0]['scheduled_for'] . ' UTC'), 5);
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	public function test_a_refusal_on_the_destination_is_dated_today_and_a_real_one_keeps_the_delay()
	{
		list( $scheduler, $repo ) = $this->scheduler(array( 'woo_target' => 'form', 'form_collection_id' => 0 ));
		$scheduler->schedule_for_purchase($this->purchase());
		$this->assertEqualsWithDelta(time(), strtotime($repo->rows[0]['scheduled_for'] . ' UTC'), 5, 'refused for its destination: decided now');

		require_once __DIR__ . '/fixtures/store-pages.php';
		$GLOBALS['sbr_test_comments_open'] = array( 11 => true ); // The Mug takes reviews.
		list( $scheduler, $repo ) = $this->scheduler(array());
		$scheduler->schedule_for_purchase($this->purchase());
		$this->assertSame(InvitationsRepository::STATUS_SCHEDULED, $repo->rows[0]['status'] ?? '');
		$this->assertEqualsWithDelta(time() + 2 * DAY_IN_SECONDS, strtotime($repo->rows[0]['scheduled_for'] . ' UTC'), 5, 'a scheduled one still waits the delay');
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	public function test_the_form_target_without_a_collection_is_suppressed_not_sent_to_nowhere()
	{
		list( $scheduler, $repo ) = $this->scheduler(array( 'woo_target' => 'form', 'form_collection_id' => 0 ));

		$scheduler->schedule_for_purchase($this->purchase());

		$this->assertSame(InvitationsRepository::STATUS_SUPPRESSED, $repo->rows[0]['status']);
		$this->assertSame(InviteTarget::REASON_FORM_NOT_READY, $repo->rows[0]['suppress_reason']);
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	public function test_a_bad_address_writes_nothing()
	{
		list( $scheduler, $repo ) = $this->scheduler(array());

		$this->assertFalse($scheduler->schedule_for_purchase($this->purchase(array( 'email' => 'not-an-address' ))));
		$this->assertSame(array(), $repo->rows);
		$this->assertSame(0, $repo->optout_checks);
	}
	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	public function test_an_unticked_store_gets_no_invitation_and_the_other_store_still_does()
	{
		list( $scheduler, $repo ) = $this->scheduler(array( 'woo_enabled' => false ));

		$this->assertFalse($scheduler->schedule_for_purchase($this->purchase()));
		$this->assertSame(array(), $repo->rows);

		$scheduler->schedule_for_purchase($this->purchase(array( 'platform' => 'edd', 'order_ref' => 'edd:4' )));

		$this->assertCount(1, $repo->rows);
		$this->assertSame('edd', $repo->rows[0]['platform']);
	}

	public function test_every_product_of_the_order_is_kept_for_the_forms_item_switcher()
	{
		$json = InvitationScheduler::items_json(array( array( 'id' => 11, 'name' => 'Mug' ), array( 'id' => 0, 'name' => 'Shipping' ), array( 'id' => 12, 'name' => 'Beans' ) ));

		$this->assertSame(array( array( 'id' => 11, 'name' => 'Mug' ), array( 'id' => 12, 'name' => 'Beans' ) ), json_decode($json, true));
		$this->assertSame('', InvitationScheduler::items_json(array()));
	}

	public function test_two_variations_of_one_product_are_one_item()
	{
		$json = InvitationScheduler::items_json(array( array( 'id' => 7, 'name' => 'Shirt' ), array( 'id' => 7, 'name' => 'Shirt' ), array( 'id' => 8, 'name' => 'Socks' ) ));

		$this->assertSame(array( array( 'id' => 7, 'name' => 'Shirt' ), array( 'id' => 8, 'name' => 'Socks' ) ), json_decode($json, true));
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	public function test_a_guest_who_cant_review_the_product_goes_to_the_guests_listing()
	{
		list( $scheduler ) = $this->scheduler(array( 'woo_target' => 'product', 'woo_guest_target' => 'source:43' ));
		$GLOBALS['wp_options_mock']['woocommerce_review_rating_verification_required'] = 'yes';

		$decision = $scheduler->decide('woo', array( array( 'id' => 11, 'name' => 'Mug' ) ), 0);

		$this->assertSame('source', $decision['type']);
		$this->assertSame(43, $decision['source_id']);
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	public function test_a_guest_still_gets_the_form_by_default()
	{
		list( $scheduler ) = $this->scheduler(array( 'woo_target' => 'product' ));
		$GLOBALS['wp_options_mock']['woocommerce_review_rating_verification_required'] = 'yes';

		$this->assertSame('form', $scheduler->decide('woo', array( array( 'id' => 11, 'name' => 'Mug' ) ), 0)['type']);
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	public function test_with_product_reviews_off_every_woo_buyer_goes_to_the_form()
	{
		list( $scheduler ) = $this->scheduler(array( 'woo_target' => 'product' ));
		$GLOBALS['wp_options_mock']['woocommerce_enable_reviews'] = 'no';

		$this->assertSame('form', $scheduler->decide('woo', array( array( 'id' => 11, 'name' => 'Mug' ) ), 1)['type'], 'logged in');
		$this->assertSame('form', $scheduler->decide('woo', array( array( 'id' => 11, 'name' => 'Mug' ) ), 0)['type'], 'guest');

		$GLOBALS['wp_options_mock']['woocommerce_enable_reviews'] = 'yes';
		// No items: the product-page path, without reaching comments_open() (not in the test bootstrap).
		$this->assertSame('product', $scheduler->decide('woo', array(), 1)['type'], 'reviews on again: the product page');
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	public function test_with_product_reviews_off_saving_sets_up_the_form_collection()
	{
		require_once __DIR__ . '/fixtures/woo-only.php';
		$GLOBALS['wp_options_mock']['woocommerce_enable_reviews'] = 'no';

		$this->assertTrue(\SmashBalloon\Reviews\Pro\Integrations\Invitations\Admin\InvitationsAjax::uses_review_form(array( 'woo_target' => 'product', 'edd_enabled' => false )));

		$GLOBALS['wp_options_mock']['woocommerce_enable_reviews'] = 'yes';
		$this->assertFalse(\SmashBalloon\Reviews\Pro\Integrations\Invitations\Admin\InvitationsAjax::uses_review_form(array( 'woo_target' => 'product', 'edd_enabled' => false )));
	}
}
