<?php

namespace SmashBalloon\Reviews\Tests\Unit\Badges;

use PHPUnit\Framework\TestCase;
use SmashBalloon\Reviews\Common\Badges\SBR_Trust_Badge_Builder;
use SmashBalloon\Reviews\Common\Badges\SBR_Trust_Badge_Store;

/**
 * Every badge AJAX handler coerces its request fields from a scalar (SBR-163).
 *
 * `absint()` on an array returns **1**, not 0 — measured, not assumed:
 *
 *     php -r 'var_dump(absint(array(9)));'   =>   int(1)
 *
 * So `POST id[]=9` with a valid nonce and capability resolved to badge **1**, and
 * `ajax_save` overwrote it and reported success. `(string)` on an array is the same
 * shape one type over: a PHP 8 "Array to string conversion" warning and the literal
 * `"Array"` used as the value.
 *
 * Driven through the handlers' *_response() methods (SMASH-2074), one test per
 * guarded field, with badge 1 seeded so a smuggled array has something to hit.
 * Mutation log: .claude/qa/mutations/SMASH-2074-request-field-guards.md.
 */
class BadgeRequestFieldGuardTest extends TestCase
{
	/** @var array<string, mixed> */
	private $saved = array();

	/** @var array<int, string> */
	private $warnings = array();

	/**
	 * @return void
	 */
	protected function setUp(): void
	{
		parent::setUp();

		foreach (array( 'wp_posts_mock', 'wp_postmeta_mock', 'wp_query_calls', 'wp_query_posts', 'wp_query_found', 'sbr_test_user_can' ) as $key) {
			$this->saved[ $key ] = array_key_exists($key, $GLOBALS) ? array( $GLOBALS[ $key ] ) : null;
		}

		$GLOBALS['wp_posts_mock']    = array();
		$GLOBALS['wp_postmeta_mock'] = array();
		$GLOBALS['wp_query_calls']   = array();
		$GLOBALS['wp_query_posts']   = array();
		$GLOBALS['wp_query_found']   = 0;

		$this->seedBadge(1, 'Badge one');

		$this->warnings = array();
		set_error_handler(
			function ($errno, $errstr) {
				$this->warnings[] = $errstr;

				return true;
			},
			E_ALL
		);
	}

