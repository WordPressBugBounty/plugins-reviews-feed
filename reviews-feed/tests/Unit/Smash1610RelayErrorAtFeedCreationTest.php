<?php

namespace SmashBalloon\Reviews\Tests\Unit;

use PHPUnit\Framework\TestCase;
use SmashBalloon\Reviews\Common\Feed as CommonFeed;
use SmashBalloon\Reviews\Common\RemoteRequest;

/**
 * SMASH-1610: a relay refusal (e.g. freeReviewsLimitExceeded, HTTP 429) reaches Feed::api_request() as the
 * bare error envelope SBRelay::call() returns, with no `data` key, and used to be dropped silently, so a new
 * feed rendered the generic "No Posts Found". Drives the real api_request()/update_posts_cache() with the
 * relay body mocked at the HTTP shim.
 */
class Smash1610RelayErrorAtFeedCreationTest extends TestCase
{
	/** Relay body captured on staging for a quota-exhausted Google fetch (ticket evidence). */
	private const LIMIT_BODY = '{"message":"Cannot fetch reviews, You have reached the maximum free reviews.","success":false,'
		. '"data":{"id":"freeReviewsLimitExceeded","type":"reviews","code":429,"source":"ChIJFTrs68AOSUcRgsTW-sRzwZY",'
		. '"provider":"google","success":false}}';

	private const DIRECTIONS = 'Troubleshoot by visiting <a href="https://smashballoon.com/doc/reviews-feed-error-message-reference/?reviews&utm_campaign=reviews-pro&utm_source=feed&utm_medium=apierror&utm_content=Error%20Message%20Reference" target="_blank" rel="noopener noreferrer">error message reference page</a>.';

	/** @var mixed */
	private $saved_body;
	/** @var mixed */
	private $saved_code;
	/** @var mixed */
	private $saved_error;
	/** @var mixed */
	private $saved_options;

	protected function setUp(): void
	{
		parent::setUp();
		global $wp_http_body_mock, $wp_http_response_code_mock, $wp_http_error_mock, $wp_options_mock;
		$this->saved_body    = $wp_http_body_mock;
		$this->saved_code    = $wp_http_response_code_mock;
		$this->saved_error   = $wp_http_error_mock;
		$this->saved_options = $wp_options_mock;
		$this->reset_memo();
	}

	protected function tearDown(): void
	{
		global $wp_http_body_mock, $wp_http_response_code_mock, $wp_http_error_mock, $wp_options_mock;
		$wp_http_body_mock          = $this->saved_body;
		$wp_http_response_code_mock = $this->saved_code;
		$wp_http_error_mock         = $this->saved_error;
		$wp_options_mock            = $this->saved_options;
		$this->reset_memo();
		parent::tearDown();
	}

	private function reset_memo(): void
	{
		$memo = new \ReflectionProperty(RemoteRequest::class, 'memo');
		$memo->setAccessible(true);
		$memo->setValue(null, []);
	}

	private function relay_answers(string $body, int $code): void
	{
		global $wp_http_body_mock, $wp_http_response_code_mock, $wp_http_error_mock;
		$wp_http_body_mock          = $body;
		$wp_http_response_code_mock = $code;
		$wp_http_error_mock         = null;
	}

	/** Trustpilot: no API-key cap and no free-retriever gate, so the request reaches the relay. */
	private function source(string $business = 'acme.example'): array
	{
		return [
			'provider'   => 'trustpilot',
			'account_id' => 'tp-' . $business,
			'name'       => 'Acme <b>Ltd</b>',
			'business'   => $business,
			'info'       => [],
		];
	}

