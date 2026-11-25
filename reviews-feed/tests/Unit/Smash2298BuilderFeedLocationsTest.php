<?php

namespace SmashBalloon\Reviews\Tests\Unit;

require_once __DIR__ . '/Doubles/FeedLocationsWpdbDouble.php';

if (! class_exists(\WP_Post::class, false)) {
	require_once dirname(__DIR__) . '/Support/WpPostStub.php';
}

use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use SmashBalloon\Reviews\Common\Badges\SBR_Trust_Badge_Store;
use SmashBalloon\Reviews\Common\Customizer\DB;
use SmashBalloon\Reviews\Common\SBR_Schema_Service;
use SmashBalloon\Reviews\Tests\Unit\Doubles\FeedLocationsWpdbDouble;

/**
 * SMASH-2298 — "Used in" missed feeds placed with SiteOrigin, Beaver Builder or Bricks.
 *
 * The location scan read only `_elementor_data`. The SiteOrigin and Beaver fixtures under
 * fixtures/smash-2298/ are the raw meta_value rows those builders' own save paths wrote on
 * a live site (SiteOrigin 2.38.0 save_post, Beaver Lite 2.11.1.2 FLBuilderModel::save_layout).
 * Bricks is a paid theme, so its row follows the Bricks academy schema instead: a flat
 * serialized element array, the shortcode element keeping its string in settings.shortcode.
 */
class Smash2298BuilderFeedLocationsTest extends TestCase
{
	/** @var FeedLocationsWpdbDouble */
	private $wpdb;

	/** @var mixed */
	private $original_wpdb;

	/** @var mixed */
	private $previous_meta;

	protected function setUp(): void
	{
		parent::setUp();

		$this->original_wpdb = isset($GLOBALS['wpdb']) ? $GLOBALS['wpdb'] : null;
		$this->previous_meta = isset($GLOBALS['wp_postmeta_mock']) ? $GLOBALS['wp_postmeta_mock'] : null;
		$this->wpdb          = new FeedLocationsWpdbDouble();
		$GLOBALS['wpdb']     = $this->wpdb;

		$GLOBALS['wp_options_mock']         = array();
		$GLOBALS['wp_transients_mock']      = array();
		$GLOBALS['wp_filter_mock']          = array();
		$GLOBALS['wp_postmeta_mock']        = array();
		$GLOBALS['wp_user_locale_mock']     = 'en_US';
		$GLOBALS['wp_current_blog_id_mock'] = 1;
		$GLOBALS['wp_template_mock']        = 'bricks';
		$GLOBALS['wp_post_revisions_mock']  = array();
		$GLOBALS['wp_post_autosaves_mock']  = array();
		$GLOBALS['wp_post_type_by_id_mock'] = array();
		$GLOBALS['wp_post_types_mock']      = array(
			'post' => true,
			'page' => true,
		);

		$this->clear_memo();
	}

	protected function tearDown(): void
	{
		$this->clear_memo();

		$GLOBALS['wpdb']             = $this->original_wpdb;
		$GLOBALS['wp_postmeta_mock'] = $this->previous_meta;

		unset(
			$GLOBALS['wp_options_mock'],
			$GLOBALS['wp_transients_mock'],
			$GLOBALS['wp_filter_mock'],
			$GLOBALS['wp_user_locale_mock'],
			$GLOBALS['wp_current_blog_id_mock'],
			$GLOBALS['wp_template_mock'],
			$GLOBALS['wp_post_revisions_mock'],
			$GLOBALS['wp_post_autosaves_mock'],
			$GLOBALS['wp_post_type_by_id_mock'],
			$GLOBALS['wp_post_types_mock']
		);

		parent::tearDown();
	}

	// ---------- AC1: a builder placement is listed, with its page ----------

	public function test_a_feed_in_a_siteorigin_text_widget_is_listed(): void
	{
		// SiteOrigin's copy-content (on by default) puts the RENDERED feed in post_content,
		// so the content pass finds nothing and only panels_data can place it.
		$this->page(19, 'SiteOrigin text widget', $this->fixture('siteorigin-text-widget.post_content.html'));
		$this->meta(19, 'panels_data', $this->fixture('siteorigin-text-widget.panels_data.txt'));

		$this->assertSame(array(19), $this->located_post_ids(1));
		$this->assertSame(1, DB::count_feed_shortcode_locations(1));
	}

