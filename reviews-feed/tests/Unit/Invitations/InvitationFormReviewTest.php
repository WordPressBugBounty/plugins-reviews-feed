<?php

namespace SmashBalloon\Reviews\Tests\Unit\Invitations;

require_once __DIR__ . '/InvitationsDbTestCase.php';

use SmashBalloon\Reviews\Pro\Integrations\Forms\SubmissionsManager;
use SmashBalloon\Reviews\Pro\Integrations\Invitations\Form\FormCollection;


/**
 * What a first-party form review publishes, and creating its collection.
 */
class InvitationFormReviewTest extends InvitationsDbTestCase
{
	/**
	 * @param string $plugin
	 *
	 * @return array<string, mixed>
	 */
	private function review($plugin)
	{
		$review = SubmissionsManager::transform_to_review(
			array(
				'plugin'        => $plugin,
				'form_id'       => '1',
				'submission_id' => $plugin . '-1',
				'date'          => time(),
				'rating'        => 5,
				'content'       => 'Great mug.',
				'json_data'     => json_encode(array( 'full_name' => 'Ana Pop', 'email' => 'ana@example.com' )),
			),
			array( 'account_id' => 'collection-1', 'id' => 1 )
		);

		return is_array($review) ? $review : array();
	}

	public function test_an_invitation_form_review_never_carries_a_gravatar_of_the_buyers_address()
	{
		$this->assertSame('', $this->review('sbr')['reviewer']['avatar'], 'the form promises the address is never shown');
	}

	public function test_other_form_plugins_keep_their_gravatar()
	{
		$this->assertStringContainsString('avatar', $this->review('wpforms')['reviewer']['avatar']);
	}

	public function test_a_collection_that_could_not_be_created_is_neither_saved_nor_connected()
	{
		// The sources table answers nothing: the insert "succeeded" but no row can be read back.
		$this->db()->rows = array();

		$this->assertSame(0, FormCollection::ensure(0));
		$this->assertArrayNotHasKey('form_collection_id', (array) ( $GLOBALS['wp_options_mock']['sbr_invitations_settings'] ?? array() ));
	}

	public function test_setups_new_collection_is_created_under_the_name_given()
	{
		$this->db()->rows = array();

		FormCollection::ensure(0, 'Bean club');
		FormCollection::ensure(0);

		$names = array_values(array_filter(array_map(static function ($insert) {
			return $insert[1]['name'] ?? null;
		}, $this->db()->inserts)));

		$this->assertSame(array( 'Bean club', 'Review invitations' ), $names);
	}

	public function test_a_setup_run_again_reuses_its_collection_instead_of_making_a_second()
	{
		$this->db()->rows = array(
			array( 'id' => 7, 'account_id' => 'collection-7', 'provider' => 'collection', 'name' => 'Homepage' ),
			array( 'id' => 592, 'account_id' => 'collection-592', 'provider' => 'collection', 'name' => 'Review Invitations' ),
			array( 'id' => 9, 'account_id' => 'ChIJ', 'provider' => 'google', 'name' => 'review invitations' ),
		);
		// ensure() then connects the form through the container, which this harness has no stand-in for.
		$find = new \ReflectionMethod(FormCollection::class, 'find_by_name');
		$find->setAccessible(true);

		$this->assertSame('collection-592', $find->invoke(null, 'review INVITATIONS'), 'any case, collections only');
		$this->assertSame('', $find->invoke(null, 'Bean club'));
	}

	public function test_the_form_limits_come_from_the_endpoint()
	{
		$template = (string) file_get_contents(dirname(__DIR__, 3) . '/templates/frontend/review-form.php');

		foreach (array( 'TITLE_MAX', 'TEXT_MAX', 'NAME_MAX' ) as $constant) {
			$this->assertTrue(\SbrPhpSource::contains($template, 'ReviewFormEndpoint::' . $constant), $constant . ' feeds the maxlength');
		}
	}
}
