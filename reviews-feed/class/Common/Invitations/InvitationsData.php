<?php

namespace SmashBalloon\Reviews\Common\Invitations;

/**
 * Review Invitations' stored data, for code both editions run (SBR-157).
 *
 * The Free build drops class/Pro (build/reviews-feed/filter), so a store that downgrades keeps the rows
 * Pro wrote. Erasing, exporting and the 180-day retention must still reach them: the table contract
 * those need lives here, and the Pro repository refers to it rather than keeping a second copy.
 */
class InvitationsData
{
	/** Columns blanked when a row is anonymised (retention or an erasure request); `items` too, see anonymise_sql(). */
	const ANONYMISED = array( 'email', 'customer_name', 'item_name', 'target_url', 'last_error', 'form_token_hash' );

	/** email_hash of an anonymised row: not a real sha256, so it can't match an address again. */
	const ERASED_HASH = '0000000000000000000000000000000000000000000000000000000000000000';

	const STATUS_SCHEDULED  = 'scheduled';
	const STATUS_SENDING    = 'sending';
	const STATUS_CANCELLED  = 'cancelled';
	const STATUS_SUPPRESSED = 'suppressed';

	/** A queued row still unsent at RETENTION_DAYS, settled so its buyer's data can be anonymised. */
	const REASON_RETENTION = 'retention';

	/** Invitations and their form reviews are kept this long. */
	const RETENTION_DAYS = 180;

	/** The daily retention cron; Pro's InvitationsManager runs it too, under the same name. */
	const PRUNE_HOOK = 'sbr_review_invitations_prune';

	/** InvitationsTableRoutine::VERSION_OPTION. */
	const SCHEMA_OPTION = 'sbr_invitations_schema';

	/** The form submissions' `plugin` value for invitation reviews (InvitationForm::FORM_PLUGIN_ID). */
	const FORM_PLUGIN_ID = 'sbr';

	/**
	 * The stored identity of an address.
	 *
	 * @param string $email
	 *
	 * @return string
	 */
	public static function hash_email($email)
	{
		return hash('sha256', strtolower(trim((string) $email)));
	}

	/**
	 * `col = ''` for every ANONYMISED column, for an UPDATE's SET clause.
	 *
	 * @return string
	 */
	public static function anonymise_sql()
	{
		$sql = implode(', ', array_map(static function ($column) {
			return $column . " = ''";
		}, self::ANONYMISED));

		// `items` (schema 3) holds the order's product names too. Named only once the column exists, as the
		// insert does (InvitationsRepository::schedule()): on schema 2 it would fail the whole UPDATE.
		return self::int(get_option(self::SCHEMA_OPTION, 0)) >= 3 ? $sql . ', items = NULL' : $sql;
	}

	/**
	 * @return string
	 */
	public static function table()
	{
		global $wpdb;

		return $wpdb->prefix . ( defined('SBR_INVITATIONS_TABLE') ? SBR_INVITATIONS_TABLE : 'sbr_review_invitations' );
	}

	/**
	 * @return string
	 */
	public static function optouts_table()
	{
		global $wpdb;

		return $wpdb->prefix . ( defined('SBR_INVITATION_OPTOUTS_TABLE') ? SBR_INVITATION_OPTOUTS_TABLE : 'sbr_review_invitation_optouts' );
	}

	/**
	 * Whether the invitations table exists: a Free site that never ran Pro has none, and then nothing here runs.
	 *
	 * @return bool
	 */
	public static function stored()
	{
		return self::table_exists(self::table());
	}

	/**
	 * The form submissions table, which outlives the invitations one (uninstall keeps it), so a reinstalled
	 * store can hold invitation reviews with no invitations table at all.
	 *
	 * @return bool
	 */
	public static function submissions_stored()
	{
		global $wpdb;

		return self::table_exists($wpdb->prefix . ( defined('SBR_FORM_SUBMISSIONS') ? SBR_FORM_SUBMISSIONS : 'sbr_form_submissions' ));
	}

	/**
	 * @param string $table Full name.
	 *
	 * @return bool
	 */
	public static function table_exists($table)
	{
		global $wpdb;

		// As InvitationsTableRoutine::table_exists(): an unescaped _ only widens LIKE, and the result is compared exactly.
		return $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table)) === $table;
	}

	/**
	 * @param string $email_hash
	 *
	 * @return bool
	 */
	public static function has_opted_out($email_hash)
	{
		global $wpdb;

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The only interpolation is the table name; every value goes through prepare().
		$found = $wpdb->get_var(
			$wpdb->prepare('SELECT id FROM ' . self::optouts_table() . ' WHERE email_hash = %s LIMIT 1', (string) $email_hash)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		return ! empty($found);
	}

	/**
	 * Skips queued rows created more than $days ago (REASON_RETENTION), so prune() can anonymise them. The sweep
	 * settles queued rows only while it runs, so without this they keep the buyer's data wherever it doesn't:
	 * invitations off, below Elite, or a store moved to Free. A sending row only once its lease ran out.
	 *
	 * @param int $days
	 *
	 * @return int Rows settled.
	 */
	public static function settle_stale($days)
	{
		global $wpdb;

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name only; values via prepare().
		$affected = $wpdb->query(
			$wpdb->prepare(
				'UPDATE ' . self::table() . ' SET status = %s, suppress_reason = %s WHERE created_at < %s AND ( status = %s OR ( status = %s AND scheduled_for <= %s ) ) LIMIT 500',
				self::STATUS_SUPPRESSED,
				self::REASON_RETENTION,
				gmdate('Y-m-d H:i:s', time() - max(1, (int) $days) * DAY_IN_SECONDS),
				self::STATUS_SCHEDULED,
				self::STATUS_SENDING,
				gmdate('Y-m-d H:i:s')
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		return (int) $affected;
	}

	/**
	 * Anonymises finished invitations older than $days, 500 rows a call. Scheduled or sending rows are
	 * left alone: they are still to be sent (settle_stale() finishes the ones too old to send).
	 *
	 * @param int $days
	 *
	 * @return int Rows anonymised.
	 */
	public static function prune($days)
	{
		global $wpdb;

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name only; values via prepare().
		$affected = $wpdb->query(
			$wpdb->prepare(
				'UPDATE ' . self::table() . ' SET ' . self::anonymise_sql() . ', email_hash = %s WHERE status NOT IN (%s, %s) AND created_at < %s AND email_hash <> %s LIMIT 500',
				self::ERASED_HASH,
				self::STATUS_SCHEDULED,
				self::STATUS_SENDING,
				gmdate('Y-m-d H:i:s', time() - max(1, (int) $days) * DAY_IN_SECONDS),
				self::ERASED_HASH
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		return (int) $affected;
	}

	/**
	 * @param mixed  $value
	 * @param string $default
	 *
	 * @return string
	 */
	public static function str($value, $default = '')
	{
		if (is_string($value)) {
			return $value;
		}

		return is_scalar($value) ? (string) $value : $default;
	}

	/**
	 * @param mixed $value
	 * @param int   $default
	 *
	 * @return int
	 */
	public static function int($value, $default = 0)
	{
		return is_scalar($value) ? (int) $value : $default;
	}
}