	public function test_a_feed_in_a_beaver_widget_module_is_listed(): void
	{
		// The widget module has editor_export false, so Beaver writes nothing of it to post_content.
		$this->page(24, 'Beaver WP text widget', "<!-- wp:fl-builder/layout -->\n\n<!-- /wp:fl-builder/layout -->");
		$this->meta(24, '_fl_builder_data', $this->fixture('beaver-wp-text-widget._fl_builder_data.txt'));

		$this->assertSame(array(24), $this->located_post_ids(3));
	}

	public function test_a_feed_in_a_bricks_shortcode_element_is_listed(): void
	{
		$this->page(29, 'Bricks page', '');
		$this->meta(29, '_bricks_page_content_2', $this->fixture('bricks-shortcode-element._bricks_page_content_2.txt'));

		$this->assertSame(array(29), $this->located_post_ids(4));
		$locations = DB::get_feed_shortcode_locations(4);
		$this->assertSame('Bricks page', $locations[0]['page_text']);
	}

	/**
	 * Bricks keeps a header or footer template's elements in their own keys, on a `bricks_template` post
	 * (BRICKS_DB_PAGE_HEADER / BRICKS_DB_PAGE_FOOTER / BRICKS_DB_TEMPLATE_SLUG, Bricks 2.3.3 php-stubs).
	 *
	 * @dataProvider bricks_template_keys
	 */
	public function test_a_feed_in_a_bricks_header_or_footer_template_is_listed(string $key): void
	{
		$GLOBALS['wp_post_types_mock']['bricks_template'] = false;
		$this->wpdb->rows[] = array(
			'ID'           => 31,
			'post_title'   => 'Site header',
			'post_type'    => 'bricks_template',
			'post_status'  => 'publish',
			'post_date'    => '2026-11-14 10:31:00',
			'post_content' => '',
		);
		$this->meta(31, $key, $this->fixture('bricks-shortcode-element._bricks_page_content_2.txt'));

		$this->assertContains('bricks_template', DB::scanned_post_types(), 'a non-public template type is scanned like wp_template_part');
		$this->assertSame(array(31), $this->located_post_ids(4));
	}

	/** @return array<string,array{0:string}> */
	public static function bricks_template_keys(): array
	{
		return array(
			'header' => array('_bricks_page_header_2'),
			'footer' => array('_bricks_page_footer_2'),
		);
	}

	public function test_bricks_template_keys_follow_bricks_being_active(): void
	{
		$GLOBALS['wp_template_mock'] = 'twentytwentyfive';
		$this->assertSame(array(), array_intersect(array('_bricks_page_header_2', '_bricks_page_footer_2'), DB::active_builder_meta_keys()));

		$GLOBALS['wp_template_mock'] = 'bricks';
		$this->assertContains('_bricks_page_header_2', DB::active_builder_meta_keys());
		$this->assertContains('_bricks_page_footer_2', DB::active_builder_meta_keys());
	}

	public function test_a_feed_in_a_siteorigin_layout_block_is_listed(): void
	{
		// The block-editor path: no panels_data meta, the widgets sit in the block's attribute JSON in post_content,
		// where serialize_block() writes the shortcode's quotes as ". Fixture is serialize_block()'s own output.
		$this->page(294938, 'SiteOrigin Layout Block', $this->fixture('siteorigin-layout-block.post_content.html'));

		$this->assertSame(array(294938), $this->located_post_ids(7));
	}

	public function test_schema_finds_a_feed_in_a_siteorigin_layout_block(): void
	{
		$this->assertSame(array(7), (new SBR_Schema_Service())->detect_feed_ids($this->fixture('siteorigin-layout-block.post_content.html')));
	}

	public function test_a_badge_in_a_siteorigin_layout_block_is_matched(): void
	{
		$method = new ReflectionMethod(SBR_Trust_Badge_Store::class, 'content_places_badge');
		$method->setAccessible(true);
		$content = $this->fixture('siteorigin-layout-block-badge.post_content.html');

		$this->assertTrue($method->invoke(null, $content, 12));
		$this->assertFalse($method->invoke(null, $content, 1));
	}

