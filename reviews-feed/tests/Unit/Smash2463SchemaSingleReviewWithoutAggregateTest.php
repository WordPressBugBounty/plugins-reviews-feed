<?php

namespace SmashBalloon\Reviews\Tests\Unit;

use PHPUnit\Framework\TestCase;
use SmashBalloon\Reviews\Common\SBR_Schema_Service;

/**
 * SMASH-2463 — Google rejects a node with multiple reviews and no aggregateRating
 * ("Multiple reviews without aggregateRating object"). Since SMASH-1825 the aggregate
 * is Pro-only, so every Free feed with 2+ reviews hit it.
 *
 * Rule (review-snippet docs): "If you include multiple individual reviews, also
 * include an aggregate rating of the individual reviews."
 */
class Smash2463SchemaSingleReviewWithoutAggregateTest extends TestCase
{
	/** @var SBR_Schema_Service */
	private $service;

	protected function setUp(): void
	{
		parent::setUp();
		$GLOBALS['wp_options_mock']  = [];
		$GLOBALS['wp_filter_mock']   = [];
		$GLOBALS['wp_home_url_mock'] = 'https://example.test';
		$this->service = new SBR_Schema_Service();
	}

	private function header(float $rating, int $count): array
	{
		return [['name' => 'Acme Co', 'info' => ['rating' => $rating, 'total_rating' => $count]]];
	}

	private function review(string $author, int $rating): array
	{
		return ['reviewer' => ['name' => $author], 'rating' => $rating, 'text' => 'Text by ' . $author, 'time' => 1600000000];
	}

	private function booking_review(string $author): array
	{
		return [
			'reviewer' => ['name' => $author],
			'provider' => ['name' => 'booking'],
			'metadata' => ['review_score' => 9.0],
			'rating'   => 4.5,
			'text'     => 'Stayed here',
			'time'     => 1600000000,
		];
	}

	/** @return array<int,array> */
	private function three_reviews(): array
	{
		return [$this->review('Jane', 5), $this->review('Omar', 4), $this->review('Lin', 5)];
	}

	public function test_lite_feed_with_many_reviews_emits_exactly_one(): void
	{
		// The reported case: a Free Google feed. Before the fix this node carried all
		// three reviews and no aggregate.
		$nodes = $this->service->map_feed_to_schema($this->header(4.7, 120), $this->three_reviews(), [['provider' => 'google']], false);

		$this->assertCount(1, $nodes);
		$this->assertArrayNotHasKey('aggregateRating', $nodes[0]);
		$this->assertCount(1, $nodes[0]['review']);
		$this->assertSame('Jane', $nodes[0]['review'][0]['author']['name'], 'the kept review is the first one the feed shows');
	}

	public function test_pro_feed_with_aggregate_keeps_every_review(): void
	{
		$node = $this->service->map_feed_to_schema($this->header(4.7, 120), $this->three_reviews(), [['provider' => 'google']], true)[0];

		$this->assertSame('4.7', $node['aggregateRating']['ratingValue']);
		$this->assertCount(3, $node['review']);
	}

	public function test_pro_feed_without_aggregate_emits_exactly_one(): void
	{
		// Pro, but no count to build an aggregate from: the same Google rule applies.
		$node = $this->service->map_feed_to_schema($this->header(0, 0), $this->three_reviews(), [['provider' => 'google']], true)[0];

		$this->assertArrayNotHasKey('aggregateRating', $node);
		$this->assertCount(1, $node['review']);
	}

	public function test_pro_booking_feed_without_a_count_emits_exactly_one(): void
	{
		$header = [['name' => 'Hotel', 'info' => ['review_score' => 8.5, 'review_score_word' => 'Great']]];
		$node   = $this->service->map_feed_to_schema($header, [$this->booking_review('Al'), $this->booking_review('Bea')], [['provider' => 'booking']], true)[0];

		$this->assertArrayNotHasKey('aggregateRating', $node);
		$this->assertCount(1, $node['review']);
		$this->assertSame('Al', $node['review'][0]['author']['name']);
	}

