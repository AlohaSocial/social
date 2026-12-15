<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Model\ActivityPub;

use OCA\Social\Model\ActivityPub\ACore;
use OCA\Social\Model\ActivityPub\Object\Note;
use OCA\Social\Model\ActivityPub\Stream;
use PHPUnit\Framework\TestCase;

/**
 * The `interactionPolicy` our posts publish. GoToSocial reads a clause a
 * server leaves out as one that server does not enforce, and holds its own
 * users to every clause that is stated
 * (docs/federation/interaction_controls.md, "Indicating that verification is
 * required"), so each clause says what this instance's inbox applies.
 */
class StreamInteractionPolicyTest extends TestCase {
	private const ALICE = 'https://cloud.example.org/apps/social/@alice';

	private function post(string $visibility): Note {
		$note = new Note();
		$note->setId(self::ALICE . '/1');
		$note->setLocal(true);
		$note->setVisibility($visibility);
		$note->setAttributedTo(self::ALICE);
		if ($visibility === Stream::TYPE_PUBLIC) {
			$note->setTo(ACore::CONTEXT_PUBLIC);
		} elseif ($visibility === Stream::TYPE_UNLISTED) {
			$note->addCc(ACore::CONTEXT_PUBLIC);
		}

		return $note;
	}

	public function testAPublicPostMayBeLikedRepliedToAndBoostedByAnybody(): void {
		$policy = $this->post(Stream::TYPE_PUBLIC)->exportAsActivityPub()['interactionPolicy'];

		$anybody = ['automaticApproval' => [ACore::CONTEXT_PUBLIC, self::ALICE]];
		$this->assertSame($anybody, $policy['canLike']);
		$this->assertSame($anybody, $policy['canReply']);
		$this->assertSame($anybody, $policy['canAnnounce']);
		$this->assertArrayHasKey('canQuote', $policy);
	}

	public function testAnUnlistedPostMayBeBoostedByAnybody(): void {
		$policy = $this->post(Stream::TYPE_UNLISTED)->exportAsActivityPub()['interactionPolicy'];

		$this->assertSame(['automaticApproval' => [ACore::CONTEXT_PUBLIC, self::ALICE]], $policy['canAnnounce']);
	}

	/** AnnounceInterface drops a boost of a post that is not public, so only its author may boost it. */
	public function testAFollowersOnlyPostIsBoostedByItsAuthorAlone(): void {
		$policy = $this->post(Stream::TYPE_FOLLOWERS)->exportAsActivityPub()['interactionPolicy'];

		$this->assertSame(['automaticApproval' => [self::ALICE]], $policy['canAnnounce']);
		// whoever can see it may like it: the post's audience limits that, not the policy
		$this->assertSame(['automaticApproval' => [ACore::CONTEXT_PUBLIC, self::ALICE]], $policy['canLike']);
	}

	/** Every request is answered on arrival, so nothing waits for its author. */
	public function testNothingIsLeftToManualApproval(): void {
		foreach ($this->post(Stream::TYPE_PUBLIC)->exportAsActivityPub()['interactionPolicy'] as $clause) {
			$this->assertArrayNotHasKey('manualApproval', $clause);
		}
	}
}
