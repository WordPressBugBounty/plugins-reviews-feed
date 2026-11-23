<?php

namespace SmashBalloon\Reviews\Tests\Unit\Invitations;

require_once __DIR__ . '/InvitationsDbTestCase.php';

use SmashBalloon\Reviews\Pro\Integrations\Invitations\Form\FormTokenStore;
use SmashBalloon\Reviews\Pro\Integrations\Invitations\Form\ReviewFormEndpoint;

/**
 * The single-use review link: lookup() states, and handle_submit()'s gates in order (token,
 * nonce, honeypot, validation, then consuming the link, storing, and handing the link back if
 * the store failed). output()/finish() are replaced by recorders, so nothing exits.
 */
class ReviewFormFlowTest extends InvitationsDbTestCase
{
	const TOKEN = 'AbCdEfGhIjKlMnOpQrStUvWxYz0123456789_-abcde';

	/** @var array<int, string> */
	private $calls = array();

	protected function tearDown(): void
	{
		$_POST = array();
		unset($GLOBALS['sbr_test_nonce_valid']);
		parent::tearDown();
	}

	/**
	 * @param array<string, mixed>|null $row       What the token lookup finds.
	 * @param bool                      $consumed  What consume_form_token() answers.
	 * @param bool                      $stored    What store() answers.
	 *
	 * @return ReviewFormEndpoint
	 */
	private function endpoint($row, $consumed = true, $stored = true)
	{
		$calls  = &$this->calls;
		$tokens = new class ($row, $consumed, $calls) extends FormTokenStore {
			/** @var array<string, mixed>|null */
			private $row;

			/** @var bool */
			private $consumed;

			/** @var array<int, string> */
			private $c;

			/**
			 * @param array<string, mixed>|null $row
			 * @param bool                      $consumed
			 * @param array<int, string>        $c
			 */
			public function __construct($row, $consumed, array &$c)
			{
				$this->row      = $row;
				$this->consumed = $consumed;
				$this->c        = &$c;
			}

			public function find_by_form_token($token_hash)
			{
				return $this->row;
			}

			public function consume_form_token($id)
			{
				$this->c[] = 'consume';

				return $this->consumed;
			}

			public function release_form_token($id)
			{
				$this->c[] = 'release';

				return true;
			}
		};

		return new class ($tokens, $stored, $calls) extends ReviewFormEndpoint {
			/** @var FormTokenStore */
			private $t;

			/** @var bool */
			private $s;

			/** @var array<int, string> */
			private $c;

			/**
			 * @param FormTokenStore     $t
			 * @param bool               $s
			 * @param array<int, string> $c
			 */
			public function __construct($t, $s, array &$c)
			{
				$this->t = $t;
				$this->s = $s;
				$this->c = &$c;
			}

			protected function tokens()
			{
				return $this->t;
			}

			// These tests are about the token and the store; the paused page has its own test.
			protected function paused_if_unsavable($state)
			{
				return $state;
			}

			protected function store(array $row, array $values)
			{
				$this->c[] = 'store';

				return $this->s;
			}

			protected function output($state, $row, $token, array $values, array $errors, $preview = false)
			{
				throw new \RuntimeException('output:' . $state . ':' . implode(',', array_keys($errors)));
			}

			protected function finish($token, $rating = 0)
			{
				throw new \RuntimeException('finish');
			}

			protected function back_to_link($token)
			{
				throw new \RuntimeException('back');
			}
		};
	}

	/**
	 * @param array<string, mixed> $overrides
	 *
	 * @return array<string, mixed>
	 */
	private function row(array $overrides = array())
	{
		return array_merge(
			array( 'id' => 7, 'status' => 'sent', 'form_used_at' => null, 'form_expires_at' => gmdate('Y-m-d H:i:s', time() + DAY_IN_SECONDS), 'email' => 'b@example.com' ),
			$overrides
		);
	}

	/**
	 * @param ReviewFormEndpoint   $endpoint
	 * @param array<string, mixed> $post
	 *
	 * @return string What the request ended in.
	 */
	private function submit($endpoint, array $post = array())
	{
		$_POST = array_merge(array( 'token' => self::TOKEN, 'rating' => '5', 'sbr_text' => 'Great mug, keeps tea hot.', 'sbr_name' => 'Ana', '_sbr_nonce' => 'n' ), $post);

		try {
			$endpoint->handle_submit();
		} catch (\RuntimeException $e) {
			return $e->getMessage();
		}

		return 'none';
	}

	public function test_lookup_states()
	{
		$this->assertSame('invalid', $this->endpoint($this->row())->lookup('short')['state'], 'malformed token');
		$this->assertSame('invalid', $this->endpoint(null)->lookup(self::TOKEN)['state'], 'unknown token');
		$this->assertSame('invalid', $this->endpoint($this->row(array( 'status' => 'scheduled' )))->lookup(self::TOKEN)['state'], 'link not sent yet');
		$this->assertSame('used', $this->endpoint($this->row(array( 'form_used_at' => gmdate('Y-m-d H:i:s') )))->lookup(self::TOKEN)['state']);
		$this->assertSame('expired', $this->endpoint($this->row(array( 'form_expires_at' => gmdate('Y-m-d H:i:s', time() - 60) )))->lookup(self::TOKEN)['state']);
		$this->assertSame('ok', $this->endpoint($this->row())->lookup(self::TOKEN)['state']);
	}

