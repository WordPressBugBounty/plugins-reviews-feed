<?php

namespace SmashBalloon\Reviews\Tests\Unit\Providers;

use PHPUnit\Framework\TestCase;
use SmashBalloon\Reviews\Pro\Integrations\Providers\AliExpress;

/**
 * SMASH-1946 AC5/AC6 — the AliExpress URL forms the Add Source modal accepts after
 * awesomemotive/sb-customizer#263 (not yet pinned here; this PR merges first) must resolve here.
 *
 * AliExpress's own /i/<id>.html page declares og:url //www.aliexpress.com/item/<id>.html, so both
 * paths carry the same product id. #263's modal accepts 10+ digit bare ids, which this refused.
 */
class Smash1946AliExpressUrlFormsTest extends TestCase
{
	/**
	 * @return array<string, array{0:string,1:string}>
	 */
	public static function newlyResolvedProvider(): array
	{
		return [
			'/i/ path'              => ['https://www.aliexpress.com/i/1005010027246941.html', '1005010027246941'],
			'/i/ path, no .html'    => ['https://www.aliexpress.com/i/1005010027246941', '1005010027246941'],
			'/i/ on aliexpress.us'  => ['https://www.aliexpress.us/i/1005010027246941.html?spm=x', '1005010027246941'],
			'10-digit bare id'      => ['1234567890', '1234567890'],
		];
	}

	/**
	 * @dataProvider newlyResolvedProvider
	 */
	public function test_resolves_the_forms_the_modal_accepts(string $input, string $expected): void
	{
		$this->assertSame($expected, AliExpress::extractSourceId($input));
	}

	/**
	 * BC: every real id and URL form resolved before the change still resolves to the same id.
	 *
	 * @return array<string, array{0:string,1:string}>
	 */
	public static function existingFormsProvider(): array
	{
		return [
			'www .com'            => ['https://www.aliexpress.com/item/1005010027246941.html', '1005010027246941'],
			'no www'              => ['https://aliexpress.com/item/1005010027246941.html', '1005010027246941'],
			'locale subdomain'    => ['https://it.aliexpress.com/item/1005010027246941.html', '1005010027246941'],
			'mobile subdomain'    => ['https://m.aliexpress.com/item/1005010027246941.html', '1005010027246941'],
			'with query'          => ['https://www.aliexpress.com/item/1005010027246941.html?spm=a2g0o', '1005010027246941'],
			'aliexpress.us'       => ['https://www.aliexpress.us/item/1005010027246941.html', '1005010027246941'],
			'item without .html'  => ['https://www.aliexpress.com/item/1005010027246941', '1005010027246941'],
			'16-digit bare id'    => ['1005010027246941', '1005010027246941'],
			'padded bare id'      => ['  1005010027246941  ', '1005010027246941'],
		];
	}

	/**
	 * @dataProvider existingFormsProvider
	 */
	public function test_still_resolves_every_existing_form(string $input, string $expected): void
	{
		$this->assertSame($expected, AliExpress::extractSourceId($input));
		$this->assertSame($expected, AliExpress::extract_item_id($input));
	}

	/**
	 * Pinned: with two id paths the first one wins. Before SMASH-1946 a later `/item/<id>.html` won.
	 */
	public function test_first_id_path_wins_when_an_input_has_two(): void
	{
		$input = 'https://www.aliexpress.com/item/1111111111x/item/2222222222.html';

		$this->assertSame('1111111111', AliExpress::extractSourceId($input));
	}

	/**
	 * @return array<string, array{0:string}>
	 */
	public static function unresolvableProvider(): array
	{
		return [
			// A share link carries no id; resolving it needs a request to AliExpress.
			'share link'        => ['https://a.aliexpress.com/_mKFabcd'],
			'9-digit bare id'   => ['123456789'],
			'short /item/ id'   => ['https://www.aliexpress.com/item/123456789.html'],
			'short /i/ id'      => ['https://www.aliexpress.com/i/123456789.html'],
			'store page'        => ['https://www.aliexpress.com/store/1234567890'],
			'not a url'         => ['not a url'],
			// Numeric but not all digits: the old is_numeric() branch returned these as ids.
			'exponent'          => ['1e999999999'],
			'decimal'           => ['12345678901.5'],
			'signed'            => ['+12345678901'],
		];
	}

	/**
	 * @dataProvider unresolvableProvider
	 */
	public function test_refuses_forms_without_a_product_id(string $input): void
	{
		$this->assertNull(AliExpress::extractSourceId($input));
	}
}