	public function test_the_serialized_row_is_read_without_unserializing_it(): void
	{
		// Parsed as text: no unserialize(), so a stored object can never be instantiated.
		$this->assertSame(array(3 => 3), DB::feed_ids_in_meta($this->fixture('beaver-wp-text-widget._fl_builder_data.txt')));
		$this->assertSame(array(1 => 1), DB::feed_ids_in_meta($this->fixture('siteorigin-text-widget.panels_data.txt')));
	}

	// ---------- AC2: Elementor and post content, exactly as before ----------

	public function test_elementor_and_post_content_placements_are_unchanged(): void
	{
		$this->page(40, 'Elementor page', '');
		$this->meta(40, '_elementor_data', '[{"elType":"widget","widgetType":"sb-reviews-feed","settings":{"feed_id":"7"}}]');
		$this->page(41, 'Shortcode page', '[reviews-feed feed="7"]');

		$this->assertSame(array(41, 40), $this->located_post_ids(7));
	}

	public function test_a_site_filter_on_the_meta_keys_still_wins(): void
	{
		// The filter has existed since 2.13.1; a site that narrowed it keeps its own list.
		$GLOBALS['wp_filter_mock']['sbr_feed_locations_meta_keys'] = array('_elementor_data');
		$this->page(19, 'SiteOrigin text widget', '');
		$this->meta(19, 'panels_data', $this->fixture('siteorigin-text-widget.panels_data.txt'));

		$this->assertSame(array(), $this->located_post_ids(1));
	}

	// ---------- AC3: a mention is not a placement ----------

	public function test_a_builder_page_that_only_mentions_feed_is_not_counted(): void
	{
		// Two SiteOrigin pages for feed 5: one places it, one only mentions it ("Set feed=5 in the reviews-feed docs.",
		// which passes the LIKE prefilter). Exactly the placing page is listed: base lists neither, a loose parser both.
		$placing = str_replace('feed="1"', 'feed="5"', $this->fixture('siteorigin-text-widget.panels_data.txt'));
		$this->page(26, 'SiteOrigin places feed 5', '');
		$this->meta(26, 'panels_data', $placing);
		$this->page(27, 'SiteOrigin mentions feed= only', '');
		$this->meta(27, 'panels_data', $this->fixture('siteorigin-feed-mention-only.panels_data.txt'));

		$this->assertSame(array(26), $this->located_post_ids(5));
		$this->assertSame(1, DB::count_feed_shortcode_locations(5));
	}

	// ---------- AC4: still one prefiltered meta query ----------

	public function test_the_meta_pass_is_one_query_over_every_builder_key(): void
	{
		$this->page(19, 'SiteOrigin text widget', '');
		$this->meta(19, 'panels_data', $this->fixture('siteorigin-text-widget.panels_data.txt'));

		DB::get_all_feed_shortcode_locations();

		$candidate_queries = array_values(array_filter(
			$this->wpdb->queries,
			function ($sql) {
				return false !== strpos($sql, 'INNER JOIN ' . $this->wpdb->posts);
			}
		));

		$this->assertCount(1, $candidate_queries);
		$this->assertStringContainsString(
			"m.meta_key IN ('_elementor_data','panels_data','_fl_builder_data','_bricks_page_content_2','_bricks_page_header_2','_bricks_page_footer_2')",
			$candidate_queries[0]
		);
		$this->assertStringContainsString("m.meta_value LIKE '%reviews-feed%'", $candidate_queries[0]);
		// `sb-reviews-feed` contains `reviews-feed`: a second LIKE would only re-scan the rows the first rejected.
		$this->assertStringNotContainsString('sb-reviews-feed', $candidate_queries[0]);
	}

	public function test_an_inactive_builder_s_rows_are_not_scanned(): void
	{
		// Bricks switched away: its leftover rows render nothing, so the scan skips the key and never reads them.
		$GLOBALS['wp_template_mock'] = 'twentytwentyfive';
		$this->page(29, 'Bricks page', '');
		$this->meta(29, '_bricks_page_content_2', $this->fixture('bricks-shortcode-element._bricks_page_content_2.txt'));

		$this->assertSame(array('_elementor_data', 'panels_data', '_fl_builder_data'), DB::feed_location_meta_keys());
		$this->assertSame(array(), $this->located_post_ids(4));
	}

