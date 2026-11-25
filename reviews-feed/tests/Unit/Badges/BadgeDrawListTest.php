<?php

namespace SmashBalloon\Reviews\Tests\Unit\Badges;

use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use SmashBalloon\Reviews\Common\Badges\SBR_Badge_Gd;
use SmashBalloon\Reviews\Common\Badges\SBR_Badge_Image;

/**
 * The badge draw-list both rasterisers read (SMASH-2074).
 *
 * GD used to re-parse the SVG build_svg() serialised, so a reordered or added
 * attribute could break the email-badge fallback with nothing linking the two.
 * Now draw_list() hands typed shapes to both: svg_from_draw_list() for Imagick,
 * SBR_Badge_Gd::render_draw_list() for GD. The fixture-matrix pixel diff that
 * proved the PNGs did not move is in the PR; these pin the contract in the suite.
 */
class BadgeDrawListTest extends TestCase
{
	/**
	 * One of each shape, in paint order, at the card's scale.
	 *
	 * @return array{w: int, h: int, shapes: list<array<string, mixed>>}
	 */
	private function fixture()
	{
		return array(
			'w'      => 200,
			'h'      => 120,
			'shapes' => array(
				array( 'type' => 'rect', 'x' => 1, 'y' => 1, 'w' => 198, 'h' => 118, 'rx' => 24, 'fill' => '#ffffff', 'stroke' => '#e5e7eb', 'stroke_width' => 2 ),
				array( 'type' => 'band', 'y' => 70, 'right' => 198, 'bottom' => 94, 'radius' => 24, 'fill' => '#2255aa' ),
				array( 'type' => 'text', 'x' => 100, 'y' => 104, 'size' => 20, 'fill' => '#6b7280', 'text' => 'Tom & "Jerry" <3', 'bold' => false, 'middle' => true, 'font' => 'Helvetica, Arial' ),
				array( 'type' => 'text', 'x' => 20, 'y' => 50, 'size' => 48, 'fill' => '#101828', 'text' => '4.8', 'bold' => true, 'middle' => false, 'font' => 'Helvetica, Arial' ),
				array( 'type' => 'rect', 'x' => 120, 'y' => 20, 'w' => 2, 'h' => 30, 'rx' => null, 'fill' => '#e5e7eb', 'stroke' => null, 'stroke_width' => 0 ),
				array( 'type' => 'circle', 'cx' => 160, 'cy' => 35, 'r' => 15, 'fill' => '#eef2ff', 'stroke' => '#ffffff', 'stroke_width' => 3 ),
				array( 'type' => 'image', 'x' => 150, 'y' => 25, 'w' => 20, 'h' => 20, 'png' => $this->png() ),
			),
		);
	}

	/**
	 * A 4x4 opaque red PNG, for the image shape.
	 *
	 * @return string
	 */
	private function png()
	{
		$im = imagecreatetruecolor(4, 4);
		imagefill($im, 0, 0, (int) imagecolorallocate($im, 255, 0, 0));
		ob_start();
		imagepng($im);

		return (string) ob_get_clean();
	}

	/**
	 * @param array<string, mixed>                                       $list    Draw-list.
	 * @param array<int, array<string, mixed>>|null                      $rasters Collector, or null to embed.
	 *
	 * @return string
	 */
	private function svg(array $list, &$rasters = null)
	{
		$m = new ReflectionMethod(SBR_Badge_Image::class, 'svg_from_draw_list');
		$m->setAccessible(true);

		return (string) $m->invokeArgs(null, array( $list, &$rasters ));
	}

	/**
	 * @return void
	 */
	private function requireGd()
	{
		if (! SBR_Badge_Gd::available()) {
			$this->markTestSkipped('GD with FreeType and a font is needed to draw');
		}
	}

	/**
	 * The serialised SVG is the markup build_svg() always wrote, element for
	 * element and attribute for attribute. Imagick reads this string, so a
	 * change here moves the Imagick PNG.
	 *
	 * @return void
	 */
	public function test_the_svg_is_the_markup_the_imagick_rung_always_read()
	{
		$rasters = array();
		$svg     = $this->svg($this->fixture(), $rasters);

		$this->assertSame(
			'<svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink" width="200" height="120" viewBox="0 0 200 120">'
			. '<rect x="1" y="1" width="198" height="118" rx="24" fill="#ffffff" stroke="#e5e7eb" stroke-width="2"/>'
			. '<path d="M2 70 H198 V94 a24 24 0 0 1 -24 24 H26 a24 24 0 0 1 -24 -24 Z" fill="#2255aa"/>'
			. '<text x="100" y="104" text-anchor="middle" font-family="Helvetica, Arial" font-size="20" fill="#6b7280">Tom &amp; &quot;Jerry&quot; &lt;3</text>'
			. '<text x="20" y="50" font-family="Helvetica, Arial" font-size="48" font-weight="700" fill="#101828">4.8</text>'
			. '<rect x="120" y="20" width="2" height="30" fill="#e5e7eb"/>'
			. '<circle cx="160" cy="35" r="15" fill="#eef2ff" stroke="#ffffff" stroke-width="3"/>'
			. '</svg>',
			$svg
		);

		$this->assertCount(1, $rasters, 'with a collector the image is recorded for compositing, not embedded');
		$this->assertSame(array( 150, 25, 20, 20 ), array( $rasters[0]['x'], $rasters[0]['y'], $rasters[0]['w'], $rasters[0]['h'] ));
	}

