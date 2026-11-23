<?php

namespace SmashBalloon\Reviews\Tests\Unit\Invitations;

require_once __DIR__ . '/InvitationsDbTestCase.php';

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use SmashBalloon\Reviews\Pro\Integrations\Invitations\InvitationSender;
use SmashBalloon\Reviews\Pro\Integrations\Invitations\InvitationsRepository;
use SmashBalloon\Reviews\Pro\Integrations\Invitations\InviteTarget;

/**
 * Checks the sender repeats because the delay can change the answer the scheduler got (#545 QA triage 🟡2).
 */
class InvitationSendTimeChecksTest extends InvitationsDbTestCase
{
	/**
	 * @return InvitationsRepository&object{writes: array<int, array{0: string, 1: string}>}
	 */
	private function claiming_repository()
	{
		return new class extends InvitationsRepository {
			/** @var array<int, array{0: string, 1: string}> */
			public $writes = array();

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
	 * @param string $platform
	 *
	 * @return array<string, mixed>
	 */
	private function invitation($platform)
	{
		return array(
			'id'          => 9,
			'platform'    => $platform,
			'email'       => 'buyer@example.com',
			'email_hash'  => 'h',
			'order_ref'   => '',
			'target_type' => 'form',
		);
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	public function test_woocommerce_native_request_turned_on_during_the_delay_withdraws_a_woo_invitation()
	{
		require_once __DIR__ . '/fixtures/woo-native-request.php';
		$repository = $this->claiming_repository();
		$mailed     = 0;
		$GLOBALS['sbr_test_mail_spy'] = static function () use (&$mailed) {
			$mailed++;

			return true;
		};

		$sent = ( new InvitationSender($repository) )->send($this->invitation('woo'));

		$this->assertFalse($sent);
		$this->assertSame(0, $mailed);
		$this->assertSame(array( array( InvitationsRepository::STATUS_SUPPRESSED, InviteTarget::REASON_WOO_NATIVE ) ), $repository->writes);
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	public function test_woocommerce_native_request_does_not_hold_an_edd_invitation()
	{
		require_once __DIR__ . '/fixtures/woo-native-request.php';
		$repository = $this->claiming_repository();
		$GLOBALS['sbr_test_mail_spy'] = static function () {
			return true;
		};

		( new InvitationSender($repository) )->send($this->invitation('edd'));

		$this->assertNotContains(array( InvitationsRepository::STATUS_SUPPRESSED, InviteTarget::REASON_WOO_NATIVE ), $repository->writes);
	}
}
