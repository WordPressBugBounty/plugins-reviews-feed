<?php

namespace SmashBalloon\Reviews\Tests\Unit\Badges;

use PHPUnit\Framework\TestCase;
use SmashBalloon\Reviews\Common\Util;
use SmashBalloon\Reviews\Common\Badges\SBR_Badge_Renderer;
use SmashBalloon\Reviews\Pro\Integrations\Forms\FormProviders\FormidableForms;
use SmashBalloon\Reviews\Pro\Integrations\Forms\FormProviders\WpForms;

/**
 * Every platform mark gets its real name, in PHP and in the customizer (SMASH-2075).
 *
 * Util::get_providers() drops disabled platforms and never listed the form ones,
 * so a WPForms mark read "Wpforms" on both sides. Both now read
 * Util::get_provider_labels(), localized to the customizer as `providerLabels`.
 */
final class ProviderLabelMapTest extends TestCase
{
	/**
	 * @return array<string, array{0: string, 1: string}>
	 */
	public static function namedPlatforms(): array
	{
		return array(
			'wpforms'       => array( 'wpforms', 'WPForms' ),
			'formidable'    => array( 'formidable', 'Formidable Forms' ),
			'zomato'        => array( 'zomato', 'Zomato' ),
			'wordpress.org' => array( 'wordpress.org', 'WordPress.org' ),
			'edd'           => array( 'edd', 'Easy Digital Downloads' ),
		);
	}

	/**
	 * @dataProvider namedPlatforms
	 *
	 * @param string $slug  Provider type.
	 * @param string $label Expected name.
	 *
	 * @return void
	 */
	public function test_a_platform_outside_the_source_picker_still_has_its_name($slug, $label): void
	{
		$this->assertSame($label, SBR_Badge_Renderer::provider_label_or_slug($slug));
		$this->assertSame($label, Util::get_provider_labels()[ $slug ] ?? null);
	}

	/**
	 * The form names are the ones the form integrations use for themselves.
	 *
	 * @return void
	 */
	public function test_form_platform_names_match_their_integrations(): void
	{
		$labels = Util::get_provider_labels();

		$this->assertSame(WpForms::FORM_PLUGIN_NAME, $labels['wpforms'] ?? null);
		$this->assertSame(FormidableForms::FORM_PLUGIN_NAME, $labels['formidable'] ?? null);
	}

	/**
	 * Built from the unfiltered list, so a platform switched off by a feature flag
	 * keeps its name on the reviews it already has.
	 *
	 * @return void
	 */
	public function test_every_add_source_platform_is_named_including_disabled_ones(): void
	{
		$all = ( new \ReflectionMethod(Util::class, 'all_providers') )->invoke(null);
		$this->assertIsArray($all);
		$this->assertCount(11, $all);

		$labels = Util::get_provider_labels();

		foreach ($all as $provider) {
			$this->assertSame($provider['name'], $labels[ $provider['type'] ] ?? null, 'unnamed: ' . $provider['type']);
		}
	}

	/**
	 * Every mark the plugin can inline has a name, so none reads as a bare slug.
	 *
	 * @return void
	 */
	public function test_every_bundled_provider_mark_has_a_name(): void
	{
		$files = glob(dirname(__DIR__, 3) . '/assets/icons/*-provider.svg');
		$this->assertNotEmpty($files);

		$asset = array();

		foreach (array_keys(Util::get_provider_labels()) as $type) {
			$asset[ str_replace('.', '', $type) ] = true;
		}

		foreach ((array) $files as $file) {
			$slug = basename((string) $file, '-provider.svg');
			$this->assertArrayHasKey($slug, $asset, $slug . '-provider.svg has no name in get_provider_labels()');
		}
	}

	/**
	 * Every builder that hands the customizer `providers` hands it the names too.
	 *
	 * The builders need a full admin bootstrap to run, so each localize line is pinned.
	 *
	 * @return void
	 */
	public function test_every_builder_localizing_providers_also_localizes_their_labels(): void
	{
		$root  = dirname(__DIR__, 3);
		$files = array();

		foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . '/class')) as $file) {
			if ($file instanceof \SplFileInfo && $file->getExtension() === 'php') {
				$src = (string) file_get_contents($file->getPathname());

				if (preg_match("/'providers'\\s*=>\\s*Util::get_providers\\(\\)/", $src) === 1) {
					$files[ basename($file->getPathname()) ] = preg_match("/'providerLabels'\\s*=>\\s*Util::get_provider_labels\\(\\)/", $src) === 1;
				}
			}
		}

		ksort($files);
		$this->assertCount(6, $files, 'builders found: ' . implode(', ', array_keys($files)));
		$this->assertSame(array_fill_keys(array_keys($files), true), $files);
	}

	/**
	 * A type nothing knows keeps the capitalised-slug fallback the customizer uses.
	 *
	 * @return void
	 */
	public function test_an_unknown_type_falls_back_to_its_capitalised_slug(): void
	{
		$this->assertSame('Somewhere', SBR_Badge_Renderer::provider_label_or_slug('somewhere'));
		$this->assertSame('', SBR_Badge_Renderer::provider_label_or_slug(''));
	}
}
