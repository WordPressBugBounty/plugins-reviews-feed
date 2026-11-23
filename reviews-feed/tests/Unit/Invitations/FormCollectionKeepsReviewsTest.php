<?php

namespace SmashBalloon\Reviews\Tests\Unit\Invitations;

use PHPUnit\Framework\TestCase;
use SmashBalloon\Reviews\Pro\Integrations\Forms\FormsManager;
use SmashBalloon\Reviews\Pro\Integrations\Invitations\Form\FormCollection;

/**
 * Switching "Save reviews to" must not delete the reviews already in the old collection.
 *
 * FormsManager::remove_form() → ConnectedFormsManager::remove_form() deletes every review the
 * form wrote into that collection (SubmissionsManager::delete_post_from_collection), so
 * FormCollection::detach() edits the two connection records itself.
 */
class FormCollectionKeepsReviewsTest extends TestCase
{
	protected function tearDown(): void
	{
		$GLOBALS['wp_options_mock'] = array();
		parent::tearDown();
	}

	/**
	 * Stand-in for the plugin's FormsManager: answers the collection's record and records
	 * the write, and fails the test if the destructive path is ever taken.
	 *
	 * @param array<string, mixed> $collection_data
	 *
	 * @return FormsManager
	 */
	private function manager(array $collection_data)
	{
		return new class ($collection_data) extends FormsManager {
			/** @var array<string, mixed> */
			private $data;

			/** @var array<int, array{0: string, 1: array<string, mixed>}> */
			public $writes = array();

			/**
			 * @param array<string, mixed> $data
			 */
			public function __construct(array $data)
			{
				parent::__construct();
				$this->data = $data;
			}

			public function get_form_data($account_id, $form_info)
			{
				return $this->data;
			}

			public function update_collection($account_id, $data)
			{
				$this->writes[] = array( (string) $account_id, $data );
			}

			public function remove_form($account_id, $form_info)
			{
				throw new \LogicException('remove_form() deletes the collection\'s reviews');
			}
		};
	}

	public function test_detaching_a_collection_unlinks_the_form_and_deletes_no_reviews()
	{
		$info = FormCollection::form_info();

		$GLOBALS['wp_options_mock']['sb_connected_forms'] = array(
			0 => array_merge($info, array( 'collections' => array( '511', '413' ) )),
		);
		$manager = $this->manager(array(
			'form_key'        => 0,
			'connected_forms' => array( $info ),
		));

		$detach = new \ReflectionMethod(FormCollection::class, 'detach');
		$detach->setAccessible(true);
		$detach->invoke(null, $manager, '413');

		$this->assertSame(
			array( '511' ),
			$GLOBALS['wp_options_mock']['sb_connected_forms'][0]['collections'],
			'the form stays connected to the other collection only'
		);
		$this->assertCount(1, $manager->writes, 'the old collection record is rewritten once');
		$this->assertSame('413', $manager->writes[0][0]);
		$this->assertSame(array(), $manager->writes[0][1]['connected_forms'], 'without the form in it');
	}

	public function test_detaching_a_collection_the_form_never_had_changes_nothing()
	{
		$info = FormCollection::form_info();

		$GLOBALS['wp_options_mock']['sb_connected_forms'] = array(
			0 => array_merge($info, array( 'collections' => array( '511' ) )),
		);
		$manager = $this->manager(array( 'form_key' => null, 'connected_forms' => array() ));

		$detach = new \ReflectionMethod(FormCollection::class, 'detach');
		$detach->setAccessible(true);
		$detach->invoke(null, $manager, '999');

		$this->assertSame(array( '511' ), $GLOBALS['wp_options_mock']['sb_connected_forms'][0]['collections']);
		$this->assertSame(array(), $manager->writes);
	}
}