	public function test_lite_keeps_the_first_ratable_review_when_the_first_card_is_unratable(): void
	{
		// Booking cards resolve to no rating on Lite and are skipped, so the kept review
		// is the first one that carries a rating, not the first post.
		$posts = [$this->booking_review('Max'), $this->review('Gina', 4), $this->review('Hal', 5)];
		$node  = $this->service->map_feed_to_schema($this->header(4.5, 10), $posts, [['provider' => 'booking'], ['provider' => 'google']], false)[0];

		$this->assertCount(1, $node['review']);
		$this->assertSame('Gina', $node['review'][0]['author']['name']);
	}

	public function test_lite_keeps_the_first_review_with_an_author(): void
	{
		// Google requires an author on a Review, so a nameless first card would trade
		// "Multiple reviews without aggregateRating" for "Missing field author".
		$posts = [$this->review('', 5), $this->review('Omar', 4), $this->review('Lin', 5)];
		$node  = $this->service->map_feed_to_schema($this->header(4.7, 120), $posts, [['provider' => 'google']], false)[0];

		$this->assertCount(1, $node['review']);
		$this->assertSame('Omar', $node['review'][0]['author']['name']);
	}

	public function test_lite_publishes_no_review_when_none_has_an_author(): void
	{
		$posts = [$this->review('', 5), $this->review('', 4)];
		$nodes = $this->service->map_feed_to_schema($this->header(4.7, 120), $posts, [['provider' => 'google']], false);

		$this->assertSame([], $nodes, 'no aggregate and no valid review: nothing to publish');
	}

	public function test_lite_drops_a_lone_review_without_an_author(): void
	{
		$nodes = $this->service->map_feed_to_schema($this->header(4.7, 120), [$this->review('', 5)], [['provider' => 'google']], false);

		$this->assertSame([], $nodes);
	}

	public function test_pro_with_aggregate_drops_reviews_without_an_author(): void
	{
		// SMASH-2486: Google requires an author on every Review, aggregate or not.
		$posts = [$this->review('', 5), $this->review('Omar', 4), $this->review('', 3), $this->review('Lin', 5)];
		$nodes = $this->service->map_feed_to_schema($this->header(4.7, 120), $posts, [['provider' => 'google']], true);

		$this->assertCount(1, $nodes);
		$this->assertSame(
			[
				'@type'       => 'AggregateRating',
				'ratingValue' => '4.7',
				'reviewCount' => '120',
				'bestRating'  => '5',
				'worstRating' => '1',
			],
			$nodes[0]['aggregateRating'],
			'the aggregate still counts the nameless reviews'
		);
		$this->assertSame(['Omar', 'Lin'], array_map(static fn($r) => $r['author']['name'], $nodes[0]['review']));
		$this->assertSame(['4', '5'], array_map(static fn($r) => $r['reviewRating']['ratingValue'], $nodes[0]['review']));
		$this->assertSame(['Text by Omar', 'Text by Lin'], array_column($nodes[0]['review'], 'reviewBody'));
	}

	public function test_pro_with_aggregate_and_no_named_review_keeps_the_aggregate_alone(): void
	{
		$posts = [$this->review('', 5), $this->review('', 4)];
		$nodes = $this->service->map_feed_to_schema($this->header(4.7, 120), $posts, [['provider' => 'google']], true);

		$this->assertCount(1, $nodes);
		$this->assertSame('120', $nodes[0]['aggregateRating']['reviewCount']);
		$this->assertArrayNotHasKey('review', $nodes[0], 'no empty review array either');
	}

