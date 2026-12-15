<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Model\ActivityPub;

use OCA\Social\AP;
use OCA\Social\Db\FollowsRequest;
use OCA\Social\Db\StreamRequest;
use OCA\Social\Exceptions\FollowNotFoundException;
use OCA\Social\Model\ActivityPub\ACore;
use OCA\Social\Model\ActivityPub\Actor\Person;
use OCA\Social\Model\ActivityPub\Object\Follow;
use OCA\Social\Model\ActivityPub\Object\Note;
use OCA\Social\Model\ActivityPub\Stream;
use OCA\Social\Model\StreamAction;
use OCA\Social\Tests\Model\TActivityPubMocks;
use OCP\IURLGenerator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * What GoToSocial's `manualApproval` asks of a reader here: an interaction
 * the author approves on request. The policies are shaped as GoToSocial's
 * docs/federation/interaction_controls.md writes them ("When to Send an
 * Interaction Request"), and as its versions before 0.21 wrote them, with
 * `always` and `approvalRequired` (0.20 wrote both names; the polite
 * requests came with 0.21).
 */
class StreamInteractionApprovalTest extends TestCase {
	use TActivityPubMocks;

	private const ERIN = 'https://gts.example/users/erin';
	private const CAROL = 'https://cloud.example/users/carol';
	private const DAVE = 'https://cloud.example/users/dave';

	protected function setUp(): void {
		$this->installActivityPub();
		\OC::$server->register(IURLGenerator::class, $this->createStub(IURLGenerator::class));
	}

	protected function tearDown(): void {
		AP::set(null);
		\OC::$server->reset();
	}

	/** @param array<string, mixed> $policy */
	private function erinsPost(array $policy): Stream {
		$stream = new Stream();
		$stream->import([
			'id' => self::ERIN . '/statuses/01KFGBJN586W5EZFHE16R7FMJ1',
			'type' => 'Note',
			'attributedTo' => self::ERIN,
			'to' => [ACore::CONTEXT_PUBLIC],
			'interactionPolicy' => $policy,
		]);

		return $stream;
	}

	/** GoToSocial's own example: manual approval is required for all replies. */
	public function testManualApprovalIsAskingTheAuthorNotARefusal(): void {
		$post = $this->erinsPost([
			'canReply' => [
				'automaticApproval' => [self::ERIN],
				'manualApproval' => [ACore::CONTEXT_PUBLIC],
			],
		]);

		$this->assertFalse($post->allowsInteraction(Stream::INTERACTION_REPLY, self::CAROL));
		$this->assertTrue($post->interactionNeedsApproval(Stream::INTERACTION_REPLY, self::CAROL));
		$this->assertFalse($post->interactionNeedsApproval(Stream::INTERACTION_REPLY, self::ERIN));
		$this->assertFalse($post->interactionNeedsApproval(Stream::INTERACTION_LIKE, self::CAROL));
		$this->assertSame(Stream::APPROVAL_POLITE, $post->approvalProtocol());
	}

	/** Named under `manualApproval`, an account is asked even where the public is let through. */
	public function testANamedAccountIsAskedWhereEverybodyElseIsNot(): void {
		$post = $this->erinsPost([
			'canLike' => [
				'automaticApproval' => [ACore::CONTEXT_PUBLIC],
				'manualApproval' => [self::CAROL],
			],
		]);

		$this->assertTrue($post->interactionNeedsApproval(Stream::INTERACTION_LIKE, self::CAROL));
		$this->assertFalse($post->interactionNeedsApproval(Stream::INTERACTION_LIKE, self::DAVE));
	}

	public function testTheAuthorsFollowersUnderManualApprovalAreAskedIfTheyFollow(): void {
		$author = new Person();
		$author->setId(self::ERIN);
		$author->setFollowers(self::ERIN . '/followers');
		$post = $this->erinsPost([
			'canAnnounce' => [
				'automaticApproval' => [self::ERIN],
				'manualApproval' => [self::ERIN . '/followers'],
			],
		]);
		$post->setActor($author);
		$follows = $this->createStub(FollowsRequest::class);
		$follows->method('getByPersons')->willReturnCallback(static function (string $follower): Follow {
			if ($follower !== self::CAROL) {
				throw new FollowNotFoundException();
			}

			return (new Follow())->setAccepted(true);
		});
		\OC::$server->register(FollowsRequest::class, $follows);

		$this->assertTrue($post->interactionNeedsApproval(Stream::INTERACTION_BOOST, self::CAROL));
		$this->assertFalse($post->interactionNeedsApproval(Stream::INTERACTION_BOOST, self::DAVE));
		$this->assertFalse($post->allowsInteraction(Stream::INTERACTION_BOOST, self::DAVE));
	}

	/** A post of ours is this instance's to decide about when the interaction arrives. */
	public function testALocalPostNeverAsks(): void {
		$post = $this->erinsPost(['canReply' => ['manualApproval' => [ACore::CONTEXT_PUBLIC]]]);
		$post->setLocal(true);

		$this->assertFalse($post->interactionNeedsApproval(Stream::INTERACTION_REPLY, self::CAROL));
	}

	/** @return iterable<string, array{array<string, mixed>, string}> */
	public static function versions(): iterable {
		yield 'GoToSocial 0.19' => [['approvalRequired' => [ACore::CONTEXT_PUBLIC], 'always' => [self::ERIN]], Stream::APPROVAL_LEGACY];
		yield 'GoToSocial 0.20' => [[
			'approvalRequired' => [ACore::CONTEXT_PUBLIC], 'always' => [self::ERIN],
			'manualApproval' => [ACore::CONTEXT_PUBLIC], 'automaticApproval' => [self::ERIN],
		], Stream::APPROVAL_LEGACY];
		yield 'GoToSocial 0.21' => [['manualApproval' => [ACore::CONTEXT_PUBLIC], 'automaticApproval' => [self::ERIN]], Stream::APPROVAL_POLITE];
	}

	/**
	 * A GoToSocial before 0.21 takes no `LikeRequest`: it is asked by being
	 * sent the interaction, and its old names are read all the same.
	 *
	 * @param array<string, mixed> $clause
	 */
	#[DataProvider('versions')]
	public function testAGoToSocialBefore021IsAskedTheOldWay(array $clause, string $protocol): void {
		$post = $this->erinsPost(['canLike' => $clause]);

		$this->assertSame($protocol, $post->approvalProtocol());
		$this->assertTrue($post->interactionNeedsApproval(Stream::INTERACTION_LIKE, self::CAROL));
		$this->assertFalse($post->interactionNeedsApproval(Stream::INTERACTION_LIKE, self::ERIN));
	}

	/** The reader the stream reads were scoped for. */
	private function readingAs(string $viewerId): void {
		$streams = $this->createStub(StreamRequest::class);
		$streams->method('getViewerId')->willReturn($viewerId);
		\OC::$server->register(StreamRequest::class, $streams);
	}

	/**
	 * A client is told the interaction is possible, and that doing it asks
	 * the author, rather than being told it is refused.
	 */
	public function testTheClientIsToldAnInteractionAsksTheAuthor(): void {
		$this->readingAs(self::CAROL);
		$post = $this->erinsPost(['canReply' => ['automaticApproval' => [self::ERIN], 'manualApproval' => [ACore::CONTEXT_PUBLIC]]]);
		$post->setExportFormat(Stream::FORMAT_LOCAL);

		$exported = $post->jsonSerialize();

		$this->assertSame(['reply' => true], $exported['interaction_policy']);
		$this->assertSame(['reply' => 'required'], $exported['interaction_requests']);
	}

	/** Where a like or boost waits for the author, or was refused, the reader's status says so. */
	public function testAPendingOrRefusedRequestRidesOnTheStatus(): void {
		$this->readingAs(self::CAROL);
		$post = $this->erinsPost(['canLike' => ['automaticApproval' => [ACore::CONTEXT_PUBLIC]]]);
		$action = new StreamAction(self::CAROL, $post->getId());
		$action->updateValue(StreamAction::LIKE_REQUEST, 'pending');
		$action->updateValue(StreamAction::BOOST_REQUEST, 'rejected');
		$post->setAction($action);
		$post->setExportFormat(Stream::FORMAT_LOCAL);

		$this->assertSame(['like' => 'pending', 'boost' => 'rejected'], $post->jsonSerialize()['interaction_requests']);
	}

	public function testMostPostsCarryNoRequestState(): void {
		$this->readingAs(self::CAROL);
		$post = $this->erinsPost(['canLike' => ['automaticApproval' => [ACore::CONTEXT_PUBLIC]]]);
		$post->setExportFormat(Stream::FORMAT_LOCAL);

		$this->assertNull($post->jsonSerialize()['interaction_requests']);
	}

	/**
	 * An approved reply proves it to every other server with the
	 * authorization in `replyAuthorization` ("Proving Interaction
	 * Authorization to Other Servers").
	 */
	public function testAnApprovedReplyCarriesItsAuthorizationOnTheWire(): void {
		$reply = new Note();
		$reply->setId('https://cloud.example/@carol/2');
		$reply->setLocal(true);
		$reply->setAttributedTo(self::CAROL);
		$reply->setApprovalRequest(Stream::APPROVAL_POLITE);
		$reply->setApprovalAuthorization(self::ERIN . '/authorizations/01KFGBRQBK8PPCQBE7K7Z22J5T');

		$wire = $reply->exportAsActivityPub();

		$this->assertSame(self::ERIN . '/authorizations/01KFGBRQBK8PPCQBE7K7Z22J5T', $wire['replyAuthorization']);
		$this->assertContains(['@id' => 'gts:replyAuthorization', '@type' => '@id'], $wire['@context'][1] ?? []);
	}
}
