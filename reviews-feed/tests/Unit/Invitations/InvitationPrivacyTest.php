<?php

namespace SmashBalloon\Reviews\Tests\Unit\Invitations;

require_once __DIR__ . '/InvitationsDbTestCase.php';

use SmashBalloon\Reviews\Pro\Integrations\Invitations\Privacy;

/**
 * Privacy exporter and eraser for Review Invitations.
 */
class InvitationPrivacyTest extends InvitationsDbTestCase
{
	public function test_the_eraser_also_blanks_the_nested_avatar_copy()
	{
		$avatar           = 'https://secure.gravatar.com/avatar/abc';
		$this->db()->rows = array(
			array(
				'id'        => 3,
				'json_data' => json_encode(array(
					'reviewer'  => array( 'avatar' => $avatar ),
					'json_data' => array( 'reviewer' => array( 'avatar' => $avatar ) ),
				)),
			),
		);

		$this->call_private(new Privacy(), 'blank_published_avatar', 'sbr-invitations-3');

		$this->assertCount(1, $this->db()->updates);
		$stored = json_decode($this->db()->updates[0]['data']['json_data'], true);
		$this->assertSame('', $stored['reviewer']['avatar']);
		$this->assertSame('', $stored['json_data']['reviewer']['avatar']);
	}

	public function test_the_export_reads_like_words_not_internal_codes()
	{
		$this->assertSame('WooCommerce order #2055', Privacy::order_label('woo:2055'));
		$this->assertSame('Easy Digital Downloads order #1046', Privacy::order_label('edd:1046'));
		$this->assertSame('x', Privacy::order_label('x'));
		$this->assertSame('Not sent: unsubscribed', Privacy::status_label('opted_out'));
		$this->assertSame('Not sent', Privacy::status_label('suppressed'));
	}

	public function test_the_eraser_says_the_unsubscribe_is_kept_on_purpose()
	{
		$this->db()->opted_out_hashes = array( \SmashBalloon\Reviews\Common\Invitations\InvitationsData::hash_email('buyer@example.com') );

		$result = ( new Privacy() )->erase('buyer@example.com');

		$this->assertTrue($result['items_retained']);
		$this->assertStringContainsString('unsubscribe from review invitations was kept', implode(' ', $result['messages']));

		$this->db()->opted_out_hashes = array();
		$this->assertFalse(( new Privacy() )->erase('other@example.com')['items_retained'], 'nothing kept for an address that never unsubscribed');
	}

	public function test_erasing_an_address_also_kills_its_emailed_form_link()
	{
		$this->call_private(new Privacy(), 'anonymise_email', 'buyer@example.com');

		$this->assertStringContainsString("form_token_hash = ''", implode("\n", $this->db()->queries));
	}

	public function test_an_address_stored_json_escaped_is_still_found()
	{
		$this->db()->rows = array(
			array(
				'id'        => 1,
				'json_data' => json_encode(array( 'email' => 'a/b@example.com' )),
			),
		);

		$found = $this->call_private(new Privacy(), 'submissions', 'a/b@example.com');

		$this->assertStringContainsString('LIKE %s OR LOWER(json_data) LIKE %s', $this->db()->last_get_results_sql);
		$this->assertSame(
			array( 'sbr', '%a/b@example.com%', '%a\\\\/b@example.com%' ),
			$this->db()->last_args,
			'both the raw and the JSON-escaped spelling ("a\\/b") are searched'
		);
		$this->assertCount(1, $found);
	}
}