	/**
	 * A Feed with the private collaborators api_request() reads, without the constructor's DB work.
	 *
	 * @param array<int, array<string, mixed>> $db_posts   What posts_from_db() returns.
	 * @param array<int, array<string, mixed>> $sources    The feed's sources; one Trustpilot source by default.
	 * @param bool                             $first_only Only the first source reaches the relay; the rest return nothing.
	 */
	private function feed(array $db_posts = [], array $sources = [], bool $first_only = false): CommonFeed
	{
		$feed = new class ($db_posts, $first_only) extends CommonFeed {
			/** @var array<int, array<string, mixed>> */
			private $db_posts;
			/** @var bool */
			private $first_only;

			public function __construct(array $db_posts, bool $first_only)
			{
				$this->db_posts   = $db_posts;
				$this->first_only = $first_only;
			}

			public function get_remote_posts($settings)
			{
				return $this->first_only ? $this->api_request([ $settings['sources'][0] ]) : parent::get_remote_posts($settings);
			}

			public function posts_from_db()
			{
				return $this->db_posts;
			}

			public function update_cache($posts)
			{
			}

			public function maybe_encrypt_cached_posts($posts)
			{
				return $posts;
			}
		};

		$set = static function (string $name, $value) use ($feed): void {
			$prop = new \ReflectionProperty(CommonFeed::class, $name);
			$prop->setAccessible(true);
			$prop->setValue($feed, $value);
		};
		$set('settings', [ 'sources' => $sources !== [] ? $sources : [ $this->source() ], 'apiCallLanguage' => '' ]);
		$set('statuses', [ 'from_cache' => false, 'post_found_before_filter' => false, 'errors' => [] ]);
		$set('feed_id', 7);
		$set('providers_languages', [ 'facebook', 'google' ]);
		$set('providers_no_media', []);

		return $feed;
	}

	public function test_a_quota_refusal_is_recorded_with_its_id_and_our_message(): void
	{
		$this->relay_answers(self::LIMIT_BODY, 429);
		$feed = $this->feed();

		$data = $feed->api_request([ $this->source() ]);

		$this->assertSame([], $data, 'A refused source contributes no review set.');
		$relay = $feed->get_relay_errors();
		$this->assertCount(1, $relay);
		$this->assertSame('freeReviewsLimitExceeded', $relay[0]['id']);
		$this->assertStringContainsString('reached the number of reviews', $relay[0]['message']);
		$this->assertStringNotContainsString('API key', $relay[0]['message'], 'No key advice: not every provider has a key field.');
		$this->assertStringContainsString('Acme Ltd', $relay[0]['message'], 'Names the source, markup stripped.');
		$this->assertStringNotContainsString('<', $relay[0]['message']);
		$this->assertArrayNotHasKey('actionUrl', $relay[0], 'No Settings link (SMASH-1610 option A).');
	}

	/** The site's own HTTP failing never reaches our relay, so only its owner can fix it: shown (SITE_CONNECTION_IDS). */
	public function test_an_unreachable_relay_reuses_the_message_sbrelay_wrote(): void
	{
		global $wp_http_error_mock;
		$wp_http_error_mock = new \WP_Error('http_request_failed', 'cURL error 28');
		$feed = $this->feed();

		$feed->api_request([ $this->source('unreachable.example') ]);

		$relay = $feed->get_relay_errors();
		$this->assertCount(1, $relay);
		$this->assertSame('relayUnreachable', $relay[0]['id']);
		$this->assertStringContainsString("Couldn't reach the reviews server", $relay[0]['message']);
	}

	/** The relay answering 5xx is ours to monitor: hidden from the client. */
	public function test_a_relay_server_error_is_not_shown_to_the_client(): void
	{
		$this->relay_answers('<html>502 Bad Gateway</html>', 502);
		$feed = $this->feed();

		$feed->api_request([ $this->source('down.example') ]);

		$this->assertSame([], $feed->get_relay_errors());
		$this->assertSame([], $feed->get_errors());
	}

	public function test_an_unknown_refusal_names_its_cleaned_id(): void
	{
		$this->relay_answers('{"success":false,"data":{"id":"weird Id!\"","success":false}}', 403);
		$feed = $this->feed();

		$feed->api_request([ $this->source('weird.example') ]);

		$relay = $feed->get_relay_errors();
		$this->assertCount(1, $relay);
		$this->assertSame('weirdId', $relay[0]['id']);
		$this->assertStringContainsString('(weirdId)', $relay[0]['message']);
	}

