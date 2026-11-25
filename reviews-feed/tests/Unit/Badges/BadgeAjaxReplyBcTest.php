<?php

namespace SmashBalloon\Reviews\Tests\Unit\Badges;

use PHPUnit\Framework\TestCase;
use SmashBalloon\Reviews\Common\Badges\SBR_Trust_Badge_Builder;
use SmashBalloon\Reviews\Common\Badges\SBR_Trust_Badge_Store;

/**
 * BC: every badge AJAX route still answers the admin JS the way it did (SMASH-2074).
 *
 * The handlers now build their answer in a *_response() method and send it
 * through respond(). These drive the hooked ajax_* methods themselves, with a
 * $_POST shaped like the customizer's request, and read what reached
 * wp_send_json_*: the success body, the `{message}` error body and its status.
 * The stubs throw SBR_Test_Halt where core would exit.
 */
class BadgeAjaxReplyBcTest extends TestCase
{
	/** @var array<string, mixed> */
	private $saved = array();

	/**
	 * @return void
	 */
	protected function setUp(): void
	{
		parent::setUp();

		foreach (array( 'wp_posts_mock', 'wp_postmeta_mock', 'wp_query_calls', 'wp_query_posts', 'wp_query_found', 'sbr_test_user_can', 'sbr_test_nonce_ok', '_POST' ) as $key) {
			$this->saved[ $key ] = array_key_exists($key, $GLOBALS) ? array( $GLOBALS[ $key ] ) : null;
		}

		$GLOBALS['wp_posts_mock']     = array();
		$GLOBALS['wp_postmeta_mock']  = array();
		$GLOBALS['wp_query_calls']    = array();
		$GLOBALS['wp_query_posts']    = array();
		$GLOBALS['wp_query_found']    = 0;
		$GLOBALS['sbr_test_user_can'] = true;
		$GLOBALS['sbr_test_nonce_ok'] = true;

		$post                    = new \stdClass();
		$post->ID                = 5;
		$post->post_type         = SBR_Trust_Badge_Store::POST_TYPE;
		$post->post_status       = 'publish';
		$post->post_title        = 'Five';
		$post->post_modified_gmt = '2026-11-19 00:00:00';
		$post->post_content      = '';

		$GLOBALS['wp_posts_mock'][5]    = $post;
		$GLOBALS['wp_postmeta_mock'][5] = array( SBR_Trust_Badge_Store::META_SETTINGS => wp_json_encode(array( 'style' => 'card' )) );
	}

	/**
	 * @return void
	 */
	protected function tearDown(): void
	{
		foreach ($this->saved as $key => $prior) {
			if ($prior === null) {
				unset($GLOBALS[ $key ]);
			} else {
				$GLOBALS[ $key ] = $prior[0];
			}
		}

		parent::tearDown();
	}

	/**
	 * A licensed builder, as register() makes one on Pro Plus, minus the PNG render.
	 *
	 * @return SBR_Trust_Badge_Builder
	 */
	private function builder()
	{
		$builder = new class () extends SBR_Trust_Badge_Builder {
			/**
			 * @param int                  $badge_id Saved id.
			 * @param array<string, mixed> $settings Settings.
			 *
			 * @return array{emailSnippet: string, imageURL: string, emailBlocked: string}
			 */
			protected function email_fields($badge_id, $settings)
			{
				return array( 'emailSnippet' => '', 'imageURL' => '', 'emailBlocked' => 'imagick' );
			}
		};

		$licensed = new \ReflectionProperty(SBR_Trust_Badge_Builder::class, 'licensed');
		$licensed->setAccessible(true);
		$licensed->setValue($builder, true);

		return $builder;
	}

	/**
	 * Call one ajax_* handler and return what it sent.
	 *
	 * @param string               $route Handler method.
	 * @param array<string, mixed> $post  The request.
	 *
	 * @return \SBR_Test_Halt
	 */
	private function call($route, array $post)
	{
		$_POST = $post;

		try {
			$this->builder()->$route();
		} catch (\SBR_Test_Halt $halt) {
			return $halt;
		}

		$this->fail("{$route}() returned without sending a reply");
	}

