<?php

namespace SmashBalloon\Reviews\Tests\Unit\Badges;

use PHPUnit\Framework\TestCase;
use SmashBalloon\Reviews\Common\Badges\SBR_Badge_Image;

/**
 * The badge's oklch values live in three languages and must agree (SBR-163).
 *
 * The web badge derives its colours in CSS, the emailed PNG derives the same
 * colours in PHP because a rasteriser cannot read a custom property, and the
 * editor's readout derives them again in JS so the swatch matches the render.
 * Three copies of one design decision, in three files that cannot share a
 * literal.
 *
 * A review round on sb-customizer#192 called that out, and it was already true:
 * the tinted footer band was `oklch(0.42 0.12 h)` in PHP against
 * `oklch(0.41 0.13 h)` in CSS, so the same badge mailed out with a footer strip
 * a shade off the one on the page. Four of the five tinted values agreed; one
 * had drifted, silently, with nothing to catch it.
 *
 * So the fix is not deduplication — it is impossible across PHP, CSS and JS —
 * it is making the next drift fail here. The CSS and JS sides are assets and are
 * read as files (the artefact is the subject there). The PHP side is CALLED since
 * SMASH-2074: palette() is asked for each colour at several hues and compared with
 * oklch_to_hex() of the stylesheet's own numbers, so a rewritten expression that
 * still yields the right colour passes and a drifted one fails.
 */
class BadgeColourParityTest extends TestCase
{
	/**
	 * @return string
	 */
	protected function css()
	{
		$path = dirname(__DIR__, 3) . '/assets/css/sbr-trust-badge.css';

		$this->assertFileExists($path, 'the badge stylesheet is the reference for every other copy');

		return (string) file_get_contents($path);
	}

	/** Hues spread round the wheel, so one coincidental hex cannot pass a drift. */
	const HUES = array( 0, 37, 120, 200, 250, 330 );

	/**
	 * The palette the emailed PNG paints with.
	 *
	 * @param string $theme      Theme.
	 * @param int    $tint_hue   Tint hue.
	 * @param int    $accent_hue Accent hue, or -1.
	 *
	 * @return array<string, string>
	 */
	protected function palette($theme, $tint_hue, $accent_hue = -1)
	{
		$method = new \ReflectionMethod(SBR_Badge_Image::class, 'palette');
		$method->setAccessible(true);

		return (array) $method->invoke(null, $theme, $tint_hue, $accent_hue);
	}

	/**
	 * The hex the stylesheet's oklch() resolves to, by the same conversion.
	 *
	 * @param string $l Lightness, as written in the CSS.
	 * @param string $c Chroma, as written in the CSS.
	 * @param int    $h Hue.
	 *
	 * @return string
	 */
	protected function hex($l, $c, $h)
	{
		$method = new \ReflectionMethod(SBR_Badge_Image::class, 'oklch_to_hex');
		$method->setAccessible(true);

		return (string) $method->invoke(null, (float) $l, (float) $c, $h);
	}

	/**
	 * A CSS value the test needs, failing with a message rather than a warning.
	 *
	 * @param array<string, array{0: string, 1: string}> $css      Parsed declarations.
	 * @param string                                     $property Custom property.
	 *
	 * @return array{0: string, 1: string}
	 */
	protected function declared(array $css, $property)
	{
		$this->assertArrayHasKey($property, $css, "{$property} no longer derives from oklch in the stylesheet");

		return $css[ $property ];
	}

	/**
	 * Every `oklch(l c …)` a CSS custom property is set to, keyed by property.
	 *
	 * @param string $css Stylesheet source.
	 *
	 * @return array<string, array{0: string, 1: string}>
	 */
	protected function css_oklch($css)
	{
		preg_match_all(
			'/(--[a-z0-9-]+):\s*oklch\(\s*([0-9.]+)\s+([0-9.]+)\s/i',
			$css,
			$matches,
			PREG_SET_ORDER
		);

		$out = array();

		foreach ($matches as $match) {
			// First wins: the plain declaration precedes the @supports override,
			// and both carry the same numbers by design.
			if (! isset($out[$match[1]])) {
				$out[$match[1]] = array( $match[2], $match[3] );
			}
		}

		return $out;
	}

	/**
	 * The stylesheet must still declare the tinted family this test compares.
	 *
	 * @return void
	 */
	public function test_the_stylesheet_declares_the_tinted_oklch_family()
	{
		$found = $this->css_oklch($this->css());

		foreach (array( '--sbr-tbb-surface', '--sbr-tbb-muted', '--sbr-tbb-line', '--sbr-tbb-foot', '--sbr-tbb-star-base' ) as $property) {
			$this->assertArrayHasKey(
				$property,
				$found,
				"{$property} no longer derives from oklch in CSS — if that is deliberate, this test's PHP counterpart needs the same change"
			);
		}
	}

	/**
	 * The five tinted values, PHP against CSS. This is the pair that had drifted.
	 *
	 * @return void
	 */
	public function test_every_tinted_value_matches_the_stylesheet()
	{
		$css = $this->css_oklch($this->css());

		$roles = array(
			'--sbr-tbb-surface'   => 'surface',
			'--sbr-tbb-muted'     => 'muted',
			'--sbr-tbb-line'      => 'line',
			'--sbr-tbb-foot'      => 'foot',
			'--sbr-tbb-star-base' => 'starBase',
		);

		foreach ($roles as $property => $role) {
			list( $l, $c ) = $this->declared($css, $property);

			foreach (self::HUES as $hue) {
				$this->assertSame(
					$this->hex($l, $c, $hue),
					$this->palette('tinted', $hue)[ $role ],
					"the emailed PNG must derive '{$role}' at the same lightness/chroma the page does ({$property}: {$l} {$c}, hue {$hue})"
				);
			}
		}
	}