	/**
	 * SMASH-1787 gap 1 / SMASH-2789: a licence refusal says what to do, keyed by the relay's fixed `licenseIssue`
	 * strings (LimitReviewsRequest::limitReviewsLicense), never by echoing them.
	 *
	 * @return array<string, array{0: string|null, 1: string, 2: string}>
	 */
	public static function licence_refusals(): array
	{
		return [
			'expired'     => [ 'License is expired', 'license has expired', 'If you have already renewed' ],
			'deactivated' => [ 'License is deactivated for this website', "isn't active on this site", 'click Deactivate if you see it, then Activate' ],
			'unknown'     => [ 'Unknow License issue', "couldn't confirm your license", 'click Deactivate if you see it, then Activate' ],
			'missing'     => [ null, "couldn't confirm your license", 'click Deactivate if you see it, then Activate' ],
			'unexpected'  => [ '<b>RELAY-WORDING</b>', "couldn't confirm your license", 'click Deactivate if you see it, then Activate' ],
		];
	}

	/** The editor message for a reviewsLicenseNotValid refusal carrying $issue (and $code, when the relay sends one). */
	private function licence_refusal_message(?string $issue, ?string $code = null): string
	{
		$data = [ 'id' => 'reviewsLicenseNotValid', 'type' => 'reviews', 'code' => 403, 'provider' => 'trustpilot', 'success' => false ];
		if ($issue !== null) {
			$data['licenseIssue'] = $issue;
		}
		if ($code !== null) {
			$data['licenseIssueCode'] = $code;
		}
		$this->relay_answers((string) json_encode([ 'success' => false, 'data' => $data ]), 403);
		$feed = $this->feed();

		$feed->api_request([ $this->source('licence.example') ]);

		$relay = $feed->get_relay_errors();
		$this->assertCount(1, $relay);
		$this->assertSame('reviewsLicenseNotValid', $relay[0]['id']);
		$this->assertStringNotContainsString('(reviewsLicenseNotValid)', $relay[0]['message'], 'No bare error code.');
		$this->assertStringNotContainsString('RELAY-WORDING', $relay[0]['message'], 'The relay string is never echoed.');

		return $relay[0]['message'];
	}

	/**
	 * Pro: the licence box is on Settings > General and Clear All Caches on Settings > Feeds, so the copy names both.
	 *
	 * @dataProvider licence_refusals
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_a_licence_refusal_says_why_and_what_to_do(?string $issue, string $why, string $todo): void
	{
		define('SBR_PRO', true);
		$this->local_licence('qa-key', 'valid');

		$message = $this->licence_refusal_message($issue);

		$this->assertStringContainsString($why, $message);
		$this->assertStringContainsString($todo, $message);
		$this->assertStringContainsString('Reviews Feed > Settings. On the General tab, under License Key,', $message);
		$this->assertStringContainsString('open the Feeds tab and click Clear All Caches', $message);
	}

	/**
	 * SMASH-2794: the relay's `licenseIssueCode` decides the advice when present; the `licenseIssue` text is the
	 * fallback for a relay that predates the code. Each row's text contradicts its code where it can, so a row
	 * only passes when the code is the one being read.
	 *
	 * @return array<string, array{0: string|null, 1: string|null, 2: string, 3: string}>
	 */
	public static function licence_codes(): array
	{
		return [
			'expired code, reworded text'      => [ 'Your licence ran out', 'expired', 'license has expired', 'If you have already renewed' ],
			'deactivated code beats the text'  => [ 'License is expired', 'deactivated', "isn't active on this site", 'click Deactivate if you see it, then Activate' ],
			'unknown code beats the text'      => [ 'License is expired', 'unknown', "couldn't confirm your license", 'click Deactivate if you see it, then Activate' ],
			'code only, no text'               => [ null, 'deactivated', "isn't active on this site", 'click Deactivate if you see it, then Activate' ],
			'older relay: no code, text maps'  => [ 'License is deactivated for this website', null, "isn't active on this site", 'click Deactivate if you see it, then Activate' ],
			'unrecognised code: text decides'  => [ 'License is expired', 'suspended', 'license has expired', 'If you have already renewed' ],
			'unrecognised code, unknown text'  => [ 'Something new', 'suspended', "couldn't confirm your license", 'click Deactivate if you see it, then Activate' ],
			'empty code: text decides'         => [ 'License is deactivated for this website', '', "isn't active on this site", 'click Deactivate if you see it, then Activate' ],
		];
	}