	/**
	 * @return array<string, array{0: string, 1: array<string, mixed>, 2: string, 3: int|null, 4: string|null}>
	 */
	public static function errors()
	{
		return array(
			'save without settings'    => array( 'ajax_save', array( 'id' => '5' ), 'wp_send_json_error', 400, 'Missing badge settings.' ),
			'save with bad JSON'       => array( 'ajax_save', array( 'id' => '5', 'settings' => '{nope' ), 'wp_send_json_error', 400, 'Badge settings could not be read.' ),
			'preview with bad JSON'    => array( 'ajax_preview', array( 'settings' => '{nope' ), 'wp_send_json_error', 400, 'Badge settings could not be read.' ),
			'delete with nothing'      => array( 'ajax_delete', array(), 'wp_send_json_error', 400, 'No badges selected.' ),
			'delete a missing badge'   => array( 'ajax_delete', array( 'id' => '77' ), 'wp_send_json_error', 400, 'Could not delete this badge.' ),
			'duplicate a missing one'  => array( 'ajax_duplicate', array( 'id' => '77' ), 'wp_send_json_error', 400, 'Could not duplicate this badge.' ),
			'email embed, missing'     => array( 'ajax_email_embed', array( 'id' => '77' ), 'wp_send_json_error', 400, 'Could not update the email embed.' ),
			'create page, missing'     => array( 'ajax_create_page', array( 'id' => '77' ), 'wp_send_json_error', 400, 'That badge no longer exists.' ),
		);
	}

	/**
	 * @dataProvider errors
	 *
	 * @param string               $route   Handler.
	 * @param array<string, mixed> $post    Request.
	 * @param string               $sent    Which wp_send_json_* fired.
	 * @param int|null             $status  HTTP status.
	 * @param string|null          $message Error message.
	 *
	 * @return void
	 */
	public function test_each_error_reply_is_unchanged($route, array $post, $sent, $status, $message)
	{
		$halt = $this->call($route, $post);

		$this->assertSame($sent, $halt->getMessage());
		$this->assertSame($status, $halt->status);
		$this->assertSame(array( 'message' => $message ), $halt->payload);
	}

	/**
	 * @return void
	 */
	public function test_create_page_without_publish_pages_is_still_403()
	{
		$GLOBALS['sbr_test_user_can'] = array( 'manage_reviews_feed_options' );

		$halt = $this->call('ajax_create_page', array( 'id' => '5' ));

		$this->assertSame('wp_send_json_error', $halt->getMessage());
		$this->assertSame(403, $halt->status);
		$this->assertSame(array( 'message' => 'You do not have permission to create pages.' ), $halt->payload);
	}

	/**
	 * guard() still answers first, before any handler body runs.
	 *
	 * @return void
	 */
	public function test_an_unlicensed_site_is_still_refused_with_403()
	{
		$_POST   = array( 'id' => '5', 'settings' => '{}' );
		$builder = new SBR_Trust_Badge_Builder();

		try {
			$builder->ajax_save();
			$this->fail('ajax_save() ran on an unlicensed site');
		} catch (\SBR_Test_Halt $halt) {
			$this->assertSame('wp_send_json_error', $halt->getMessage());
			$this->assertSame(403, $halt->status);
		}
	}

	/**
	 * @return void
	 */
	public function test_save_success_is_sent_as_the_badge_with_no_status()
	{
		$halt = $this->call('ajax_save', array( 'id' => '5', 'name' => 'Renamed', 'settings' => '{"style":"chip"}' ));

		$this->assertSame('wp_send_json_success', $halt->getMessage());
		$this->assertNull($halt->status);
		$this->assertSame(
			array( 'id', 'name', 'status', 'modified', 'settings', 'emailSnippet', 'imageURL', 'emailBlocked' ),
			array_keys($halt->payload),
			'the save reply is the stored badge plus the three email keys, in that order'
		);
		$this->assertSame(5, $halt->payload['id']);
		$this->assertSame('Renamed', $halt->payload['name']);
	}

