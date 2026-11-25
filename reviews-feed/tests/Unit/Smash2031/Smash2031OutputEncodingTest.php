<?php

namespace SmashBalloon\Reviews\Tests\Unit\Smash2031;

use SmashBalloon\Reviews\Common\Util;

/**
 * SMASH-2031, Guard 4: the Support page sink encodes, which also disarms an option poisoned before the update.
 *
 * One of the four guards that close the stored XSS on Reviews Feed > Support. The
 * chain, the PoC and the shared fixture are documented on Smash2031StoredXssTestCase;
 * Smash2031ChainTest asserts the four together.
 */
final class Smash2031OutputEncodingTest extends Smash2031StoredXssTestCase
{
	public function test_poisoned_error_option_renders_as_inert_text(): void
	{
		global $wp_options_mock;

		// Exactly the shape the relay stores: a success=false envelope whose
		// placeId echoes what the attacker sent.
		$wp_options_mock['sbr_errors'] = [
			[
				'id' => 'sourceConnectionError',
				'code' => 400,
				'message' => 'Unknown reason',
				'placeId' => self::PAYLOAD,
				'provider' => 'google',
			],
		];

		$output = Util::get_settings_page_errors();

		$this->assertStringNotContainsString(
			'<img',
			$output,
			'a stored payload must not reach the Support page as a live tag'
		);

		// The security property, stated exactly: nothing can open a tag. The
		// `</br>` separators this method writes itself are the only markup.
		$this->assertStringNotContainsString(
			'<',
			str_replace('</br>', '', $output),
			'no angle bracket may survive outside the line-break separators'
		);
		$this->assertStringNotContainsString('>', str_replace('</br>', '', $output));
	}

	/**
	 * The payload still has to be *readable*, because Support info exists to be
	 * pasted into a ticket. Neutralised, not deleted — and readable enough that
	 * escaping is not worth trading the Copy output for.
	 */
	public function test_the_payload_is_still_legible_once_neutralised(): void
	{
		global $wp_options_mock;

		$wp_options_mock['sbr_errors'] = [
			['id' => 'sourceConnectionError', 'placeId' => self::PAYLOAD],
		];

		$output = Util::get_settings_page_errors();

		$this->assertStringContainsString('sourceConnectionError', $output, 'the error id must stay greppable');
		$this->assertStringContainsString('onerror', $output, 'the payload must remain diagnosable as text');
		$this->assertStringContainsString(
			'"placeId"',
			$output,
			'JSON structural quotes stay literal, so a pasted log still reads as JSON'
		);
	}

	/**
	 * A payload that arrives already entity-encoded must not be decoded back
	 * into live markup on the way out — the SMASH-1795 re-arming trap.
	 */
	public function test_entity_encoded_payload_is_not_re_armed(): void
	{
		global $wp_options_mock;

		$wp_options_mock['sbr_errors'] = [
			['id' => 'x', 'placeId' => '&lt;script&gt;alert(1)&lt;/script&gt;'],
		];

		$output = Util::get_settings_page_errors();

		$this->assertStringNotContainsString('<script', $output);
		$this->assertStringNotContainsString('</script', $output);
	}

	/**
	 * BC: the customizer's Copy button does
	 * `supportInfo.replaceAll('</br>', "\n")`, and the block is identified by
	 * its header. Escaping the entries must not disturb either.
	 */
	public function test_header_and_line_break_separators_are_preserved(): void
	{
		global $wp_options_mock;

		$wp_options_mock['sbr_errors'] = [['id' => 'a'], ['id' => 'b']];

		$output = Util::get_settings_page_errors();

		$this->assertStringStartsWith('## ERROR LOGS: ## </br></br>', $output);
		$this->assertGreaterThanOrEqual(
			2,
			substr_count($output, '</br></br>'),
			'each entry keeps its own separator so Copy still yields one per line'
		);
		$this->assertIsString($output);
	}

	/** BC: an empty log still returns just the header, as before. */
	public function test_empty_log_still_returns_the_header_only(): void
	{
		global $wp_options_mock;
		$wp_options_mock['sbr_errors'] = [];

		$this->assertSame('## ERROR LOGS: ## </br></br></br>', Util::get_settings_page_errors());
	}