	/**
	 * The tinted star fill, which is the palette entry that is NOT a derivation.
	 *
	 * Found by looking at a real badge: the emailed PNG drew WHITE stars and the same
	 * badge on the page drew GOLD ones. The stylesheet's own header says "stars go
	 * white" and SBR_Badge_Image's tinted palette uses '#ffffff' — but the CSS never
	 * DECLARED `--sbr-tbb-star-fill`, so
	 * `var(--sbr-tb-star, var(--sbr-tbb-star-fill, var(--sb-color-yellow-500)))`
	 * fell through to the gold token on every tinted badge in a browser.
	 *
	 * The sibling test above could not catch it: it walks the tinted values that are
	 * `oklch_to_hex(l, c, $tint_hue)` derivations, and this is the one entry in that
	 * palette that is a flat colour — so it sat outside the shape the guard checks.
	 *
	 * @return void
	 */
	public function test_the_tinted_star_fill_is_declared_and_matches_php()
	{
		$css = $this->css();

		// The tinted block must declare it, or the cascade silently reaches gold.
		$this->assertMatchesRegularExpression(
			'/\[data-theme=tinted\][^}]*--sbr-tbb-star-fill\s*:/s',
			$css,
			'the tinted theme must DECLARE --sbr-tbb-star-fill; without it the star '
			. 'cascade falls through to --sb-color-yellow-500 and tinted badges render gold'
		);

		// And it must be white, matching the PNG's palette.
		$this->assertMatchesRegularExpression(
			'/--sbr-tbb-star-fill\s*:\s*var\(\s*--sb-color-white\s*\)/',
			$css,
			'tinted stars are white on the page, as they are in the PNG'
		);

		foreach (self::HUES as $hue) {
			$this->assertSame(
				'#ffffff',
				$this->palette('tinted', $hue, $hue)['star'],
				'SBR_Badge_Image must still paint tinted stars white, accent or not, or the page and the '
				. 'emailed image disagree again'
			);
		}
	}

	/**
	 * The minified copy the FRONT END actually loads must carry it too.
	 *
	 * The unminified file is the reference, but `sbr-trust-badge.min.css` is what a
	 * visitor downloads — a fix applied only to the source would test green here and
	 * change nothing on a live page.
	 *
	 * @return void
	 */
	public function test_the_minified_stylesheet_mirrors_the_tinted_star_fill()
	{
		$path = dirname(__DIR__, 3) . '/assets/css/sbr-trust-badge.min.css';

		$this->assertFileExists($path);

		$this->assertStringContainsString(
			'--sbr-tbb-star-fill:var(--sb-color-white)',
			(string) file_get_contents($path),
			'the minified stylesheet is what the front end loads; it must mirror the fix'
		);
	}

	/**
	 * The accent star, which is a different lightness per theme from one hue.
	 *
	 * @return void
	 */
	public function test_the_accent_star_matches_per_theme()
	{
		$css = $this->css();

		preg_match('/has-accent\[data-theme=light\][^}]*oklch\(\s*([0-9.]+)\s+([0-9.]+)\s/i', $css, $light);
		preg_match('/has-accent\[data-theme=dark\][^}]*oklch\(\s*([0-9.]+)\s+([0-9.]+)\s/i', $css, $dark);

		$this->assertNotEmpty($light, 'the light accent must still derive from oklch in CSS');
		$this->assertNotEmpty($dark, 'the dark accent must still derive from oklch in CSS');

		foreach (self::HUES as $hue) {
			$this->assertSame(
				$this->hex($light[1], $light[2], $hue),
				$this->palette('light', 250, $hue)['star'],
				"light-theme accent star at hue {$hue}: PHP and CSS must agree"
			);

			$this->assertSame(
				$this->hex($dark[1], $dark[2], $hue),
				$this->palette('dark', 250, $hue)['star'],
				"dark-theme accent star at hue {$hue}: PHP and CSS must agree"
			);
		}
	}

	/**
	 * The editor's own copy, in the vendored customizer.
	 *
	 * Only the light accent and the tinted surface are duplicated there — the JS
	 * exists to paint a swatch and read a hex back, not to render a badge — so
	 * that is all this compares. Skipped rather than failed when the symlink is
	 * absent, which is how a plain `composer install` without the private
	 * customizer looks.
	 *
	 * @return void
	 */
	public function test_the_editor_constants_match_the_stylesheet()
	{
		$path = dirname(__DIR__, 3) . '/vendor/smashballoon/customizer/sb-common/sb-customizer/src/Utils/OklchUtils.js';

		if (! is_readable($path)) {
			$this->markTestSkipped('vendored customizer not present — nothing to compare');
		}

		$js  = (string) file_get_contents($path);
		$css = $this->css();

		preg_match('/has-accent\[data-theme=light\][^}]*oklch\(\s*([0-9.]+)\s+([0-9.]+)\s/i', $css, $light);
		$this->assertNotEmpty($light);

		$this->assertMatchesRegularExpression(
			'/BADGE_ACCENT\s*=\s*\{\s*l:\s*' . preg_quote($light[1], '/') . '\s*,\s*c:\s*' . preg_quote($light[2], '/') . '\s*\}/',
			$js,
			'BADGE_ACCENT is the lightness/chroma the sidebar swatch paints; it must be the one the badge paints'
		);

		list( $l, $c ) = $this->declared($this->css_oklch($css), '--sbr-tbb-surface');

		$this->assertMatchesRegularExpression(
			'/BADGE_TINT\s*=\s*\{\s*l:\s*' . preg_quote($l, '/') . '\s*,\s*c:\s*' . preg_quote($c, '/') . '\s*\}/',
			$js,
			'BADGE_TINT must match the tinted surface the stylesheet derives'
		);
	}
}