	public function test_a_blank_or_hash_only_name_is_no_author(): void
	{
		// A nameless collection review is stored as ' ' (create_update_collection_review()).
		// &nbsp; and a zero-width space are invisible, invalid UTF-8 can't be encoded, and a
		// '#'-only name is emptied on the AIOSEO path by neutralize_smart_tags().
		$posts = [$this->review(' ', 5), $this->review('&nbsp;', 5), $this->review("\u{200B}", 5), $this->review("\xC3\x28", 5), $this->review(' # ', 5), $this->review('#1 Fan', 5), $this->review('Omar', 4)];

		$pro  = $this->service->map_feed_to_schema($this->header(4.7, 120), $posts, [['provider' => 'collection']], true)[0];
		$lite = $this->service->map_feed_to_schema($this->header(4.7, 120), $posts, [['provider' => 'collection']], false)[0];

		$this->assertSame(['#1 Fan', 'Omar'], array_map(static fn($r) => $r['author']['name'], $pro['review']));
		$this->assertSame(['#1 Fan'], array_map(static fn($r) => $r['author']['name'], $lite['review']));
	}

	public function test_nameless_reviews_do_not_use_up_the_review_cap(): void
	{
		// The cap counts published reviews, so a nameless card must not take a slot.
		$posts = [$this->review('', 5), $this->review('', 5)];
		for ($i = 0; $i < SBR_Schema_Service::MAX_REVIEWS; $i++) {
			$posts[] = $this->review('User' . $i, 5);
		}

		$node = $this->service->map_feed_to_schema($this->header(4.7, 120), $posts, [['provider' => 'google']], true)[0];

		$this->assertCount(SBR_Schema_Service::MAX_REVIEWS, $node['review']);
		$this->assertSame('User0', $node['review'][0]['author']['name']);
	}

	public function test_a_nameless_booking_review_is_dropped_on_pro(): void
	{
		$header = [['name' => 'Hotel', 'info' => ['rating' => 4.5, 'total_rating' => 30]]];
		$posts  = [$this->booking_review(''), $this->booking_review('Bea'), $this->review('', 5), $this->review('Gus', 4)];
		$node   = $this->service->map_feed_to_schema($header, $posts, [['provider' => 'booking'], ['provider' => 'google']], true)[0];

		$this->assertArrayHasKey('aggregateRating', $node);
		$this->assertSame(['Bea', 'Gus'], array_map(static fn($r) => $r['author']['name'], $node['review']));
	}

	/**
	 * Review-snippet docs, author: "This field must be shorter than 100 characters." A longer
	 * name is dropped, not cut: a truncated name is not the name the feed shows.
	 *
	 * @dataProvider author_length_cases
	 */
	public function test_an_author_name_of_100_characters_or_more_is_no_author(string $name, bool $kept): void
	{
		$posts = [$this->review($name, 5), $this->review('Omar', 4)];

		foreach ([true, false] as $is_pro) {
			$node = $this->service->map_feed_to_schema($this->header(4.7, 120), $posts, [['provider' => 'google']], $is_pro)[0];

			$this->assertSame($kept ? $name : 'Omar', $node['review'][0]['author']['name'], $is_pro ? 'pro' : 'lite');
			$this->assertCount($is_pro && $kept ? 2 : 1, $node['review']);
		}
	}

	/** @return array<string,array{0:string,1:bool}> */
	public static function author_length_cases(): array
	{
		return [
			'99 ascii'                      => [str_repeat('a', 99), true],
			'100 ascii'                     => [str_repeat('a', 100), false],
			'99 two-byte letters'           => [str_repeat('ș', 99), true],
			'100 two-byte letters'          => [str_repeat('ș', 100), false],
			'99 three-byte letters'         => [str_repeat('日', 99), true],
			'100 three-byte letters'        => [str_repeat('日', 100), false],
			// Counted in UTF-16 units, the largest count Google could be using.
			'49 emoji, 98 units'            => [str_repeat("\u{1F600}", 49), true],
			'50 emoji, 100 units'           => [str_repeat("\u{1F600}", 50), false],
			// print_json_ld() hex-escapes '<' (JSON_HEX_TAG), which Google decodes back to one character.
			"99 chars with '<'"             => [str_repeat('a', 98) . '<', true],
			"100 chars with '<'"            => [str_repeat('a', 99) . '<', false],
		];
	}

