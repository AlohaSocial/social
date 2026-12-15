<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Integration\Federation;

use OCA\Social\Db\StreamActionsRequest;
use OCA\Social\Model\StreamAction;
use OCA\Social\Service\CacheActorService;
use OCA\Social\Service\LikeService;
use OCP\Server;

require_once __DIR__ . '/InboxTestCase.php';

/**
 * A like GoToSocial's author approves by hand, through the real database: the
 * like is stored here and asked for with a `LikeRequest`, and the `Accept`
 * GoToSocial sends once the author authorizes it (shaped after
 * `InteractionReqToASAccept()`, the request embedded as `object`) ends the
 * wait, the like still given. The live suite's
 * GoToSocialDeliveryTest::testAFavouriteGoToSocialsAuthorApprovesIsAskedForAndCountedOnceApproved
 * failed here: the action select left out `values`, so the waiting like was
 * never found.
 */
class GoToSocialLikeApprovalTest extends InboxTestCase {
	private const ERIN = 'https://gts.example/users/erin';
	private const POST = self::ERIN . '/statuses/01M9TW1PFRGFCSX6EK2KQ7Z0GY';

	protected function hosts(): array {
		return ['gts.example'];
	}

	public function testAnAcceptOfOurLikeRequestEndsTheWait(): void {
		$this->remoteActor(self::ERIN, 'erin');
		$this->assertTrue($this->deliver((string)json_encode([
			'@context' => ['https://gotosocial.org/ns', 'https://www.w3.org/ns/activitystreams'],
			'id' => self::POST . '/activity',
			'type' => 'Create',
			'actor' => self::ERIN,
			'to' => ['https://www.w3.org/ns/activitystreams#Public'],
			'object' => [
				'id' => self::POST,
				'type' => 'Note',
				'attributedTo' => self::ERIN,
				'to' => ['https://www.w3.org/ns/activitystreams#Public'],
				'cc' => [self::ERIN . '/followers'],
				'content' => '<p>ask first</p>',
				'published' => gmdate('Y-m-d\TH:i:s\Z'),
				'interactionPolicy' => [
					'canLike' => ['automaticApproval' => [self::ERIN], 'manualApproval' => ['https://www.w3.org/ns/activitystreams#Public']],
					'canReply' => ['automaticApproval' => ['https://www.w3.org/ns/activitystreams#Public']],
					'canAnnounce' => ['automaticApproval' => ['https://www.w3.org/ns/activitystreams#Public']],
				],
			],
		])));
		$post = $this->stored(self::POST);
		$this->assertNotNull($post);

		$actor = Server::get(CacheActorService::class)->getFromLocalAccount(self::LOCAL);
		$like = Server::get(LikeService::class)->create($actor, self::POST);
		$actions = Server::get(StreamActionsRequest::class);
		$this->assertSame('pending', $actions->getAction($actor->getId(), self::POST)->getValues()[StreamAction::LIKE_REQUEST] ?? null, 'the favourite is not asked for');

		$request = $actor->getId() . '#likerequest/' . substr(hash('sha256', $like->getId()), 0, 24);
		$this->deliver((string)json_encode([
			'@context' => ['https://gotosocial.org/ns', 'https://www.w3.org/ns/activitystreams'],
			'actor' => self::ERIN,
			'id' => self::ERIN . '/accepts/01J0GTS0000000000000000060',
			'object' => [
				'actor' => $actor->getId(),
				'id' => $request,
				'instrument' => $like->getId(),
				'object' => self::POST,
				'type' => 'LikeRequest',
			],
			'result' => self::ERIN . '/authorizations/01J0GTS0000000000000000061',
			'to' => $actor->getId(),
			'type' => 'Accept',
		], JSON_UNESCAPED_SLASHES));

		$after = $actions->getAction($actor->getId(), self::POST);
		$this->assertSame('', $after->getValues()[StreamAction::LIKE_REQUEST] ?? null, 'the favourite still waits after the author approved it');
		$this->assertTrue($after->getValueBool(StreamAction::LIKED), 'the approved favourite is not given here');
	}
}
