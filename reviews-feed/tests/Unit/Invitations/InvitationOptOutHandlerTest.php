<?php

namespace SmashBalloon\Reviews\Tests\Unit\Invitations;

require_once __DIR__ . '/InvitationsDbTestCase.php';

use SmashBalloon\Reviews\Pro\Integrations\Invitations\InvitationsRepository;
use SmashBalloon\Reviews\Pro\Integrations\Invitations\OptOut;

/**
 * OptOut::handle(): a GET only ever shows the confirm page (mail scanners open links), a POST
 * with a valid signature records the opt-out and stops queued invitations, and an invalid link
 * writes nothing. render() is replaced by a recorder, so nothing exits.
 */
class InvitationOptOutHandlerTest extends InvitationsDbTestCase
{
	/** @var array<int, string> */
	private $writes = array();

	protected function tearDown(): void
	{
		unset($_GET['h'], $_GET['t'], $_SERVER['REQUEST_METHOD']);
		parent::tearDown();
	}

	/**
	 * @return string The state render() was asked for.
	 */
	private function handle($method, $hash, $token, $saved = true)
	{
		$_SERVER['REQUEST_METHOD'] = $method;
		$_GET['h']                 = $hash;
		$_GET['t']                 = $token;

		$writes = &$this->writes;
		$repo   = new class ($writes, $saved) extends InvitationsRepository {
			/** @var array<int, string> */
			private $w;

			/** @var bool */
			private $saved;

			/**
			 * @param array<int, string> $w
			 */
			public function __construct(array &$w, $saved)
			{
				$this->w     = &$w;
				$this->saved = $saved;
			}

			public function record_optout($email_hash)
			{
				$this->w[] = 'record';

				return $this->saved;
			}

			public function cancel_scheduled_for($email_hash)
			{
				$this->w[] = 'cancel';

				return 1;
			}
		};
		$optout = new class ($repo) extends OptOut {
			/** @var InvitationsRepository */
			private $repo;

			/**
			 * @param InvitationsRepository $repo
			 */
			public function __construct($repo)
			{
				$this->repo = $repo;
			}

			protected function repository()
			{
				return $this->repo;
			}

			protected function render($state, $action_url)
			{
				throw new \RuntimeException('render:' . $state);
			}
		};

		try {
			$optout->handle();
		} catch (\RuntimeException $e) {
			return substr($e->getMessage(), 7);
		}

		return 'none';
	}

	public function test_a_get_shows_the_confirm_page_and_writes_nothing()
	{
		$hash = InvitationsRepository::hash_email('buyer@example.com');

		$this->assertSame('confirm', $this->handle('GET', $hash, OptOut::token($hash)));
		$this->assertSame(array(), $this->writes);
	}

	public function test_a_signed_post_records_the_opt_out_and_stops_queued_invitations()
	{
		$hash = InvitationsRepository::hash_email('buyer@example.com');

		$this->assertSame('done', $this->handle('POST', $hash, OptOut::token($hash)));
		$this->assertSame(array( 'record', 'cancel' ), $this->writes);
	}

	public function test_a_forged_or_cut_link_writes_nothing_on_get_or_post()
	{
		$hash = InvitationsRepository::hash_email('buyer@example.com');

		$this->assertSame('invalid', $this->handle('GET', $hash, 'forged'));
		$this->assertSame('invalid', $this->handle('POST', $hash, 'forged'));
		$this->assertSame('invalid', $this->handle('POST', '', ''));
		$this->assertSame(array(), $this->writes);
	}

	public function test_the_test_emails_link_shows_the_page_and_can_unsubscribe_nobody()
	{
		$this->assertSame('preview', $this->handle('GET', OptOut::PREVIEW_HASH, ''));
		$this->assertSame('preview', $this->handle('POST', OptOut::PREVIEW_HASH, ''), 'a mailbox one-click POST too');
		$this->assertSame(array(), $this->writes);
		$this->assertStringContainsString('h=preview', OptOut::preview_url());
	}

	public function test_an_opt_out_that_could_not_be_saved_never_says_done()
	{
		$hash = InvitationsRepository::hash_email('buyer@example.com');

		$this->assertSame('error', $this->handle('POST', $hash, OptOut::token($hash), false));
		$this->assertSame(array( 'record', 'cancel' ), $this->writes, 'queued invitations still stop');
	}
}
