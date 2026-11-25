<?php

namespace SmashBalloon\Reviews\Tests\Unit\Badges;

use PHPUnit\Framework\TestCase;
use SmashBalloon\Reviews\Common\Badges\SBR_Trust_Badge_Builder;
use SmashBalloon\Reviews\Common\Badges\SBR_Trust_Badge_Store;

/**
 * A saved badge answers with everything the email step needs (SBR-163).
 *
 * The page-load payload sets `imageURL` and `emailSnippet` only when an EXISTING
 * badge is loaded — `$badge !== null` in `enqueue_assets()`. A badge created in the
 * editor has neither, because it had no id until the save that just happened. So
 * the save response has to carry both, or the Embed → Email step for a
 * newly-created badge offers an empty image.
 *
 * Driven through save_response() (SMASH-2074). It used to be a source scan,
 * because the handler ended in wp_send_json_success().
 */
class BadgeSaveResponseTest extends TestCase
{
	/** @var array<string, mixed> */
	private $saved = array();

	/**
	 * @return void
	 */
	protected function setUp(): void
	{
		parent::setUp();

		foreach (array( 'wp_posts_mock', 'wp_postmeta_mock' ) as $key) {
			$this->saved[ $key ] = array_key_exists($key, $GLOBALS) ? array( $GLOBALS[ $key ] ) : null;
		}

		$GLOBALS['wp_posts_mock']    = array();
		$GLOBALS['wp_postmeta_mock'] = array();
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
	 * A builder that records which id the email fields were asked for.
	 *
	 * @return SBR_Trust_Badge_Builder&object{asked: array<int, int>}
	 */
	private function recordingBuilder()
	{
		return new class () extends SBR_Trust_Badge_Builder {
			/** @var array<int, int> */
			public $asked = array();

			/**
			 * @param int                  $badge_id Saved id.
			 * @param array<string, mixed> $settings Settings.
			 *
			 * @return array{emailSnippet: string, imageURL: string, emailBlocked: string}
			 */
			protected function email_fields($badge_id, $settings)
			{
				$this->asked[] = (int) $badge_id;

				// Fixed markers, not derived from the id: which id was asked for is
				// the sibling test's question, so a wrong id fails that one alone.
				return array(
					'emailSnippet' => '<img data-marker="snippet">',
					'imageURL'     => 'https://example.test/?sb-badge=marker',
					'emailBlocked' => 'marker',
				);
			}
		};
	}

	/**
	 * The save handler must attach the email fields to its answer.
	 *
	 * @return void
	 */
	public function test_the_save_response_carries_a_fresh_image_url_and_snippet()
	{
		$builder = $this->recordingBuilder();
		$out     = $builder->save_response(array( 'id' => '0', 'name' => 'New', 'settings' => '{"style":"card"}' ));

		$this->assertTrue($out['success']);
		$this->assertSame('<img data-marker="snippet">', $out['data']['emailSnippet'], 'the snippet must reach the response');
		$this->assertSame('https://example.test/?sb-badge=marker', $out['data']['imageURL'], 'the image URL must reach the response');
		$this->assertSame('marker', $out['data']['emailBlocked'], 'the blocked reason must reach the response');
	}

	/**
	 * And from `$saved`, not the posted id: a new badge posts 0.
	 *
	 * @return void
	 */
	public function test_both_are_derived_from_the_saved_id_not_the_posted_one()
	{
		$builder = $this->recordingBuilder();
		$out     = $builder->save_response(array( 'id' => '0', 'name' => 'New', 'settings' => '{"style":"card"}' ));

		$this->assertGreaterThan(0, $out['data']['id']);
		$this->assertSame(array( $out['data']['id'] ), $builder->asked, 'the email fields must be built for the saved id; a new badge posts id 0');
	}

	/**
	 * No snippet, no URL: an ungated URL 503s forever on a host that cannot rasterise.
	 *
	 * A badge with no sources and no feed cannot resolve, so its snippet is ''.
	 *
	 * @return void
	 */
	public function test_the_image_url_is_withheld_when_there_is_no_snippet()
	{
		$method = new \ReflectionMethod(SBR_Trust_Badge_Builder::class, 'email_fields');
		$method->setAccessible(true);

		$fields = $method->invoke(new SBR_Trust_Badge_Builder(), 7, SBR_Trust_Badge_Store::sanitize_settings(array( 'style' => 'card' )));

		$this->assertSame('', $fields['emailSnippet'], 'precondition: an unresolvable badge renders no snippet');
		$this->assertSame('', $fields['imageURL'], 'the image URL must be gated on a real render');
		$this->assertNotSame('', $fields['emailBlocked'], 'and the view must be told why');
	}

	/**
	 * The page-load payload still sets both for an existing badge.
	 *
	 * Kept as a source check: enqueue_assets() needs an admin screen and a
	 * localised script this suite does not have. Comments stripped first.
	 *
	 * @return void
	 */
	public function test_page_load_still_supplies_both_for_an_existing_badge()
	{
		$src = \SbrPhpSource::code_only(
			(string) file_get_contents(dirname(__DIR__, 3) . '/class/Common/Badges/SBR_Trust_Badge_Builder.php')
		);

		$this->assertStringContainsString("\$data['trustBadges']['imageURL']", $src, 'reopening a saved badge must still get its image URL at page load');
		$this->assertStringContainsString("\$data['trustBadges']['emailSnippet']", $src, 'reopening a saved badge must still get its snippet at page load');
	}
}
