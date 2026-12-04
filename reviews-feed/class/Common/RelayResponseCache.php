<?php

/**
 * Class RelayResponseCache
 */

namespace SmashBalloon\Reviews\Common;

use SmashBalloon\Reviews\Common\Utils\SourceFetchOutcome;

/**
 * A short-lived, cross-request cache for the relay GETs RemoteRequest::fetch() sends (SMASH-2663).
 *
 * The feed builder re-fetches every source of the feed on each action (fly preview clears the feed cache), so adding
 * the Nth source cost ~4N relay calls. The SMASH-1360 memo only dedupes inside one PHP request. This keeps a relay
 * answer for a few minutes, keyed like that memo (source_id ignored), so an unchanged source is fetched once.
 *
 * One transient per source holds its variants (endpoint + args). The transient name carries the tenant scope (site
 * URL, blog id, licence key, relay token) and a generation that flush() rotates, so no other site, blog or licence
 * can read an entry, and a flush needs no enumeration. Only a clean success is stored.
 */
class RelayResponseCache
{
	/** Option holding the generation; flush() rotates it. Not a transient, so clear_plugin_cache()'s sweep keeps it. */
	public const GENERATION_OPTION = 'sbr_relay_cache_generation';

	/** Default lifetime of one stored answer, in seconds. Filter: `sbr_relay_response_cache_ttl` (0 disables). */
	public const DEFAULT_TTL = 10 * MINUTE_IN_SECONDS;

	/** `sbr_` so clear_plugin_cache()'s `_transient_sbr_%` sweep also deletes the rows; uninstall.php removes them too. */
	public const TRANSIENT_PREFIX = 'sbr_rrc_';

	/** Upper bound on the filtered TTL: the cache is for a builder session, not a second feed cache. */
	private const MAX_TTL = HOUR_IN_SECONDS;

	/** Variants kept per source (languages, star filters, both endpoints); the oldest goes first. */
	private const MAX_VARIANTS = 8;

	/**
	 * How long an answer the cron refresh itself stored is reused by the same refresh cycle (its 5-minute follow-up
	 * batches), so a source shared by several feeds is fetched once per cycle, not once per feed (SMASH-2901). Shorter
	 * than the hourly cadence, so each cycle refetches at least once; a follow-up batch late in one cycle can still
	 * hand a ≤30-minute-old answer to the next hourly run. The `sbr_relay_response_cache_ttl` filter doesn't shorten
	 * this window; only 0 turns it off.
	 */
	public const REFRESH_REUSE_SECONDS = 30 * MINUTE_IN_SECONDS;

	/**
	 * True for the rest of this PHP request once refresh_only() ran: the cron refresh reads only answers it stored.
	 *
	 * @var bool
	 */
	private static $refresh_only = false;

	/**
	 * The transient that holds this source's answers, or null when nothing may be cached (no relay token, no id).
	 * Taken BEFORE the relay call, so an answer that was in flight during a flush() lands under the old generation.
	 *
	 * @param string $provider Provider slug.
	 * @param string $place_id The source's business / account id.
	 */
	public static function slot(string $provider, string $place_id): ?string
	{
		return self::transient_name($provider, $place_id);
	}

	/**
	 * A stored answer for this slot and variant, or null on a miss.
	 *
	 * @param string|null $slot     slot().
	 * @param string      $provider Provider slug.
	 * @param string      $variant  RemoteRequest::memo_key() of the request.
	 * @return array<mixed>|null
	 */
	public static function get(?string $slot, string $provider, string $variant): ?array
	{
		if ($slot === null || self::ttl() <= 0) {
			return null;
		}

		$stored = get_transient($slot);
		$key    = self::variant_key($provider, $variant);
		$entry  = is_array($stored) && isset($stored['v'][ $key ]) && is_array($stored['v'][ $key ]) ? $stored['v'][ $key ] : null;
		if ($entry === null || !isset($entry['t'], $entry['r']) || !is_array($entry['r'])) {
			return null;
		}

		$age = time() - (int) $entry['t'];
		// The cron still refreshes past a builder's answer (SMASH-2663); it reuses only what a refresh stored.
		if (self::$refresh_only) {
			return !empty($entry['c']) && $age < self::REFRESH_REUSE_SECONDS ? $entry['r'] : null;
		}

		// Each variant carries its own time: a later write to the same transient resets the transient's expiry.
		return $age < self::ttl() ? $entry['r'] : null;
	}

	/**
	 * Store an answer, if it is a clean success for its endpoint.
	 *
	 * @param string|null $slot     slot(), taken before the relay call.
	 * @param string      $provider Provider slug.
	 * @param string      $variant  RemoteRequest::memo_key() of the request.
	 * @param string      $endpoint 'reviews' or 'sources'.
	 * @param mixed       $response SBRelay::call()'s answer.
	 */
	public static function put(?string $slot, string $provider, string $variant, string $endpoint, $response): void
	{
		$ttl = self::ttl();
		if ($slot === null || $ttl <= 0 || !is_array($response) || !self::is_cacheable($endpoint, $response)) {
			return;
		}

		$stored   = get_transient($slot);
		$variants = is_array($stored) && isset($stored['v']) && is_array($stored['v']) ? $stored['v'] : [];
		$key      = self::variant_key($provider, $variant);
		unset($variants[ $key ]);
		$variants[ $key ] = self::$refresh_only ? ['t' => time(), 'r' => $response, 'c' => 1] : ['t' => time(), 'r' => $response];
		if (count($variants) > self::MAX_VARIANTS) {
			$variants = array_slice($variants, -self::MAX_VARIANTS, null, true);
		}

		set_transient($slot, ['v' => $variants], self::$refresh_only ? max($ttl, self::REFRESH_REUSE_SECONDS) : $ttl);
	}

