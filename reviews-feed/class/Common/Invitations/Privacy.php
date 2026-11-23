<?php

namespace SmashBalloon\Reviews\Common\Invitations;

use Smashballoon\Stubs\Services\ServiceProvider;

/**
 * WordPress personal-data exporter and eraser (Tools → Export / Erase Personal Data) for
 * review invitations, opt-outs and first-party form submissions.
 *
 * Registered regardless of the feature toggle and of the edition: data written while it was on must stay
 * exportable and erasable after it is switched off or the store moves to Free (SBR-157).
 */
class Privacy extends ServiceProvider
{
	const GROUP = 'sbr-review-invitations';

	/**
	 * @return void
	 */
	public function register()
	{
		if (! function_exists('add_filter')) {
			return;
		}

		add_filter('wp_privacy_personal_data_exporters', array( $this, 'register_exporter' ));
		add_filter('wp_privacy_personal_data_erasers', array( $this, 'register_eraser' ));
	}

	/**
	 * @param array<string, mixed> $exporters
	 *
	 * @return array<string, mixed>
	 */
	public function register_exporter($exporters)
	{
		$exporters = is_array($exporters) ? $exporters : array();

		$exporters[ self::GROUP ] = array(
			'exporter_friendly_name' => __('Reviews Feed review invitations', 'reviews-feed'),
			'callback'               => array( $this, 'export' ),
		);

		return $exporters;
	}

	/**
	 * @param array<string, mixed> $erasers
	 *
	 * @return array<string, mixed>
	 */
	public function register_eraser($erasers)
	{
		$erasers = is_array($erasers) ? $erasers : array();

		$erasers[ self::GROUP ] = array(
			'eraser_friendly_name' => __('Reviews Feed review invitations', 'reviews-feed'),
			'callback'             => array( $this, 'erase' ),
		);

		return $erasers;
	}

	/**
	 * @param string $email
	 * @param int    $page
	 *
	 * @return array{data: array<int, array<string, mixed>>, done: bool}
	 */
	public function export($email, $page = 1)
	{
		// Each part only where its table exists: a Free site that never ran Pro has none, and a reinstalled store
		// can keep form submissions with no invitations table (uninstall drops that one only).
		$email = (string) $email;
		$data  = InvitationsData::stored() ? array_merge($this->export_invitations($email), $this->export_optout($email)) : array();

		if (InvitationsData::submissions_stored()) {
			$data = array_merge($data, $this->export_submissions($email));
		}

		return array( 'data' => $data, 'done' => true );
	}

	/**
	 * @param string $email
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function export_invitations($email)
	{
		$data = array();

		foreach ($this->for_email($email) as $row) {
			$data[] = array(
				'group_id'    => self::GROUP,
				'group_label' => __('Review invitations', 'reviews-feed'),
				'item_id'     => 'sbr-invitation-' . InvitationsData::int($row['id'] ?? 0),
				'data'        => array(
					array( 'name' => __('Order', 'reviews-feed'), 'value' => self::order_label(InvitationsData::str($row['order_ref'] ?? '')) ),
					array( 'name' => __('Product', 'reviews-feed'), 'value' => InvitationsData::str($row['item_name'] ?? '') ),
					array( 'name' => __('All products in the order', 'reviews-feed'), 'value' => self::item_names($row) ),
					array( 'name' => __('Name', 'reviews-feed'), 'value' => InvitationsData::str($row['customer_name'] ?? '') ),
					array( 'name' => __('Email', 'reviews-feed'), 'value' => InvitationsData::str($row['email'] ?? '') ),
					array( 'name' => __('Status', 'reviews-feed'), 'value' => self::status_label(InvitationsData::str($row['status'] ?? '')) ),
					array( 'name' => __('Scheduled for (UTC)', 'reviews-feed'), 'value' => InvitationsData::str($row['scheduled_for'] ?? '') ),
					array( 'name' => __('Sent at (UTC)', 'reviews-feed'), 'value' => InvitationsData::str($row['sent_at'] ?? '') ),
				),
			);
		}

		return $data;
	}

	/**
	 * The order as the buyer knows it ("WooCommerce order #2055"), not the internal "woo:2055".
	 *
	 * @param string $order_ref
	 *
	 * @return string
	 */
	public static function order_label($order_ref)
	{
		if (preg_match('/^(woo|edd):(\d+)$/', $order_ref, $match)) {
			/* translators: %s: order number. */
			return sprintf($match[1] === 'edd' ? __('Easy Digital Downloads order #%s', 'reviews-feed') : __('WooCommerce order #%s', 'reviews-feed'), $match[2]);
		}

		return $order_ref;
	}

