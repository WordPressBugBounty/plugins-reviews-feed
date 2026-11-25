<?php

namespace SmashBalloon\Reviews\Tests\Unit\Smash2031;

use SmashBalloon\Reviews\Common\Util;

/**
 * SMASH-2031, the four guards asserted together on the Wordfence PoC.
 *
 * Each guard has its own file and its own detail. This is the one place the
 * whole chain is walked with the same payload, so a reader sees that every link
 * is closed, not only the one a file is about.
 */
final class Smash2031ChainTest extends Smash2031StoredXssTestCase
{
	public function test_the_poc_payload_is_stopped_at_every_link(): void
	{
		global $wp_options_mock;

		// 1. The route refuses an unauthenticated caller.
		$GLOBALS['sbr_test_user_logged_in'] = false;
		$refused = self::provider()->check_rest_permission();
		$this->assertInstanceOf(\WP_Error::class, $refused, 'guard 1: the route is open again');
		// 401, not the capability check's 403 a logged-out caller would fall through to.
		$this->assertSame(401, $refused->get_error_data()['status'], 'guard 1: a logged-out caller reached the capability check');

		// 2. The payload is not a place id, so it never reaches the relay.
		$this->assertFalse(self::isValidPlaceId(self::PAYLOAD), 'guard 2: the PoC place_id is accepted');

		// 3. Echoed back in a relay error, it is stripped before storage.
		$stored = self::sanitizeErrorPayload(array( 'id' => 'sourceConnectionError', 'placeId' => self::PAYLOAD ));
		$this->assertStringNotContainsString('<', (string) $stored['placeId'], 'guard 3: markup reaches the error log');

		// 4. Already in storage (a site poisoned before the update), the sink encodes it.
		$wp_options_mock['sbr_errors'] = array( array( 'id' => 'sourceConnectionError', 'placeId' => self::PAYLOAD ) );
		$this->assertCannotOpenATagAtTheSink(Util::get_settings_page_errors());
	}
}