	/**
	 * The AIOSEO path publishes '<' as '&lt;' (escape_markup_for_aioseo()), so there it counts as 4.
	 *
	 * @dataProvider aioseo_author_length_cases
	 */
	public function test_on_the_aioseo_path_a_less_than_sign_counts_as_its_entity(string $name, bool $kept): void
	{
		$service = new class () extends SBR_Schema_Service {
			protected function publishes_through_aioseo(): bool
			{
				return true;
			}
		};
		$posts   = [$this->review($name, 5), $this->review('Omar', 4)];
		$node    = $service->map_feed_to_schema($this->header(4.7, 120), $posts, [['provider' => 'google']], true)[0];

		$this->assertSame($kept ? $name : 'Omar', $node['review'][0]['author']['name']);
	}

	/** @return array<string,array{0:string,1:bool}> */
	public static function aioseo_author_length_cases(): array
	{
		return [
			"96 chars with '<', 99 escaped"  => [str_repeat('a', 95) . '<', true],
			"97 chars with '<', 100 escaped" => [str_repeat('a', 96) . '<', false],
			'99 ascii'                       => [str_repeat('a', 99), true],
		];
	}

	public function test_the_kept_name_reaches_each_sink_under_100_characters(): void
	{
		// Path B: what print_json_ld() echoes, decoded the way a parser reads it.
		$name = str_repeat('a', 98) . '<';
		$this->set_nodes($this->service, $this->service->map_feed_to_schema($this->header(4.7, 120), [$this->review($name, 5)], [['provider' => 'google']], true));
		ob_start();
		$this->service->print_json_ld();
		$out = (string) ob_get_clean();
		preg_match('#<script[^>]*>(.*)</script>#s', $out, $m);
		$doc = json_decode($m[1] ?? '', true);

		$this->assertSame($name, $doc['@graph'][0]['review'][0]['author']['name']);
		$this->assertSame(99, mb_strlen($doc['@graph'][0]['review'][0]['author']['name']));

		// Path A: what merge_into_aioseo() hands AIOSEO, '<' already '&lt;'.
		$aioseo = new class () extends SBR_Schema_Service {
			protected function publishes_through_aioseo(): bool
			{
				return true;
			}
		};
		$name   = str_repeat('a', 95) . '<';
		$this->set_nodes($aioseo, $aioseo->map_feed_to_schema($this->header(4.7, 120), [$this->review($name, 5)], [['provider' => 'google']], true));
		$graph  = $aioseo->merge_into_aioseo([]);

		$this->assertSame(str_repeat('a', 95) . '&lt;', $graph[0]['review'][0]['author']['name']);
		$this->assertSame(99, mb_strlen($graph[0]['review'][0]['author']['name']));

		// One character more on each path: never published.
		$posts = [$this->review(str_repeat('a', 99) . '<', 5), $this->review('Omar', 4)];
		$this->set_nodes($this->service, $this->service->map_feed_to_schema($this->header(4.7, 120), $posts, [['provider' => 'google']], true));
		ob_start();
		$this->service->print_json_ld();
		$out = (string) ob_get_clean();
		preg_match('#<script[^>]*>(.*)</script>#s', $out, $m);
		$doc = json_decode($m[1] ?? '', true);
		$this->assertSame(['Omar'], array_map(static fn($r) => $r['author']['name'], $doc['@graph'][0]['review']));

		$posts = [$this->review(str_repeat('a', 96) . '<', 5), $this->review('Omar', 4)];
		$this->set_nodes($aioseo, $aioseo->map_feed_to_schema($this->header(4.7, 120), $posts, [['provider' => 'google']], true));
		$graph = $aioseo->merge_into_aioseo([]);
		$this->assertSame(['Omar'], array_map(static fn($r) => $r['author']['name'], $graph[0]['review']));
	}

	private function set_nodes(SBR_Schema_Service $service, array $nodes): void
	{
		$ref = new \ReflectionProperty(SBR_Schema_Service::class, 'nodes');
		$ref->setAccessible(true);
		$ref->setValue($service, $nodes);
	}

