<?php

namespace SmashBalloon\Reviews\Tests\Unit;

use PHPUnit\Framework\TestCase;
use SmashBalloon\Reviews\Common\ReviewAlerts\SBR_Review_Alert_Frontend;

/**
 * SMASH-2075: the Review Alert's platform badge is named, its artwork hidden.
 *
 * The badge is the only place the popup says which platform a review came
 * from. Every provider icon is aria-hidden, so the wrapper carries the name,
 * and the JS cycler gets the same label per review to keep it current.
 */
final class Smash2075ReviewAlertPlatformNameTest extends TestCase
{
	/**
	 * @param string $provider Provider slug of the first review.
	 *
	 * @return \DOMXPath
	 */
	private function render_popup(string $provider): \DOMXPath
	{
		$popup    = array( 'id' => 5, 'settings' => array( 'popup_type' => 'recent' ) );
		$settings = $popup['settings'];
		$reviews  = array( array( 'reviewer' => array( 'name' => 'Ana' ), 'rating' => 5, 'text' => 'Great', 'time' => time() - 3600, 'provider' => array( 'name' => $provider ) ) );
		$config   = array( 'totalReviews' => 1, 'averageRating' => 5.0 );

		ob_start();
		try {
			include dirname(__DIR__, 2) . '/templates/review-alerts/popup.php';
		} finally {
			$html = (string) ob_get_clean();
		}

		$dom = new \DOMDocument();
		libxml_use_internal_errors(true);
		$dom->loadHTML('<?xml encoding="utf-8"?>' . $html);
		libxml_clear_errors();

		return new \DOMXPath($dom);
	}

	/**
	 * @return void
	 */
	public function test_the_platform_badge_is_named_and_its_artwork_hidden(): void
	{
		$xp    = $this->render_popup('booking');
		$badge = $xp->query('//span[contains(@class, "sbr-review-alert__provider-badge")]')->item(0);

		$this->assertInstanceOf(\DOMElement::class, $badge, 'the popup drew no platform badge');
		$this->assertSame('img', $badge->getAttribute('role'));
		$this->assertSame('Review from Booking.com', $badge->getAttribute('aria-label'));

		$svg = $xp->query('svg', $badge)->item(0);
		$this->assertInstanceOf(\DOMElement::class, $svg);
		$this->assertSame('true', $svg->getAttribute('aria-hidden'));
	}

	/**
	 * The cycler swaps the icon per review, so it needs the label per review.
	 *
	 * BC: `provider.name` keeps its slug; `ariaLabel` is added beside it.
	 *
	 * @return void
	 */
	public function test_each_frontend_review_carries_its_platform_label(): void
	{
		$fe = ( new \ReflectionClass(SBR_Review_Alert_Frontend::class) )->newInstanceWithoutConstructor();
		$m  = new \ReflectionMethod($fe, 'format_reviews_for_frontend');
		$m->setAccessible(true);

		$out = $m->invoke(
			$fe,
			array(
				array( 'review_id' => 'a', 'text' => 'x', 'rating' => 5, 'reviewer' => array( 'name' => 'A' ), 'provider' => array( 'name' => 'wordpress.org' ) ),
				array( 'review_id' => 'b', 'text' => 'y', 'rating' => 4, 'reviewer' => array( 'name' => 'B' ), 'provider' => 'zomato' ),
			)
		);

		$this->assertSame(array( 'name' => 'wordpress.org', 'ariaLabel' => 'Review from WordPress.org' ), $out[0]['provider']);
		$this->assertSame(array( 'name' => 'zomato', 'ariaLabel' => 'Review from Zomato' ), $out[1]['provider']);
	}

	/**
	 * The JS cycler renames the badge when it swaps in another review's icon.
	 *
	 * Unbuilt plugin JS has no unit harness, so this pins the source, scoped to
	 * the badge-update block, the way Smash2106ProviderIconUrlSlugTest pins the
	 * icon URL. Without it the PHP label would stay on the first review's platform.
	 *
	 * @return void
	 */
	public function test_the_js_cycler_renames_the_badge_from_the_payload(): void
	{
		$js = (string) file_get_contents(dirname(__DIR__, 2) . '/assets/js/sbr-review-alerts.js');

		$start = strpos($js, "querySelector('.sbr-review-alert__provider-badge')");
		$end   = $start === false ? false : strpos($js, 'this.fetchProviderIcon(', $start);

		$this->assertNotFalse($start, 'the cycler no longer looks up the platform badge');
		$this->assertNotFalse($end, 'the cycler no longer fetches the next icon after the lookup');

		$block = substr($js, $start, $end - $start);

		$this->assertStringContainsString(
			"providerBadge.setAttribute('aria-label', provider.ariaLabel)",
			$block,
			'the cycler swaps the icon without renaming the badge, so the name goes stale'
		);
		// No ariaLabel: popup.php's "Review from X" stays while the platform is the same (read before data-provider moves).
		$read  = strpos($block, "providerBadge.getAttribute('data-provider') === providerName");
		$write = strpos($block, "providerBadge.setAttribute('data-provider', providerName)");
		$this->assertNotFalse($read, 'the cycler no longer compares the platform before renaming');
		$this->assertNotFalse($write, 'the cycler no longer records the platform');
		$this->assertLessThan($write, $read, 'the same-platform check must read data-provider before it is overwritten');
		$this->assertStringNotContainsString('provider.ariaLabel || providerName', $block, 'a missing ariaLabel would replace the server name with the slug');
	}
}
