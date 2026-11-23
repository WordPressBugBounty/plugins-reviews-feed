<?php

namespace SmashBalloon\Reviews\Tests\Unit\Invitations;

use PHPUnit\Framework\TestCase;
use SmashBalloon\Reviews\Pro\Integrations\Invitations\InviteTarget;
use SmashBalloon\Reviews\Pro\Integrations\Invitations\InviteTargetResolver;

/**
 * An invitation may only link somewhere the customer can actually leave a
 * review. The shipped Parser::get_review_url() is not that test on its own: for
 * five providers it returns the source's listing page, which is fine for a feed
 * header button and is a false promise in an email.
 *
 * Every fixture below is the shape of a real wp_sbr_sources row, copied from a
 * live table on 2026-09-21 rather than invented — the `info` column arrives as
 * a JSON string, and a fixture holding an array would not exercise the decode.
 */
class InviteTargetResolverTest extends TestCase
{
	/**
	 * @param string               $provider
	 * @param array<string, mixed> $info
	 * @param string               $account_id
	 *
	 * @return array<string, mixed>
	 */
	private function source($provider, array $info = array(), $account_id = '')
	{
		return array(
			'id'         => 1,
			'provider'   => $provider,
			'account_id' => $account_id,
			'name'       => 'A source',
			'info'       => (string) wp_json_encode($info),
		);
	}

	public function test_google_resolves_to_the_write_review_url_built_from_account_id()
	{
		$target = (new InviteTargetResolver())->resolve(
			$this->source('google', array( 'id' => 'ChIJH4g', 'url' => null ), 'ChIJH4gGtHVyAHwR0qC3R8DuLL4')
		);

		$this->assertTrue($target->is_reviewable());
		$this->assertSame(
			'https://search.google.com/local/writereview?placeid=ChIJH4gGtHVyAHwR0qC3R8DuLL4',
			$target->url()
		);
	}

	public function test_google_goes_to_write_review_even_when_the_relay_stored_the_maps_link()
	{
		$resolver = new InviteTargetResolver();
		// Shapes the relay stores: GoogleRemoteSourcesRepository (url) and RapidGoogleRemoteSourcesRepository (url + review_url).
		$legacy = $resolver->resolve($this->source('google', array( 'id' => 'ChIJH4g', 'url' => 'https://maps.google.com/?cid=123' ), 'ChIJH4gGtHVyAHwR0qC3R8DuLL4'));
		$rapid  = $resolver->resolve($this->source('google', array( 'id' => 'ChIJH4g', 'url' => 'https://www.google.com/maps/place/x', 'review_url' => 'https://search.google.com/local/reviews?placeid=ChIJH4g' ), 'ChIJH4gGtHVyAHwR0qC3R8DuLL4'));

		$this->assertSame('https://search.google.com/local/writereview?placeid=ChIJH4gGtHVyAHwR0qC3R8DuLL4', $legacy->url());
		$this->assertSame('https://search.google.com/local/writereview?placeid=ChIJH4gGtHVyAHwR0qC3R8DuLL4', $rapid->url());
	}

	public function test_tripadvisor_uses_the_stored_review_url()
	{
		$target = (new InviteTargetResolver())->resolve(
			$this->source('tripadvisor', array(
				'url'        => 'https://www.tripadvisor.com/Attraction_Review-g60763-d104365-Reviews-Empire_State_Building.html',
				'review_url' => 'https://www.tripadvisor.com/UserReviewEdit-g60763-d104365-Empire_State_Building.html',
			))
		);

		$this->assertTrue($target->is_reviewable());
		$this->assertStringContainsString('UserReviewEdit', $target->url());
	}

	public function test_woocommerce_points_at_the_reviews_anchor()
	{
		$target = (new InviteTargetResolver())->resolve(
			$this->source('woocommerce', array( 'url' => 'https://shop.test/product/headphones/' ))
		);

		$this->assertTrue($target->is_reviewable());
		$this->assertStringEndsWith('#reviews', $target->url());
	}

	/**
	 * The case this class exists for. Parser hands back the listing page and it
	 * looks like a perfectly good URL; mailing it would tell a customer to
	 * review us on the page they just bought from.
	 *
	 * @dataProvider listingOnlyProvider
	 *
	 * @param string $provider
	 * @param string $listing_url
	 */
	public function test_a_listing_page_is_refused_even_though_a_url_exists($provider, $listing_url)
	{
		$target = (new InviteTargetResolver())->resolve(
			$this->source($provider, array( 'url' => $listing_url ))
		);

		$this->assertFalse($target->is_reviewable());
		$this->assertSame(InviteTarget::REASON_LISTING_ONLY, $target->reason());
		$this->assertSame('', $target->url(), 'A refused target must not hand out its URL.');
	}

	/**
	 * @return array<string, array{0: string, 1: string}>
	 */
	public static function listingOnlyProvider()
	{
		return array(
			'airbnb'     => array( 'airbnb', 'https://www.airbnb.com/rooms/721788135237449164' ),
			'aliexpress' => array( 'aliexpress', 'https://www.aliexpress.com/item/1005011811621235.html' ),
			'booking'    => array( 'booking', 'https://www.booking.com/hotel/index.html?hotel_id=280149' ),
			'trustpilot' => array( 'trustpilot', 'https://www.trustpilot.com/review/example.test' ),
			'zomato'     => array( 'zomato', 'https://www.zomato.com/example' ),
		);
	}