	/**
	 * @dataProvider licence_codes
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_the_licence_issue_code_is_preferred_over_the_text(?string $issue, ?string $code, string $why, string $todo): void
	{
		define('SBR_PRO', true);
		$this->local_licence('qa-key', 'valid');

		$message = $this->licence_refusal_message($issue, $code);

		$this->assertStringContainsString($why, $message);
		$this->assertStringContainsString($todo, $message);
		$this->assertStringNotContainsString('suspended', $message, 'The relay code is never echoed.');
	}

	/**
	 * A code that is not a string (a malformed envelope) is ignored, never cast into a match.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_a_non_string_code_falls_back_to_the_text(): void
	{
		define('SBR_PRO', true);
		$this->local_licence('qa-key', 'valid');
		$data = [ 'id' => 'reviewsLicenseNotValid', 'success' => false, 'licenseIssue' => 'License is expired', 'licenseIssueCode' => [ 'deactivated' ] ];
		$this->relay_answers((string) json_encode([ 'success' => false, 'data' => $data ]), 403);
		$feed = $this->feed();

		$feed->api_request([ $this->source('licence.example') ]);

		$relay = $feed->get_relay_errors();
		$this->assertCount(1, $relay);
		$this->assertStringContainsString('license has expired', $relay[0]['message']);
	}

	/** The plugin's own licence state, which decides whether Settings is in the menu (check_license_valid()). */
	private function local_licence(string $key, string $status): void
	{
		global $wp_options_mock;
		$wp_options_mock['sbr_settings'] = [ 'license_key' => $key, 'license_status' => $status ];
	}

	/**
	 * Local licence states where check_license_valid() fails: no key, a key the server marked invalid, and a key kept
	 * after Deactivate with an empty status (LicenseManagerService::clear_local_license_state()).
	 *
	 * @return array<string, array{0: string, 1: string, 2: string|null}>
	 */
	public static function local_licences_without_settings(): array
	{
		return [
			'no key, expired'          => [ '', '', 'License is expired' ],
			'invalid key, deactivated' => [ 'qa-key', 'invalid', 'License is deactivated for this website' ],
			'deactivated key, unknown' => [ 'qa-key', '', 'Unknow License issue' ],
			'no key, missing issue'    => [ '', '', null ],
		];
	}

