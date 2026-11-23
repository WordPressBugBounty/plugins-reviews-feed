<?php

namespace SmashBalloon\Reviews\Tests\Unit\Invitations;

require_once __DIR__ . '/InvitationsDbTestCase.php';

use SmashBalloon\Reviews\Pro\Integrations\Invitations\Admin\InvitationsBuilder;
use SmashBalloon\Reviews\Pro\Integrations\Invitations\InvitationsRepository;

/**
 * Every reason the sweep or retention writes on a row has its own words in Activity: a reason without
 * one shows its machine value, and two reasons sharing words tell the admin the wrong story.
 */
class InvitationReasonWordsTest extends InvitationsDbTestCase
{
	public function test_retention_and_overdue_each_have_their_own_label_and_sentence()
	{
		$labels    = InvitationsBuilder::reason_labels();
		$sentences = InvitationsBuilder::reason_sentences();

		foreach (array( InvitationsRepository::REASON_OVERDUE, InvitationsRepository::REASON_RETENTION ) as $reason) {
			$this->assertNotSame('', $labels[ $reason ] ?? '', $reason . ' label');
			$this->assertNotSame('', $sentences[ $reason ] ?? '', $reason . ' sentence');
		}

		$this->assertNotSame($labels[ InvitationsRepository::REASON_OVERDUE ], $labels[ InvitationsRepository::REASON_RETENTION ]);
		$this->assertStringNotContainsString('invitations were off', $sentences[ InvitationsRepository::REASON_RETENTION ], 'retention also settles rows on a site that is on');
	}

	public function test_retention_writes_its_own_reason_not_overdue()
	{
		\SmashBalloon\Reviews\Common\Invitations\InvitationsData::settle_stale(180);

		$sql = (string) ( $this->db()->queries[0] ?? '' );
		$this->assertStringContainsString('"suppressed","retention"', $sql);
	}
}
