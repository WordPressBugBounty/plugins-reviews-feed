<?php

namespace SmashBalloon\Reviews\Tests\Unit\Smash2031;

use SmashBalloon\Reviews\Common\Helpers\SBR_Error_Handler;
use SmashBalloon\Reviews\Common\Integrations\Providers\BaseProvider;
use SmashBalloon\Reviews\Common\Integrations\SBRelay;

/**
 * SMASH-2031, Guard 3: nothing reaches the error log with markup in it.
 *
 * One of the four guards that close the stored XSS on Reviews Feed > Support. The
 * chain, the PoC and the shared fixture are documented on Smash2031StoredXssTestCase;
 * Smash2031ChainTest asserts the four together.
 */
final class Smash2031StorageSanitisationTest extends Smash2031StoredXssTestCase
{
	public function test_relay_error_strings_are_stripped_before_storage(): void
	{
		$out = self::sanitizeErrorPayload([
			'id' => 'sourceConnectionError',
			'placeId' => self::PAYLOAD,
			'nested' => ['reason' => '<script>alert(1)</script>bad id'],
		]);

		$this->assertStringNotContainsString('<img', $out['placeId']);
		$this->assertStringNotContainsString('<script', $out['nested']['reason']);
		$this->assertSame('sourceConnectionError', $out['id'], 'a clean value must pass through unchanged');
	}

	/**
	 * SBR_Error_Handler::check_error() compares `code` and reads `provider`, and
	 * the Support page prints `success`. Sanitising must not retype them.
	 */
	public function test_non_string_fields_survive_sanitisation_untouched(): void
	{
		$out = self::sanitizeErrorPayload([
			'code' => 403,
			'success' => false,
			'ratio' => 1.5,
			'nothing' => null,
		]);

		$this->assertSame(403, $out['code']);
		$this->assertFalse($out['success']);
		$this->assertSame(1.5, $out['ratio']);
		$this->assertNull($out['nothing']);
	}

	/**
	 * Regression: the first cut of this fix used sanitize_text_field(), which
	 * also deletes every `%XX` sequence. It rewrote the stored `endpoint` to
	 * `website_url=httpssb-reviews-plugin.ddev.site` — corrupting the one field
	 * support reads, in the log they read it from. Found on a live relay error,
	 * not here, because the old bootstrap shim was trim(strip_tags()) and could
	 * not reproduce it; the shim is faithful now, so this test can hold.
	 */
	public function test_percent_encoding_in_a_stored_url_is_preserved(): void
	{
		$url = 'https://reviews.smashballoon.com/api/v1.0/reviews/google'
			. '?place_id=ChIJ123&website_url=https%3A%2F%2Fsb-reviews-plugin.ddev.site';

		$out = self::sanitizeErrorPayload(['endpoint' => $url]);

		$this->assertSame($url, $out['endpoint'], 'a diagnostic URL must survive sanitisation byte for byte');
		$this->assertStringContainsString('%3A%2F%2F', $out['endpoint']);
	}

	public function test_percent_encoding_in_a_forwarded_param_is_preserved(): void
	{
		$out = self::sanitizeRequestParams(['website_url' => 'https%3A%2F%2Fexample.test']);

		$this->assertSame('https%3A%2F%2Fexample.test', $out['website_url']);
	}

	/**
	 * Tag removal has to survive the usual evasions, since it is what lets the
	 * sanitiser preserve everything else. Each of these was run against the
	 * live WordPress function before being pinned here.
	 *
	 * @dataProvider tagEvasions
	 */
	public function test_tag_evasions_leave_nothing_that_can_open_a_tag(string $payload): void
	{
		$out = self::sanitizeErrorPayload(['apiMessage' => $payload])['apiMessage'];

		$this->assertDoesNotMatchRegularExpression(
			'/<[a-zA-Z!\/]/',
			$out,
			'nothing that can begin a tag may survive: ' . $payload
		);
	}

	/** @return array<string, array{0: string}> */
	public static function tagEvasions(): array
	{
		return [
			'plain' => ['<img src=x onerror=alert(1)>'],
			'unterminated' => ['<img src=x onerror=alert(1)'],
			'double bracket' => ['<<img src=x onerror=alert(1)>>'],
			'nested' => ['<im<script>g src=x onerror=alert(1)>'],
			'newline in tag' => ["<img\nsrc=x\nonerror=alert(1)>"],
			'case mix' => ['<IMG SRC=x OnErRoR=alert(1)>'],
			'script close' => ['abc</script><script>alert(1)</script>'],
		];
	}

