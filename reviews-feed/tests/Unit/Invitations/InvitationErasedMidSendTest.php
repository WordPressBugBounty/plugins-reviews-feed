<?php

namespace SmashBalloon\Reviews\Tests\Unit\Invitations;

require_once __DIR__ . '/InvitationsDbTestCase.php';

use SmashBalloon\Reviews\Pro\Integrations\Invitations\InvitationSender;
use SmashBalloon\Reviews\Pro\Integrations\Invitations\InvitationsRepository;

/**
 * SBR-157: the privacy eraser cancels only `scheduled` rows, so an erasure landing after claim() must stop
 * the mail and leave no working link on the anonymised row.
 */
class InvitationErasedMidSendTest extends InvitationsDbTestCase
{
	/**
	 * @param array<string, mixed>|null $row What find() answers once the row is claimed.
	 *
	 * @return InvitationsRepository&object{writes: array<int, array{0: string, 1: string}>}
	 */
	private function repository_reading($row)
	{
		return new class ($row) extends InvitationsRepository {
			/** @var array<int, array{0: string, 1: string}> */
			public $writes = array();

			/** @var array<string, mixed>|null */
			private $row;

			/**
			 * @param array<string, mixed>|null $row
			 */
			public function __construct($row)
			{
				$this->row = $row;
			}

			public function claim($id)
			{
				return true;
			}

			public function has_opted_out($email_hash)
			{
				return false;
			}

			public function other_invite_since($email_hash, $since, $id)
			{
				return '';
			}

			public function find($id)
			{
				return $this->row;
			}

			public function set_status($id, $status, $reason = '')
			{
				$this->writes[] = array( $status, $reason );

				return true;
			}

			public function record_failure($id, $attempts, $error)
			{
				return true;
			}
		};
	}

	/**
	 * @return array<string, mixed>
	 */
	private function invitation()
	{
		return array(
			'id'          => 9,
			'platform'    => 'edd',
			'email'       => 'buyer@example.com',
			'email_hash'  => 'h',
			'order_ref'   => '',
			'target_type' => 'source:1',
			'target_url'  => 'https://example.test/write-a-review',
		);
	}

	/**
	 * @param int $mailed
	 *
	 * @return void
	 */
	private function spy_mail(&$mailed)
	{
		$GLOBALS['sbr_test_mail_spy'] = static function () use (&$mailed) {
			$mailed++;

			return true;
		};
	}

	protected function tearDown(): void
	{
		unset($GLOBALS['sbr_test_mail_spy']);
		parent::tearDown();
	}

	public function test_a_row_erased_after_claim_is_cancelled_unmailed_and_its_token_cleared()
	{
		$mailed = 0;
		$this->spy_mail($mailed);
		$repository = $this->repository_reading(array( 'id' => 9, 'email_hash' => InvitationsRepository::ERASED_HASH ));

		$sent = ( new InvitationSender($repository) )->send($this->invitation());

		$this->assertFalse($sent);
		$this->assertSame(0, $mailed, 'the erased buyer is not mailed');
		$this->assertSame(array( array( InvitationsRepository::STATUS_CANCELLED, '' ) ), $repository->writes);
		$this->assertContains(
			array( 'form_token_hash' => '' ),
			array_column($this->db()->updates, 'data'),
			'a token stored for this send is wiped, as the eraser wipes it'
		);
	}

	public function test_a_row_still_holding_its_address_is_mailed_as_before()
	{
		$mailed = 0;
		$this->spy_mail($mailed);
		$repository = $this->repository_reading(array( 'id' => 9, 'email_hash' => 'h' ));

		$this->assertTrue(( new InvitationSender($repository) )->send($this->invitation()));
		$this->assertSame(1, $mailed);
		$this->assertSame(array( array( InvitationsRepository::STATUS_SENT, '' ) ), $repository->writes);
	}

	public function test_backwards_compatible_a_repository_that_finds_no_row_still_sends()
	{
		$mailed = 0;
		$this->spy_mail($mailed);

		$this->assertTrue(( new InvitationSender($this->repository_reading(null)) )->send($this->invitation()));
		$this->assertSame(1, $mailed);
	}
}
