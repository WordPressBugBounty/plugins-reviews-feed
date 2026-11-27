<?php

/**
 * Class SinglePostCache
 *
 * @since 1.0
 */

namespace SmashBalloon\Reviews\Common;

use SmashBalloon\Reviews\Common\Builder\SBR_Feed_Saver_Manager;
use SmashBalloon\Reviews\Common\Helpers\Data_Encryption;
use SmashBalloon\Reviews\Pro\Integrations\Forms\ReviewsSubmissionsRules;

class PostAggregator {
	public const UPLOAD_FOLDER_NAME = 'sbr-feed-images';
	public const POSTS_TABLE_NAME = SBR_POSTS_TABLE;

	/** Rows created this long after a source's first row still count as its first import. SMASH-1161. */
	const FIRST_IMPORT_SECONDS = 3600;

	/**
	 * @var array
	 */
	private $post_set = array();

	private $upload_dir;

	private $upload_url;

	private $missing_media_found;

	public function __construct()
	{
		$upload = wp_upload_dir();
		$upload_dir = $upload['basedir'];
		$upload_dir = trailingslashit($upload_dir) . self::UPLOAD_FOLDER_NAME;
		$this->upload_dir = $upload_dir;

		$upload_url = trailingslashit($upload['baseurl']) . self::UPLOAD_FOLDER_NAME;
		$this->upload_url = $upload_url;
		$this->missing_media_found = false;
	}

	public function missing_media_found()
	{
		return $this->missing_media_found;
	}

	public function add($post_set)
	{
		return $this->post_set = array_merge($this->post_set, $post_set);
	}

