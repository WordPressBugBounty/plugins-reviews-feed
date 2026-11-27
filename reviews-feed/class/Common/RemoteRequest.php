<?php

/**
 * Class RemoteRequest
 *
 * @since 1.0
 */

namespace SmashBalloon\Reviews\Common;

use SmashBalloon\Reviews\Common\Builder\SBR_Feed_Saver_Manager;
use SmashBalloon\Reviews\Common\Integrations\SBRelay;
use SmashBalloon\Reviews\Common\Services\SettingsManagerService;

/**
 * Summary of RemoteRequest
 */
class RemoteRequest
{
	public const BASE_URL = \SBR_RELAY_BASE_URL;

	/**
	 * Per-request memoization for relay fetches. Key = sha256 of the
	 * (endpoint, provider, place_id, type, slug, language, starsFilter,
	 * api_key) tuple — the same fields that determine the upstream response
	 * shape. Two callers within the SAME PHP request asking for the same
	 * (provider, place_id) collapse to ONE relay round-trip.
	 *
	 * Why this exists: SMASH-1360 Phase 2. The customizer-load path on
	 * `feed_customizer_fly_preview` and the Save path on `builder_update`
	 * both build a `Feed` and call `Feed::do_remote_requests()`, which can
	 * iterate the same source twice with subtly different `info` arrays
	 * (one carrying `relay_source_id`, one not). The relay-side cache (PR #84
	 * `UpstreamResponseCache`) catches these at the upstream-billable
	 * boundary, but they still cost the WP host a full HTTP roundtrip to
	 * the relay. This in-process memo skips even the WP-side roundtrip when
	 * the same data was already fetched milliseconds ago.
	 *
	 * Key INTENTIONALLY excludes `source_id` and any `info[*]` discriminators
	 * that don't reach upstream (matches the relay-side EXCLUDED_PARAMS
	 * design). The two URL shapes the wp_lhr_log captured on demo-wp2
	 * 2026-05-06 (`?source_id=N&place_id=X` vs `?place_id=X`) hash to the
	 * same memo key under this design.
	 *
	 * Lifetime: a single PHP request. Cleared automatically when PHP-FPM
	 * recycles the worker. Across requests, RelayResponseCache keeps clean
	 * successes for a few minutes (SMASH-2663). Bounded at 64 keys (typical Pro fleet has
	 * 1-30 sources per feed; we never need more than that in a single
	 * request).
	 *
	 * @var array<string, mixed>
	 */
	private static $memo = [];

	/**
	 * Memo cap — defensive upper bound so a pathological feed with hundreds
	 * of sources doesn't grow the static unbounded.
	 */
	private const MEMO_MAX_KEYS = 64;

	/** Option: gap key (gap_key()) => the time `since` was first sent (int), or GAP_CLOSED. SMASH-1161. */
	const GAP_OPTION = 'sbr_google_gap_fill';

	const GAP_CLOSED = 'closed';

	/** Stop sending `since` this long after the first one, filled or not (a relay without the backfill never says so). */
	const GAP_WINDOW_SECONDS = 2592000;

	/**
	 * Option: ['at' => when the Google key last went from none to set, 'key' => that key's hash]. SMASH-2888.
	 * Written only by record_google_key() and RecordGoogleKeyBaselineRoutine.
	 */
	const GOOGLE_KEY_OPTION = 'sbr_google_key_state';

	private $provider;

	private $args;

	private $endpoint;

	/**
	 * Summary of __construct
	 * @param mixed $provider
	 * @param mixed $args
	 * @param mixed $endpoint
	 */
	public function __construct($provider, $args, $endpoint = 'reviews')
	{
		$this->provider = $provider;
		$this->args     = $args;
		$this->endpoint = $endpoint;
	}

	/**
	 * Summary of fetch
	 * @return array|string
	 */
	public function fetch()
	{
		if (empty($this->args['business'])) {
			return '';
		}

		$business = $this->args['business'];

		// Build request args - always include place_id for fallback
		// If source_id is available, include it too (preferred - encoding-immune)
		// Relay middleware will use source_id first, fall back to place_id if needed
		$args = [
			'place_id' => $business,
		];

		if (!empty($this->args['info']['relay_source_id'])) {
			$args['source_id'] = (int) $this->args['info']['relay_source_id'];
		}

		// Add additional parameters
		$args = array_merge($args, $this->buildBaseArgs());

		// SMASH-1360 Phase 2: per-request memo — collapse identical
		// (provider, place_id) lookups within a single PHP request.
		// `source_id` is deliberately EXCLUDED from the memo key because
		// it's plugin-side tracking and doesn't change what upstream returns.
		$memo_key = $this->memo_key($args);
		if ($memo_key !== null && isset(self::$memo[$memo_key])) {
			return self::$memo[$memo_key];
		}

		// SMASH-2663: the same lookup from an earlier PHP request (the builder re-fetches every source per action).
		$slot   = $memo_key !== null && is_scalar($business) ? RelayResponseCache::slot($this->provider, (string) $business) : null;
		$cached = $memo_key !== null ? RelayResponseCache::get($slot, $this->provider, $memo_key) : null;
		if ($memo_key !== null && $cached !== null) {
			$this->remember($memo_key, $cached);
			return $cached;
		}

		$settings = new SettingsManagerService();
		$relay = new SBRelay($settings);

		$response = $relay->call($this->endpoint . '/' . $this->provider, $args, 'GET', true);

		if ($memo_key !== null) {
			$this->remember($memo_key, $response);
			RelayResponseCache::put($slot, $this->provider, $memo_key, $this->endpoint, $response);
		}

		if (isset($args['since']) && is_scalar($this->args['account_id'] ?? null)) {
			self::record_google_gap($this->gap_key((string) $this->args['account_id']), $response);
		}

		return $response;
	}