	/**
	 * The error log was not the only contributor rendered raw. Support info is
	 * eight strings concatenated into one `dangerouslySetInnerHTML`
	 * (SBR_Support_Builder::get_support_info()), and several blocks interpolated
	 * provider-supplied values.
	 *
	 * The catch that makes this subtle: the blob reaches the page through
	 * wp_localize_script(), which html_entity_decode()s every scalar
	 * (wp-includes/class-wp-scripts.php:661). So `esc_html()` is undone in
	 * transit and the payload is live again at the sink — verified in a browser
	 * before the fix, where an escaped source name still executed. Every
	 * assertion below therefore applies that decode first; without it a test
	 * passes against code that is still vulnerable, which is exactly what
	 * happened on the first attempt at this fix.
	 */
	public function test_a_hostile_source_name_is_inert_even_after_the_localize_decode(): void
	{
		$restore = self::installSourceRows([
			[
				'name' => 'Hostile <img src=x onerror=alert(1)> Cafe',
				'provider' => 'google',
				'account_id' => 'ChIJH4gGtHVyAHwR0qC3R8DuLL4',
				// source_query() reads this to decide whether to look up feed
				// instances; a row without it is not a shape the query returns.
				'used_in' => 0,
			],
		]);

		try {
			$out = Util::get_sources_settings_info();
		} finally {
			$restore();
		}

		$this->assertCannotOpenATagAtTheSink($out);
		$this->assertStringContainsString('Hostile', $out, 'the name must still be readable');
	}

	/**
	 * An already entity-encoded name is the case esc_html() cannot survive: the
	 * decode in transit turns `&lt;img …&gt;` back into a tag. Decoding before
	 * stripping is what closes it.
	 */
	public function test_an_entity_encoded_source_name_is_not_revived_in_transit(): void
	{
		$restore = self::installSourceRows([
			[
				'name' => 'Sneaky &lt;img src=x onerror=alert(1)&gt; Cafe',
				'provider' => 'google',
				'account_id' => 'ChIJH4gGtHVyAHwR0qC3R8DuLL4',
				'used_in' => 0,
			],
		]);

		try {
			$out = Util::get_sources_settings_info();
		} finally {
			$restore();
		}

		$this->assertCannotOpenATagAtTheSink($out);
	}

	/**
	 * One decode is one short of the sink's own. `&amp;lt;img …&amp;gt;` decodes to
	 * `&lt;img …&gt;`, which holds no tag for wp_strip_all_tags() to remove, and
	 * then wp_localize_script() decodes it the rest of the way into live
	 * markup. Storage really does hold values encoded that deeply:
	 * SubmissionsManager keeps submitted entities on purpose (its own comment
	 * says so, deliberately, since SMASH-1795) and get_posts_table_info()
	 * dumps a row verbatim. Hence the decode-to-fixed-point.
	 *
	 * @dataProvider multiplyEncodedPayloads
	 */
	public function test_a_multiply_encoded_payload_cannot_survive_to_the_sink(string $payload): void
	{
		$restore = self::installSourceRows([
			[
				'name' => $payload,
				'provider' => 'google',
				'account_id' => 'ChIJH4gGtHVyAHwR0qC3R8DuLL4',
				'used_in' => 0,
			],
		]);

		try {
			$out = Util::get_sources_settings_info();
		} finally {
			$restore();
		}

		$this->assertCannotOpenATagAtTheSink($out);
	}

	/** @return array<string, array{0: string}> */
	public static function multiplyEncodedPayloads(): array
	{
		return [
			'one layer' => ['Sneaky &lt;img src=x onerror=alert(1)&gt; Cafe'],
			'two layers' => ['Sneaky &amp;lt;img src=x onerror=alert(1)&amp;gt; Cafe'],
			'three layers' => ['Sneaky &amp;amp;lt;img src=x onerror=alert(1)&amp;amp;gt; Cafe'],
			'numeric ampersand' => ['Sneaky &#38;lt;svg onload=alert(1)&#38;gt; Cafe'],
			'hex ampersand' => ['Sneaky &#x26;lt;svg onload=alert(1)&#x26;gt; Cafe'],
			'ampersand then numeric' => ['Sneaky &amp;#60;svg onload=alert(1)&amp;#62; Cafe'],
			'javascript href' => ['<a href=javascript:alert(1)>x</a>'],
			// A tag interleaved INSIDE an entity. These are already a decode
			// fixed point, so the decode loop is a no-op — and then stripping
			// the filler tag joins the halves back into `&lt;`. Stacking entity
			// layers alone never produces this shape, which is why the corpus
			// missed it until a review round built it by hand.
			'tag inside entity' => ['Sneaky &amp;<x>lt;img src=x onerror=alert(1)&amp;<x>gt; Cafe'],
			'tag inside entity name' => ['Sneaky &amp;l<b>t;img src=x onerror=alert(1)&amp;g<b>t; Cafe'],
			'tag inside numeric entity' => ['Sneaky &amp;<x>#60;svg onload=alert(1)&amp;<x>#62; Cafe'],
			'tag inside hex entity' => ['Sneaky &amp;<i>#x3C;svg onload=alert(1)&amp;<i>#x3E; Cafe'],
			'comment inside entity' => ['Sneaky &amp;<!--c-->lt;img src=x onerror=alert(1)&amp;<!--c-->gt; Cafe'],
			'script inside entity' => ['Sneaky &amp;<script>x</script>lt;img src=x onerror=alert(1)&amp;<script>x</script>gt; Cafe'],
		];
	}