	public function test_a_valid_review_consumes_the_link_once_and_finishes()
	{
		$this->assertSame('finish', $this->submit($this->endpoint($this->row())));
		$this->assertSame(array( 'consume', 'store' ), $this->calls);
	}

	public function test_an_expired_nonce_keeps_the_link_and_asks_again()
	{
		$GLOBALS['sbr_test_nonce_valid'] = false;

		$this->assertSame('output:ok:form', $this->submit($this->endpoint($this->row())));
		$this->assertSame(array(), $this->calls);
	}

	public function test_a_filled_honeypot_thanks_the_bot_and_uses_nothing()
	{
		$this->assertSame('output:thanks:', $this->submit($this->endpoint($this->row()), array( 'sbr_rf_hp' => 'http://spam.example' )));
		$this->assertSame(array(), $this->calls, 'the link is not consumed and nothing is stored');
	}

	public function test_an_invalid_review_keeps_the_link()
	{
		$this->assertSame('output:ok:text', $this->submit($this->endpoint($this->row()), array( 'sbr_text' => 'short' )));
		$this->assertSame(array(), $this->calls);
	}

	public function test_a_rating_that_is_not_one_whole_star_is_refused_not_rounded_into_one()
	{
		foreach (array( '-3', '2.5', '4abc', '05', '6' ) as $rating) {
			$this->calls = array();
			$this->assertSame('output:ok:rating', $this->submit($this->endpoint($this->row()), array( 'rating' => $rating )), "rating '{$rating}'");
			$this->assertSame(array(), $this->calls, "rating '{$rating}' stores nothing");
		}

		$this->assertSame('finish', $this->submit($this->endpoint($this->row()), array( 'rating' => '4' )));
	}

	public function test_a_link_used_by_a_parallel_submit_is_not_stored_twice()
	{
		$this->assertSame('back', $this->submit($this->endpoint($this->row(), false)), 'redirected to the link, which shows "Already reviewed" as a GET');
		$this->assertSame(array( 'consume' ), $this->calls);
	}

	public function test_a_failed_store_hands_the_link_back()
	{
		$this->assertSame('output:ok:form', $this->submit($this->endpoint($this->row(), true, false)));
		$this->assertSame(array( 'consume', 'store', 'release' ), $this->calls);
	}

	public function test_a_link_whose_review_id_is_held_by_an_older_review_is_blocked_before_anything_is_used()
	{
		// An earlier install's review under the same sbr-invitations-7, older than this invitation.
		$this->db()->stored_review_date = '2026-03-01 09:00:00';
		$row                            = $this->row(array( 'created_at' => '2026-11-10 12:00:00' ));

		$this->assertSame('output:blocked:', $this->submit($this->endpoint($row)));
		$this->assertSame(array(), $this->calls, 'the link is not consumed and nothing is stored');

		$_GET = array( ReviewFormEndpoint::QUERY_VAR => self::TOKEN );

		try {
			$this->endpoint($row)->maybe_render();
			$rendered = 'none';
		} catch (\RuntimeException $e) {
			$rendered = $e->getMessage();
		} finally {
			$_GET = array();
		}

		$this->assertSame('output:blocked:', $rendered, 'the page says the link cannot be used before the buyer writes anything');
		$this->assertSame(1, substr_count($this->log(), 'Review link blocked: invitation 7 reuses the id'), 'the owner gets one log line a day, not one per view');
	}

	public function test_a_link_with_its_own_newer_review_is_not_paused()
	{
		$this->db()->stored_review_date = '2026-11-10 12:05:00';

		$this->assertSame('finish', $this->submit($this->endpoint($this->row(array( 'created_at' => '2026-11-10 12:00:00' )))));
	}

	public function test_the_test_emails_form_link_opens_the_preview_even_logged_out_and_never_submits()
	{
		$GLOBALS['sbr_test_user_can'] = false;
		$_GET                         = array( ReviewFormEndpoint::QUERY_VAR => ReviewFormEndpoint::PREVIEW_TOKEN, 'inline' => '1' );

		try {
			$this->endpoint(null)->maybe_render();
			$rendered = 'none';
		} catch (\RuntimeException $e) {
			$rendered = $e->getMessage();
		} finally {
			$_GET = array();
			unset($GLOBALS['sbr_test_user_can']);
		}

		$this->assertSame('output:ok:form', $rendered, 'the placeholder with its "cannot be submitted" note, not "Link not found"; no inline card logged out');
	}

	public function test_consuming_needs_exactly_one_row_changed()
	{
		$this->db()->query_returns = array( 1, 0 );
		$store                     = new FormTokenStore();

		$this->assertTrue($store->consume_form_token(7));
		$this->assertFalse($store->consume_form_token(7), 'already used');
		$this->assertStringContainsString('form_used_at IS NULL AND form_expires_at > %s', $this->db()->queries[0]);
	}
}
