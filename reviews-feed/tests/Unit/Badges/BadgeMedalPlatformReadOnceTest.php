<?php

namespace SmashBalloon\Reviews\Tests\Unit\Badges;

use PHPUnit\Framework\TestCase;
use SmashBalloon\Reviews\Common\Badges\SBR_Badge_Renderer;

/**
 * A screen reader hears each platform once per badge (SMASH-2075).
 *
 * A single-source medal showing its count prints "N reviews on Google", and
 * the logo row named its mark "Google" too, so the platform was read twice.
 * The mark stays named wherever the text does not say the platform.
 */
final class BadgeMedalPlatformReadOnceTest extends TestCase
{
	/**
	 * @param array<string, mixed> $over      Badge args.
	 * @param array<int, string>   $providers Aggregate providers.
	 *
	 * @return string
	 */
	private function render(array $over, array $providers): string
	{
		$html = SBR_Badge_Renderer::render(
			array_merge(
				array(
					'shape'  => 'medal',
					'theme'  => 'light',
					'rating' => true,
					'stars'  => true,
					'count'  => true,
					'logos'  => true,
				),
				$over
			),
			array(
				'rating'    => 4.8,
				'count'     => 128,
				'resolved'  => true,
				'scale'     => 5,
				'providers' => $providers,
			)
		);

		$this->assertNotSame('', $html, 'the badge rendered nothing');

		return $html;
	}

	/**
	 * What assistive tech reads: text outside aria-hidden, and role="img" names
	 * in place of their children.
	 *
	 * @param string $html Rendered badge.
	 *
	 * @return string
	 */
	private function spoken(string $html): string
	{
		$doc = new \DOMDocument();
		libxml_use_internal_errors(true);
		$doc->loadHTML('<?xml encoding="utf-8"?><div id="root">' . $html . '</div>');
		libxml_clear_errors();

		$root = $doc->getElementById('root');
		$this->assertNotNull($root);

		return trim((string) preg_replace('/\s+/', ' ', $this->walk($root)));
	}

	/**
	 * @param \DOMNode $node Node to read.
	 *
	 * @return string
	 */
	private function walk(\DOMNode $node): string
	{
		if ($node instanceof \DOMText) {
			return $node->data;
		}

		if (! $node instanceof \DOMElement) {
			return '';
		}

		if ($node->getAttribute('aria-hidden') === 'true') {
			return '';
		}

		if ($node->getAttribute('role') === 'img') {
			return ' ' . $node->getAttribute('aria-label') . ' ';
		}

		$out = '';

		foreach ($node->childNodes as $child) {
			$out .= $this->walk($child);
		}

		return $out;
	}

	/**
	 * @return array<string, array{0: array<string, mixed>}>
	 */
	public static function logoStyles(): array
	{
		return array(
			'icon' => array( array( 'logo_style' => 'icon' ) ),
			'full' => array( array( 'logo_style' => 'full' ) ),
			'mono' => array( array( 'logo_style' => 'icon', 'logo_color' => 'mono' ) ),
		);
	}

	/**
	 * @dataProvider logoStyles
	 *
	 * @param array<string, mixed> $over Logo args.
	 *
	 * @return void
	 */
	public function test_a_single_source_medal_with_its_count_names_the_platform_once($over): void
	{
		$spoken = $this->spoken($this->render($over, array( 'google' )));

		$this->assertStringContainsString('128 reviews on Google', $spoken);
		$this->assertSame(1, substr_count($spoken, 'Google'), 'read: ' . $spoken);
	}

	/**
	 * With the count off, the text names no platform, so the mark must.
	 *
	 * @return void
	 */
	public function test_a_medal_without_its_count_still_names_the_platform(): void
	{
		$spoken = $this->spoken($this->render(array( 'count' => false ), array( 'google' )));

		$this->assertSame(1, substr_count($spoken, 'Google'), 'read: ' . $spoken);
	}

	/**
	 * Several sources: the count says "N reviews", so every mark keeps its name.
	 *
	 * @return void
	 */
	public function test_a_multi_source_medal_names_every_platform_once(): void
	{
		$spoken = $this->spoken($this->render(array(), array( 'google', 'yelp' )));

		$this->assertStringContainsString('128 reviews', $spoken);
		$this->assertSame(1, substr_count($spoken, 'Google'), 'read: ' . $spoken);
		$this->assertSame(1, substr_count($spoken, 'Yelp'), 'read: ' . $spoken);
	}

	/**
	 * Unlisted platform: the count prints no platform, so the mark keeps its name.
	 *
	 * @return void
	 */
	public function test_an_unlisted_single_source_keeps_the_name_on_its_mark(): void
	{
		$spoken = $this->spoken($this->render(array(), array( 'zomato' )));

		$this->assertStringContainsString('128 reviews Zomato', $spoken);
		$this->assertSame(1, substr_count($spoken, 'Zomato'), 'read: ' . $spoken);
	}

	/**
	 * A provider label that is not the platform's name does not hide the mark.
	 *
	 * @return void
	 */
	public function test_a_custom_provider_label_keeps_the_platform_name_on_the_mark(): void
	{
		$spoken = $this->spoken($this->render(array( 'provider' => 'our customers' ), array( 'google' )));

		$this->assertStringContainsString('128 reviews on our customers', $spoken);
		$this->assertSame(1, substr_count($spoken, 'Google'), 'read: ' . $spoken);
	}

	/**
	 * @return array<string, array{0: string}>
	 */
	public static function otherShapes(): array
	{
		return array(
			'card' => array( 'card' ),
			'chip' => array( 'chip' ),
		);
	}

	/**
	 * Card and chip never name the platform in text, so the mark is the only place.
	 *
	 * @dataProvider otherShapes
	 *
	 * @param string $shape Badge shape.
	 *
	 * @return void
	 */
	public function test_card_and_chip_name_a_single_platform_on_its_mark($shape): void
	{
		$spoken = $this->spoken($this->render(array( 'shape' => $shape ), array( 'google' )));

		$this->assertSame(1, substr_count($spoken, 'Google'), 'read: ' . $spoken);
	}
}
