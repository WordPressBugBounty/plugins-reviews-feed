<?php

namespace SmashBalloon\Reviews\Tests\Unit;

use PHPUnit\Framework\TestCase;
use ReflectionClass;
use SmashBalloon\Reviews\Common\Badges\SBR_Trust_Badge_Builder;
use SmashBalloon\Reviews\Common\ReviewAlerts\SBR_ReviewAlert_Builder;
use SmashBalloon\Reviews\Common\Util;

/**
 * The ?ver= the Review Alerts and Trust Badges builders put on the shared
 * customizer bundle (SMASH-2076).
 *
 * Each test drives the builders' real enqueue methods and reads what they
 * handed wp_enqueue_style()/wp_enqueue_script(). Every test defines
 * SB_CUSTOMIZER_ASSETS, and a constant cannot be undeclared, so each one runs in
 * its own process.
 */
class Smash2076CustomizerAssetVersionTest extends TestCase
{
	private const CSS = 'build/static/css/main.css';
	private const JS  = 'build/static/js/main.js';

	/** This plugin's own vendored copy, relative to SBR_PLUGIN_DIR. */
	private const OWN = 'vendor/smashballoon/customizer/sb-common/sb-customizer/';

	/** @var string[] Directories this test created, removed in tearDown. */
	private $temp_dirs = array();

	/** @var string[] Stub files and directories this test created under vendor/, deepest last. */
	private $created_paths = array();

	/** @var array<string, mixed> Globals this test writes, restored in tearDown. */
	private $globals_before = array();

	/**
	 * @return void
	 */
	protected function setUp(): void
	{
		parent::setUp();

		foreach (array( 'sbr_test_enqueued_styles', 'sbr_test_registered_styles', 'sbr_test_enqueued_scripts', 'sbr_test_doing_it_wrong', 'wp_options_mock' ) as $key) {
			$this->globals_before[ $key ] = $GLOBALS[ $key ] ?? null;
			$GLOBALS[ $key ]              = array();
		}
	}

	/**
	 * @return void
	 */
	protected function tearDown(): void
	{
		foreach ($this->globals_before as $key => $value) {
			if (null === $value) {
				unset($GLOBALS[ $key ]);
			} else {
				$GLOBALS[ $key ] = $value;
			}
		}

		foreach (array_reverse($this->created_paths) as $path) {
			is_dir($path) ? rmdir($path) : unlink($path);
		}

		foreach (array_reverse($this->temp_dirs) as $dir) {
			$this->remove_tree($dir);
		}

		parent::tearDown();
	}

	/**
	 * The normal install's layout: the URL is the served one and the version is
	 * that copy's mtime, with nothing reported. A stub bundle in a temp content
	 * dir, so it runs where vendor/ is not built (CI).
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 * @return void
	 */
	public function test_rendered_urls_are_unchanged_when_this_plugin_serves_the_bundle()
	{
		$content = $this->temp_dir();
		$rel     = '/plugins/sb-reviews/' . rtrim(self::OWN, '/');
		$assets  = 'https://example.test/wp-content' . $rel;

		$this->write_file($content . $rel . '/' . self::CSS, 1700000300);
		$this->write_file($content . $rel . '/' . self::JS, 1700000000);
		$this->define_site($content, $assets);

		$css = SBRVER . '.1700000300';
		$js  = SBRVER . '.1700000000';

		$this->assertSame(
			array(
				'alerts upsell css' => array( $assets . '/' . self::CSS, $css ),
				'alerts css'        => array( $assets . '/' . self::CSS, $css ),
				'alerts js'         => array( $assets . '/' . self::JS, $js ),
				'badges upsell css' => array( $assets . '/' . self::CSS, $css ),
			),
			$this->enqueue_all()
		);
		$this->assertSame(array(), $GLOBALS['sbr_test_doing_it_wrong'], 'a readable bundle must not report anything');
	}

	/**
	 * Another Smash Balloon plugin can own SB_CUSTOMIZER_ASSETS (bootstrap.php
	 * defines it behind `! defined()`). The browser then loads that plugin's
	 * copy, so that copy's mtime is the one that has to move ?ver=.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 * @return void
	 */
	public function test_the_version_follows_the_copy_the_browser_loads()
	{
		$content = $this->temp_dir();
		$rel     = '/plugins/other-sb-plugin/vendor/smashballoon/customizer/sb-common/sb-customizer';
		$css     = $content . $rel . '/' . self::CSS;
		$js      = $content . $rel . '/' . self::JS;

		$this->write_file($css, 1700000300);
		$this->write_file($js, 1700000000);

		// http where WP_CONTENT_URL is https: plugin_dir_url() follows the request.
		$this->define_site($content, 'http://example.test/wp-content' . $rel);

		$queue = $this->enqueue_all();

		$this->assertSame(SBRVER . '.1700000300', $queue['alerts css'][1]);
		$this->assertSame(SBRVER . '.1700000000', $queue['alerts js'][1]);
		$this->assertSame(SBRVER . '.1700000300', $queue['badges upsell css'][1]);

		// A plugin update that ships a new bundle has to move the URL.
		$this->write_file($js, 1700000600);

		$this->assertSame(SBRVER . '.1700000600', $this->enqueue_all()['alerts js'][1]);
	}

