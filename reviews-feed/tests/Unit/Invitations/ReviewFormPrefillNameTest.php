<?php

namespace SmashBalloon\Reviews\Tests\Unit\Invitations;

require_once __DIR__ . '/InvitationsDbTestCase.php';

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use SmashBalloon\Reviews\Pro\Integrations\Invitations\Form\FormTokenStore;
use SmashBalloon\Reviews\Pro\Integrations\Invitations\Form\ReviewFormEndpoint;

/**
 * The review form fills in the name shown with the review: the order's name, as the prototype
 * (p-review-form), and in the admin previews the sample buyer, never the admin's own name.
 * Driven through maybe_render(), the request's entry.
 */
class ReviewFormPrefillNameTest extends InvitationsDbTestCase
{
	protected function tearDown(): void
	{
		$_GET = array();
		unset($GLOBALS['sbr_test_user_can']);
		parent::tearDown();
	}

	/**
	 * A page request whose output() records what the page would print, then stops.
	 *
	 * @param array<string, mixed>|null $row What the token lookup finds.
	 *
	 * @return array<string, mixed> The page variables.
	 */
	private function render_page($row)
	{
		$tokens = new class ($row) extends FormTokenStore {
			/** @var array<string, mixed>|null */
			private $row;

			/**
			 * @param array<string, mixed>|null $row
			 */
			public function __construct($row)
			{
				$this->row = $row;
			}

			public function find_by_form_token($token_hash)
			{
				return $this->row;
			}
		};

		$endpoint = new class ($tokens) extends ReviewFormEndpoint {
			/** @var FormTokenStore */
			private $t;

			/** @var array<string, mixed> */
			public static $vars = array();

			/**
			 * @param FormTokenStore $t
			 */
			public function __construct($t)
			{
				$this->t = $t;
			}

			protected function tokens()
			{
				return $this->t;
			}

			protected function paused_if_unsavable($state)
			{
				return $state;
			}

			protected function blocked_if_id_taken($state, $row)
			{
				return $state;
			}

			protected function output($state, $row, $token, array $values, array $errors, $preview = false)
			{
				self::$vars = self::page_vars($state, $row, $token, $values, $errors, (bool) $preview, false);
				throw new \RuntimeException('output');
			}
		};

		try {
			$endpoint->maybe_render();
		} catch (\RuntimeException $e) {
			return $endpoint::$vars;
		}

		return array();
	}

	public function test_the_buyers_form_prefills_the_name_on_the_order()
	{
		$_GET = array( ReviewFormEndpoint::QUERY_VAR => 'AbCdEfGhIjKlMnOpQrStUvWxYz0123456789_-abcde' );
		$row  = array( 'id' => 7, 'status' => 'sent', 'customer_name' => 'Gil Edd', 'item_name' => 'Plugin Bundle', 'product_id' => 0, 'created_at' => '', 'form_used_at' => null, 'form_expires_at' => gmdate('Y-m-d H:i:s', time() + DAY_IN_SECONDS) );

		$vars = $this->render_page($row);

		$this->assertSame('ok', $vars['state'] ?? '');
		$this->assertSame('Gil Edd', $vars['name'] ?? '');
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	public function test_the_admin_preview_greets_the_sample_buyer_not_the_admin()
	{
		if (! function_exists('wp_get_current_user')) {
			eval('function wp_get_current_user() { return (object) array( "ID" => 1, "user_email" => "admin@shop.test", "display_name" => "admin" ); }'); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- Test-only stub.
		}
		$GLOBALS['sbr_test_user_can'] = true;

		foreach (array( array(), array( 'inline' => '1' ) ) as $extra) {
			$_GET = array( ReviewFormEndpoint::QUERY_VAR => ReviewFormEndpoint::PREVIEW_TOKEN ) + $extra;

			$vars = $this->render_page(null);

			$this->assertSame('Alex Morgan', $vars['name'] ?? '', 'preview ' . wp_json_encode($extra));
		}
	}
}