	/**
	 * Pro with no valid local licence: Settings is not in the menu (SBR_Settings_Builder add_to_menu), and All Feeds
	 * shows the key field instead (DashboardScreen.js mirrors check_license_valid()), so the advice names that screen.
	 *
	 * @dataProvider local_licences_without_settings
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_on_pro_without_a_valid_local_licence_the_advice_names_the_key_screen(string $key, string $status, ?string $issue): void
	{
		define('SBR_PRO', true);
		$this->local_licence($key, $status);

		$message = $this->licence_refusal_message($issue);

		$this->assertStringContainsString("Your license isn't active in the plugin on this site", $message);
		$this->assertStringContainsString('go to Reviews Feed > All Feeds, check or paste your key under Activate your plugin to get started, and click Activate.', $message);
		$this->assertStringContainsString('After that, go to Reviews Feed > Settings, open the Feeds tab and click Clear All Caches.', $message);
		$this->assertStringNotContainsString('On the General tab', $message, 'Settings is hidden until the licence is active.');
	}

	/**
	 * Free has no Activate or Deactivate (ManageLicenseKeyFree.js), only a key field and Install Pro, yet the relay
	 * refuses on the licence row stored for the site, so a site moved from Pro back to Free can still get this.
	 *
	 * @dataProvider licence_refusals
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_on_free_a_licence_refusal_gives_steps_free_can_follow(?string $issue): void
	{
		$this->assertFalse(defined('SBR_PRO'), 'Free edition.');

		$message = $this->licence_refusal_message($issue);

		$this->assertStringContainsString('still linked to a Reviews Feed Pro license', $message);
		$this->assertStringContainsString('on the General tab, and click Install Pro', $message);
		$this->assertStringNotContainsString('Activate', $message, 'Free has no Activate button.');
		$this->assertStringContainsString('open the Feeds tab and click Clear All Caches', $message);
	}

	public function test_an_id_with_nothing_usable_still_counts_as_a_refusal(): void
	{
		$this->relay_answers('{"success":false,"data":{"id":"!!!","success":false}}', 403);
		$feed = $this->feed();

		$feed->api_request([ $this->source('bang.example') ]);

		$relay = $feed->get_relay_errors();
		$this->assertCount(1, $relay);
		$this->assertSame('relayError', $relay[0]['id']);
	}

	/** An envelope that says it succeeded is not a refusal, even without `data`. */
	public function test_a_successful_envelope_without_data_is_not_a_refusal(): void
	{
		$this->relay_answers('{"success":true,"id":"oddButOk"}', 200);
		$feed = $this->feed();

		$feed->api_request([ $this->source('odd.example') ]);

		$this->assertSame([], $feed->get_relay_errors());
	}

	/** BC: a normal payload records nothing and is passed through as before. */
	public function test_a_successful_fetch_records_no_relay_error(): void
	{
		$this->relay_answers('{"success":true,"data":{"reviews":[{"text":"Great","rating":5}]}}', 200);
		$feed = $this->feed();

		$data = $feed->api_request([ $this->source('ok.example') ]);

		$this->assertSame([], $feed->get_relay_errors());
		$this->assertSame([], $feed->get_errors());
		$this->assertCount(1, $data);
		$this->assertSame('Great', $data[0]['data']['reviews'][0]['text']);
	}

	/** BC: the existing `data.error` path still reports, and is not mistaken for a relay refusal. */
	public function test_the_data_error_shape_keeps_its_old_error(): void
	{
		$this->relay_answers('{"success":true,"data":{"error":"Something upstream"}}', 200);
		$feed = $this->feed();

		$feed->api_request([ $this->source('legacy.example') ]);

		$this->assertSame([], $feed->get_relay_errors());
		$this->assertCount(1, $feed->get_errors());
		$this->assertArrayNotHasKey('error_id', $feed->get_errors()[0]);
	}

	/** BC: the `data.error` text and directions stay byte-identical now that both branches share the helpers. */
	public function test_the_data_error_text_is_unchanged(): void
	{
		$this->relay_answers('{"success":true,"data":{"error":"Something upstream"}}', 200);
		$feed = $this->feed();

		$feed->api_request([ $this->source('legacy.example') ]);

		$error = $feed->get_errors()[0];
		$this->assertSame(
			'An error has occurred when fetching new reviews<br><br>This is affecting the source Acme Ltd for trustpilot. New reviews will not be fetched until this is resolved.<br><br>',
			$error['message']
		);
		$this->assertSame(self::DIRECTIONS, $error['directions']);
	}

	public function test_a_refusal_uses_the_same_directions(): void
	{
		$this->relay_answers(self::LIMIT_BODY, 429);
		$feed = $this->feed();

		$feed->api_request([ $this->source() ]);

		$this->assertSame(self::DIRECTIONS, $feed->get_errors()[0]['directions']);
	}

	public function test_an_empty_feed_after_a_refusal_does_not_claim_no_reviews(): void
	{
		$this->relay_answers(self::LIMIT_BODY, 429);
		$feed = $this->feed();

		$this->assertSame([], $feed->update_posts_cache());

		$messages = array_column($feed->get_errors(), 'message');
		$this->assertCount(1, $messages, 'Only the relay reason, no generic "No Posts Found".');
		$this->assertStringNotContainsString('No Posts Found', implode(' ', $messages));
	}

