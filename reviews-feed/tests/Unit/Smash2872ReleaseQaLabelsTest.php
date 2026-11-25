<?php

namespace SmashBalloon\Reviews\Tests\Unit;

use PHPUnit\Framework\TestCase;
use SmashBalloon\Reviews\Common\Customizer\Tabs\SBR_Customize_Tab;
use SmashBalloon\Reviews\Common\Util;

/**
 * SMASH-2872 release QA: System Info printed the menu slug as the plugin
 * version, and the Load More background picker was labelled "Text".
 */
final class Smash2872ReleaseQaLabelsTest extends TestCase
{
	public function test_system_info_reports_the_plugin_version(): void
	{
		$info = Util::get_site_n_server_info();

		$this->assertStringContainsString('Plugin Version:' . Util::get_whitespace(11) . SBRVER . '</br>', $info);
		// 'sbr' is SBR_MENU_SLUG (bootstrap.php), which the line used to print.
		$this->assertStringNotContainsString('Plugin Version:' . Util::get_whitespace(11) . 'sbr</br>', $info);
	}

	public function test_load_more_background_picker_is_labelled_background(): void
	{
		$pickers = $this->load_more_color_pickers();

		$this->assertArrayHasKey('loadButtonBg', $pickers);
		$this->assertSame('Background', $pickers['loadButtonBg']);
	}

	public function test_load_more_color_pickers_have_distinct_labels(): void
	{
		$pickers = $this->load_more_color_pickers();

		$this->assertCount(4, $pickers);
		$this->assertSame(array_values(array_unique($pickers)), array_values($pickers));
	}

	/**
	 * @return array<string, string> picker id => heading, from the Load More "Color" group.
	 */
	private function load_more_color_pickers(): array
	{
		$pickers = [];
		foreach (SBR_Customize_Tab::get_loadbutton_controls() as $control) {
			if (($control['id'] ?? '') !== 'loadmorebutton_color') {
				continue;
			}
			foreach ($control['controls'] as $picker) {
				$pickers[ $picker['id'] ] = $picker['heading'];
			}
		}
		return $pickers;
	}
}
