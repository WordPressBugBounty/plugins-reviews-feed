<?php

// phpcs:disable WordPress.DB.PreparedSQL, WordPress.DB.DirectDatabaseQuery
// Note: Legacy file with dynamic table name queries. Table names are internal constants.

/**
 * Reviews Sources Management
 *
 * @since 1.0
 */

namespace SmashBalloon\Reviews\Common\Builder;

use SmashBalloon\Reviews\Common\Clear_Cache;
use SmashBalloon\Reviews\Common\Customizer\DB;
use SmashBalloon\Reviews\Common\Parser;
use SmashBalloon\Reviews\Common\PostAggregator;
use SmashBalloon\Reviews\Common\RelayResponseCache;

class SBR_Sources{
	/**
	 * Add a new source as a row in the sbi_sources table
	 *
	 * @param array $source_data
	 *
	 * @return false|int
	 *
	 * @since 1.0
	 */
	public static function insert($source_data)
	{
		$db = new DB();
		// Only use 'id' as 'account_id' if account_id is not already set
		if (isset($source_data['id']) && !isset($source_data['account_id'])) {
			$source_data['account_id'] = $source_data['id'];
		}
		// Remove 'id' from data as the DB table uses 'account_id'
		if (isset($source_data['id'])) {
			unset($source_data['id']);
		}

		// Decode HTML entities in account_id (fixes Danish characters like æ, ø, å)
		if (isset($source_data['account_id'])) {
			$source_data['account_id'] = html_entity_decode($source_data['account_id'], ENT_QUOTES | ENT_HTML5, 'UTF-8');
		}

		$data = $source_data;

		return $db->source_insert($data);
	}

	/**
	 * Whether or not the source exists in the database
	 *
	 * @param array $args
	 *
	 * @return bool
	 *
	 * @since 6.0
	 */
	public static function exists_in_database($args)
	{
		$db = new DB();
		$results = $db->get_single_source($args);
		return isset($results[0]);
	}


	 /**
	 * Get Single Source
	 *
	 * @param array $args
	 *
	 * @return array
	 *
	 * @since 6.0
	 */
	public static function get_single_source_info($args)
	{
		$db = new DB();
		$results = $db->get_single_source($args);
		return isset($results[0]) ? $results[0] : [];
	}

	/**
	 * Used to update or insert connected accounts (sources)
	 *
	 * @param array $source_data
	 *
	 * @return bool
	 *
	 * @since 6.0
	 */
	public static function update_or_insert($source_data)
	{
		if (! isset($source_data['id'])) {
			return false;
		}

		if (isset($source_data)) {
			// data from an API request related to the source is saved as a JSON string
			// Only wrap if 'info' is not already set (to avoid double-wrapping)
			if (( is_object($source_data) || is_array($source_data) ) && ! isset($source_data['info'])) {
				$source_data['info'] = sbr_json_encode($source_data);
			}
		}

		// SMASH-2663: an added or edited source is fetched fresh, not from an earlier request's relay answer.
		// Decoded like insert() stores account_id, which is what RemoteRequest keys on.
		if (isset($source_data['provider']) && is_scalar($source_data['id'])) {
			RelayResponseCache::forget_source($source_data['provider'], html_entity_decode((string) $source_data['id'], ENT_QUOTES | ENT_HTML5, 'UTF-8'));
		}

		if (self::exists_in_database($source_data)) {
			$source_data['last_updated'] = date('Y-m-d H:i:s');
			self::update($source_data, false);
			// SMASH-2408: re-adding a source is the admin's fix for a failing one, so its stored failure goes.
			if (isset($source_data['provider'])) {
				(new DB())->source_set_fetch_state($source_data['id'], $source_data['provider'], '');
			}
		} else {
			self::insert($source_data);
		}

		return true;
	}

	/**
	 * Update info in rows that match the source data
	 *
	 * @param array $source_data
	 *
	 * @return false|int
	 *
	 * @since 6.0
	 */
	public static function update($source_data)
	{
		$where = array(
			'id' => $source_data['id'],
			'provider' => $source_data['provider']
		 );

		$data = $source_data;
		$db = new DB();
		return $db->source_update($data, $where);
	}


	/**
	 * Update info in rows that match the source data
	 *
	 * @param array $source_data
	 *
	 * @return false|int
	 *
	 * @since 6.0
	 */
	public static function delete_source($source_id)
	{
		$db = new DB();
		return $db->delete_source($source_id);
	}

	/**
	 * Get Sources
	 *
	 * @return array
	 *
	 * @since 1.0
	 */
	public static function get_sources_list($args = [])
	{
		$db = new DB();
		return $db->source_query($args);
	}