	/**
	 * Get posts from database for given sources
	 *
	 * @param array      $requests_needed Source IDs to fetch posts for
	 * @param string|int $language_or_limit Language code (deprecated, ignored) or limit number
	 * @param int        $limit             Maximum number of posts to fetch (default 150)
	 * @return array
	 */
	public function db_post_set($requests_needed, $language_or_limit = null, $limit = 150)
	{
		global $wpdb;
		$table_name = esc_sql($wpdb->prefix . self::POSTS_TABLE_NAME);
		$where_clause = $this->build_provider_business_where_clause($requests_needed);

		// Handle backwards compatibility: if second param is numeric, treat it as limit
		// Otherwise, use third param (for calls that pass language string as second param)
		if (is_numeric($language_or_limit) && $language_or_limit > 0) {
			$limit = absint($language_or_limit);
		} else {
			$limit = absint($limit);
		}

		// Ensure minimum limit of 1
		$limit = max(1, $limit);

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is esc_sql'd, where_clause built from sanitized values
		$results = $wpdb->get_results(
			"SELECT * FROM $table_name
					WHERE $where_clause ORDER BY time_stamp DESC LIMIT $limit",
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$results  =  self::remove_duplicated_posts_list($results);
		return $results;
	}

	// phpcs:disable Generic.Metrics.CyclomaticComplexity.TooHigh -- Pre-existing complexity
	public static function remove_duplicated_posts_list($posts_list, $type = 'db')
	{
		// phpcs:enable Generic.Metrics.CyclomaticComplexity.TooHigh
		$posts_db = [];
		$posts_list_result = [];
		$encryption = new Data_Encryption();
		foreach ($posts_list as $postKey => $post) {
			if (!is_array($post)) {
				$post = is_string($post) ? json_decode($encryption->maybe_decrypt($post), true) : null;
			}
			// A cached entry that does not decode to an array is not a review. The
			// `$post['post_content'] = …` write below is a string-offset write on
			// anything else, which is a TypeError on PHP 8 (SMASH-2024).
			if (!is_array($post)) {
				continue;
			}
			if ($type === 'db') {
				list($post, $post_json) = self::decode_db_row($post, $encryption);
			} else {
				$post_json = $post;
			}

			if ($post_json !== null) {
				// SMASH-1587: PHP 7-era json_data can hold a scalar 'provider' slug;
				// the $post_json['provider']['name'] reads below fatal on PHP 8 without this.
				$post_json = Util::normalize_review_shape($post_json);
				$search_value = $post_json['source']['id'] . '-' . $post_json['rating'] . '-' . $post_json['reviewer']['name'] . '-' . $post_json['provider']['name'];
				//IF EDD CHECK WITH TIME TOO SINCE A USER CAN POST MULTIPLE REVIEWS
				$search_value .= $post_json['provider']['name'] === 'edd' ? $post_json['time'] : '';
				// Include text content hash to allow same rating from same reviewer with different content
				$review_text = $post_json['text'] ?? '';
				if (! empty($review_text)) {
					$search_value .= '-' . md5($review_text);
				}

				if (!in_array($search_value, $posts_db)) {
					array_push($posts_db, $search_value);
					// For the 'json' path (cache-hit render, Feed.php:172) push the
					// shape-normalized review so display readers (FeedDisplay/Parser)
					// can't fatal on a scalar provider/reviewer/source from an old
					// cache. The 'db' path returns raw rows that normalize_db_post_set
					// re-decodes + normalizes, so it stays as-is. (SMASH-1587/WPSA-63160)
					array_push($posts_list_result, $type === 'json' ? $post_json : $post);
				}
			}
		}
		return $posts_list_result;
	}

	/**
	 * Decrypt (Facebook) and decode one `wp_sbr_reviews_posts` row for the dedup pass.
	 *
	 * @param  array<string,mixed> $post       Row as returned by wpdb (ARRAY_A).
	 * @param  Data_Encryption     $encryption
	 * @return array{0:array<string,mixed>,1:array|null} The row with decrypted
	 *         columns, and its decoded review — null when json_data is not one.
	 */
	private static function decode_db_row(array $post, Data_Encryption $encryption)
	{
		$post['post_content'] = $post['post_content'] ?? '';
		$post['json_data']    = $post['json_data'] ?? '';
		if (($post['provider'] ?? '') === 'facebook') {
			$post['post_content'] = $encryption->maybe_decrypt($post['post_content']);
			$post['json_data']    = $encryption->maybe_decrypt($post['json_data']);
		}
		$post_json = Util::decode_review_json($post['json_data']);
		if (!empty($post_json)) {
			$post_json['source'] = ['id' => $post['provider_id'] ?? '', 'url' => $post_json['url'] ?? ''];
			if (intval($post['images_done'] ?? 0) === 0) {
				self::cache_review_images($post, $post_json);
			}
		}

		return [$post, $post_json];
	}

	/**
	 * @deprecated Moved to Util::decode_review_json() (SMASH-2076). Kept for callers outside this plugin's classes.
	 *
	 * @param  mixed $json_data Raw column value, or an already-decoded review.
	 * @return array|null       Decoded review, or null when it is not one.
	 */
	public static function decode_review_json($json_data)
	{
		return Util::decode_review_json($json_data);
	}

	public static function cache_review_images($post, $post_json)
	{
		return;
		$cache_post = [
			'review_id' => $post_json['review_id'],
			'text' => $post_json['text'],
			'rating' => $post_json['rating'],
			'time' => $post_json['time'],
			'reviewer' => $post_json['reviewer'],
			'source' => [
				'id' => $post_json['source']['id'],
				'url' => $post_json['source']['url']
			],
			'lang' => $post['lang'],
		];
		SBR_Feed_Saver_Manager::cache_single_review(
			$cache_post,
			[
				'id' => $post['provider_id'],
				'provider' => $post['provider'],
				'name' => $post['provider'],
				'url' => $post_json['source']['url']
			],
			$post['lang'],
			sbr_get_no_media_providers(),
			sbr_get_lang_providers()
		);
	}

	// phpcs:disable Generic.Metrics.CyclomaticComplexity.TooHigh -- Pre-existing complexity
	public static function remove_duplicated_posts_routine()
	{
		global $wpdb;
		$table_name = esc_sql($wpdb->prefix . self::POSTS_TABLE_NAME);
		$posts_db = [];
		$posts_id_todelete = [];

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is esc_sql'd
		$results = $wpdb->get_results(
			"SELECT * FROM $table_name",
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		foreach ($results as $post) {
			// Non-array json_data (SMASH-2024) decodes to null here, so the row is
			// neither keyed nor deleted — same as a row that never decoded at all.
			$post_json = Util::decode_review_json($post['json_data'] ?? null);
			if ($post_json !== null) {
				// SMASH-1587: scalar 'provider' in old json_data would fatal the reads below on PHP 8.
				$post_json = Util::normalize_review_shape($post_json);
				$search_value = $post_json['source']['id'] . '-' . $post_json['rating'] . '-' . $post_json['reviewer']['name'] . '-' . $post_json['provider']['name'];
				//IF EDD CHECK WITH TIME TOO SINCE A USER CAN POST MULTIPLE REVIEWS
				$search_value .= $post_json['provider']['name'] === 'edd' ? $post_json['time'] : '';

				if (in_array($search_value, $posts_db)) {
					array_push($posts_id_todelete, $post['id']);
				} else {
					array_push($posts_db, $search_value);
				}
			}
		}

		if (sizeof($posts_id_todelete) > 0) {
			$posts_ids = implode(',', $posts_id_todelete);
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- IDs are integers from DB, table name is esc_sql'd
			$wpdb->query(
				"DELETE FROM $table_name WHERE id IN ($posts_ids)"
			);
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}
	}
	// phpcs:enable Generic.Metrics.CyclomaticComplexity.TooHigh


	public function db_posts_for_media_finding_and_resizing_set($requests_needed)
	{
		global $wpdb;
		$table_name = esc_sql($wpdb->prefix . self::POSTS_TABLE_NAME);

		$where_clause = $this->build_provider_business_where_clause($requests_needed);

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is esc_sql'd, where_clause built from sanitized values
		$results = $wpdb->get_results(
			"SELECT * FROM $table_name
					WHERE $where_clause
					AND images_done = 0
					ORDER BY time_stamp DESC LIMIT 150",
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		return $results;
	}



	public function normalize_db_post_set($results)
	{
		$normalized_set = array();
		foreach ($results as $result) {
			if (! empty($result['json_data'])) {
				$post = Util::decode_review_json($result['json_data']);
				// A row whose json_data is not a review object has nothing to
				// render; skip it rather than hand a scalar to the readers
				// downstream (SMASH-2024).
				if ($post === null) {
					continue;
				}
				if (! empty($post)) {
					// SMASH-1587/WPSA-63160: PHP 7-era json_data can hold scalar
					// provider/reviewer/source/media shapes. This is the render-path
					// source (posts_from_db, moderation, media-finding), so coerce here
					// once — covers add_local_image_urls below + every FeedDisplay /
					// Parser reader downstream, which would otherwise fatal on PHP 8.
					$post = Util::normalize_review_shape($post);
					$post = self::add_local_image_urls($post, $result);
				}
				if ((int)$result['images_done'] === 0) {
					$this->missing_media_found = true;
				}
				$normalized_set[] = $post;
			}
		}

		return $normalized_set;
	}

	public function add_local_image_urls($post, $result)
	{
		$return     = $post;
		$base_url   = $this->upload_url;
		$resize_url = apply_filters('sbr_resize_url', trailingslashit($base_url));

		if (! empty($post['reviewer']['avatar'])) {
			if (! empty($result['avatar_id']) && $result['avatar_id'] !== 'error') {
				$return['reviewer']['avatar_local'] = $resize_url . $result['avatar_id'] . '.png';
			}
		}

		if (! empty($post['media'])) {
			$sizes = ! empty($result['sizes']) ? json_decode($result['sizes']) : array();
			$i     = 0;
			foreach ($post['media'] as $single_image) {
				// A scalar media element (e.g. a flat URL string) would make the
				// $return['media'][$i]['local'] write below a string-offset write =
				// PHP 8 fatal. Skip it (keep $i aligned to the media index). SMASH-1587.
				if (! is_array($single_image)) {
					$i++;
					continue;
				}
				if (! empty($result['media_id']) && $result['media_id'] !== 'error') {
					$return['media'][ $i ]['local'] = array();
					$media_id                       = $result['media_id'];
					foreach ($sizes as $size) {
						$local_url_for_size = $resize_url . $media_id . '-' . $i . '-' .  $size . '.jpg';
						$return['media'][ $i ]['local'][ $size ] = $local_url_for_size;
					}
				}
				$i++;
			}
		}

		return $return;
	}

	public function update_last_requested($requests_needed)
	{
		global $wpdb;
		$table_name = esc_sql($wpdb->prefix . self::POSTS_TABLE_NAME);
		$where_clause = $this->build_provider_business_where_clause($requests_needed);
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is esc_sql'd, where_clause built from sanitized values
		$query = $wpdb->query(
			$wpdb->prepare(
				"UPDATE $table_name
					SET last_requested = %s
					WHERE $where_clause;",
				date('Y-m-d')
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * The language a source's newest stored row is in, or null when it has none. '' is a real answer: a Google feed on
	 * the default language stores its rows with lang ''. SMASH-2407.
	 *
	 * @param string $provider_id Source account id.
	 * @return string|null
	 */
	public function newest_stored_lang($provider_id)
	{
		global $wpdb;
		$table_name = esc_sql($wpdb->prefix . self::POSTS_TABLE_NAME);

		// get_row, not get_var: wpdb::get_var() returns null for '', which would hide the default language.
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is esc_sql'd
		$row = $wpdb->get_row(
			$wpdb->prepare("SELECT lang FROM $table_name WHERE provider_id = %s ORDER BY time_stamp DESC LIMIT 1", (string) $provider_id),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		return is_array($row) && isset($row['lang']) && is_string($row['lang']) ? $row['lang'] : null;
	}

	/**
	 * Unix time of the newest review in a source's first import, any language, or null when it has none. SMASH-1161.
	 *
	 * The first import is the keyless 10 a site had before adding a key. Later keyed rows are left out, because their
	 * newest is Google's own and would hide the gap. A row with no created_on predates the column, so it counts.
	 *
	 * @param string $provider_id Source account id.
	 * @param string $provider    Its provider; no index leads with provider_id, so this one narrows the scan.
	 * @return int|null
	 */
	public static function first_import_newest_time($provider_id, $provider = 'google')
	{
		global $wpdb;
		$table_name = esc_sql($wpdb->prefix . self::POSTS_TABLE_NAME);

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is esc_sql'd
		$newest = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT MAX(time_stamp) FROM $table_name
				WHERE provider = %s AND provider_id = %s
				AND (created_on IS NULL OR created_on <= (
					SELECT DATE_ADD(MIN(created_on), INTERVAL %d SECOND) FROM $table_name WHERE provider = %s AND provider_id = %s
				))",
				(string) $provider,
				(string) $provider_id,
				self::FIRST_IMPORT_SECONDS,
				(string) $provider,
				(string) $provider_id
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		// SinglePostCache writes time_stamp with date(), which WordPress runs in UTC.
		$time = is_string($newest) && $newest !== '' ? strtotime($newest . ' UTC') : false;

		return is_int($time) && $time > 0 ? $time : null;
	}

	/**
	 * Unix time a source's first row was stored, or null when it has none or any row predates `created_on`. SMASH-2888.
	 *
	 * @param string $provider_id Source account id.
	 * @param string $provider    Its provider; no index leads with provider_id, so this one narrows the scan.
	 * @return int|null
	 */
	public static function first_import_created_time($provider_id, $provider = 'google')
	{
		global $wpdb;
		$table_name = esc_sql($wpdb->prefix . self::POSTS_TABLE_NAME);

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is esc_sql'd
		$first = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT CASE WHEN COUNT(*) = COUNT(created_on) THEN MIN(created_on) END FROM $table_name
				WHERE provider = %s AND provider_id = %s",
				(string) $provider,
				(string) $provider_id
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		// SinglePostCache writes created_on with date(), which WordPress runs in UTC.
		$time = is_string($first) && $first !== '' ? strtotime($first . ' UTC') : false;

		return is_int($time) && $time > 0 ? $time : null;
	}

	/**
	 * Does a source have any stored row in this language? Raw (no decode, no dedup), so every reader asks the
	 * same question the same way. SMASH-2407.
	 *
	 * @param string $provider_id
	 * @param string $lang
	 * @return bool
	 */
	public function has_rows_in_lang($provider_id, $lang)
	{
		global $wpdb;
		$table_name = esc_sql($wpdb->prefix . self::POSTS_TABLE_NAME);

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is esc_sql'd
		$found = $wpdb->get_var(
			$wpdb->prepare("SELECT 1 FROM $table_name WHERE provider_id = %s AND lang = %s LIMIT 1", (string) $provider_id, (string) $lang)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		return $found !== null;
	}

	private function build_provider_business_where_clause($requests_needed)
	{

		$i            = 1;
		$where_clause = '';
		foreach ($requests_needed as $request) {
			$single_clause = sprintf('provider_id = "%s"', esc_sql($request['account_id']));
			if (isset($request['lang'])) {
				$single_clause .= sprintf(' AND lang = "%s"', esc_sql($request['lang']));
			}
			$where_clause .= '(' . $single_clause . ')';
			if ($i <  count($requests_needed)) {
				$where_clause .= ' OR ';
			}
			$i++;
		}

		return $where_clause;
	}


	/**
	 * Get List Provider/Source Posts
	 *
	 * @param string $provider_id | int $page
	 *
	 * @return array
	 *
	 * @since 1.4
	 */
	public static function get_source_posts_list($provider_id, $page = 1)
	{
		global $wpdb;
		$table_name = esc_sql($wpdb->prefix . self::POSTS_TABLE_NAME);
		$limit = 40;
		$offset = ($page - 1) * $limit;
		$encryption = new Data_Encryption();

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is esc_sql'd
		$results = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT *
				FROM $table_name
				WHERE provider_id = %s
				ORDER BY id DESC
				LIMIT %d
				OFFSET %d
				",
				$provider_id,
				$limit,
				$offset
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		$decrypted_results = [];
		foreach ($results as $s_post) {
			if ($s_post['provider'] === 'facebook') {
				$s_post['post_content'] = $encryption->maybe_decrypt($s_post['post_content']);
				$s_post['json_data'] = $encryption->maybe_decrypt($s_post['json_data']);
				$json_data = json_decode($s_post['json_data'], true);

				// SMASH-2476: only 'positive'/'negative' map to stars; '' stays unrated instead of becoming 5.
				if (is_array($json_data) && isset($json_data['rating']) && !is_numeric($json_data['rating'])) {
					$json_data['rating'] = Util::facebook_collection_rating($json_data);
				}

				$s_post['json_data'] = wp_json_encode($json_data);
			}
			array_push($decrypted_results, $s_post);
		}
		return $decrypted_results;
	}

	/**
	 * Delete Review from Collection
	 *
	 * @param string $provider_id | string $provider
	 *
	 * @return void
	 *
	 * @since 1.4
	 */
	public static function delete_review($provider_id, $review_id, $provider)
	{
		global $wpdb;
		$table_name = esc_sql($wpdb->prefix . self::POSTS_TABLE_NAME);
		$provider_value = $provider === 'collection' ? 'none' : $provider;

		ReviewsSubmissionsRules::remove_auto_approved($review_id, $provider_id, '', 'single', false);

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is esc_sql'd
		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM $table_name
				WHERE provider_id = %s AND provider = %s AND post_id = %s
				",
				$provider_id,
				$provider_value,
				$review_id
			)
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);
	}


	/**
	 * Select a List of reviews By Review ID
	 *
	 * @param array $reviews_ids
	 *
	 * @return array|boolean
	 *
	 * @since 1.4
	 */
	public static function get_list_reviews_by_ids($reviews_ids)
	{
		global $wpdb;
		$table_name = $wpdb->prefix . self::POSTS_TABLE_NAME;

		if (empty($reviews_ids) || ! is_array($reviews_ids)) {
			return false;
		}

		// Filter out empty values
		$reviews_ids = array_filter($reviews_ids, function ($id) {
			return ! empty($id);
		});

		if (empty($reviews_ids)) {
			return false;
		}

		// Build placeholders for prepare() - one %s for each ID
		$placeholders = implode(', ', array_fill(0, count($reviews_ids), '%s'));

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is internal constant, placeholders are dynamically generated
		$results = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$table_name} WHERE post_id IN ({$placeholders})",
				...$reviews_ids
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		return $results;
	}

	/**
	 * Select a List of reviews By Review ID
	 *
	 * @param string $provider_id | array $reviews_ids
	 *
	 * @return void
	 *
	 * @since 1.4
	 */
	public static function insert_multiple_reviews($provider_id, $reviews_ids)
	{
		$reviews_to_insert = PostAggregator::get_list_reviews_by_ids($reviews_ids);
		$encryption = new Data_Encryption();
		if (is_array($reviews_to_insert)) {
			foreach ($reviews_to_insert as $rev) {
				$review_id = $provider_id . time() . wp_rand();
				$json_data = $encryption->maybe_decrypt($rev['json_data']);
				$review = json_decode($json_data, true);
				$review_store = Util::parse_single_review($review, $provider_id, $review_id);
				$review_store['json_data'] = $review_store;

				$single_post_cache = new \SmashBalloon\Reviews\Pro\SinglePostCache($review_store, new \SmashBalloon\Reviews\Pro\MediaFinder($review_store['source']));
				$single_post_cache->set_provider_id($provider_id);
				$single_post_cache->store();
			}
		}
	}

	/**
	 * Delete All Reviews from Provider/Source ID
	 *
	 * @param string $provider_id
	 *
	 * @return void
	 *
	 * @since 1.4
	 */
	public static function delete_reviews_by_provide_id($provider_id)
	{
		global $wpdb;
		$table_name = esc_sql($wpdb->prefix . self::POSTS_TABLE_NAME);
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is esc_sql'd
		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM $table_name
				WHERE provider_id = %s",
				$provider_id
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		// SMASH-1161: a source added again starts a new first import, so its gap is open again.
		RemoteRequest::forget_google_gap($provider_id);
	}

	/**
	 * Get List Provider/Source Posts
	 *
	 * @param string $provider_id
	 *
	 * @return array
	 *
	 * @since 1.4
	 */
	public static function get_source_all_posts($provider_id)
	{
		global $wpdb;
		$table_name = esc_sql($wpdb->prefix . self::POSTS_TABLE_NAME);
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is esc_sql'd
		$results = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT *
				FROM $table_name
				WHERE provider_id = %s
				",
				$provider_id
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return $results;
	}


	/**
	 * Search Reviews of a specific Provider
	 *
	 * @param string $provider_id | string $search_text
	 *
	 * @return array
	 *
	 * @since 1.4
	 */
	public static function search_source_posts_list($provider_id, $search_text)
	{
		global $wpdb;
		$table_name = esc_sql($wpdb->prefix . self::POSTS_TABLE_NAME);
		$search_text_array = explode(' ', $search_text);
		$search_string = implode('.*', $search_text_array);
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.QuotedSimplePlaceholder -- Table name is esc_sql'd, REGEXP requires quotes
		$results = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT *
				FROM $table_name
				WHERE provider_id = %s
				AND json_data REGEXP '%s'
				",
				$provider_id,
				$search_string
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.QuotedSimplePlaceholder
		return $results;
	}
}