	/**
	 * @return void
	 */
	public function test_list_success_is_items_and_total()
	{
		$halt = $this->call('ajax_list', array( 'page' => '1' ));

		$this->assertSame('wp_send_json_success', $halt->getMessage());
		$this->assertNull($halt->status);
		$this->assertSame(array( 'items', 'total' ), array_keys($halt->payload));
	}

	/**
	 * The editor's preview: markup, the unreported sources, and the settings the
	 * store made of the request (an unknown style snaps to card).
	 *
	 * @return void
	 */
	public function test_preview_success_is_html_and_the_rest_unchanged()
	{
		$halt = $this->call('ajax_preview', array( 'settings' => '{"style":"sparkle"}' ));

		$this->assertSame('wp_send_json_success', $halt->getMessage());
		$this->assertNull($halt->status);
		$this->assertSame(array( 'html', 'unreported', 'settings' ), array_keys($halt->payload));
		$this->assertIsString($halt->payload['html']);
		$this->assertSame(array(), $halt->payload['unreported']);
		$this->assertSame('card', $halt->payload['settings']['style']);
	}

	/**
	 * @return void
	 */
	public function test_duplicate_success_is_the_new_badge()
	{
		$halt = $this->call('ajax_duplicate', array( 'id' => '5' ));

		$this->assertSame('wp_send_json_success', $halt->getMessage());
		$this->assertNotSame(5, $halt->payload['id']);
		$this->assertSame('card', $halt->payload['settings']['style']);
	}

	/**
	 * @return void
	 */
	public function test_delete_success_keeps_the_customizers_keys()
	{
		$halt = $this->call('ajax_delete', array( 'id' => '5' ));

		$this->assertSame('wp_send_json_success', $halt->getMessage());
		$this->assertSame(array( 'id', 'ids', 'deletedCount', 'badgesList', 'badgesCount' ), array_keys($halt->payload));
		$this->assertSame(5, $halt->payload['id']);
	}

	/**
	 * @return void
	 */
	public function test_create_page_success_is_id_and_edit_url()
	{
		$halt = $this->call('ajax_create_page', array( 'id' => '5', 'title' => 'Reviews page' ));

		$this->assertSame('wp_send_json_success', $halt->getMessage());
		$this->assertSame(array( 'id', 'editURL' ), array_keys($halt->payload));
		$this->assertStringContainsString('post.php?post=' . $halt->payload['id'] . '&action=edit', $halt->payload['editURL']);
	}

	/**
	 * @return void
	 */
	public function test_email_embed_success_is_id_and_instances()
	{
		// get_instances() scans posts and postmeta; an empty site has no placements.
		global $wpdb;
		$previous = $wpdb;
		$wpdb     = new class () {
			/** @var string */
			public $prefix = 'wp_';
			/** @var string */
			public $posts = 'wp_posts';
			/** @var string */
			public $postmeta = 'wp_postmeta';
			/** @var string */
			public $last_error = '';

			/**
			 * @param string $sql  SQL.
			 * @param mixed  ...$args Values.
			 *
			 * @return string
			 */
			public function prepare($sql, ...$args)
			{
				return $sql;
			}

			/**
			 * @param string $text Text.
			 *
			 * @return string
			 */
			public function esc_like($text)
			{
				return (string) $text;
			}

			/**
			 * @return array<int, mixed>
			 */
			public function get_results()
			{
				return array();
			}

			/**
			 * @return array<int, mixed>
			 */
			public function get_col()
			{
				return array();
			}
		};

		try {
			$halt = $this->call('ajax_email_embed', array( 'id' => '5' ));
		} finally {
			$wpdb = $previous;
		}

		$this->assertSame('wp_send_json_success', $halt->getMessage());
		$this->assertSame(array( 'id', 'instances' ), array_keys($halt->payload));
		$this->assertSame(5, $halt->payload['id']);
	}
}