	/**
	 * The defect the ticket is about: an unreadable bundle used to fall back to
	 * SBRVER without a word, which is the 30-day stale-cache bug coming back
	 * unnoticed. The enqueue still has to happen; the miss has to be reported.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 * @return void
	 */
	public function test_an_unreadable_bundle_is_reported_and_still_enqueued()
	{
		$content = $this->temp_dir();
		$assets  = 'https://example.test/wp-content/plugins/moved-sb-plugin/vendor/smashballoon/customizer/sb-common/sb-customizer';

		$this->define_site($content, $assets);

		$queue = $this->enqueue_all();

		$this->assertSame(array( $assets . '/' . self::CSS, SBRVER ), $queue['alerts css']);
		$this->assertSame(array( $assets . '/' . self::JS, SBRVER ), $queue['alerts js']);
		$this->assertSame(array( $assets . '/' . self::CSS, SBRVER ), $queue['badges upsell css']);

		$reports = $GLOBALS['sbr_test_doing_it_wrong'];

		// One per enqueue: alerts upsell css, alerts css + js, badges upsell css.
		$this->assertCount(4, $reports);
		$this->assertSame('SmashBalloon\Reviews\Common\Util::customizer_asset_version', $reports[0]['function_name']);
		$this->assertStringContainsString(self::CSS, $reports[0]['message']);
		$this->assertStringContainsString($assets, $reports[0]['message'], 'the message must say which copy was looked for');
		$this->assertStringContainsString(self::JS, $reports[2]['message']);
	}

	/**
	 * A URL that does not sit under wp-content (a CDN rewrite, a relocated
	 * content dir) cannot be mapped to a file. It keeps versioning by our own
	 * copy, exactly as before.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 * @return void
	 */
	public function test_an_unmappable_url_keeps_versioning_by_this_plugins_copy()
	{
		// Our own copy is the fallback, so it has to exist: the real build, or a stub where vendor/ is not built (CI).
		$own = $this->own_bundle_file(self::CSS);
		$this->own_bundle_file(self::JS);

		$this->define_site($this->temp_dir(), 'https://cdn.example.net/sb-customizer');

		$this->assertSame(SBRVER . '.' . filemtime($own), $this->enqueue_all()['alerts css'][1]);
		$this->assertSame(array(), $GLOBALS['sbr_test_doing_it_wrong']);
	}

	/**
	 * An unmappable URL with our own copy missing too: the file we stat is not the one served,
	 * so its absence proves nothing and a CDN install must not log it on every admin load.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 * @return void
	 */
	public function test_an_unmappable_url_does_not_report_a_missing_own_copy()
	{
		$own = rtrim(SBR_PLUGIN_DIR, '/') . '/' . self::OWN;

		if (is_readable($own . self::JS) || is_readable($own . self::CSS)) {
			$this->markTestSkipped('vendor/ has a built customizer here; this case needs our own copy missing.');
		}

		$this->define_site($this->temp_dir(), 'https://cdn.example.net/sb-customizer');

		$queue = $this->enqueue_all();

		$this->assertSame(array( 'https://cdn.example.net/sb-customizer/' . self::JS, SBRVER ), $queue['alerts js']);
		$this->assertSame(SBRVER, $queue['alerts css'][1]);
		$this->assertSame(array(), $GLOBALS['sbr_test_doing_it_wrong'], 'an unmappable URL is a blind spot, not a missing build');
	}

	/**
	 * `wp-content-cdn/` starts with `wp-content` but is not under it; mapping it
	 * would stat a file in the wrong tree. Same boundary as sb-customizer's
	 * SB_Utils::served_path().
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 * @return void
	 */
	public function test_a_sibling_of_wp_content_is_not_mapped_into_it()
	{
		$content = $this->temp_dir();

		$this->define_site($content, 'https://example.test/wp-content-cdn/sb-customizer');

		$this->assertSame('', Util::customizer_asset_path(self::JS));
	}

