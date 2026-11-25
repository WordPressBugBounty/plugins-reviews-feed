<?php

namespace SmashBalloon\Reviews\Tests\Unit\Smash2031;

use SmashBalloon\Reviews\Common\Integrations\Providers\BaseProvider;

/**
 * SMASH-2031, Guard 1: the REST route needs a capability.
 *
 * One of the four guards that close the stored XSS on Reviews Feed > Support. The
 * chain, the PoC and the shared fixture are documented on Smash2031StoredXssTestCase;
 * Smash2031ChainTest asserts the four together.
 */
final class Smash2031RouteAuthTest extends Smash2031StoredXssTestCase
{
	public function test_unauthenticated_request_is_refused_with_401(): void
	{
		$GLOBALS['sbr_test_user_logged_in'] = false;

		$result = self::provider()->check_rest_permission();

		$this->assertInstanceOf(\WP_Error::class, $result);
		$this->assertSame(401, $result->get_error_data()['status']);
	}

	public function test_logged_in_user_without_the_capability_is_refused_with_403(): void
	{
		$GLOBALS['sbr_test_user_logged_in'] = true;
		$GLOBALS['sbr_test_user_can'] = false;

		$result = self::provider()->check_rest_permission();

		$this->assertInstanceOf(\WP_Error::class, $result);
		$this->assertSame(403, $result->get_error_data()['status']);
	}

	public function test_an_administrator_still_gets_through(): void
	{
		$GLOBALS['sbr_test_user_logged_in'] = true;
		$GLOBALS['sbr_test_user_can'] = true;

		$this->assertTrue(self::provider()->check_rest_permission(), 'the admin builder must keep working');
	}

	/**
	 * The route must not be registered with an open callback again. Asserted at
	 * the source because register_rest_route() needs a running REST server.
	 */
	public function test_the_route_is_not_registered_with_an_open_callback(): void
	{
		$src = (string) file_get_contents(
			dirname(__DIR__, 3) . '/class/Common/Integrations/Providers/BaseProvider.php'
		);

		// Read the callback that is actually registered, rather than grepping
		// the whole file — prose mentioning the old open callback would
		// otherwise fail this, and a real regression would still pass it.
		preg_match_all("/'permission_callback'\s*=>\s*([^\n]+)/", $src, $matches);

		$this->assertNotEmpty($matches[1], 'the route must still declare a permission_callback');

		foreach ($matches[1] as $callback) {
			$this->assertStringContainsString(
				'check_rest_permission',
				$callback,
				'every provider extending this class shares the route: ' . $callback
			);
		}
	}

	/**
	 * BC: registerProvider() feeds `supportedProviders` in MenuService, which the
	 * admin builder reads. Gating the route must not change that contract.
	 */
	public function test_register_provider_contract_is_unchanged(): void
	{
		$providers = self::provider()->registerProvider([]);

		$this->assertCount(1, $providers);
		$this->assertSame(
			['name', 'endpoint', 'uses_connect', 'friendly_name'],
			array_keys($providers[0]),
			'the admin builder reads these four keys'
		);
	}
}
