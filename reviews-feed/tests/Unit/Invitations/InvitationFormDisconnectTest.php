<?php

namespace SmashBalloon\Reviews\Tests\Unit\Invitations;

use PHPUnit\Framework\TestCase;
use SmashBalloon\Reviews\Pro\Integrations\Forms\FormsManager;
use SmashBalloon\Reviews\Pro\Integrations\Invitations\Form\FormCollection;

/**
 * Collections → Disconnect on the Review Invitations form would delete every review it collected
 * (ConnectedFormsManager::remove_form → SubmissionsManager::delete_post_from_collection), and they
 * exist nowhere else. The AJAX handler refuses that one form and still disconnects the others.
 */
class InvitationFormDisconnectTest extends TestCase
{
	protected function setUp(): void
	{
		parent::setUp();
		$GLOBALS['sbr_test_nonce_ok'] = true;
		$GLOBALS['sbr_test_user_can'] = true;
	}

	protected function tearDown(): void
	{
		$_POST = array();
		unset($GLOBALS['sbr_test_nonce_ok'], $GLOBALS['sbr_test_user_can']);
		parent::tearDown();
	}

	/**
	 * @return FormsManager&object{removed: int}
	 */
	private function manager()
	{
		return new class extends FormsManager {
			/** @var int */
			public $removed = 0;

			public function remove_form($account_id, $form_info)
			{
				$this->removed++;
			}
		};
	}

	/**
	 * @param FormsManager         $manager
	 * @param array<string, mixed> $form
	 *
	 * @return \SBR_Test_Halt
	 */
	private function disconnect($manager, array $form)
	{
		$_POST = array(
			'nonce'               => 'n',
			'collectionAccountID' => '413',
			'formInfo'            => wp_json_encode($form),
		);

		try {
			$manager->disconnect_form();
		} catch (\SBR_Test_Halt $halt) {
			return $halt;
		}

		$this->fail('disconnect_form() always ends the request');
	}

	public function test_the_invitation_form_is_refused_and_none_of_its_reviews_are_deleted()
	{
		$manager = $this->manager();

		$halt = $this->disconnect($manager, FormCollection::form_info());

		$this->assertSame(0, $manager->removed, 'remove_form() deletes the collection\'s reviews');
		$this->assertSame('wp_send_json_error', $halt->getMessage());
		$this->assertStringContainsString('Review Invitations → Settings', (string) ( $halt->payload['message'] ?? '' ));
	}

	public function test_any_other_form_is_still_disconnected()
	{
		$manager = $this->manager();
		$this->expectOutputRegex('/"currentCollection"/'); // The collection's new state, as before.

		$halt = $this->disconnect($manager, array( 'id' => 7, 'plugin' => 'wpforms', 'name' => 'Contact' ));

		$this->assertSame(1, $manager->removed);
		$this->assertSame('wp_die', $halt->getMessage());
	}
}