	/**
	 * @return void
	 */
	protected function tearDown(): void
	{
		restore_error_handler();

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
	 * @param int    $id    Post id.
	 * @param string $title Title.
	 *
	 * @return void
	 */
	private function seedBadge($id, $title)
	{
		$post                    = new \stdClass();
		$post->ID                = $id;
		$post->post_type         = SBR_Trust_Badge_Store::POST_TYPE;
		$post->post_status       = 'publish';
		$post->post_title        = $title;
		$post->post_modified_gmt = '2026-11-19 00:00:00';
		$post->post_content      = '';

		$GLOBALS['wp_posts_mock'][ $id ]    = $post;
		$GLOBALS['wp_postmeta_mock'][ $id ] = array(
			SBR_Trust_Badge_Store::META_SETTINGS => wp_json_encode(array( 'style' => 'card' )),
		);
	}

	/**
	 * A builder whose save answer skips the PNG render, which needs a feed.
	 *
	 * @return SBR_Trust_Badge_Builder
	 */
	private function builder()
	{
		return new class () extends SBR_Trust_Badge_Builder {
			/**
			 * @param int                  $badge_id Saved id.
			 * @param array<string, mixed> $settings Settings.
			 *
			 * @return array{emailSnippet: string, imageURL: string, emailBlocked: string}
			 */
			protected function email_fields($badge_id, $settings)
			{
				return array( 'emailSnippet' => '', 'imageURL' => '', 'emailBlocked' => '' );
			}
		};
	}

	/**
	 * The `s` arg of the last WP_Query the handler built, or null when it had none.
	 *
	 * @return string|null
	 */
	private function lastSearch()
	{
		$calls = (array) $GLOBALS['wp_query_calls'];
		$last  = end($calls);

		return is_array($last) && isset($last['s']) ? (string) $last['s'] : null;
	}

	/**
	 * @return void
	 */
	private function assertNoWarnings()
	{
		$this->assertSame(array(), $this->warnings, 'a request field was cast from an array: ' . implode(' | ', $this->warnings));
	}

	/**
	 * The measurement the guards exist for, so the reason cannot rot into folklore.
	 *
	 * @return void
	 */
	public function test_absint_of_an_array_is_one_not_zero()
	{
		$this->assertSame(1, absint(array( 9 )), 'a non-empty array casts to 1, which is a valid post id');
		$this->assertSame(0, absint(array()), 'an EMPTY array casts to 0, so it cannot be mistaken for an id');
	}

	/**
	 * @return void
	 */
	public function test_save_does_not_overwrite_badge_one_from_an_array_id()
	{
		$out = $this->builder()->save_response(
			array( 'id' => array( 9 ), 'name' => 'Smuggled', 'settings' => '{"style":"chip"}' )
		);

		$this->assertTrue($out['success']);
		$this->assertSame('Badge one', $GLOBALS['wp_posts_mock'][1]->post_title, 'id[]=9 resolved to badge 1 and renamed it');
		$this->assertNotSame(1, $out['data']['id'], 'an array id must create a new badge, not edit badge 1');
	}

	/**
	 * @return void
	 */
	public function test_save_ignores_an_array_name()
	{
		$out = $this->builder()->save_response(
			array( 'id' => '1', 'name' => array( 'x' ), 'settings' => '{"style":"chip"}' )
		);

		$this->assertTrue($out['success']);
		$this->assertNotSame('Array', $GLOBALS['wp_posts_mock'][1]->post_title, 'name[] was saved as the word Array');
		$this->assertNoWarnings();
	}

	/**
	 * @return void
	 */
	public function test_save_refuses_array_settings_as_missing()
	{
		$out = $this->builder()->save_response(
			array( 'id' => '1', 'name' => 'n', 'settings' => array( '{"style":"chip"}' ) )
		);

		$this->assertFalse($out['success']);
		$this->assertSame(400, $out['status']);
		$this->assertSame('Missing badge settings.', $out['data']['message'], 'settings[] must read as absent, not as malformed JSON');
		$this->assertNoWarnings();
	}

	/**
	 * @return void
	 */
	public function test_preview_refuses_array_settings_without_a_warning()
	{
		$out = $this->builder()->preview_response(array( 'settings' => array( '{"style":"chip"}' ) ));

		$this->assertFalse($out['success']);
		$this->assertSame(400, $out['status']);
		$this->assertNoWarnings();
	}

	/**
	 * @return void
	 */
	public function test_duplicate_does_not_copy_badge_one_from_an_array_id()
	{
		$out = $this->builder()->duplicate_response(array( 'id' => array( 9 ) ));

		$this->assertFalse($out['success'], 'id[]=9 resolved to badge 1 and duplicated it');
		$this->assertCount(1, $GLOBALS['wp_posts_mock']);
	}

	/**
	 * @return void
	 */
	public function test_email_embed_does_not_mark_badge_one_from_an_array_id()
	{
		$out = $this->builder()->email_embed_response(array( 'id' => array( 9 ) ));

		$this->assertFalse($out['success'], 'id[]=9 resolved to badge 1 and recorded an email embed on it');
		$this->assertArrayNotHasKey(SBR_Trust_Badge_Store::META_EMAIL_EMBED, $GLOBALS['wp_postmeta_mock'][1]);
	}

	/**
	 * @return void
	 */
	public function test_create_page_does_not_target_badge_one_from_an_array_id()
	{
		$GLOBALS['sbr_test_user_can'] = true;

		$out = $this->builder()->create_page_response(array( 'id' => array( 9 ), 'title' => 't' ));

		$this->assertFalse($out['success'], 'id[]=9 resolved to badge 1 and made a page for it');
		$this->assertSame(400, $out['status']);
	}

	/**
	 * @return void
	 */
	public function test_create_page_ignores_an_array_title()
	{
		$GLOBALS['sbr_test_user_can'] = true;

		$out = $this->builder()->create_page_response(array( 'id' => '1', 'title' => array( 'x' ) ));

		$this->assertTrue($out['success']);
		$this->assertSame('Reviews', $GLOBALS['wp_posts_mock'][ $out['data']['id'] ]->post_title, 'title[] must fall back to the default');
		$this->assertNoWarnings();
	}

	/**
	 * @return void
	 */
	public function test_list_ignores_an_array_search()
	{
		$out = $this->builder()->list_response(array( 'search' => array( 'x' ) ));

		$this->assertTrue($out['success']);
		$this->assertNull($this->lastSearch(), 'search[] searched for the word Array');
		$this->assertNoWarnings();
	}

	/**
	 * @return void
	 */
	public function test_delete_ignores_an_array_search_in_the_refreshed_list()
	{
		$this->seedBadge(2, 'Badge two');

		$out = $this->builder()->delete_response_for(array( 'id' => '2', 'search' => array( 'x' ) ));

		$this->assertTrue($out['success']);
		$this->assertNull($this->lastSearch(), 'search[] searched for the word Array');
		$this->assertNoWarnings();
	}

	/**
	 * The two `page` reads are guarded with is_numeric too, but that guard is an
	 * equivalent mutant: `(int) array(5)` is 1 and so is the default, so removing
	 * it changes nothing observable. Pinned here as the answer, not as a guard.
	 *
	 * @return void
	 */
	public function test_an_array_page_reads_as_page_one()
	{
		$this->builder()->list_response(array( 'page' => array( 5 ) ));

		$calls = (array) $GLOBALS['wp_query_calls'];
		$this->assertSame(1, $calls[0]['paged']);
		$this->assertNoWarnings();
	}

	/**
	 * The non-handler reads still need the same rule: these are `$_GET` reads on a
	 * page render, with no seam to drive. A text scan, tokenised so a comment
	 * cannot satisfy it. A handler's `$request` reads are not scanned here: the
	 * behaviour tests above own them, one test per guard.
	 *
	 * @return void
	 */
	public function test_every_badge_class_guards_its_superglobal_reads()
	{
		$unguarded = array();
		$scanned   = 0;

		foreach ((array) glob(dirname(__DIR__, 3) . '/class/Common/Badges/*.php') as $path) {
			$src = (string) file_get_contents((string) $path);

			foreach (array( '$_POST', '$_GET' ) as $superglobal) {
				foreach (\SbrPhpSource::statements_reading($src, $superglobal) as $read) {
					if (! preg_match('/absint\(|\(int\)|\(string\)/', $read['statement'])) {
						continue;
					}

					$scanned++;

					if (! preg_match('/is_scalar\(|is_numeric\(/', $read['preceding'] . ' ' . $read['statement'])) {
						$unguarded[] = basename((string) $path) . ': ' . trim((string) preg_replace('/\s+/', ' ', $read['statement']));
					}
				}
			}
		}

		$this->assertGreaterThan(0, $scanned, 'no coercing request read was examined at all');
		$this->assertSame(array(), $unguarded, "Every coercing superglobal read needs is_scalar/is_numeric first:\n" . implode("\n", $unguarded));
	}
}
