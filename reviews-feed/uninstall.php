<?php

if (!defined('ABSPATH')) {
	exit; // Exit if accessed directly
}
if (! defined('WP_UNINSTALL_PLUGIN')) {
	exit();
}


$settings = get_option('sbr_settings', array());
if (! is_array($settings)) {
	$settings = array();
}

$preserve_settings = ! empty($settings['preserve_settings']) && $settings['preserve_settings'];

// Cron events are cleared unconditionally: they are runtime state, not
// settings, and leaving them scheduled after deletion fires handler-less
// events weekly forever.
$cron_keys = array(
	'sbr_cron_additional_batch',
	'sbr_feed_update',
	'sbr_usage_tracking_cron',
	'sbr_smash_usage_tracking_cron',
	'sbr_review_invitations_sweep',
	'sbr_review_invitations_prune',
);
foreach ($cron_keys as $key) {
	wp_clear_scheduled_hook($key);
}

// Abilities API state tokens + slots (SBR_State_Token::PREFIX) are 15-minute
// transients, i.e. runtime state, so they are removed even when settings are
// preserved. They deliberately do not start with `sbr_`, so no cache-wipe
// pattern reaches them; remove the transient and its timeout row explicitly.
global $wpdb;
$wpdb->query("DELETE FROM {$wpdb->options} WHERE `option_name` LIKE ('\_transient\_sb\_abilities\_sbr\_state\_%')");
$wpdb->query("DELETE FROM {$wpdb->options} WHERE `option_name` LIKE ('\_transient\_timeout\_sb\_abilities\_sbr\_state\_%')");
// RelayResponseCache::TRANSIENT_PREFIX (SMASH-2663): relay answers held a few minutes, runtime state too.
$wpdb->query("DELETE FROM {$wpdb->options} WHERE `option_name` LIKE ('\_transient\_sbr\_rrc\_%')");
$wpdb->query("DELETE FROM {$wpdb->options} WHERE `option_name` LIKE ('\_transient\_timeout\_sbr\_rrc\_%')");

if (! $preserve_settings) {
	// wp_options
	$wp_options_keys = array(
		'sbr_apikeys',
		'sbr_apikeys_limit',
		'sbr_business_cache',
		'sbr_db_version',
		'sbr_settings',
		'sbr_statuses',
		'sbr_usage_tracking_config',
		'sbr_smash_usage_tracking',
		'sbr_smash_usage_tracking_site_token',
		'sbr_smash_usage_tracking_schedule',
		'sbr_smash_usage_events',
		'sbr_smash_usage_active_dates',
		'sbr_smash_usage_session_durations',
		'sbr_invitations_settings',
		'sbr_invitations_schema',
		'sbr_invitations_tables_created',
		'sbr_invitations_sweep_lock',
		'sbr_invitations_optout_key',
		// RemoteRequest::GAP_OPTION; a leftover `closed` entry stops a re-added place from getting its fill.
		'sbr_google_gap_fill',
		// RemoteRequest::GOOGLE_KEY_OPTION (SMASH-2888); a reinstall records a fresh baseline.
		'sbr_google_key_state',
		// RelayResponseCache::GENERATION_OPTION.
		'sbr_relay_cache_generation',
	);
	foreach ($wp_options_keys as $key) {
		delete_option($key);
	}
	delete_transient('sbr_invitations_schema_retry');
	delete_transient('sbr_invitations_retention_checked');

	// user roles
	global $wp_roles;
	$wp_roles->remove_cap('administrator', 'manage_reviews_feed_options');

	// custom tables
	global $wpdb;

	$table_keys = array(
		'sbr_feeds',
		'sbr_feed_caches',
		'sbr_feed_locator',
		'sbr_posts',
		'sbr_reviews_posts',
		'sbr_sources',
		'sbr_review_invitations',
		'sbr_review_invitation_optouts',
	);
	foreach ($table_keys as $key) {
		$table_name = $wpdb->prefix . $key;
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is safely constructed from $wpdb->prefix
		$wpdb->query("DROP TABLE IF EXISTS $table_name");
	}

	// custom image files
	$upload = wp_upload_dir();
	$folder = trailingslashit($upload['basedir']) . trailingslashit('sbr-feed-images');
	$image_files = glob($folder . '*'); // get all file names
	foreach ((array) $image_files as $file) { // iterate files (glob can return false)
		if (is_file($file)) {
			unlink($file);
		}
	}

	// $wp_filesystem is not initialised during plugin deletion — calling
	// ->delete() on null fatals and aborts the uninstall midway.
	global $wp_filesystem;
	if (! $wp_filesystem && function_exists('WP_Filesystem')) {
		require_once ABSPATH . 'wp-admin/includes/file.php';
		WP_Filesystem();
	}
	if ($wp_filesystem) {
		$wp_filesystem->delete($folder, true);
	}
}

// Gate epoch (SBR_Write_Gate::EPOCH_OPTION). Deleted LAST, after sbr_settings: if the
// plugin's hooks were ever live in this request, deleting the settings option fires
// delete_option_sbr_settings, which re-creates the epoch. Runtime state, so removed
// even when settings are preserved (the tokens it guards are already gone).
delete_option('sb_abilities_sbr_gate_epoch');

// Review invitations hold buyers' names and email addresses (SBR-157). On a network every site has its own
// tables and options, and this file runs once, for the current site: the other sites' invitation data is
// removed here too, each honouring its own "preserve settings". Last, so a timeout on a large network
// can't stop the current site's cleanup above.
if (function_exists('is_multisite') && is_multisite() && function_exists('get_sites')) {
	$sbr_current_site    = get_current_blog_id();
	$sbr_settings_option = 'sbr_settings';
	foreach ((array) get_sites(array( 'fields' => 'ids', 'number' => 0 )) as $sbr_site_id) {
		if ((int) $sbr_site_id === (int) $sbr_current_site) {
			continue;
		}
		switch_to_blog((int) $sbr_site_id);
		wp_clear_scheduled_hook('sbr_review_invitations_sweep');
		wp_clear_scheduled_hook('sbr_review_invitations_prune');
		$sbr_site_settings = get_option($sbr_settings_option, array());
		if (! is_array($sbr_site_settings) || empty($sbr_site_settings['preserve_settings'])) {
			foreach (array( 'sbr_invitations_settings', 'sbr_invitations_schema', 'sbr_invitations_tables_created', 'sbr_invitations_sweep_lock', 'sbr_invitations_optout_key' ) as $sbr_option) {
				delete_option($sbr_option);
			}
			delete_transient('sbr_invitations_schema_retry');
			delete_transient('sbr_invitations_retention_checked');
			foreach (array( 'sbr_review_invitations', 'sbr_review_invitation_optouts' ) as $sbr_table) {
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- Table name from $wpdb->prefix and a literal.
				$wpdb->query('DROP TABLE IF EXISTS ' . $wpdb->prefix . $sbr_table);
			}
		}
		restore_current_blog();
	}
}