	/**
	 * A stored status in words, for the export a buyer reads.
	 *
	 * @param string $status
	 *
	 * @return string
	 */
	public static function status_label($status)
	{
		$labels = array(
			'scheduled'  => __('Scheduled', 'reviews-feed'),
			'sending'    => __('Sending', 'reviews-feed'),
			'sent'       => __('Sent', 'reviews-feed'),
			'suppressed' => __('Not sent', 'reviews-feed'),
			'opted_out'  => __('Not sent: unsubscribed', 'reviews-feed'),
			'failed'     => __('Could not be sent', 'reviews-feed'),
			'cancelled'  => __('Cancelled', 'reviews-feed'),
		);

		return $labels[ $status ] ?? $status;
	}

	/**
	 * @param string $email
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function export_optout($email)
	{
		$data = array();

		if (InvitationsData::has_opted_out(InvitationsData::hash_email((string) $email))) {
			$data[] = array(
				'group_id'    => self::GROUP,
				'group_label' => __('Review invitations', 'reviews-feed'),
				'item_id'     => 'sbr-invitation-optout',
				'data'        => array(
					array( 'name' => __('Unsubscribed from review invitations', 'reviews-feed'), 'value' => __('Yes', 'reviews-feed') ),
				),
			);
		}

		return $data;
	}

	/**
	 * @param string $email
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function export_submissions($email)
	{
		$data = array();

		foreach ($this->submissions($email) as $submission) {
			$json   = json_decode(InvitationsData::str($submission['json_data'] ?? ''), true);
			$json   = is_array($json) ? $json : array();
			$data[] = array(
				'group_id'    => self::GROUP,
				'group_label' => __('Review invitations', 'reviews-feed'),
				'item_id'     => 'sbr-review-' . InvitationsData::str($submission['submission_id'] ?? ''),
				'data'        => array(
					array( 'name' => __('Review title', 'reviews-feed'), 'value' => InvitationsData::str($json['title'] ?? '') ),
					array( 'name' => __('Review', 'reviews-feed'), 'value' => InvitationsData::str($submission['content'] ?? '') ),
					array( 'name' => __('Rating', 'reviews-feed'), 'value' => InvitationsData::str($submission['rating'] ?? '') ),
					array( 'name' => __('Name shown', 'reviews-feed'), 'value' => InvitationsData::str($json['full_name'] ?? '') ),
				),
			);
		}

		return $data;
	}

	/**
	 * Invitations are anonymised; the opt-out is kept (as a hash) so the address is still not
	 * emailed; form submissions lose the email address. Published review text is kept and
	 * reported, as WordPress does for comments.
	 *
	 * @param string $email
	 * @param int    $page
	 *
	 * @return array{items_removed: bool, items_retained: bool, messages: array<int, string>, done: bool}
	 */
	public function erase($email, $page = 1)
	{
		global $wpdb;

		// Per table, as export() does.
		$removed  = InvitationsData::stored() && $this->anonymise_email((string) $email) > 0;
		$kept     = false;
		$messages = array();

		// The unsubscribe is kept on purpose, as a one-way hash, so the address is never emailed again.
		if (InvitationsData::stored() && InvitationsData::has_opted_out(InvitationsData::hash_email((string) $email))) {
			$kept       = true;
			$messages[] = __('The unsubscribe from review invitations was kept, as a one-way code of the email address, so it is never emailed again.', 'reviews-feed');
		}
		$table   = $wpdb->prefix . SBR_FORM_SUBMISSIONS;

		foreach (InvitationsData::submissions_stored() ? $this->submissions((string) $email) : array() as $submission) {
			$json = json_decode(InvitationsData::str($submission['json_data'] ?? ''), true);
			$json = is_array($json) ? $json : array();
			unset($json['email'], $json['order_ref']);

			$wpdb->update($table, array( 'json_data' => wp_json_encode($json) ), array( 'id' => InvitationsData::int($submission['id'] ?? 0) ));
			$this->blank_published_avatar(InvitationsData::str($submission['submission_id'] ?? ''));

			$removed = true;
			$kept    = true;
			$review  = __('Review text left through a review invitation was kept, without the email address or its avatar.', 'reviews-feed');

			if (! in_array($review, $messages, true)) {
				$messages[] = $review;
			}
		}

		return array(
			'items_removed'  => $removed,
			'items_retained' => $kept,
			'messages'       => $messages,
			'done'           => true,
		);
	}