	public function test_a_custom_widget_marker_is_kept_beside_the_default(): void
	{
		// A filtered widget type with no "reviews-feed" in it still needs its own LIKE (SMASH-2109).
		$GLOBALS['wp_filter_mock']['sbr_feed_locations_widget_types'] = array('sb-reviews-feed', 'my-wrapper');
		$this->page(19, 'SiteOrigin text widget', '');
		$this->meta(19, 'panels_data', $this->fixture('siteorigin-text-widget.panels_data.txt'));

		DB::get_all_feed_shortcode_locations();

		$scan = implode("\n", $this->wpdb->queries);
		$this->assertStringContainsString("LIKE '%my-wrapper%'", $scan);
		$this->assertStringNotContainsString("LIKE '%sb-reviews-feed%'", $scan);
	}

	// ---------- AC5: a builder save refreshes the map ----------

	public function test_a_builder_meta_write_busts_both_placement_caches(): void
	{
		$GLOBALS['wp_post_type_by_id_mock'][19] = 'page';

		sbr_flush_placement_caches_on_builder_meta(0, 19, 'panels_data');

		$this->assertSame(2, $GLOBALS['wp_options_mock'][DB::FEED_LOCATIONS_VERSION_OPTION]);
		$this->assertSame(2, $GLOBALS['wp_options_mock'][SBR_Trust_Badge_Store::INSTANCE_MAP_VERSION_OPTION]);
	}

	public function test_an_unrelated_meta_write_does_not_bust_the_caches(): void
	{
		$GLOBALS['wp_post_type_by_id_mock'][19] = 'page';

		sbr_flush_placement_caches_on_builder_meta(0, 19, '_edit_lock');
		sbr_flush_placement_caches_on_builder_meta(0, 19, '_fl_builder_draft');

		$this->assertArrayNotHasKey(DB::FEED_LOCATIONS_VERSION_OPTION, $GLOBALS['wp_options_mock']);
		$this->assertArrayNotHasKey(SBR_Trust_Badge_Store::INSTANCE_MAP_VERSION_OPTION, $GLOBALS['wp_options_mock']);
	}

	public function test_a_revision_meta_write_does_not_bust_the_caches(): void
	{
		// Beaver writes layout meta to revisions too (FLBuilderModel::update_layout_data()).
		$GLOBALS['wp_post_type_by_id_mock'][55] = 'page';
		$GLOBALS['wp_post_revisions_mock']      = array(55);

		sbr_flush_placement_caches_on_builder_meta(0, 55, '_fl_builder_data');

		$this->assertArrayNotHasKey(DB::FEED_LOCATIONS_VERSION_OPTION, $GLOBALS['wp_options_mock']);
	}

	public function test_the_meta_write_hooks_are_registered(): void
	{
		foreach (array('added_post_meta', 'updated_post_meta', 'deleted_post_meta') as $hook) {
			// Registered once, when bootstrap.php loads sbr-functions.php; other tests reset sbr_test_actions.
			$callbacks = array_column(isset($GLOBALS['sbr_test_actions_at_load'][$hook]) ? $GLOBALS['sbr_test_actions_at_load'][$hook] : array(), 'callback');
			$this->assertContains('sbr_flush_placement_caches_on_builder_meta', $callbacks, $hook);
		}
	}

	// ---------- AC6: one list, read by the scan, schema and badges ----------

	public function test_the_default_list_names_all_four_builders(): void
	{
		$this->assertSame(
			array('_elementor_data', 'panels_data', '_fl_builder_data', '_bricks_page_content_2', '_bricks_page_header_2', '_bricks_page_footer_2'),
			DB::feed_location_meta_keys()
		);
	}

	public function test_a_filtered_list_drops_empty_and_non_string_keys(): void
	{
		// An empty key makes get_post_meta() return every meta row, and a non-string desyncs the %s placeholders.
		$GLOBALS['wp_filter_mock']['sbr_feed_locations_meta_keys'] = array('', 'panels_data', 7, null, 'panels_data');

		$this->assertSame(array('panels_data'), DB::feed_location_meta_keys());
	}