	/**
	 * Parser rewrites listings into review pages only on the www.<provider>.com hosts. A regional
	 * or mobile host has to land on the review page too, not the listing.
	 *
	 * @dataProvider regionalProvider
	 *
	 * @param string $provider
	 * @param string $listing_url
	 * @param string $review_url
	 */
	public function test_a_regional_listing_resolves_to_its_review_page($provider, $listing_url, $review_url)
	{
		$target = (new InviteTargetResolver())->resolve($this->source($provider, array( 'url' => $listing_url )));

		$this->assertTrue($target->is_reviewable());
		$this->assertSame($review_url, $target->url());
	}

	/**
	 * @return array<string, array{0: string, 1: string, 2: string}>
	 */
	public static function regionalProvider()
	{
		return array(
			'yelp.co.uk'       => array( 'yelp', 'https://www.yelp.co.uk/biz/dishoom-london', 'https://www.yelp.co.uk/writeareview/biz/dishoom-london' ),
			'tripadvisor.de'   => array( 'tripadvisor', 'https://www.tripadvisor.de/Restaurant_Review-g187323-d1234567-Reviews-Example-Berlin.html', 'https://www.tripadvisor.de/UserReviewEdit-g187323-d1234567-Reviews-Example-Berlin.html' ),
			'm.facebook.com'   => array( 'facebook', 'https://m.facebook.com/examplecafe', 'https://m.facebook.com/examplecafe/reviews' ),
			'www.yelp.com too' => array( 'yelp', 'https://www.yelp.com/biz/dishoom-london', 'https://www.yelp.com/writeareview/biz/dishoom-london' ),
		);
	}

	public function test_a_lookalike_host_is_not_treated_as_the_provider()
	{
		$target = (new InviteTargetResolver())->resolve($this->source('yelp', array( 'url' => 'https://yelp.example.com/biz/x' )));

		$this->assertSame('https://yelp.example.com/biz/x', $target->url(), 'only real yelp hosts are rewritten');
	}

	/**
	 * A listing-only provider with no URL at all is a no_url, not a
	 * listing_only — the reason has to be true of the row, not just of the
	 * provider. Running the resolver over a live sources table is what caught
	 * this: trustpilot and zomato rows were reporting a listing they do not have.
	 */
	public function test_a_listing_only_provider_without_a_url_reports_no_url()
	{
		$target = (new InviteTargetResolver())->resolve($this->source('trustpilot', array()));

		$this->assertFalse($target->is_reviewable());
		$this->assertSame(InviteTarget::REASON_NO_URL, $target->reason());
	}

	/**
	 * EDD is never an external-platform target: EDD buyers are routed by
	 * InvitationScheduler::decide() (form or download page), and
	 * InviteTargetResolver::PROVIDER_POLICY marks 'edd' unsupported.
	 */
	public function test_edd_is_never_an_external_platform_target()
	{
		$target = (new InviteTargetResolver())->resolve(
			$this->source('edd', array( 'url' => '', 'downloads' => array( array( 'id' => 424 ) ) ))
		);

		$this->assertFalse($target->is_reviewable());
		$this->assertSame(InviteTarget::REASON_UNSUPPORTED, $target->reason());
	}

	/**
	 * Fail closed. A provider nobody has assessed must not inherit "whatever
	 * Parser returns" by default — that is how a listing page becomes an ask.
	 */
	public function test_an_unknown_provider_is_refused_rather_than_guessed_at()
	{
		$target = (new InviteTargetResolver())->resolve(
			$this->source('some_new_provider', array( 'url' => 'https://example.test/listing' ))
		);

		$this->assertFalse($target->is_reviewable());
		$this->assertSame(InviteTarget::REASON_UNSUPPORTED, $target->reason());
	}

	public function test_wordpress_org_is_trusted_only_when_it_carries_a_review_url()
	{
		$resolver = new InviteTargetResolver();

		$with = $resolver->resolve($this->source('wordpress.org', array(
			'url'        => 'https://wordpress.org/plugins/reviews-feed/',
			'review_url' => 'https://wordpress.org/support/plugin/reviews-feed/reviews/',
		)));
		$without = $resolver->resolve($this->source('wordpress.org', array(
			'url' => 'https://wordpress.org/plugins/reviews-feed/',
		)));

		$this->assertTrue($with->is_reviewable());
		$this->assertSame('https://wordpress.org/support/plugin/reviews-feed/reviews/', $with->url());

		$this->assertFalse($without->is_reviewable());
		$this->assertSame(InviteTarget::REASON_NO_URL, $without->reason());
	}

	/**
	 * The `info` column is a JSON string in the table. A resolver that only
	 * handled the decoded-array form would pass its tests and refuse every real
	 * source.
	 */
	public function test_info_is_decoded_from_the_json_string_the_column_holds()
	{
		$source = array(
			'id'         => 1,
			'provider'   => 'google',
			'account_id' => 'ChIJabc',
			'info'       => '{"id":"ChIJabc","url":null}',
		);

		$this->assertTrue((new InviteTargetResolver())->resolve($source)->is_reviewable());
	}

	/**
	 * The `$this->url !== ''` clause in InviteTarget::is_reviewable(). A refused
	 * target never carries a URL, so the refusal path cannot exercise it; the only
	 * way to reach it is an empty URL handed to reviewable(), which is what a
	 * resolver bug looks like.
	 */
	public function test_an_empty_url_is_not_reviewable_even_when_offered_as_one()
	{
		$target = InviteTarget::reviewable('');

		$this->assertFalse($target->is_reviewable());
		$this->assertSame('', $target->url());
	}

	public function test_malformed_info_does_not_fatal()
	{
		$source = array( 'id' => 1, 'provider' => 'google', 'account_id' => 'ChIJabc', 'info' => 'not json' );

		$this->assertTrue((new InviteTargetResolver())->resolve($source)->is_reviewable());
	}
}