	/**
	 * Keep an answer in the per-request memo. Defensive cap: past the bound (a typical Pro feed has <30 sources ×
	 * 2 endpoints), drop the oldest half so a long-running PHP-FPM worker can't grow it unbounded.
	 *
	 * @param mixed $response
	 */
	private function remember(string $memo_key, $response): void
	{
		if (count(self::$memo) >= self::MEMO_MAX_KEYS) {
			self::$memo = array_slice(self::$memo, (int) (self::MEMO_MAX_KEYS / 2), null, true);
		}
		self::$memo[$memo_key] = $response;
	}

	/**
	 * SMASH-1161: a keyed Google fetch is Google's newest 5. Until the relay says the gap is filled, `since` is the
	 * first (keyless) import's newest review, and the relay fills the reviews between it and those 5.
	 */
	private function google_since(bool $keyed, ?string $api_key = null): ?int
	{
		if (!$keyed || $this->provider !== 'google' || $this->endpoint !== 'reviews' || empty($this->args['account_id']) || !is_scalar($this->args['account_id'])) {
			return null;
		}
		$account_id = (string) $this->args['account_id'];
		if (!self::google_gap_open($this->gap_key($account_id))) {
			return null;
		}
		$since = PostAggregator::first_import_newest_time($account_id);

		// SMASH-2888: a source first imported with the key already set has no keyless reviews, so no gap to fill.
		return $since !== null && self::had_keyless_import($account_id, $api_key) ? $since : null;
	}

	/**
	 * Was the source's first import made before the current Google key was set? Unknown counts as yes, which is what
	 * every keyed source got before SMASH-2888: no recorded state, a key changed by a build that doesn't record it,
	 * or rows older than `created_on`.
	 */
	private static function had_keyless_import(string $account_id, ?string $api_key): bool
	{
		$state = get_option(self::GOOGLE_KEY_OPTION, null);
		if (!is_array($state) || !is_int($state['at'] ?? null) || !is_string($state['key'] ?? null)) {
			return true;
		}
		if (!hash_equals($state['key'], self::google_key_hash($api_key))) {
			return true;
		}
		$first = PostAggregator::first_import_created_time($account_id);

		return $first === null || $first < $state['at'];
	}

	/** @param mixed $key */
	public static function google_key_hash($key): string
	{
		return is_string($key) && $key !== '' ? hash('sha256', $key) : '';
	}

	/**
	 * Keep GOOGLE_KEY_OPTION in step with a Google key save (SBR_Feed_Saver_Manager::update_provider_apikey(), the
	 * key's only writer). `at` moves only when a key arrives where there was none; a key swap or removal keeps it.
	 *
	 * @param mixed $old_key
	 * @param mixed $new_key
	 */
	public static function record_google_key($old_key, $new_key): void
	{
		$old   = self::google_key_hash($old_key);
		$new   = self::google_key_hash($new_key);
		$state = get_option(self::GOOGLE_KEY_OPTION, null);
		$at    = is_array($state) && is_int($state['at'] ?? null) ? $state['at'] : null;
		if ($at === null || ($old === '' && $new !== '')) {
			$at = time();
		}

		update_option(self::GOOGLE_KEY_OPTION, ['at' => $at, 'key' => $new], false);
	}

	/** A source's gap is per feed language: the relay walks and answers each language on its own. */
	private function gap_key(string $account_id): string
	{
		$language = $this->args['language'] ?? '';

		return is_string($language) && $language !== '' && $language !== 'default' ? $account_id . '|' . $language : $account_id;
	}

	/** @return array<string, int|string> */
	private static function google_gaps(): array
	{
		$gaps = get_option(self::GAP_OPTION, []);

		return is_array($gaps) ? $gaps : [];
	}

	/** Is this source's gap still to fill: never closed, and inside the window from the first `since`? */
	private static function google_gap_open(string $gap_key): bool
	{
		$state = self::google_gaps()[ $gap_key ] ?? null;

		return $state === null || (is_int($state) && time() - $state < self::GAP_WINDOW_SECONDS);
	}