	/**
	 * The dev server serves its own main.js from localhost:3000, so there is no
	 * build file to version it by. Stat-ing one anyway reported a miss on every
	 * admin page load of a dev install with no local build.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 * @return void
	 */
	public function test_the_dev_server_script_is_not_versioned_against_the_build()
	{
		$this->use_dev_server();
		$this->define_site($this->temp_dir(), 'https://example.test/wp-content/plugins/sb-reviews/' . rtrim(self::OWN, '/'));

		$GLOBALS['wp_options_mock']['sbr_statuses'] = array( 'license_tier' => 2 );
		$this->alerts_builder()->enqueue_admin_scripts();

		$this->assert_dev_server_enqueue();
	}

	/**
	 * Same for the shared enqueue Trust Badges uses: its licensed branch builds
	 * its data from the database first, so the helper is driven directly here and
	 * BadgeAssetVersionTest pins that the builder calls it.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 * @return void
	 */
	public function test_the_shared_app_enqueue_does_not_version_the_dev_server_script()
	{
		$this->use_dev_server();
		$this->define_site($this->temp_dir(), 'https://example.test/wp-content/plugins/sb-reviews/' . rtrim(self::OWN, '/'));

		Util::enqueue_customizer_app();

		$this->assert_dev_server_enqueue();
	}

	/**
	 * In production the shared enqueue ships both files, versioned by the copy served.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 * @return void
	 */
	public function test_the_shared_app_enqueue_versions_the_production_bundle()
	{
		$content = $this->temp_dir();
		$rel     = '/plugins/sb-reviews/' . rtrim(self::OWN, '/');
		$assets  = 'https://example.test/wp-content' . $rel;

		$this->write_file($content . $rel . '/' . self::CSS, 1700000300);
		$this->write_file($content . $rel . '/' . self::JS, 1700000000);
		$this->define_site($content, $assets);

		Util::enqueue_customizer_app();

		$this->assertSame(array( $assets . '/' . self::CSS, SBRVER . '.1700000300' ), $this->style());
		$script = $GLOBALS['sbr_test_enqueued_scripts']['sb-customizer-app'];
		$this->assertSame(array( $assets . '/' . self::JS, SBRVER . '.1700000000' ), array( $script['src'], $script['ver'] ));
		$this->assertSame(array( 'wp-i18n', 'wp-api-fetch', 'jquery' ), $script['deps']);
		$this->assertTrue($script['in_footer']);
		$this->assertSame(array(), $GLOBALS['sbr_test_doing_it_wrong']);
	}

	/**
	 * The dev-server enqueue: the localhost script with no ?ver=, no built
	 * stylesheet (the dev server injects its own), and nothing reported.
	 *
	 * @return void
	 */
	private function assert_dev_server_enqueue()
	{
		$script = $GLOBALS['sbr_test_enqueued_scripts']['sb-customizer-app'] ?? array( 'src' => 'not enqueued', 'ver' => 'not enqueued' );

		$this->assertSame('http://localhost:3000/static/js/main.js', $script['src']);
		$this->assertNull($script['ver'], 'the dev server script is not versioned by a build file');
		$this->assertArrayNotHasKey('sb-customizer-style', $GLOBALS['sbr_test_enqueued_styles']);
		$this->assertSame(array(), $GLOBALS['sbr_test_doing_it_wrong'], 'a dev server with no local build must not report a miss');
	}

	/**
	 * Swap in an SB_Utils whose is_production() is false. Has to win the race
	 * with the autoloader, which this separate process has not run for it yet.
	 *
	 * @return void
	 */
	private function use_dev_server()
	{
		$this->assertFalse(class_exists(\Smashballoon\Customizer\V2\SB_Utils::class, false), 'the real SB_Utils is already loaded');
		require_once dirname(__DIR__) . '/Support/DevServerSbUtils.php';
	}

	/**
	 * This plugin's own vendored copy of a bundle file: the real build, or a stub
	 * created for the test (and removed in tearDown) where vendor/ is not built.
	 *
	 * @param string $relative Path under sb-customizer/.
	 * @return string
	 */
	private function own_bundle_file($relative)
	{
		$path = rtrim(SBR_PLUGIN_DIR, '/') . '/' . self::OWN . $relative;

		if (is_readable($path)) {
			return $path;
		}

		$missing = array();

		for ($dir = dirname($path); ! is_dir($dir); $dir = dirname($dir)) {
			$missing[] = $dir;
		}

		foreach (array_reverse($missing) as $dir) {
			$this->assertTrue(mkdir($dir), 'could not create ' . $dir);
			$this->created_paths[] = $dir;
		}

		$this->assertNotFalse(file_put_contents($path, '/* stub bundle */'), 'could not write ' . $path);
		$this->created_paths[] = $path;

		return $path;
	}

