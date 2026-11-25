<?php

namespace SmashBalloon\Reviews\Tests\Unit\Badges;

use PHPUnit\Framework\TestCase;

/**
 * Invariants for every icon DisplayElements inlines (SMASH-2075).
 *
 * `*-provider.svg`, `*-mono.svg` and `*-lockup.svg` are read by
 * get_provider_icon(), get_provider_mono_icon() and get_provider_lockup() and
 * echoed into the page, so whatever they carry ships on every render. Asserted
 * over the whole set, not a list of names, so a newly added icon is held to the
 * same rules the day it lands.
 */
final class BadgeIconSetInvariantsTest extends TestCase
{
	/**
	 * Every inlined icon, keyed by file name.
	 *
	 * @return array<string, string>
	 */
	private function icons(): array
	{
		$files = glob(dirname(__DIR__, 3) . '/assets/icons/*-{provider,mono,lockup}.svg', GLOB_BRACE);
		$out   = array();

		foreach (is_array($files) ? $files : array() as $file) {
			$out[ basename($file) ] = (string) file_get_contents($file);
		}

		// 36 on 2026-11-14 (14 marks, 11 mono, 11 lockups). A floor, so a moved
		// directory cannot turn every loop below into a pass over nothing.
		$this->assertGreaterThanOrEqual(36, count($out), 'the icon set was not found');

		return $out;
	}

	/**
	 * The root element's start tag.
	 *
	 * @param string $svg Markup.
	 *
	 * @return string
	 */
	private function root(string $svg): string
	{
		return preg_match('/<svg\b[^>]*>/', $svg, $m) ? $m[0] : '';
	}

	/**
	 * Ids the file declares.
	 *
	 * @param string $svg Markup.
	 *
	 * @return array<int, string>
	 */
	private function ids(string $svg): array
	{
		preg_match_all('/\bid="([^"]+)"/', $svg, $m);

		return $m[1];
	}

	/**
	 * Ids the file itself references, in every form the uniquifier rewrites.
	 *
	 * @param string $svg Markup.
	 *
	 * @return array<int, string>
	 */
	private function references(string $svg): array
	{
		preg_match_all('/url\([\'"]?#([^\'")]+)[\'"]?\)|href="#([^"]+)"/', $svg, $m);

		return array_values(array_unique(array_filter(array_merge($m[1], $m[2]))));
	}

	/**
	 * AC1. Imagick hands the same string to its SVG reader, which reads it as XML.
	 *
	 * @return void
	 */
	public function test_every_inlined_icon_declares_the_svg_namespace(): void
	{
		$bad = array();

		foreach ($this->icons() as $name => $svg) {
			if (strpos($this->root($svg), 'xmlns="http://www.w3.org/2000/svg"') === false) {
				$bad[] = $name;
			}
		}

		$this->assertSame(array(), $bad, 'no xmlns on the root <svg>: ' . implode(', ', $bad));
	}

	/**
	 * AC3. The artwork is hidden; the call site names it where it is the only label.
	 *
	 * The same file is inlined in a badge logo row, a full-logo badge and the
	 * review-alert popup, and only the call site knows which platform name to say.
	 *
	 * @return void
	 */
	public function test_every_inlined_icon_is_hidden_from_assistive_tech(): void
	{
		$bad = array();

		foreach ($this->icons() as $name => $svg) {
			$root = $this->root($svg);

			if (strpos($root, 'aria-hidden="true"') === false || strpos($root, 'focusable="false"') === false) {
				$bad[] = $name;
			}
		}

		$this->assertSame(array(), $bad, 'root <svg> lacks aria-hidden="true" focusable="false": ' . implode(', ', $bad));
	}

	/**
	 * AC2. An id nothing in the file points at is exporter residue.
	 *
	 * @return void
	 */
	public function test_every_id_is_referenced_inside_its_own_file(): void
	{
		$bad = array();

		foreach ($this->icons() as $name => $svg) {
			foreach (array_diff($this->ids($svg), $this->references($svg)) as $id) {
				$bad[] = $name . '#' . $id;
			}
		}

		$this->assertSame(array(), $bad, 'unreferenced ids: ' . implode(', ', $bad));
	}

	/**
	 * AC2, the other half: removing ids must not orphan a reference.
	 *
	 * This is what keeps edd-lockup's clip-path, booking-provider's and the
	 * pattern-drawn AliExpress and Formidable marks resolving.
	 *
	 * @return void
	 */
	public function test_every_reference_resolves_inside_its_own_file(): void
	{
		$bad     = array();
		$checked = 0;
		$icons   = $this->icons();

		foreach ($icons as $name => $svg) {
			$ids = $this->ids($svg);

			foreach ($this->references($svg) as $ref) {
				++$checked;

				if (! in_array($ref, $ids, true)) {
					$bad[] = $name . ' -> #' . $ref;
				}
			}
		}

		$this->assertGreaterThan(0, $checked, 'no file references an id, so this proved nothing');
		$this->assertStringContainsString('clip-path="url(#', $icons['edd-lockup.svg'], 'edd-lockup must keep its clip');
		$this->assertSame(array(), $bad, 'dangling references: ' . implode(', ', $bad));
	}

	/**
	 * AC2. Empty <defs> and namespace prefixes nothing uses.
	 *
	 * @return void
	 */
	public function test_no_empty_defs_and_no_unused_namespace_prefix(): void
	{
		$bad = array();

		foreach ($this->icons() as $name => $svg) {
			if (preg_match('/<defs\b[^>]*\/>|<defs\b[^>]*>\s*<\/defs>/', $svg)) {
				$bad[] = $name . ' (empty <defs>)';
			}

			preg_match_all('/\sxmlns:([A-Za-z]+)="/', $svg, $prefixes);

			foreach ($prefixes[1] as $prefix) {
				// The prefix used anywhere outside its own declaration.
				if (! preg_match('/[\s<]' . $prefix . ':(?!' . $prefix . '=)/', str_replace('xmlns:' . $prefix . '=', '', $svg))) {
					$bad[] = $name . ' (xmlns:' . $prefix . ')';
				}
			}
		}

		$this->assertSame(array(), $bad, 'dead markup: ' . implode(', ', $bad));
	}
}
