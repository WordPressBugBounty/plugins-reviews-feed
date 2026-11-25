<?php

namespace SmashBalloon\Reviews\Tests\Unit\Badges;

use PHPUnit\Framework\TestCase;
use SmashBalloon\Reviews\Common\Badges\SBR_Badge_Renderer;

/**
 * The badge logo row names each platform; the artwork inside it is hidden.
 *
 * Card says "Based on N reviews" and chip "(N)", and neither names a platform,
 * so on those styles, and on any multi-source badge, the marks are the only
 * place the platform is stated (SMASH-2075). Every icon file is aria-hidden, so
 * the wrapper carries the name: the same `role="img"` + `aria-label` pattern the
 * star row uses.
 */
final class BadgeLogoAccessibleNameTest extends TestCase
{
	/**
	 * @param array<string, mixed> $badge View data.
	 *
	 * @return \DOMXPath
	 */
	private function render(array $badge): \DOMXPath
	{
		$sbr_badge = array_merge(
			array(
				'providers'      => array(),
				'logo_style'     => 'icon',
				'logos_attr'     => 'brand',
				'is_placeholder' => false,
			),
			$badge
		);

		ob_start();
		include dirname(__DIR__, 3) . '/templates/frontend/badges/logos.php';
		$html = (string) ob_get_clean();

		$this->assertNotSame('', trim($html), 'logos.php drew nothing');

		$doc = new \DOMDocument();
		libxml_use_internal_errors(true);
		$doc->loadHTML('<?xml encoding="utf-8"?><div id="root">' . $html . '</div>');
		libxml_clear_errors();

		return new \DOMXPath($doc);
	}

	/**
	 * @param \DOMXPath $xp    Rendered row.
	 * @param string    $class Wrapper class to read.
	 *
	 * @return array<int, string> aria-label of each wrapper whose role is img.
	 */
	private function names(\DOMXPath $xp, string $class): array
	{
		$out = array();

		foreach ($xp->query('//span[contains(concat(" ", normalize-space(@class), " "), " ' . $class . ' ")]') ?: array() as $node) {
			if ($node instanceof \DOMElement) {
				$out[] = $node->getAttribute('role') === 'img' ? $node->getAttribute('aria-label') : '(no role)';
			}
		}

		return $out;
	}

	/**
	 * @return array<string, array{0: string}>
	 */
	public static function logoColours(): array
	{
		return array(
			'brand' => array( 'brand' ),
			'mono'  => array( 'mono' ),
		);
	}

	/**
	 * @dataProvider logoColours
	 *
	 * @param string $logos Resolved logo colour.
	 *
	 * @return void
	 */
	public function test_each_mark_in_the_row_is_named_by_its_platform($logos): void
	{
		$xp = $this->render(
			array(
				'providers'  => array( 'google', 'wordpress.org', 'booking' ),
				'logos_attr' => $logos,
			)
		);

		$this->assertSame(array( 'Google', 'WordPress.org', 'Booking.com' ), $this->names($xp, 'sbr-tb-provider'));
	}

	/**
	 * The artwork itself stays hidden, so the name is read once.
	 *
	 * @return void
	 */
	public function test_the_artwork_inside_a_named_mark_is_hidden(): void
	{
		$xp   = $this->render(array( 'providers' => array( 'google', 'yelp' ) ));
		$svgs = $xp->query('//span[@role="img"]/svg');

		$this->assertNotFalse($svgs);
		$this->assertSame(2, $svgs->length);

		foreach ($svgs as $svg) {
			$this->assertInstanceOf(\DOMElement::class, $svg);
			$this->assertSame('true', $svg->getAttribute('aria-hidden'));
		}
	}

	/**
	 * A full-logo badge has one lockup, and card style names no platform beside it.
	 *
	 * @return void
	 */
	public function test_a_full_lockup_is_named_by_its_platform(): void
	{
		$xp = $this->render(
			array(
				'providers'  => array( 'booking' ),
				'logo_style' => 'full',
			)
		);

		$this->assertSame(array( 'Booking.com' ), $this->names($xp, 'sbr-tb-lockup'));
	}

	/**
	 * A platform Util::get_providers() does not list still gets a name.
	 *
	 * Zomato ships a mark and no entry there; the fallback is the capitalised
	 * slug, the same one sb-customizer's getProviderLabel() gives, rather than an
	 * empty label on a role="img".
	 *
	 * @return void
	 */
	public function test_an_unlisted_platform_falls_back_to_its_capitalised_slug(): void
	{
		$xp = $this->render(array( 'providers' => array( 'zomato' ) ));

		$this->assertSame(array( 'Zomato' ), $this->names($xp, 'sbr-tb-provider'));
		$this->assertSame('', SBR_Badge_Renderer::provider_label_or_slug(''));
	}
}