	/**
	 * Retention for form reviews: past $days, the stored buyer address and order reference are
	 * removed (the review text stays), as the invitation rows themselves are anonymised.
	 *
	 * @param int $days
	 *
	 * @return int Submissions changed.
	 */
	public function prune_submissions($days)
	{
		global $wpdb;

		if (! InvitationsData::submissions_stored()) {
			return 0;
		}

		$table  = $wpdb->prefix . SBR_FORM_SUBMISSIONS;
		$cutoff = gmdate('Y-m-d H:i:s', time() - max(1, (int) $days) * DAY_IN_SECONDS);

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- Table name from prefix + constant; values via prepare().
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, submission_id, json_data FROM $table WHERE plugin = %s AND date < %s AND ( json_data LIKE %s OR json_data LIKE %s ) LIMIT 500",
				InvitationsData::FORM_PLUGIN_ID,
				$cutoff,
				'%"email"%',
				'%"order_ref"%'
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared

		$changed = 0;

		foreach (is_array($rows) ? $rows : array() as $row) {
			$json = json_decode(InvitationsData::str($row['json_data'] ?? ''), true);

			if (! is_array($json) || ( ! array_key_exists('email', $json) && ! array_key_exists('order_ref', $json) )) {
				continue;
			}

			unset($json['email'], $json['order_ref']);

			$wpdb->update($table, array( 'json_data' => wp_json_encode($json) ), array( 'id' => InvitationsData::int($row['id'] ?? 0) ));
			$this->blank_published_avatar(InvitationsData::str($row['submission_id'] ?? ''));
			$changed++;
		}

		return $changed;
	}

