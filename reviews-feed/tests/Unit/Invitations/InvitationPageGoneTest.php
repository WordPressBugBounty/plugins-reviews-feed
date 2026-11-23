<?php

namespace SmashBalloon\Reviews\Tests\Unit\Invitations;

require_once __DIR__ . '/InvitationsDbTestCase.php';

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use SmashBalloon\Reviews\Pro\Integrations\Invitations\InvitationSender;
use SmashBalloon\Reviews\Pro\Integrations\Invitations\InvitationsRepository;
use SmashBalloon\Reviews\Pro\Integrations\Invitations\InviteTarget;

/**
 * SBR-157 QA: a product deleted, unpublished or closed to reviews during the delay must not get an
 * email whose link lands on a 404 or a page with no review form.
 */
class InvitationPageGoneTest extends InvitationsDbTestCase
{
	/**
	 * @return InvitationsRepository&object{statuses: array<int, array{0: string, 1: string}>}
	 */
	private function repository()
	{
		return new class extends InvitationsRepository {
			/** @var array<int, array{0: string, 1: string}> */
			public $statuses = array();

			public function claim($id)
			{
				return true;
			}

			public function has_opted_out($email_hash)
			{
				return false;
			}

			public function set_status($id, $status, $reason = '')
			{
				$this->statuses[] = array( $status, $reason );

				return true;
			}
		};
	}

	/**
	 * @param InvitationsRepository $repository
	 *
	 * @return array{sent: bool, mailed: int}
	 */
	private function send_for_product_77($repository, $type = 'product')
	{
		$mailed                       = 0;
		$GLOBALS['sbr_test_mail_spy'] = static function () use (&$mailed) {
			$mailed++;

			return true;
		};

		$sent = ( new InvitationSender($repository) )->send(array(
			'id'          => 3,
			'order_ref'   => $type === 'product' ? 'woo:12' : 'edd:12',
			'email'       => 'buyer@example.com',
			'email_hash'  => InvitationsRepository::hash_email('buyer@example.com'),
			'target_type' => $type,
			'product_id'  => 77,
			'target_url'  => 'https://shop.example/product/mug/#reviews',
			'item_name'   => 'Mug',
		));

		return array( 'sent' => $sent, 'mailed' => $mailed );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	public function test_a_product_deleted_during_the_delay_is_not_mailed_and_says_why()
	{
		require_once __DIR__ . '/fixtures/store-pages.php';
		$GLOBALS['sbr_test_woo_status'] = 'completed';
		$GLOBALS['sbr_test_post_status'] = array(); // Force-deleted: get_post_status() answers false.
		$repository                      = $this->repository();

		$result = $this->send_for_product_77($repository);

		$this->assertFalse($result['sent']);
		$this->assertSame(0, $result['mailed']);
		$this->assertSame(array( array( InvitationsRepository::STATUS_SUPPRESSED, InviteTarget::REASON_PRODUCT_GONE ) ), $repository->statuses);
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	public function test_a_product_whose_reviews_closed_during_the_delay_is_not_mailed()
	{
		require_once __DIR__ . '/fixtures/store-pages.php';
		$GLOBALS['sbr_test_woo_status'] = 'completed';
		$GLOBALS['sbr_test_post_status']   = array( 77 => 'publish' );
		$GLOBALS['sbr_test_comments_open'] = array( 77 => false );
		$repository                        = $this->repository();

		$result = $this->send_for_product_77($repository);

		$this->assertSame(0, $result['mailed']);
		$this->assertSame(array( array( InvitationsRepository::STATUS_SUPPRESSED, InviteTarget::REASON_REVIEWS_CLOSED ) ), $repository->statuses);
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	public function test_a_product_still_open_for_reviews_is_mailed_with_its_stored_link()
	{
		require_once __DIR__ . '/fixtures/store-pages.php';
		$GLOBALS['sbr_test_woo_status'] = 'completed';
		$GLOBALS['sbr_test_post_status']   = array( 77 => 'publish' );
		$GLOBALS['sbr_test_comments_open'] = array( 77 => true );
		$repository                        = $this->repository();

		$result = $this->send_for_product_77($repository);

		$this->assertTrue($result['sent']);
		$this->assertSame(1, $result['mailed']);
		$this->assertSame(array( array( InvitationsRepository::STATUS_SENT, '' ) ), $repository->statuses);
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	public function test_an_edd_download_unpublished_during_the_delay_is_not_mailed()
	{
		require_once __DIR__ . '/fixtures/store-pages.php';
		$GLOBALS['sbr_test_edd_status']  = 'complete';
		$GLOBALS['sbr_test_post_status'] = array( 77 => 'draft' );
		$repository                      = $this->repository();

		$result = $this->send_for_product_77($repository, 'platform');

		$this->assertSame(0, $result['mailed']);
		$this->assertSame(array( array( InvitationsRepository::STATUS_SUPPRESSED, InviteTarget::REASON_PRODUCT_GONE ) ), $repository->statuses);
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	public function test_an_edd_download_whose_reviews_closed_during_the_delay_is_not_mailed()
	{
		require_once __DIR__ . '/fixtures/store-pages.php';
		$GLOBALS['sbr_test_edd_status']  = 'complete';
		$GLOBALS['sbr_test_post_status'] = array( 77 => 'publish' );
		$GLOBALS['wp_postmeta_mock']     = array( 77 => array( 'edd_reviews_status' => 'closed' ) );
		$repository                      = $this->repository();

		$result = $this->send_for_product_77($repository, 'platform');

		$this->assertSame(0, $result['mailed']);
		$this->assertSame(array( array( InvitationsRepository::STATUS_SUPPRESSED, InviteTarget::REASON_REVIEWS_CLOSED ) ), $repository->statuses);
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	public function test_an_edd_download_still_open_is_mailed()
	{
		require_once __DIR__ . '/fixtures/store-pages.php';
		$GLOBALS['sbr_test_edd_status']  = 'complete';
		$GLOBALS['sbr_test_post_status'] = array( 77 => 'publish' );
		$GLOBALS['wp_postmeta_mock']     = array();
		$repository                      = $this->repository();

		$result = $this->send_for_product_77($repository, 'platform');

		$this->assertSame(1, $result['mailed']);
		$this->assertSame(array( array( InvitationsRepository::STATUS_SENT, '' ) ), $repository->statuses);
	}

	public function test_without_woocommerce_loaded_the_stored_link_is_trusted_as_before()
	{
		$this->assertFalse(function_exists('wc_get_order'), 'this process has no WooCommerce');
		$this->assertFalse(function_exists('edd_get_payment_user_email'), 'nor EDD');
		$repository = $this->repository();

		$result = $this->send_for_product_77($repository);

		$this->assertSame(1, $result['mailed']);
	}

	public function test_a_name_longer_than_the_column_is_cut_to_fit_instead_of_losing_the_invitation()
	{
		$long = str_repeat('Ăăâ ', 100); // 400 characters, multibyte.

		( new InvitationsRepository() )->schedule(array( 'order_ref' => 'woo:44', 'email' => 'a@example.com', 'item_name' => $long, 'customer_name' => $long ));

		$row = $this->db()->inserts[0][1];
		$this->assertSame(255, mb_strlen($row['item_name']));
		$this->assertSame(255, mb_strlen($row['customer_name']));
		$this->assertSame(mb_substr($long, 0, 255), $row['item_name'], 'cut on characters, never inside one');
	}
}