	/**
	 * Without a collector the image is embedded, so the SVG stands alone.
	 *
	 * @return void
	 */
	public function test_without_a_collector_the_image_is_embedded()
	{
		$svg = $this->svg($this->fixture());

		$this->assertStringContainsString(
			'<image x="150" y="25" width="20" height="20" xlink:href="data:image/png;base64,' . base64_encode($this->png()) . '"/>',
			$svg
		);
	}

	/**
	 * GD drawing the list lands on exactly the pixels of GD drawing its SVG.
	 *
	 * The deprecated render() reads the serialised SVG back into shapes, so this
	 * compares the list with what the SVG says, text and entities included. The
	 * pre-draw-list regex replay was compared on the full fixture matrix in the PR.
	 *
	 * @return void
	 */
	public function test_gd_draws_the_list_as_it_drew_the_svg()
	{
		$this->requireGd();

		$rasters = array();
		$svg     = $this->svg($this->fixture(), $rasters);

		$from_list = SBR_Badge_Gd::render_draw_list($this->fixture());
		$from_svg  = SBR_Badge_Gd::render($svg, $rasters);

		$this->assertNotSame('', $from_list);
		$this->assertSame(0, $this->changedPixels($from_svg, $from_list), 'the draw-list and the SVG must give GD the same picture');
	}

	/**
	 * Every shape type is drawn, not skipped: each one's own colour is on the canvas.
	 *
	 * @return void
	 */
	public function test_gd_paints_every_shape_type()
	{
		$this->requireGd();

		$im = imagecreatefromstring(SBR_Badge_Gd::render_draw_list($this->fixture()));
		$this->assertNotFalse($im);

		// Inside the band, clear of the footer text.
		$this->assertSame('2255aa', $this->hexAt($im, 10, 80), 'the footer band was not drawn');
		// The divider rect has no stroke and no radius.
		$this->assertSame('e5e7eb', $this->hexAt($im, 121, 30), 'the divider rect was not drawn');
		// The circle's fill, outside the 20x20 raster on top of it.
		$this->assertSame('eef2ff', $this->hexAt($im, 160, 23), 'the circle was not drawn');
		// The raster, composited last.
		$this->assertSame('ff0000', $this->hexAt($im, 160, 35), 'the image was not composited');
		// The bold value: some pixel in its box is far darker than the surface.
		$this->assertTrue($this->hasInkIn($im, 20, 15, 70, 50), 'the text was not drawn');
	}

	/**
	 * Entities: GD's list path draws what GD drew from the SVG, which the old
	 * replay decoded once before imagettftext() decoded again. A text that is
	 * itself an entity, `&amp;amp;`, is the one case where that matters.
	 *
	 * @return void
	 */
	public function test_gd_draws_an_entity_as_it_did_from_the_svg()
	{
		$this->requireGd();

		$list = $this->fixture();
		$list['shapes'][2]['text'] = 'AT&amp;amp;T';

		$rasters = array();
		$svg     = $this->svg($list, $rasters);

		$this->assertSame(0, $this->changedPixels(SBR_Badge_Gd::render($svg, $rasters), SBR_Badge_Gd::render_draw_list($list)));
	}