	/** Mixed feed: one source refused, the other empty. The refusal must not hide the other source's reason. */
	public function test_a_mixed_feed_keeps_no_posts_found_beside_the_refusal(): void
	{
		$this->relay_answers(self::LIMIT_BODY, 429);
		$feed = $this->feed([], [ $this->source('refused.example'), $this->source('empty.example') ], true);

		$feed->update_posts_cache();

		$this->assertCount(1, $feed->get_relay_errors(), 'Only the first source was refused.');
		$this->assertStringContainsString('No Posts Found', implode(' ', array_column($feed->get_errors(), 'message')));
	}

	/** Every source refused: only the refusals, no generic "No Posts Found". */
	public function test_a_feed_with_every_source_refused_does_not_claim_no_reviews(): void
	{
		$this->relay_answers(self::LIMIT_BODY, 429);
		$feed = $this->feed([], [ $this->source('one.example'), $this->source('two.example') ]);

		$feed->update_posts_cache();

		$this->assertCount(2, $feed->get_relay_errors());
		$this->assertStringNotContainsString('No Posts Found', implode(' ', array_column($feed->get_errors(), 'message')));
	}

	/** A provider failure is hidden, and it still counts as the reason the feed is empty: no "No Posts Found" either. */
	public function test_an_empty_feed_after_a_provider_failure_shows_the_client_nothing(): void
	{
		$this->relay_answers('{"success":false,"data":{"id":"reviewsSourceNotCreated"}}', 404);
		$feed = $this->feed();

		$this->assertSame([], $feed->update_posts_cache());
		$this->assertSame([], $feed->get_errors());
	}

	/** BC: a genuinely empty source still says "No Posts Found". */
	public function test_an_empty_feed_without_a_refusal_still_says_no_posts_found(): void
	{
		$this->relay_answers('{"success":true,"data":{"reviews":[]}}', 200);
		$feed = $this->feed();

		$feed->update_posts_cache();

		$this->assertSame([], $feed->get_relay_errors());
		$this->assertStringContainsString('No Posts Found', implode(' ', array_column($feed->get_errors(), 'message')));
	}

	/** The feed cache stores errors as JSON and set_errors() restores them; the relay error must survive that. */
	public function test_relay_errors_survive_the_feed_cache_round_trip(): void
	{
		$this->relay_answers(self::LIMIT_BODY, 429);
		$feed = $this->feed();
		$feed->api_request([ $this->source() ]);

		$cached = json_decode((string) json_encode($feed->get_errors()), true);
		$fresh  = $this->feed();
		$fresh->set_errors($cached);

		$this->assertSame($feed->get_relay_errors(), $fresh->get_relay_errors());
	}

	/**
	 * Every endpoint that hands the feed editor a fresh post set must hand it the relay errors too, or the
	 * editor's notice disagrees with the posts it just replaced (the editor stores [] when the key is absent).
	 * Source-level because these AJAX handlers echo and die; the behaviour is covered on the customizer side.
	 *
	 * @return array<string, array{0: string, 1: string}>
	 */
	public static function editor_post_endpoints(): array
	{
		return [
			'initial editor data' => [ 'class/Common/Builder/SBR_Feed_Builder.php', 'customizer_feed_data' ],
			'fly preview'         => [ 'class/Common/Builder/SBR_Feed_Saver_Manager.php', 'feed_customizer_fly_preview' ],
			'save with posts'     => [ 'class/Common/Builder/SBR_Feed_Saver_Manager.php', 'builder_update' ],
		];
	}

	/** @dataProvider editor_post_endpoints */
	public function test_each_editor_post_endpoint_returns_relay_errors(string $file, string $method): void
	{
		$body = \SbrPhpSource::method_body((string) file_get_contents(__DIR__ . '/../../' . $file), $method);

		$this->assertNotSame('', $body, "{$method}() must exist");
		$this->assertStringContainsString("'relayErrors'", $body, "{$method}() returns posts to the editor, so it must return relayErrors too.");
		$this->assertStringContainsString('get_relay_errors()', $body);
	}
}