	/**
	 * Every customizer-bundle enqueue the two builders make, as [src, ver].
	 *
	 * @return array<string, array{0: mixed, 1: mixed}>
	 */
	private function enqueue_all()
	{
		$out = array();

		// Review Alerts below Pro Plus: the stylesheet only.
		$GLOBALS['wp_options_mock']['sbr_statuses'] = array( 'license_tier' => 1 );
		$this->reset_queue();
		$this->alerts_builder()->enqueue_admin_scripts();
		$out['alerts upsell css'] = $this->style();

		// Review Alerts on Pro Plus: stylesheet and app.
		$GLOBALS['wp_options_mock']['sbr_statuses'] = array( 'license_tier' => 2 );
		$this->reset_queue();
		$this->alerts_builder()->enqueue_admin_scripts();
		$out['alerts css'] = $this->style();
		$script            = $GLOBALS['sbr_test_enqueued_scripts']['sb-customizer-app'] ?? array( 'src' => 'not enqueued', 'ver' => null );
		$out['alerts js']  = array( $script['src'], $script['ver'] );

		// Trust Badges below Pro Plus. The licensed branch builds its data from
		// the database before it enqueues, so it is covered by the source guard in
		// BadgeAssetVersionTest instead.
		$this->reset_queue();
		( new ReflectionClass(SBR_Trust_Badge_Builder::class) )->newInstanceWithoutConstructor()->enqueue_assets();
		$out['badges upsell css'] = $this->style();

		return $out;
	}

	/**
	 * Review Alerts with its two database reads answered empty.
	 *
	 * @return SBR_ReviewAlert_Builder
	 */
	private function alerts_builder()
	{
		return new class () extends SBR_ReviewAlert_Builder {
			// phpcs:ignore Generic.CodeAnalysis.UselessOverridingMethod.Found -- skips the Proxy the parent requires
			public function __construct()
			{
			}

			public function get_popups_data(): array
			{
				return array();
			}

			public function custom_builder_data(): array
			{
				return array();
			}
		};
	}

	/**
	 * @return array{0: mixed, 1: mixed}
	 */
	private function style()
	{
		$style = $GLOBALS['sbr_test_enqueued_styles']['sb-customizer-style'] ?? array( 'src' => 'not enqueued', 'ver' => null );

		return array( $style['src'], $style['ver'] );
	}

	/**
	 * @return void
	 */
	private function reset_queue()
	{
		$GLOBALS['sbr_test_enqueued_styles']   = array();
		$GLOBALS['sbr_test_registered_styles'] = array();
		$GLOBALS['sbr_test_enqueued_scripts']  = array();
	}

	/**
	 * @param string $content_dir What WP_CONTENT_DIR points at.
	 * @param string $assets_url  What SB_CUSTOMIZER_ASSETS points at.
	 * @return void
	 */
	private function define_site($content_dir, $assets_url)
	{
		define('WP_CONTENT_DIR', $content_dir);
		define('WP_CONTENT_URL', 'https://example.test/wp-content');
		define('SB_CUSTOMIZER_ASSETS', $assets_url);
		define('SBR_PRO', true);

		// SB_Utils::get_icons() globs this; empty is enough.
		$common = $this->temp_dir();
		mkdir($common . '/sb-customizer/assets/icons', 0777, true);
		define('SB_COMMON_ASSETS_DIR', $common . '/');
	}

	/**
	 * @return string
	 */
	private function temp_dir()
	{
		$dir = sys_get_temp_dir() . '/sbr-2076-' . uniqid('', true);
		$this->assertTrue(mkdir($dir, 0777, true), 'could not create ' . $dir);
		$this->temp_dirs[] = $dir;

		return $dir;
	}

	/**
	 * @param string $path  File to write.
	 * @param int    $mtime Modification time to give it.
	 * @return void
	 */
	private function write_file($path, $mtime)
	{
		if (! is_dir(dirname($path))) {
			mkdir(dirname($path), 0777, true);
		}

		file_put_contents($path, '/* built */');
		touch($path, $mtime);
		clearstatcache(true, $path);
	}

	/**
	 * @param string $dir Directory to delete with everything under it.
	 * @return void
	 */
	private function remove_tree($dir)
	{
		if (! is_dir($dir)) {
			return;
		}

		foreach ((array) scandir($dir) as $entry) {
			if ('.' === $entry || '..' === $entry) {
				continue;
			}

			$path = $dir . '/' . $entry;

			if (is_dir($path) && ! is_link($path)) {
				$this->remove_tree($path);
			} else {
				unlink($path);
			}
		}

		rmdir($dir);
	}
}