	/**
	 * The guard that matters most for the future. Sanitising at the three
	 * SBRelay call sites only helps the callers that remember to; the option
	 * itself is the trust boundary, and log_error() is its only writer. A
	 * fourth writer already exists (SBR_New_Providers_Manager.php:2028), so
	 * this asserts the choke point rather than the call sites.
	 */
	public function test_the_error_log_writer_strips_markup_whoever_calls_it(): void
	{
		global $wp_options_mock;

		SBR_Error_Handler::log_error([
			'id' => 'someWriter',
			'code' => 500,
			'success' => false,
			'message' => self::PAYLOAD,
			'nested' => ['reason' => '<svg onload=alert(1)></svg>deep'],
		]);

		$stored = $wp_options_mock['sbr_errors'][0];

		$this->assertStringNotContainsString('<img', $stored['message']);
		$this->assertStringNotContainsString('<svg', $stored['nested']['reason']);
		$this->assertStringContainsString('deep', $stored['nested']['reason'], 'the prose around it survives');
		$this->assertSame(500, $stored['code'], 'code must stay an int for check_error()');
		$this->assertFalse($stored['success'], 'success must stay a bool');
	}

	/**
	 * update_errors() is public static and writes the option directly, so a
	 * caller that bypasses log_error() has to be covered too — that is why the
	 * guard sits here rather than in log_error().
	 */
	public function test_a_writer_bypassing_log_error_is_still_sanitised(): void
	{
		global $wp_options_mock;

		SBR_Error_Handler::update_errors([
			['id' => 'directWriter', 'code' => 500, 'message' => self::PAYLOAD],
		], 'no_merge');

		$stored = $wp_options_mock['sbr_errors'][0];

		$this->assertStringNotContainsString('<img', $stored['message']);
		$this->assertSame(500, $stored['code'], 'code must stay an int');
	}

	/** The logged endpoint URL must not lose its percent-encoding here either. */
	public function test_the_error_log_writer_preserves_a_percent_encoded_url(): void
	{
		global $wp_options_mock;

		$url = 'https://r.example.test/api?place_id=ChIJ123&website_url=https%3A%2F%2Fsb.test';
		SBR_Error_Handler::log_error(['id' => 'someWriter', 'endpoint' => $url]);

		$this->assertSame($url, $wp_options_mock['sbr_errors'][0]['endpoint']);
	}

	/**
	 * SBRelay still sanitises its own envelopes, so the two layers are
	 * independent — neither one being removed leaves the option unguarded.
	 */
	public function test_every_log_error_call_in_the_relay_is_sanitised(): void
	{
		$src = (string) file_get_contents(
			dirname(__DIR__, 3) . '/class/Common/Integrations/SBRelay.php'
		);

		// Two windows, because the sanitiser can legitimately appear on either
		// side: inline inside the argument, or on the line above where the
		// variable is reassigned from it (which is the form that also sanitises
		// the copy returned to callers). Matching only forwards read the correct
		// second form as a violation.
		preg_match_all('/log_error\(/', $src, $matches, PREG_OFFSET_CAPTURE);

		$this->assertNotEmpty($matches[0], 'SBRelay must still log relay errors');

		foreach ($matches[0] as $match) {
			$at     = (int) $match[1];
			$window = substr($src, max(0, $at - 260), 260 + 80);

			$this->assertStringContainsString(
				'sanitize_error_payload(',
				$window,
				'every log_error() in SBRelay must be handed a sanitised payload, at offset ' . $at
			);
		}
	}

	/**
	 * The envelope handed back to callers is sanitised too, not only the logged copy.
	 *
	 * `call()`'s return value reaches the browser: BaseProvider::getAllReviews()
	 * answers with `wp_send_json($response)`, `SbUtils.ajaxPost` reads
	 * `data.message` off it, and `Notice.js:26` renders that with
	 * dangerouslySetInnerHTML. Sanitising only the argument to log_error() closed
	 * the stored half of SMASH-2031 and left the reflected half open.
	 */
	public function test_the_envelope_returned_to_callers_is_sanitised_as_well(): void
	{
		global $wp_options_mock, $wp_http_response_code_mock, $wp_http_body_mock;

		$wp_http_response_code_mock = 400;
		$wp_http_body_mock = (string) wp_json_encode([
			'success' => false,
			'data'    => [
				'id'      => 'sourceNotFound',
				'code'    => 500,
				'message' => self::PAYLOAD,
			],
		]);

		// finally, not two lines after the call: if call() ever throws instead of
		// returning, these process-wide mocks would leak into whichever test runs
		// next — the same order-dependent flake this file's own class docblock is
		// about for mt_srand() and $wp_options_mock.
		try {
			$returned = ( new SBRelay() )->call('sources/info', [], 'GET', false);
		} finally {
			$wp_http_response_code_mock = null;
			$wp_http_body_mock = null;
		}

		// Proves the envelope actually arrived — an empty return would satisfy
		// every assertion below for the wrong reason.
		$this->assertSame('sourceNotFound', $returned['id'] ?? null);

		$this->assertStringNotContainsString('<img', (string) ( $returned['message'] ?? '' ));
		$this->assertStringNotContainsString('onerror', (string) ( $returned['message'] ?? '' ));

		// Non-strings survive: the Support page prints `code` as-is.
		$this->assertSame(500, $returned['code'] ?? null, 'code must stay an int');

		// And the stored half stays closed — one sanitise, both consumers.
		$stored = $wp_options_mock['sbr_errors'][0] ?? [];
		$this->assertStringNotContainsString('<img', (string) ( $stored['message'] ?? '' ));
	}
}
