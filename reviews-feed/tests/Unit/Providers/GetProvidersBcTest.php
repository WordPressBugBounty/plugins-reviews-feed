<?php

namespace SmashBalloon\Reviews\Tests\Unit\Providers;

use PHPUnit\Framework\TestCase;
use SmashBalloon\Reviews\Common\Util;

/**
 * Util::get_providers() keeps its contract for every existing caller (SMASH-2075 BC).
 *
 * The list was split into an unfiltered source plus this filter so
 * get_provider_labels() can name disabled platforms. Callers still get the
 * enabled add-source platforms, re-indexed, in the same order and shape.
 */
final class GetProvidersBcTest extends TestCase
{
	/**
	 * @return void
	 */
	public function test_returns_the_add_source_platforms_in_order(): void
	{
		$providers = Util::get_providers();

		$this->assertSame(array_keys($providers), range(0, count($providers) - 1));
		$this->assertSame(
			array( 'google', 'facebook', 'tripadvisor', 'yelp', 'trustpilot', 'wordpress.org', 'woocommerce', 'edd', 'airbnb', 'booking', 'aliexpress' ),
			array_column($providers, 'type')
		);
	}

	/**
	 * The form platforms are named elsewhere; they never become add-source tiles.
	 *
	 * @return void
	 */
	public function test_lists_no_form_platform(): void
	{
		$types = array_column(Util::get_providers(), 'type');

		$this->assertNotContains('wpforms', $types);
		$this->assertNotContains('formidable', $types);
	}

	/**
	 * Each entry keeps the keys the add-source modal reads.
	 *
	 * @return void
	 */
	public function test_entries_keep_their_shape(): void
	{
		$by_type = array_column(Util::get_providers(), null, 'type');

		$this->assertSame(array( 'type', 'name', 'heading', 'placeholder', 'docLink' ), array_keys($by_type['google']));
		$this->assertSame(array( 'type', 'name' ), array_keys($by_type['facebook']));
		$this->assertSame('TrustPilot', $by_type['trustpilot']['name']);
		$this->assertArrayHasKey('pluginRequired', $by_type['woocommerce']);
		$this->assertArrayHasKey('pluginRequiredMessage', $by_type['edd']);
	}
}
