<?php

namespace SmashBalloon\Reviews\Common\Services\Upgrade\Routines;

use SmashBalloon\Reviews\Common\RemoteRequest;
use Smashballoon\Stubs\Services\ServiceProvider;

/**
 * One-shot, on its own flag (the option itself): records the Google key as of the upgrade. SMASH-2888.
 *
 * Sources first imported before this moment keep getting `since` as before (their keyless period can't be told
 * apart any more); a source imported after it, under the same key, sends none. A key changed later by a build
 * without this code shows as a hash mismatch, which RemoteRequest treats as unknown and keeps sending `since`.
 */
class RecordGoogleKeyBaselineRoutine extends ServiceProvider
{
	/** @return void */
	public function register()
	{
		if ($this->will_run()) {
			$this->run();
		}
	}

	/** @return bool */
	protected function will_run()
	{
		return get_option(RemoteRequest::GOOGLE_KEY_OPTION, false) === false;
	}

	/** @return void */
	public function run()
	{
		$keys = get_option('sbr_apikeys', []);
		$key  = is_array($keys) ? ($keys['google'] ?? null) : null;

		add_option(RemoteRequest::GOOGLE_KEY_OPTION, ['at' => time(), 'key' => RemoteRequest::google_key_hash($key)], '', false);
	}
}