	/**
	 * Closes the gap when the relay answers `gap_filled: true`; otherwise starts the window on the first `since`.
	 * Only a relay answer counts: an unreachable relay or an error envelope leaves the state as it was.
	 *
	 * @param mixed $response SBRelay::call()'s answer.
	 */
	private static function record_google_gap(string $gap_key, $response): void
	{
		if (!is_array($response) || ($response['success'] ?? null) !== true) {
			return;
		}
		$gaps  = self::google_gaps();
		$state = $gaps[ $gap_key ] ?? null;
		if (($response['data']['gap_filled'] ?? null) === true) {
			$gaps[ $gap_key ] = self::GAP_CLOSED;
		} elseif ($state === null) {
			$gaps[ $gap_key ] = time();
		} else {
			return;
		}

		update_option(self::GAP_OPTION, $gaps, false);
	}

	/**
	 * Forget a source's gap state in every language, so a source added again gets its own fill. SMASH-1161.
	 *
	 * @param mixed $account_id
	 */
	public static function forget_google_gap($account_id): void
	{
		if (!is_scalar($account_id)) {
			return;
		}
		$account_id = (string) $account_id;
		$gaps       = self::google_gaps();
		$kept       = array_filter(
			$gaps,
			static function ($key) use ($account_id) {
				return (string) $key !== $account_id && strpos((string) $key, $account_id . '|') !== 0;
			},
			ARRAY_FILTER_USE_KEY
		);
		if (count($kept) === count($gaps)) {
			return;
		}

		update_option(self::GAP_OPTION, $kept, false);
	}

	/**
	 * Build the memo key from the args that actually affect the upstream
	 * response. Returns null if the args contain non-scalar values (e.g.,
	 * an array under `info` that we'd hash unstably) — those bypass the
	 * memo and call upstream directly, mirroring the relay-side cache's
	 * conservative array-param policy.
	 *
	 * Public so unit tests can pin the contract.
	 *
	 * @param  array  $args  The post-buildBaseArgs() argument set passed to
	 *                       SBRelay::call().
	 * @return string|null   sha256 hex string, or null when args aren't
	 *                       safely hashable.
	 */
	public function memo_key(array $args): ?string
	{
		$relevant = $args;

		// Plugin-side tracking — NOT in upstream response shape.
		unset($relevant['source_id']);

		foreach ($relevant as $value) {
			if (is_array($value) || is_object($value)) {
				return null;
			}
		}

		ksort($relevant);

		return hash('sha256', $this->endpoint . '|' . $this->provider . '|' . http_build_query($relevant));
	}

	/**
	 * Test-only helper to flush the static memo between tests. PHPUnit
	 * doesn't reset class-level static state automatically; tests that
	 * exercise the memo need to call this in setUp/tearDown.
	 *
	 * Not part of the public plugin API — keep `@internal`.
	 *
	 * @internal
	 */
	public static function flush_memo(): void
	{
		self::$memo = [];
		RelayResponseCache::reset_request_state();
	}

	/**
	 * Build base arguments that are common to all requests
	 *
	 * @return array
	 */
	private function buildBaseArgs()
	{
		$args = [];

		if ($this->provider === 'wordpress.org') {
			// `info` is empty on a source row that never completed a fetch, so the
			// url can be absent. Reading it blind raised "Undefined array key".
			$info = isset($this->args['info']) && is_array($this->args['info']) ? $this->args['info'] : [];
			$wordpressorg_args = SBR_Feed_Saver_Manager::get_place_id_wordpressorg($info['url'] ?? null);
			$args['type'] = $wordpressorg_args['type'];
			$args['slug'] = $wordpressorg_args['slug'];
		}

		// SMASH-782 Phase 2 — RapidAPI providers (Airbnb, Booking, AliExpress)
		// validate a provider-specific id param at the controller level
		// (`property_id`/`hotel_id`/`item_id`). The relay's middleware reads
		// place_id for source lookup, but the controller's `$request->validate()`
		// requires the typed id and rejects the request with 422 when missing.
		// Forward the source's business id under the correct param name so
		// both validations pass. Mirrors the per-route alias logic in the
		// relay's NormalizesRapidAPIParameters trait.
		$rapidapi_id_param = [
			'airbnb'     => 'property_id',
			'booking'    => 'hotel_id',
			'aliexpress' => 'item_id',
		];
		if (
			isset($rapidapi_id_param[$this->provider])
			&& !empty($this->args['business'])
		) {
			$args[$rapidapi_id_param[$this->provider]] = (string) $this->args['business'];
		}

		if ($this->provider !== 'facebook') {
			$api_keys = get_option('sbr_apikeys', []);
			if (!empty($api_keys[$this->provider])) {
				$args['api_key'] = $api_keys[$this->provider];
			}
		} else {
			$args['api_key'] = !empty($this->args['access_token']) ? $this->args['access_token'] : '';
		}

		// SMASH-1161: `since` only when google_since() has one (is_int drops its null).
		$args += array_filter(['since' => $this->google_since(!empty($args['api_key']), is_string($args['api_key'] ?? null) ? $args['api_key'] : null)], 'is_int');

		if (!empty($this->args['language']) && $this->args['language'] !== 'default') {
			$args['language'] = $this->args['language'];
		}

		if (!empty($this->args['starsFilter']) && $this->args['starsFilter'] !== '') {
			$args['starsFilter'] = $this->args['starsFilter'];
		}

		return $args;
	}

}
