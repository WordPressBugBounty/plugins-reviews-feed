<?php

namespace SmashBalloon\Reviews\Tests\Unit\Smash2031;

use SmashBalloon\Reviews\Common\Integrations\Providers\Google;

/**
 * SMASH-2031, Guard 2: parameters are checked before the relay call.
 *
 * One of the four guards that close the stored XSS on Reviews Feed > Support. The
 * chain, the PoC and the shared fixture are documented on Smash2031StoredXssTestCase;
 * Smash2031ChainTest asserts the four together.
 */
final class Smash2031ParameterValidationTest extends Smash2031StoredXssTestCase
{
	/**
	 * Every id form the endpoint legitimately forwards, taken from the local
	 * sources table rather than imagined: Google, Yelp, TripAdvisor, Trustpilot,
	 * wordpress.org and the Woo / EDD composites.
	 *
	 * @dataProvider realPlaceIds
	 */
	public function test_real_place_ids_are_accepted(string $place_id): void
	{
		$this->assertTrue(self::isValidPlaceId($place_id), $place_id . ' is a live id and must not be refused');
	}

	/** @return array<string, array{0: string}> */
	public static function realPlaceIds(): array
	{
		return [
			'google' => ['ChIJH4gGtHVyAHwR0qC3R8DuLL4'],
			'google with hyphen' => ['ChIJFTrs68AOSUcRgsTW-sRzwZY'],
			'yelp alias' => ['mPZbuFIr7tPPBg4OqNNGFA'],
			'tripadvisor numeric' => ['195020'],
			'tripadvisor g-d form' => ['g60763-d93450'],
			'wordpress.org slug' => ['sbr-qa-wordpress.org'],
			'woocommerce composite' => ['wc_multi_54fc71d16ac017cf2c0d481a43cade09'],
			'edd composite' => ['edd_multi_e3a8313e-6390-490c-b940-ad6a9ea6dffa'],
			// A Trustpilot id IS a URL — the relay returns the schema.org
			// LocalBusiness.url as the source id
			// (sb-relay TrustPilotRemoteSourcesRepository.php:56). An
			// id-shaped-only allow-list would have broken every Trustpilot
			// source, so both of these are load-bearing.
			'trustpilot review url' => ['https://www.trustpilot.com/review/www.nike.com'],
			'trustpilot locale host' => ['https://uk.trustpilot.com/review/example.co.uk'],
			// wordpress.org sends `type/slug`
			// (SBR_Feed_Saver_Manager.php:843), so a slash is legitimate.
			'wordpress.org type and slug' => ['plugin/my-plugin-slug'],
		];
	}

	/** @dataProvider rejectedPlaceIds */
	public function test_attacker_shaped_place_ids_are_refused(string $place_id): void
	{
		$this->assertFalse(self::isValidPlaceId($place_id), 'must never be forwarded to the relay: ' . $place_id);
	}

	/** @return array<string, array{0: string}> */
	public static function rejectedPlaceIds(): array
	{
		return [
			'the wordfence poc' => [self::PAYLOAD],
			'script tag' => ['<script>alert(1)</script>'],
			'attribute break out' => ['abc" onmouseover="alert(1)'],
			'entity encoded' => ['&lt;img src=x onerror=alert(1)&gt;'],
			// No spaces, so only the `&` exclusion refuses this one.
			'compact entity' => ['&lt;img&gt;'],
			'quote' => ["abc'"],
			'backtick' => ['abc`b'],
			'newline injection' => ["abc\nX-Injected: 1"],
			'null byte' => ["abc\0def"],
			'space' => ['abc def'],
			'empty' => [''],
			'over length' => [str_repeat('a', 256)],
		];
	}

	public function test_a_non_string_place_id_is_refused(): void
	{
		$this->assertFalse(self::isValidPlaceId(['nested']));
		$this->assertFalse(self::isValidPlaceId(null));
	}

	public function test_forwarded_params_are_sanitised_and_typed_values_kept(): void
	{
		$out = self::sanitizeRequestParams([
			'place_id' => 'ChIJH4gGtHVyAHwR0qC3R8DuLL4',
			'note' => self::PAYLOAD,
			'page' => 2,
			'nested' => ['q' => '<b>x</b>'],
		]);

		$this->assertSame('ChIJH4gGtHVyAHwR0qC3R8DuLL4', $out['place_id'], 'a clean id must be forwarded verbatim');
		$this->assertStringNotContainsString('<img', $out['note']);
		$this->assertSame(2, $out['page'], 'a numeric param must stay numeric');
		$this->assertStringNotContainsString('<b>', $out['nested']['q']);
	}