	/**
	 * Is this answer a success worth reusing? A refusal, an error envelope, an error map sent as reviews, an empty
	 * list (which may be an outage the plugin can't tell apart) or a sources answer without info never is.
	 *
	 * @param string       $endpoint 'reviews' or 'sources'.
	 * @param array<mixed> $response SBRelay::call()'s answer.
	 */
	public static function is_cacheable(string $endpoint, array $response): bool
	{
		if (($response['success'] ?? null) !== true || isset($response['http_status']) || !is_array($response['data'] ?? null) || !empty($response['data']['error'])) {
			return false;
		}

		if ($endpoint === 'reviews') {
			return !empty($response['data']['reviews'])
				&& SourceFetchOutcome::classify($response)['outcome'] === SourceFetchOutcome::FETCHED;
		}

		return $endpoint === 'sources' && is_array($response['data']['info'] ?? null) && !empty($response['data']['info']['id']);
	}

	/**
	 * Drop one source's stored answers: it was added again, edited or deleted.
	 *
	 * @param mixed $provider   Provider slug.
	 * @param mixed $account_id The source's account id (RemoteRequest's `business`).
	 */
	public static function forget_source($provider, $account_id): void
	{
		if (!is_scalar($provider) || !is_scalar($account_id)) {
			return;
		}
		$name = self::transient_name((string) $provider, (string) $account_id);
		if ($name !== null) {
			delete_transient($name);
		}
	}

	/**
	 * Make every stored answer a miss: Clear All Caches. Rotating the generation works with a persistent object cache
	 * too, where the SQL sweep in clear_plugin_cache() never sees the transients.
	 */
	public static function flush(): void
	{
		update_option(self::GENERATION_OPTION, uniqid('', true), false);
	}

	/**
	 * The cron refresh asks the relay itself for the rest of this request, and its answers replace the stored ones;
	 * an answer an earlier batch of the same refresh stored is reused (REFRESH_REUSE_SECONDS).
	 * Not flush(): rotating every tick would orphan one transient per source per tick until WordPress's daily purge.
	 */
	public static function refresh_only(): void
	{
		self::$refresh_only = true;
	}

	/**
	 * Test-only: end the "request". RemoteRequest::flush_memo() calls it, as a real request boundary resets both.
	 *
	 * @internal
	 */
	public static function reset_request_state(): void
	{
		self::$refresh_only = false;
	}

	/**
	 * The variant key inside a source's transient. Google's answer also depends on the stored `googleApiType`, which
	 * SBRelay::apply_new_google_args() adds after RemoteRequest built its memo key.
	 */
	private static function variant_key(string $provider, string $variant): string
	{
		if ($provider !== 'google') {
			return $variant;
		}
		$api_keys = get_option('sbr_apikeys', []);
		$api_type = is_array($api_keys) && isset($api_keys['googleApiType']) && is_scalar($api_keys['googleApiType']) ? (string) $api_keys['googleApiType'] : '';

		return $api_type === '' ? $variant : $variant . '|' . $api_type;
	}

	/** Seconds an answer stays fresh, 0 when the cache is off. */
	private static function ttl(): int
	{
		/**
		 * How long a relay answer is reused across requests. 0 turns the cache off.
		 *
		 * @param int $ttl Seconds. Default 10 minutes, at most 1 hour.
		 */
		$ttl = (int) apply_filters('sbr_relay_response_cache_ttl', self::DEFAULT_TTL);

		return max(0, min($ttl, self::MAX_TTL));
	}

	/**
	 * The source's transient name, scoped to this site, blog, licence and relay token. Null without a token: the relay
	 * refuses such a site, and an unscoped key is the one thing this cache must never have.
	 */
	private static function transient_name(string $provider, string $place_id): ?string
	{
		$settings = get_option('sbr_settings', []);
		$settings = is_array($settings) ? $settings : [];
		$token    = isset($settings['access_token']) && is_string($settings['access_token']) ? $settings['access_token'] : '';
		if ($token === '' || $place_id === '') {
			return null;
		}
		$licence    = isset($settings['license_key']) && is_string($settings['license_key']) ? $settings['license_key'] : '';
		$generation = get_option(self::GENERATION_OPTION, '');

		$scope = implode("\n", [(string) get_home_url(), (string) get_current_blog_id(), $licence, $token, is_scalar($generation) ? (string) $generation : '', $provider, $place_id]);

		return self::TRANSIENT_PREFIX . md5($scope);
	}
}
