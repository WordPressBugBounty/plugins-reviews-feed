<?php

namespace SmashBalloon\Reviews\Tests\Unit\Invitations;

use PHPUnit\Framework\TestCase;
use SmashBalloon\Reviews\Common\Parser;

/**
 * SMASH-2131 AC7: invitations wrap Parser::get_review_url() in InviteTargetResolver and never change it,
 * so the feed header's "review us" link keeps the exact URL it produced before. Called as FeedDisplay.php:207 does.
 */
class HeaderReviewUrlBcTest extends TestCase
{
	/**
	 * @return array<string, array{0: array<string, mixed>, 1: array<string, mixed>, 2: string}>
	 */
	public static function providers()
	{
		return array(
			'stored review_url wins'  => array(
				array(
					'review_url' => 'https://www.tripadvisor.com/UserReviewEdit-g60763-d104365-Empire.html',
					'info'       => array( 'url' => 'https://www.tripadvisor.com/Attraction_Review-g60763-d104365-Reviews-Empire.html' ),
				),
				array( 'provider' => 'tripadvisor' ),
				'https://www.tripadvisor.com/UserReviewEdit-g60763-d104365-Empire.html',
			),
			'facebook page'           => array(
				array( 'info' => array( 'url' => 'https://www.facebook.com/smashballoon' ) ),
				array( 'provider' => 'facebook' ),
				'https://www.facebook.com/smashballoon/reviews',
			),
			'yelp business'           => array(
				array( 'info' => array( 'url' => 'https://www.yelp.com/biz/joes-pizza' ) ),
				array( 'provider' => 'yelp' ),
				'https://www.yelp.com/writeareview/biz/joes-pizza',
			),
			'tripadvisor listing'     => array(
				array( 'info' => array( 'url' => 'https://www.tripadvisor.com/Attraction_Review-g60763-d104365-Reviews-Empire.html' ) ),
				array( 'provider' => 'tripadvisor' ),
				'https://www.tripadvisor.com/UserReviewEdit-g60763-d104365-Reviews-Empire.html',
			),
			'woocommerce product'     => array(
				array( 'info' => array( 'url' => 'https://shop.test/product/headphones#tab' ) ),
				array( 'provider' => 'woocommerce' ),
				'https://shop.test/product/headphones/#reviews',
			),
			// The listing pages InviteTargetResolver refuses still come back here unchanged.
			'airbnb listing'          => array(
				array( 'info' => array( 'url' => 'https://www.airbnb.com/rooms/123' ) ),
				array( 'provider' => 'airbnb' ),
				'https://www.airbnb.com/rooms/123',
			),
			'booking listing'         => array(
				array( 'info' => array( 'url' => 'https://www.booking.com/hotel/us/plaza.html' ) ),
				array( 'provider' => 'booking' ),
				'https://www.booking.com/hotel/us/plaza.html',
			),
			'google without info.url' => array(
				array( 'info' => array() ),
				array( 'provider' => 'google', 'account_id' => 'ChIJH4gGtHVyAHwR0qC3R8DuLL4' ),
				'https://search.google.com/local/writereview?placeid=ChIJH4gGtHVyAHwR0qC3R8DuLL4',
			),
			'trustpilot without url'  => array(
				array( 'info' => array() ),
				array( 'provider' => 'trustpilot' ),
				'',
			),
		);
	}

	/**
	 * @dataProvider providers
	 *
	 * @param array<string, mixed> $business
	 * @param array<string, mixed> $source
	 * @param string               $expected
	 */
	public function test_header_review_url_is_unchanged($business, $source, $expected)
	{
		$this->assertSame($expected, (new Parser())->get_review_url($business, $source));
	}
}