	/**
	 * The reachable path for the above, and the call site rather than the
	 * helper: get_posts_table_info() does `SELECT *` on the newest row and
	 * dumps every column (Util.php:977-982). Review submissions are a public
	 * writer, and SubmissionsManager stores their entities as submitted.
	 */
	public function test_a_submitted_double_encoded_review_cannot_reach_the_sink(): void
	{
		global $wpdb;
		$previous = $wpdb;

		$wpdb = new class {
			public $prefix = 'wp_';

			// get_posts_table_info() gates each block on `show tables like
			// '<name>'` returning that exact name, so echo the name back.
			public function get_var($sql)
			{
				preg_match("/like '([^']+)'/", $sql, $m);
				return $m[1] ?? null;
			}

			public function get_results($sql, $output = null)
			{
				return [
					(object) [
						'id' => 1,
						'post_content' => 'Sneaky &amp;lt;svg onload=alert(1)&amp;gt; review',
						'json_data' => '{"text":"&amp;lt;img src=x onerror=alert(1)&amp;gt;"}',
					],
				];
			}

			public function prepare($sql, ...$args)
			{
				return $sql;
			}

			public function esc_like($text)
			{
				return addcslashes((string) $text, '_%\\');
			}
		};

		try {
			$out = Util::get_posts_table_info();
		} finally {
			$wpdb = $previous;
		}

		$this->assertCannotOpenATagAtTheSink($out);
		$this->assertStringContainsString('Sneaky', $out, 'the row must still be readable for support');
	}

	/** Ordinary prose and diagnostic URLs must survive the repeated decoding. */
	public function test_the_fixed_point_decode_does_not_damage_normal_values(): void
	{
		$restore = self::installSourceRows([
			[
				'name' => 'Smith & Sons Caf&eacute;',
				'provider' => 'google',
				'account_id' => 'ChIJH4gGtHVyAHwR0qC3R8DuLL4',
				'used_in' => 0,
			],
		]);

		try {
			$out = Util::get_sources_settings_info();
		} finally {
			$restore();
		}

		$this->assertStringContainsString('Smith & Sons', $out, 'an ampersand in a business name must survive');
		$this->assertStringContainsString('Café', $out, 'an accented name must decode to its glyph, not vanish');
	}

	/**
	 * The corpus above is hand-written, and hand-written corpora are exactly
	 * what missed the tag-inside-entity shape for two review rounds. This
	 * asserts the invariant instead of the examples: whatever combination of
	 * entity and tag fragments goes in, what arrives at the sink after the
	 * transport's decode must not be able to open a tag or a bogus comment.
	 *
	 * Fixed seed, so a failure is reproducible rather than a flake. 2000 cases
	 * here; the same generator was run at 60000 by hand with no failures.
	 */
	public function test_no_combination_of_entity_and_tag_fragments_reaches_the_sink_live(): void
	{
		$fragments = [
			'&amp;', '&', '<x>', '<b>', '</b>', '<!--c-->', '<script>', '</script>',
			'lt;', 'gt;', '#60;', '#62;', '#x3C;', '#x3E;', '&lt;', '&gt;',
			'img src=x onerror=alert(1)', 'svg onload=alert(1)', '<', '>',
			'<%', '<?', '</', '<!', "\0", '<0img', ' ', '&#38;', '&#x26;', '&amp;amp;',
		];

		mt_srand(20310903);
		$count = count($fragments);

		for ($i = 0; $i < 2000; $i++) {
			$value = '';
			for ($j = 0, $parts = mt_rand(2, 9); $j < $parts; $j++) {
				$value .= $fragments[mt_rand(0, $count - 1)];
			}

			$delivered = html_entity_decode(
				self::supportInfoText($value),
				ENT_QUOTES,
				'UTF-8'
			);

			$this->assertDoesNotMatchRegularExpression(
				'/<[a-zA-Z!\/?%]/',
				$delivered,
				'reached the sink able to open a tag, from input: ' . $value
			);
		}
	}

	/** The API-keys block is the same shape, so it gets the same guarantee. */
	public function test_a_hostile_api_key_is_inert_even_after_the_localize_decode(): void
	{
		global $wp_options_mock;
		$wp_options_mock['sbr_apikeys'] = ['google' => '<img src=x onerror=alert(1)>abc'];

		$out = Util::get_api_settings_info();

		$this->assertCannotOpenATagAtTheSink($out);
		$this->assertStringContainsString('abc', $out, 'the key must still be readable for support');
	}
}