	/**
	 * Get Sources Count
	 *
	 * @param array $args Optional args including 'search' for filtering
	 * @return int
	 *
	 * @since 1.0
	 */
	public static function get_sources_count($args = array())
	{
		$db = new DB();
		return $db->source_query_count($args);
	}




	/**
	 * Update Collection Info
	 * Number of Reviews and Ratings average
	 *
	 * @return array|boolean
	 *
	 * @since 1.0
	 */
	public static function update_collection_ratings($account_id)
	{
		$db = new DB();
		$args = [
			'id' => $account_id,
			'provider' => 'collection'
		];
		$results = $db->get_single_source($args);
		if (!isset($results[0])) {
			return false;
		}
		$collection = $results[0];

		if (isset($collection['instances']) && sizeof($collection['instances']) > 0) {
			$feed_ids = [];
			foreach ($collection['instances'] as $instance) {
				array_push(
					$feed_ids,
					$instance['id'],
					$instance['id'] . '_CUSTOMIZER'
				);
			}
			unset($collection['instances']);
			unset($collection['used_in']);
			Clear_Cache::clear_feed_caches_by_id($feed_ids);
		}

		$reviews_list = PostAggregator::get_source_all_posts($account_id);
		$rating = 0;
		$rated = 0;
		$total_rating = sizeof($reviews_list);
		$parser = new Parser();

		// SMASH-2468: a review with no stars counts toward "Over N Reviews" but not the average, like WooCommerce.
		foreach ($reviews_list as $review) {
			if ($parser->has_author_rating($review)) {
				$rating += $parser->get_rating($review);
				$rated++;
			}
		}

		$info_collection = json_decode($collection['info'], true);
		$info_collection = is_array($info_collection) ? $info_collection : [];
		$info_collection['total_rating'] = $total_rating;
		// SMASH-2477: what the average is over, so multi-source averages can weight by it.
		$info_collection['rated_count'] = $rated;
		// SMASH-1685: the real average (two decimals, like Woo/EDD), not ceil(): 5,5,3,5,5 is 4.6, not 5.
		// Displays round to one decimal and draw stars to the half below.
		$info_collection['rating'] = $rated > 0 ? round($rating / $rated, 2) : 0;


		$collection['last_updated'] = date('Y-m-d H:i:s');
		$collection['id'] = $account_id;
		$collection['info'] = json_encode($info_collection);
		SBR_Sources::update($collection);

		return $collection;
	}

	/**
	 * Get Sources List By Provider
	 *
	 * @param array $providers
	 *
	 * @return array
	 *
	 * @since 2.0
	 */
	public static function sources_by_providers($providers = [])
	{
		global $wpdb;
		$source_table = $wpdb->prefix . SBR_SOURCES_TABLE;

		if (empty($providers)) {
			return [];
		}

		// Build placeholders for each provider string (%s for strings, not %d)
		$placeholders = implode(', ', array_fill(0, count($providers), '%s'));

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		$sql = $wpdb->prepare(
			"SELECT * FROM $source_table WHERE provider IN ($placeholders)",
			...$providers
		);
		return $wpdb->get_results($sql, ARRAY_A);
	}

	/**
	 * Check Source reviews were already retrieved
	 *
	 * @param string $provider
	 * @param string $provider_id
	 *
	 * @return boolean
	 *
	 * @since 2.0
	 */
	public static function already_fetched($provider, $provider_id)
	{
		global $wpdb;
		$posts_table = $wpdb->prefix . SBR_POSTS_TABLE;

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is safe constant
		$sql = $wpdb->prepare(
			"SELECT COUNT(*) FROM $posts_table WHERE provider = %s AND provider_id = %s",
			$provider,
			$provider_id
		);

		return $wpdb->get_var($sql) > 0;
	}

	/**
	 * Check Source reviews were already retrieved
	 *	The Current Week
	 *
	 * @param string $provider
	 * @param string $provider_id
	 *
	 * @return boolean
	 *
	 * @since 2.0
	 */
	public static function already_fetched_week($provider, $provider_id)
	{
		global $wpdb;
		$posts_table = $wpdb->prefix . SBR_POSTS_TABLE;

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is safe constant
		$sql = $wpdb->prepare(
			"SELECT COUNT(*) FROM $posts_table
			WHERE provider = %s AND provider_id = %s AND created_on > %s",
			$provider,
			$provider_id,
			gmdate('Y-m-d', strtotime('-1 week', time()))
		);

		return $wpdb->get_var($sql) > 0;
	}
}