	public function test_schema_reads_the_scan_s_list(): void
	{
		// A key only the filter knows about reaches schema, so the two cannot drift.
		$GLOBALS['wp_filter_mock']['sbr_feed_locations_meta_keys'] = array('_my_builder_layout');
		$GLOBALS['wp_postmeta_mock'] = array(7 => array('_my_builder_layout' => '<p>[reviews-feed feed="9"]</p>'));

		$method = new ReflectionMethod(SBR_Schema_Service::class, 'placement_feed_ids');
		$method->setAccessible(true);
		$ids = $method->invoke(new SBR_Schema_Service(), new \WP_Post((object) array('ID' => 7, 'post_content' => '')));

		$this->assertSame(array(9), $ids);
	}

	/**
	 * @return array<string, array{0: mixed}>
	 */
	public static function narrowing_filters(): array
	{
		return array(
			'empty list'       => array(array()),
			'false'            => array(false),
			'replacement list' => array(array('_elementor_data')),
		);
	}

	/**
	 * BC: since SMASH-2122 schema has read the builder keys whatever this filter returns, so a site that narrowed or
	 * emptied it for the location scan keeps its rich snippets.
	 *
	 * @dataProvider narrowing_filters
	 *
	 * @param mixed $filtered
	 */
	public function test_schema_still_reads_builder_keys_when_the_location_filter_narrows($filtered): void
	{
		$GLOBALS['wp_filter_mock']['sbr_feed_locations_meta_keys'] = $filtered;
		$GLOBALS['wp_postmeta_mock'] = array(7 => array('panels_data' => unserialize($this->fixture('siteorigin-text-widget.panels_data.txt'), array('allowed_classes' => false))));

		$method = new ReflectionMethod(SBR_Schema_Service::class, 'placement_feed_ids');
		$method->setAccessible(true);
		$ids = $method->invoke(new SBR_Schema_Service(), new \WP_Post((object) array('ID' => 7, 'post_content' => '')));

		$this->assertSame(array(1), $ids);
	}

	public function test_badges_default_to_the_same_list(): void
	{
		$this->assertSame(DB::BUILDER_META_KEYS, SBR_Trust_Badge_Store::instance_meta_keys());

		$GLOBALS['wp_template_mock'] = '';
		$this->assertSame(DB::active_builder_meta_keys(), SBR_Trust_Badge_Store::instance_meta_keys());
		$this->assertNotContains('_bricks_page_content_2', SBR_Trust_Badge_Store::instance_meta_keys());
	}

	public function test_inactive_plugin_builders_are_not_scanned(): void
	{
		// SiteOrigin and Beaver count as running only while the constant each defines on load exists.
		$property = (new ReflectionClass(DB::class))->getProperty('builder_version_constants');
		$property->setAccessible(true);
		$original = $property->getValue();
		$property->setValue(null, array('panels_data' => 'SBR_TEST_NOT_LOADED_SO', '_fl_builder_data' => 'SBR_TEST_NOT_LOADED_FL'));

		try {
			$this->assertSame(array('_elementor_data', '_bricks_page_content_2', '_bricks_page_header_2', '_bricks_page_footer_2'), DB::active_builder_meta_keys());
			$property->setValue(null, array('panels_data' => 'SBR_TEST_NOT_LOADED_SO', '_fl_builder_data' => 'FL_BUILDER_VERSION'));
			$this->assertSame(array('_elementor_data', '_fl_builder_data', '_bricks_page_content_2', '_bricks_page_header_2', '_bricks_page_footer_2'), DB::active_builder_meta_keys());
		} finally {
			$property->setValue(null, $original);
		}
	}

	public function test_bricks_is_detected_by_its_constant_under_a_renamed_folder(): void
	{
		// BRICKS_VERSION is what the Bricks theme defines on load; the folder name is only a fallback.
		if (! defined('SBR_TEST_BRICKS_VERSION_LOADED')) {
			define('SBR_TEST_BRICKS_VERSION_LOADED', '2.3.3');
		}
		$property = (new ReflectionClass(DB::class))->getProperty('builder_version_constants');
		$property->setAccessible(true);
		$original = $property->getValue();
		// The constant the Bricks theme's functions.php defines (Bricks 2.3.3 source, via its php-stubs).
		$this->assertSame('BRICKS_VERSION', $original['_bricks_page_content_2']);
		$GLOBALS['wp_template_mock'] = 'bricks-2-renamed';

		try {
			$this->assertNotContains('_bricks_page_content_2', DB::active_builder_meta_keys(), 'no constant, folder renamed: not active');
			$property->setValue(null, array_merge($original, array('_bricks_page_content_2' => 'SBR_TEST_BRICKS_VERSION_LOADED')));
			$this->assertContains('_bricks_page_content_2', DB::active_builder_meta_keys(), 'constant defined: active whatever the folder');
		} finally {
			$property->setValue(null, $original);
		}
	}

