<?php

namespace SmashBalloon\Reviews\Tests\Unit;

use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use SmashBalloon\Reviews\Common\PostAggregator;
use SmashBalloon\Reviews\Common\Util;

/**
 * decode_review_json() moved from PostAggregator to Util (SMASH-2076).
 *
 * The old name is a public static method, so code outside this plugin may call
 * it: it stays, and answers exactly what the new one does.
 */
class Smash2076DecodeReviewJsonMoveTest extends TestCase
{
	/**
	 * @return array<string, array{0: mixed}>
	 */
	public static function column_values(): array
	{
		$review = array( 'review_id' => 'r1', 'rating' => 5, 'source' => array( 'id' => 's1' ) );

		return array(
			'review JSON'          => array( json_encode($review) ),
			'decoded array'        => array( $review ),
			'JSON string literal'  => array( '"a double-encoded review"' ),
			'JSON number'          => array( '42' ),
			'JSON true'            => array( 'true' ),
			'invalid JSON'         => array( '{not json' ),
			'empty string'         => array( '' ),
			'null'                 => array( null ),
			'int'                  => array( 42 ),
			'false'                => array( false ),
		);
	}

	/**
	 * A caller of the old location gets the same answer as the new one.
	 *
	 * @dataProvider column_values
	 * @param mixed $value Column value.
	 * @return void
	 */
	public function test_the_old_location_answers_like_the_new_one($value)
	{
		$this->assertSame(Util::decode_review_json($value), PostAggregator::decode_review_json($value));
	}

	/**
	 * The new home keeps the guard's contract (SMASH-2024): a review object
	 * decodes, anything else is null.
	 *
	 * @return void
	 */
	public function test_the_new_location_keeps_the_guard()
	{
		$review = array( 'review_id' => 'r1' );

		$this->assertSame($review, Util::decode_review_json(json_encode($review)));
		$this->assertSame($review, Util::decode_review_json($review));
		$this->assertNull(Util::decode_review_json('"a string"'));
		$this->assertNull(Util::decode_review_json(null));
	}

	/**
	 * The shim is still callable the way an existing caller calls it.
	 *
	 * @return void
	 */
	public function test_the_old_location_is_still_public_and_static()
	{
		$method = new ReflectionMethod(PostAggregator::class, 'decode_review_json');

		$this->assertTrue($method->isPublic());
		$this->assertTrue($method->isStatic());
		$this->assertSame(1, $method->getNumberOfRequiredParameters());
	}

	/**
	 * Every caller in this plugin uses the new home; only the shim names the old one.
	 *
	 * @return void
	 */
	public function test_no_caller_in_the_plugin_uses_the_old_location()
	{
		$this->assertSame(array(), \SbrPhpSource::class_files_matching('#(PostAggregator|self)::decode_review_json\(#'));
	}
}
