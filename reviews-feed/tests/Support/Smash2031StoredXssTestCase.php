<?php

namespace SmashBalloon\Reviews\Tests\Unit\Smash2031;

use PHPUnit\Framework\TestCase;
use ReflectionClass;
use SmashBalloon\Reviews\Common\Integrations\Providers\BaseProvider;
use SmashBalloon\Reviews\Common\Integrations\Providers\Google;
use SmashBalloon\Reviews\Common\Integrations\SBRelay;
use SmashBalloon\Reviews\Common\Util;

/**
 * SMASH-2031 — unauthenticated stored XSS landing on Reviews Feed > Support.
 *
 * Reported by Wordfence 2026-09-02 against 2.11.0. The chain, each link verified
 * against the tag before this fix:
 *
 *   1. BaseProvider::registerRestEndpoint() published GET /SBR/v1/reviews/{provider}
 *      with permission_callback => '__return_true'
 *   2. getAllReviews() forwarded every request param to the relay untouched
 *   3. the relay echoes the caller's place_id back inside its error envelope
 *      (sb-relay app/Traits/CanSendSourcesResponse.php:30)
 *   4. SBRelay::call() passed that envelope to log_error() as-is, persisting it
 *      in the `sbr_errors` option (last 20 entries, so it sticks)
 *   5. Util::get_settings_page_errors() concatenated json_encode($error) into an
 *      HTML string — json_encode() leaves < and > alone without JSON_HEX_TAG
 *   6. the shared customizer renders that string with dangerouslySetInnerHTML
 *      (SupportPage.js:297), so it executed in the admin's session
 *
 * Four guards close this, matching the CHANGELOG's numbering: (1) the route
 * needs a capability, (2) parameters are checked before the relay call,
 * (3) nothing reaches the error log with markup in it, (4) the sink encodes.
 * Each is closed independently, so no single regression re-opens the hole.
 * Guard 4 is the one that also disarms an option poisoned before the update,
 * which is why it is asserted against a payload already sitting in storage
 * rather than one arriving through the endpoint.
 *
 * `errorsList` in the same page payload is NOT a second sink: SupportPage.js
 * renders those fields as React text nodes ({error?.id} etc.), which React
 * escapes. Verified at customizer SupportPage.js:494-527 — the only
 * dangerouslySetInnerHTML fed by error data is supportInfo.
 */
abstract class Smash2031StoredXssTestCase extends TestCase
{
	/** The Wordfence proof-of-concept payload, as it arrives in place_id. */
	protected const PAYLOAD = '<img src=x onerror=alert(document.domain)>';

	/**
	 * The bootstrap's mock state is shared across the whole suite, so this file
	 * borrows it and puts it back rather than wiping it. Clobbering it in
	 * tearDown made the suite order-dependent: under `--order-by=random` this
	 * file perturbed Smash782ExternalRefreshCronTest into "Undefined array key"
	 * warnings, which a default-order run never showed.
	 *
	 * @var array<string, mixed>
	 */
	private $saved_state = [];

	protected function setUp(): void
	{
		parent::setUp();
		require_once dirname(__DIR__, 2) . '/class/sbr-functions.php';

		global $wp_options_mock;
		$this->saved_state = [
			'options' => $wp_options_mock,
			'globals' => [],
		];
		foreach (['sbr_test_user_logged_in', 'sbr_test_user_can'] as $key) {
			$this->saved_state['globals'][$key] = array_key_exists($key, $GLOBALS)
				? ['set' => true, 'value' => $GLOBALS[$key]]
				: ['set' => false, 'value' => null];
		}

		$wp_options_mock = [];
		$GLOBALS['sbr_test_user_logged_in'] = false;
		$GLOBALS['sbr_test_user_can'] = false;
	}

	protected function tearDown(): void
	{
		global $wp_options_mock;
		$wp_options_mock = $this->saved_state['options'];

		foreach ($this->saved_state['globals'] as $key => $prior) {
			if ($prior['set']) {
				$GLOBALS[$key] = $prior['value'];
			} else {
				unset($GLOBALS[$key]);
			}
		}

		// One test below seeds mt_srand() for a reproducible fuzz corpus, and
		// PHPUnit runs the suite in one process — so without this every later test
		// inherits that fixed seed. Nothing else here reaches for mt_rand() today,
		// which is exactly what makes it the kind of thing that surfaces later as
		// "only fails in the full run".
		mt_srand();

		parent::tearDown();
	}