	public function test_a_name_of_only_blank_looking_letters_is_no_author(): void
	{
		// The Hangul fillers and U+2800 (blank braille) render as nothing but sit outside \p{Z}/\p{Cf}.
		$posts = [$this->review("\u{3164}", 5), $this->review(" \u{2800}\u{3164} ", 5), $this->review("\u{115F}\u{1160}\u{FFA0}", 5), $this->review("\u{2800}Omar", 4)];

		foreach ([true, false] as $is_pro) {
			$node = $this->service->map_feed_to_schema($this->header(4.7, 120), $posts, [['provider' => 'google']], $is_pro)[0];

			$this->assertSame(['Omar'], array_map(static fn($r) => $r['author']['name'], $node['review']), $is_pro ? 'pro' : 'lite');
		}
	}

	public function test_a_relay_placeholder_name_is_published_as_the_card_shows_it(): void
	{
		// Unlike Review Alerts' 'anonymous' skip, the snippet mirrors the card, and Google accepts the placeholder.
		$posts = [$this->review('Anonymous', 5), $this->review('Guest', 4)];
		$node  = $this->service->map_feed_to_schema($this->header(4.7, 120), $posts, [['provider' => 'google']], true)[0];

		$this->assertSame(['Anonymous', 'Guest'], array_map(static fn($r) => $r['author']['name'], $node['review']));
	}

	public function test_an_over_long_name_is_measured_after_decoding(): void
	{
		// 99 characters once '&amp;' decodes to '&' — the value actually published.
		$name = str_repeat('a', 98) . '&amp;';
		$node = $this->service->map_feed_to_schema($this->header(4.7, 120), [$this->review($name, 5)], [['provider' => 'google']], true)[0];

		$this->assertSame(str_repeat('a', 98) . '&', $node['review'][0]['author']['name']);
	}

	/**
	 * @dataProvider invariant_cases
	 */
	public function test_every_published_review_has_an_author(array $header, bool $is_pro): void
	{
		$posts = [];
		for ($i = 0; $i < 6; $i++) {
			$posts[] = $this->review($i % 2 === 0 ? '' : 'User' . $i, 5);
		}

		$nodes = $this->service->map_feed_to_schema($header, $posts, [['provider' => 'google']], $is_pro);
		$this->assertNotEmpty($nodes);

		foreach ($nodes as $node) {
			$this->assertNotEmpty($node['review'] ?? [], 'named, rated reviews exist, so at least one is published');
			foreach ($node['review'] as $review) {
				$this->assertSame('Person', $review['author']['@type'] ?? null);
				$this->assertNotSame('', trim($review['author']['name'] ?? ''));
			}
		}
	}

	/**
	 * @dataProvider invariant_cases
	 */
	public function test_multiple_reviews_always_come_with_an_aggregate(array $header, bool $is_pro): void
	{
		$posts = [];
		for ($i = 0; $i < SBR_Schema_Service::MAX_REVIEWS + 3; $i++) {
			$posts[] = $this->review('User' . $i, 5);
		}

		$nodes = $this->service->map_feed_to_schema($header, $posts, [['provider' => 'google']], $is_pro);
		$this->assertNotEmpty($nodes, 'every case has ratable reviews, so a node must be emitted');

		foreach ($nodes as $node) {
			if (count($node['review'] ?? []) > 1) {
				$this->assertArrayHasKey('aggregateRating', $node, 'Google: multiple reviews need an aggregateRating');
			} else {
				$this->assertCount(1, $node['review']);
			}
		}
	}

	/** @return array<string,array{0:array,1:bool}> */
	public static function invariant_cases(): array
	{
		return [
			'lite, real aggregate data' => [[['name' => 'A', 'info' => ['rating' => 4.8, 'total_rating' => 100]]], false],
			'lite, no aggregate data'   => [[['name' => 'A', 'info' => ['rating' => 0, 'total_rating' => 0]]], false],
			'pro, real aggregate data'  => [[['name' => 'A', 'info' => ['rating' => 4.8, 'total_rating' => 100]]], true],
			'pro, rating but no count'  => [[['name' => 'A', 'info' => ['rating' => 4.8, 'total_rating' => 0]]], true],
			'pro, no aggregate data'    => [[['name' => 'A', 'info' => ['rating' => 0, 'total_rating' => 0]]], true],
		];
	}
}
