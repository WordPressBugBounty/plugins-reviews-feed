<?php

namespace SmashBalloon\Reviews\Common\Invitations;

use SmashBalloon\Reviews\Common\Util;
use Smashballoon\Stubs\Services\ServiceProvider;

/**
 * The 180-day retention for a store that moved from Pro to Free (SBR-157): Pro's InvitationsManager runs
 * the same daily cron, but the Free build has no class/Pro, so without this the buyers' addresses would
 * be kept for ever.
 */
class InvitationsRetention extends ServiceProvider
{
	/** InvitationsTableRoutine::VERSION_OPTION: set once Pro created the tables, so a pure Free site skips this. */
	const SCHEMA_OPTION = 'sbr_invitations_schema';

	/** Set for a day after looking for leftover form submissions, so the check isn't per request. */
	const CHECKED_TRANSIENT = 'sbr_invitations_retention_checked';

	/**
	 * @return void
	 */
	public function register()
	{
		if (! function_exists('add_action') || Util::sbr_is_pro()) {
			return;
		}

		add_action(InvitationsData::PRUNE_HOOK, array( $this, 'run' ));
		add_action('init', array( $this, 'schedule' ));
	}

	/**
	 * @return void
	 */
	public function schedule()
	{
		// As Pro's InvitationsManager::may_reschedule(): admin, cron and WP-CLI only, never a front-end page view.
		$cron = function_exists('wp_doing_cron') ? wp_doing_cron() : ( defined('DOING_CRON') && DOING_CRON );

		if (! ( is_admin() || $cron || ( defined('WP_CLI') && WP_CLI ) ) || wp_next_scheduled(InvitationsData::PRUNE_HOOK)) {
			return;
		}

		// Data Pro left: its schema option, or, after an uninstall that kept the submissions table, invitation
		// reviews alone. The table check runs at most once a day, so a pure Free site pays one SHOW TABLES a day.
		if (! get_option(self::SCHEMA_OPTION)) {
			if (get_transient(self::CHECKED_TRANSIENT)) {
				return;
			}
			set_transient(self::CHECKED_TRANSIENT, 1, DAY_IN_SECONDS);

			if (! InvitationsData::submissions_stored()) {
				return;
			}
		}

		wp_schedule_event(time() + HOUR_IN_SECONDS, 'daily', InvitationsData::PRUNE_HOOK);
	}

	/**
	 * @return void
	 */
	public function run()
	{
		// 500 rows a call, as in Pro; ten a day keeps up with a large store.
		$stored = InvitationsData::stored();

		// Free never sends, so rows Pro left queued would never finish, and prune() skips queued rows.
		for ($i = 0; $stored && $i < 10 && InvitationsData::settle_stale(InvitationsData::RETENTION_DAYS) > 0; $i++) {
			continue;
		}

		for ($i = 0; $stored && $i < 10 && InvitationsData::prune(InvitationsData::RETENTION_DAYS) > 0; $i++) {
			continue;
		}

		// Checks its own table: it may be all that is left.
		( new Privacy() )->prune_submissions(InvitationsData::RETENTION_DAYS);
	}
}