	/**
	 * What the Support page actually does to the string, asserted in one place:
	 * wp_localize_script() decodes entities, then the customizer hands the
	 * result to dangerouslySetInnerHTML. Only `</br>` may be live markup.
	 */
	protected function assertCannotOpenATagAtTheSink(string $output): void
	{
		$as_delivered = html_entity_decode($output, ENT_QUOTES, 'UTF-8');
		$body = str_replace('</br>', '', $as_delivered);

		$this->assertDoesNotMatchRegularExpression(
			'/<[a-zA-Z!\/]/',
			$body,
			'nothing may open a tag once wp_localize_script has decoded the blob'
		);
	}

	// ---------- helpers ----------

	/**
	 * Install a $wpdb whose get_results() returns the given source rows, and
	 * return a closure that puts the previous one back. $wpdb is process-wide,
	 * so it has to be restored or it leaks into every later test — the defect
	 * this file tripped over in FeedCacheUpdateServiceTest.
	 *
	 * @param array<int, array<string, string>> $rows
	 *
	 * @return callable(): void
	 */
	protected static function installSourceRows(array $rows): callable
	{
		global $wpdb;
		$previous = $wpdb;

		$wpdb = new class ($rows) {
			public $prefix = 'wp_';
			/** @var array<int, array<string, string>> */
			private $rows;

			public function __construct(array $rows)
			{
				$this->rows = $rows;
			}

			public function prepare($sql, ...$args)
			{
				return $sql;
			}

			public function get_results($sql, $output = null)
			{
				return $this->rows;
			}

			public function get_var($sql)
			{
				return count($this->rows);
			}

			public function esc_like($text)
			{
				return addcslashes((string) $text, '_%\\');
			}
		};

		return static function () use ($previous): void {
			global $wpdb;
			$wpdb = $previous;
		};
	}

	/** @param mixed $value */
	protected static function supportInfoText($value): string
	{
		$method = (new ReflectionClass(Util::class))->getMethod('support_info_text');
		$method->setAccessible(true);

		return (string) $method->invoke(null, $value);
	}

	/** Records whether the relay was called, and with what. */
	protected static function relayRecorder()
	{
		return new class {
			/** @var bool */
			public $called = false;
			/** @var array<string, mixed> */
			public $args = [];

			public function call($endpoint, $args = [], $method = 'GET', $flag = false)
			{
				$this->called = true;
				$this->args = $args;
				return ['success' => true, 'data' => ['reviews' => []]];
			}
		};
	}

	/**
	 * Stands in for WP_REST_Request: getAllReviews() only needs get_params().
	 *
	 * @param array<string, mixed> $params
	 *
	 * @return object
	 */
	protected static function request(array $params)
	{
		return new class ($params) {
			/** @var array<string, mixed> */
			private $params;

			public function __construct(array $params)
			{
				$this->params = $params;
			}

			public function get_params()
			{
				return $this->params;
			}
		};
	}

	/**
	 * Put a recorder in place of the real relay on a constructor-less provider.
	 *
	 * @param object $relay Stand-in exposing call().
	 */
	protected static function injectRelay(Google $provider, $relay): void
	{
		$property = new \ReflectionProperty(BaseProvider::class, 'relay');
		$property->setAccessible(true);
		$property->setValue($provider, $relay);
	}

	protected static function provider(): Google
	{
		// SBRelay's constructor reads options and would need a live WP; the
		// permission callback and the param guards touch no instance state.
		// Same constraint RelaySlowEndpointsTest documents.
		return (new ReflectionClass(Google::class))->newInstanceWithoutConstructor();
	}

	/** @param mixed $place_id */
	protected static function isValidPlaceId($place_id): bool
	{
		return (bool) self::callGuard(Google::class, 'is_valid_place_id', [$place_id]);
	}

	protected static function sanitizeRequestParams(array $params): array
	{
		return (array) self::callGuard(Google::class, 'sanitize_request_params', [$params]);
	}

	protected static function sanitizeErrorPayload(array $data): array
	{
		$method = (new ReflectionClass(SBRelay::class))->getMethod('sanitize_error_payload');
		$method->setAccessible(true);

		return (array) $method->invoke(
			(new ReflectionClass(SBRelay::class))->newInstanceWithoutConstructor(),
			$data
		);
	}

	/**
	 * @param array<int, mixed> $args
	 *
	 * @return mixed
	 */
	protected static function callGuard(string $class, string $method, array $args)
	{
		$reflection = (new ReflectionClass($class))->getMethod($method);
		$reflection->setAccessible(true);

		return $reflection->invokeArgs(null, $args);
	}
}