	/**
	 * The published copy of a form review carries a Gravatar URL, which is a hash of the
	 * address (SubmissionsManager::transform_to_review). Blank it; the feed falls back to
	 * its placeholder avatar.
	 *
	 * @param string $submission_id
	 *
	 * @return void
	 */
	private function blank_published_avatar($submission_id)
	{
		global $wpdb;

		if ($submission_id === '') {
			return;
		}

		$table = $wpdb->prefix . SBR_POSTS_TABLE;

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name from prefix.
		$rows = $wpdb->get_results(
			$wpdb->prepare("SELECT id, json_data FROM $table WHERE post_id = %s AND provider = %s", $submission_id, InvitationsData::FORM_PLUGIN_ID),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		foreach (is_array($rows) ? $rows : array() as $row) {
			$json = json_decode(InvitationsData::str($row['json_data'] ?? ''), true);

			if (! is_array($json) || ! isset($json['reviewer']) || ! is_array($json['reviewer'])) {
				continue;
			}

			$json['reviewer']['avatar'] = '';

			// SubmissionsManager::transform_to_review() nests a copy of the review under json_data.
			if (isset($json['json_data']['reviewer']) && is_array($json['json_data']['reviewer'])) {
				$json['json_data']['reviewer']['avatar'] = '';
			}

			$wpdb->update($table, array( 'json_data' => wp_json_encode($json) ), array( 'id' => InvitationsData::int($row['id'] ?? 0) ));
		}
	}

	/**
	 * @param string $email
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function submissions($email)
	{
		global $wpdb;

		$email = strtolower(trim((string) $email));

		if (! is_email($email)) {
			return array();
		}

		$table = $wpdb->prefix . SBR_FORM_SUBMISSIONS;

		// LIKE narrows, PHP decides: JSON_EXTRACT errors on a row whose json_data is not
		// valid JSON (the column defaults to ''), and an erased address must never be missed.
		// json_data stores the address JSON-escaped (a "/" in the local part becomes "\/"), so
		// both spellings are searched.
		$encoded = trim(InvitationsData::str(wp_json_encode($email)), '"');

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- Table name from prefix + constant; values via prepare().
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM $table WHERE plugin = %s AND ( LOWER(json_data) LIKE %s OR LOWER(json_data) LIKE %s )",
				InvitationsData::FORM_PLUGIN_ID,
				'%' . $wpdb->esc_like($email) . '%',
				'%' . $wpdb->esc_like($encoded) . '%'
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared

		$matches = array();

		foreach (is_array($rows) ? $rows : array() as $row) {
			$json = json_decode(InvitationsData::str($row['json_data'] ?? ''), true);

			if (is_array($json) && strtolower(trim(InvitationsData::str($json['email'] ?? ''))) === $email) {
				$matches[] = $row;
			}
		}

		return $matches;
	}

	/**
	 * @return string
	 */
	private function table()
	{
		global $wpdb;

		return $wpdb->prefix . SBR_INVITATIONS_TABLE;
	}

	/**
	 * Every invitation for an address, for the privacy exporter.
	 *
	 * @param string $email
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function for_email($email)
	{
		global $wpdb;

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name only; values via prepare().
		$rows = $wpdb->get_results(
			$wpdb->prepare('SELECT * FROM ' . $this->table() . ' WHERE email_hash = %s ORDER BY id ASC', InvitationsData::hash_email($email)),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		return is_array($rows) ? $rows : array();
	}

	/**
	 * Privacy eraser: blanks the address and name on every invitation and cancels any still
	 * waiting. Rows stay, anonymised, so the activity counts remain true.
	 *
	 * @param string $email
	 *
	 * @return int Rows anonymised.
	 */
	private function anonymise_email($email)
	{
		global $wpdb;

		$hash = InvitationsData::hash_email($email);

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name only; values via prepare().
		$wpdb->query(
			$wpdb->prepare(
				'UPDATE ' . $this->table() . ' SET status = %s, scheduled_for = %s WHERE email_hash = %s AND status = %s',
				InvitationsData::STATUS_CANCELLED,
				gmdate('Y-m-d H:i:s'),
				$hash,
				InvitationsData::STATUS_SCHEDULED
			)
		);

		$affected = $wpdb->query(
			$wpdb->prepare(
				// Same columns as retention (InvitationsData::ANONYMISED); the form token among them,
				// so an erased buyer's emailed link no longer takes a review.
				'UPDATE ' . $this->table() . ' SET ' . InvitationsData::anonymise_sql() . ', email_hash = %s WHERE email_hash = %s',
				InvitationsData::ERASED_HASH,
				$hash
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		return (int) $affected;
	}

	/**
	 * The order's products (the `items` column), as a list for the export.
	 *
	 * @param array<string, mixed> $row
	 *
	 * @return string
	 */
	private static function item_names(array $row)
	{
		$items = json_decode(InvitationsData::str($row['items'] ?? ''), true);
		$names = array();

		foreach (is_array($items) ? $items : array() as $item) {
			$name = is_array($item) ? InvitationsData::str($item['name'] ?? '') : '';

			if ($name !== '') {
				$names[] = $name;
			}
		}

		return implode(', ', $names);
	}
}