	/**
	 * `sources/*` is the path where the relay itself echoes the submitted id
	 * back (CanSendSourcesResponse), so what leaves here has to be clean too.
	 * Asserted on what actually reaches the relay, since no state observes it.
	 */
	public function test_params_reaching_the_sources_route_are_sanitised(): void
	{
		$provider = self::provider();
		$recorder = new class {
			/** @var array<string, mixed> */
			public $args = [];

			public function call($endpoint, $args = [], $method = 'GET', $flag = false)
			{
				$this->args = $args;
				return ['success' => true, 'data' => []];
			}
		};
		self::injectRelay($provider, $recorder);

		$provider->getSourcesInfo([
			'place_id' => 'https://www.trustpilot.com/review/www.nike.com',
			'note' => self::PAYLOAD,
		]);

		$this->assertStringNotContainsString('<img', $recorder->args['note']);
		$this->assertSame(
			'https://www.trustpilot.com/review/www.nike.com',
			$recorder->args['place_id'],
			'a Trustpilot URL id must reach the relay byte for byte'
		);
	}

	/**
	 * The same path legitimately sends '' (the Trustpilot key probe,
	 * SMASH-1973) and 'XXX' as sentinels, so it must NOT get the place_id
	 * allow-list — that would break the key probe this codebase already fixed.
	 */
	public function test_the_sources_route_still_accepts_its_sentinel_ids(): void
	{
		foreach (['', 'XXX'] as $sentinel) {
			$provider = self::provider();
			$recorder = new class {
				/** @var array<string, mixed> */
				public $args = [];

				public function call($endpoint, $args = [], $method = 'GET', $flag = false)
				{
						$this->args = $args;
						return ['success' => true, 'data' => []];
				}
			};
			self::injectRelay($provider, $recorder);

			$provider->getSourcesInfo(['place_id' => $sentinel]);

			$this->assertSame(
				$sentinel,
				$recorder->args['place_id'],
				'sentinel must survive: ' . var_export($sentinel, true)
			);
		}
	}

	/**
	 * Guard 2 at the call site, not the helper. These drive `getAllReviews()` itself — the
	 * route the Wordfence proof-of-concept hit — because a helper can be
	 * perfectly tested while nothing calls it. A probe during review proved
	 * exactly that: deleting the guard from this method left the suite green.
	 *
	 * Uses this branch's own SBR_Test_Halt terminator shim, so there is one
	 * mechanism for driving a handler that responds and exits, not two.
	 */
	public function test_getallreviews_never_forwards_a_hostile_place_id(): void
	{
		$provider = self::provider();
		$recorder = self::relayRecorder();
		self::injectRelay($provider, $recorder);

		try {
			$provider->getAllReviews(self::request(['place_id' => self::PAYLOAD]));
			$this->fail('a malformed place_id must be refused before the relay call');
		} catch (\SBR_Test_Halt $halt) {
			$this->assertSame('wp_send_json_error', $halt->getMessage());
			$this->assertSame(400, $halt->status);
		}

		$this->assertFalse($recorder->called, 'the relay must not be called at all');
	}

	public function test_getallreviews_forwards_a_clean_id_and_sanitises_the_rest(): void
	{
		$provider = self::provider();
		$recorder = self::relayRecorder();
		self::injectRelay($provider, $recorder);

		try {
			$provider->getAllReviews(self::request([
				'place_id' => 'ChIJH4gGtHVyAHwR0qC3R8DuLL4',
				'note' => self::PAYLOAD,
				'page' => 2,
			]));
			$this->fail('a clean request must reach the relay and respond');
		} catch (\SBR_Test_Halt $halt) {
			$this->assertSame('wp_send_json', $halt->getMessage(), 'the relay response must be sent back');
		}

		$this->assertTrue($recorder->called, 'the relay must be called for a clean id');
		$this->assertSame(
			'ChIJH4gGtHVyAHwR0qC3R8DuLL4',
			$recorder->args['place_id'],
			'a clean id must be forwarded verbatim'
		);
		$this->assertStringNotContainsString('<img', $recorder->args['note'], 'other params must be stripped');
		$this->assertSame(2, $recorder->args['page'], 'a numeric param must stay numeric');
	}

	/** A Trustpilot URL id must survive the call site too, not just the helper. */
	public function test_getallreviews_forwards_a_trustpilot_url_id(): void
	{
		$provider = self::provider();
		$recorder = self::relayRecorder();
		self::injectRelay($provider, $recorder);

		$url = 'https://www.trustpilot.com/review/www.nike.com';

		try {
			$provider->getAllReviews(self::request(['place_id' => $url]));
		} catch (\SBR_Test_Halt $halt) {
			$this->assertSame('wp_send_json', $halt->getMessage());
		}

		$this->assertTrue($recorder->called, 'a Trustpilot URL id must not be refused');
		$this->assertSame($url, $recorder->args['place_id']);
	}
}