	public function test_a_bricks_child_theme_is_detected(): void
	{
		// A child theme's stylesheet is its own folder; get_template() still names the parent.
		$GLOBALS['wp_template_mock']   = 'bricks';
		$GLOBALS['wp_stylesheet_mock'] = 'bricks-child';

		try {
			$this->assertContains('_bricks_page_content_2', DB::active_builder_meta_keys());
		} finally {
			unset($GLOBALS['wp_stylesheet_mock']);
		}
	}

	public function test_activating_a_builder_is_picked_up_without_a_flush(): void
	{
		// A builder can come online with no hook we see (network activation on another blog, an mu-plugin, a theme
		// switch). The scanned key set is part of both cache keys, so the next read misses the old map by itself.
		$GLOBALS['wp_template_mock'] = 'twentytwentyfive';
		$this->page(29, 'Bricks page', '');
		$this->meta(29, '_bricks_page_content_2', $this->fixture('bricks-shortcode-element._bricks_page_content_2.txt'));
		$this->assertSame(array(), $this->located_post_ids(4));
		$badge_key = SBR_Trust_Badge_Store::instance_map_cache_key();

		$GLOBALS['wp_template_mock'] = 'bricks';
		$this->clear_memo();

		$this->assertSame(array(29), $this->located_post_ids(4));
		$this->assertNotSame($badge_key, SBR_Trust_Badge_Store::instance_map_cache_key());
	}

	public function test_a_badge_filter_returning_a_non_array_still_disables_the_builder_scan(): void
	{
		// Unchanged contract: meta_candidates() returned no rows for a non-array filter value before SMASH-2298.
		$GLOBALS['wp_filter_mock']['sbr_badge_instance_meta_keys'] = '_elementor_data';

		$this->assertSame(array(), SBR_Trust_Badge_Store::instance_meta_keys());
	}

	public function test_a_badge_in_a_siteorigin_widget_is_matched(): void
	{
		$method = new ReflectionMethod(SBR_Trust_Badge_Store::class, 'meta_places_badge');
		$method->setAccessible(true);
		$raw = $this->fixture('siteorigin-text-widget-badge.panels_data.txt');

		$this->assertTrue($method->invoke(null, $raw, 12));
		$this->assertFalse($method->invoke(null, $raw, 1));
	}

	// ---------- helpers ----------

	/**
	 * @param string $name
	 * @return string
	 */
	private function fixture($name)
	{
		return (string) file_get_contents(__DIR__ . '/fixtures/smash-2298/' . $name);
	}

	/**
	 * @param int    $id
	 * @param string $title
	 * @param string $content
	 * @return void
	 */
	private function page($id, $title, $content)
	{
		$this->wpdb->rows[] = array(
			'ID'           => $id,
			'post_title'   => $title,
			'post_type'    => 'page',
			'post_status'  => 'publish',
			'post_date'    => sprintf('2026-11-14 10:%02d:00', $id % 60),
			'post_content' => $content,
		);
	}

	/**
	 * @param int    $post_id
	 * @param string $key
	 * @param string $value
	 * @return void
	 */
	private function meta($post_id, $key, $value)
	{
		$this->wpdb->meta_rows[] = array(
			'post_id'    => $post_id,
			'meta_key'   => $key,
			'meta_value' => $value,
		);
	}

	/**
	 * @param int $feed_id
	 * @return array<int, int>
	 */
	private function located_post_ids($feed_id)
	{
		$ids = array();
		foreach (DB::get_feed_shortcode_locations($feed_id, 20) as $location) {
			$ids[] = (int) $location['post_id'];
		}

		return $ids;
	}

	private function clear_memo(): void
	{
		$property = (new ReflectionClass(DB::class))->getProperty('feed_locations_memo');
		$property->setAccessible(true);
		$property->setValue(null, array());
	}
}