	/**
	 * The GD rung renders a real badge from its settings, through draw_list(),
	 * on the pixels the pre-draw-list path gave: GD replaying build_svg().
	 *
	 * @dataProvider styles
	 *
	 * @param string $style Badge style.
	 *
	 * @return void
	 */
	public function test_the_gd_rung_renders_each_style_as_the_svg_replay_did($style)
	{
		$this->requireGd();

		$key = (string) ( new ReflectionMethod(\SmashBalloon\Reviews\Common\Badges\SBR_Badge_Renderer::class, 'cache_key') )->getClosure()->__invoke(9001, array(), '');

		global $wp_transients_mock;
		$had    = is_array($wp_transients_mock) && array_key_exists($key, $wp_transients_mock);
		$before = $had ? $wp_transients_mock[ $key ] : null;

		$wp_transients_mock[ $key ] = array( 'rating' => 4.5, 'count' => 120, 'rated' => 120, 'scale' => 5, 'word' => '', 'resolved' => true, 'providers' => array() );

		try {
			$settings = array_merge(
				\SmashBalloon\Reviews\Common\Badges\SBR_Trust_Badge_Store::defaults(),
				array( 'style' => $style, 'feed_id' => 9001, 'sources' => array(), 'show_logos' => false )
			);

			$gd = new ReflectionMethod(SBR_Badge_Image::class, 'render_png_gd');
			$gd->setAccessible(true);
			$png = (string) $gd->invoke(null, $settings);

			$build = new ReflectionMethod(SBR_Badge_Image::class, 'build_svg');
			$build->setAccessible(true);
			$rasters = array();
			$svg     = (string) $build->invokeArgs(null, array( $settings, &$rasters ));

			$this->assertNotSame('', $png, 'the GD rung drew nothing for a resolved ' . $style);
			$this->assertSame(0, $this->changedPixels(SBR_Badge_Gd::render($svg, $rasters), $png));
		} finally {
			if ($had) {
				$wp_transients_mock[ $key ] = $before;
			} else {
				unset($wp_transients_mock[ $key ]);
			}
		}
	}

	/**
	 * @return array<string, array{0: string}>
	 */
	public static function styles()
	{
		return array(
			'card'  => array( 'card' ),
			'chip'  => array( 'chip' ),
			'medal' => array( 'medal' ),
		);
	}

	/**
	 * A key the GD rung does not know about cannot break it. This is what the
	 * regex replay could not promise: an added SVG attribute changed what it read.
	 *
	 * @return void
	 */
	public function test_an_extra_field_on_a_shape_does_not_change_the_gd_picture()
	{
		$this->requireGd();

		$plain = $this->fixture();
		$extra = $this->fixture();

		foreach ($extra['shapes'] as $i => $shape) {
			$extra['shapes'][ $i ]['opacity'] = '0.5';
			$extra['shapes'][ $i ]['id']      = 'shape-' . $i;
		}

		$this->assertSame(0, $this->changedPixels(SBR_Badge_Gd::render_draw_list($plain), SBR_Badge_Gd::render_draw_list($extra)));
	}

	/**
	 * BC: the deprecated render() is still callable the way a caller outside the
	 * plugin would call it, and still draws.
	 *
	 * @return void
	 */
	public function test_the_deprecated_svg_render_still_draws()
	{
		$this->requireGd();

		$rasters = array();
		$svg     = $this->svg($this->fixture(), $rasters);
		$png     = SBR_Badge_Gd::render($svg, $rasters);

		$size = getimagesizefromstring($png);
		$this->assertIsArray($size);
		$this->assertSame(array( 200, 120 ), array( $size[0], $size[1] ));
		$this->assertSame('', SBR_Badge_Gd::render('<p>not an svg</p>'), 'an SVG with no size still answers empty');
	}

	/**
	 * @param string $a PNG bytes.
	 * @param string $b PNG bytes.
	 *
	 * @return int
	 */
	private function changedPixels($a, $b)
	{
		$ia = imagecreatefromstring($a);
		$ib = imagecreatefromstring($b);
		$this->assertNotFalse($ia);
		$this->assertNotFalse($ib);
		$this->assertSame(array( imagesx($ia), imagesy($ia) ), array( imagesx($ib), imagesy($ib) ));

		$changed = 0;

		for ($y = 0; $y < imagesy($ia); $y++) {
			for ($x = 0; $x < imagesx($ia); $x++) {
				$changed += imagecolorat($ia, $x, $y) === imagecolorat($ib, $x, $y) ? 0 : 1;
			}
		}

		return $changed;
	}

	/**
	 * @param \GdImage $im Image.
	 * @param int      $x  X.
	 * @param int      $y  Y.
	 *
	 * @return string Six hex digits, alpha ignored.
	 */
	private function hexAt($im, $x, $y)
	{
		return sprintf('%06x', imagecolorat($im, $x, $y) & 0xFFFFFF);
	}

	/**
	 * @param \GdImage $im Image.
	 * @param int      $x0 Left.
	 * @param int      $y0 Top.
	 * @param int      $x1 Right.
	 * @param int      $y1 Bottom.
	 *
	 * @return bool
	 */
	private function hasInkIn($im, $x0, $y0, $x1, $y1)
	{
		for ($y = $y0; $y < $y1; $y++) {
			for ($x = $x0; $x < $x1; $x++) {
				$c = imagecolorat($im, $x, $y);

				if ((( $c >> 16 ) & 0xFF) < 80 && (( $c >> 8 ) & 0xFF) < 80 && ( $c & 0xFF ) < 80) {
					return true;
				}
			}
		}

		return false;
	}
}
