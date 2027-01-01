<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Controller;

use InvalidArgumentException;
use OCA\Social\Atproto\Reader\BlueskyDiscovery;
use OCA\Social\Atproto\Reader\BlueskyFeeds;
use OCA\Social\Atproto\Reader\StarterPacks;
use OCA\Social\Atproto\Service\AtprotoConfig;
use OCA\Social\Controller\AtprotoFeedsController;
use OCA\Social\Exceptions\ActorDoesNotExistException;
use OCA\Social\Exceptions\AtprotoException;
use OCA\Social\Model\ActivityPub\Actor\Person;
use OCA\Social\Model\ActivityPub\Object\Note;
use OCA\Social\Service\AccountService;
use OCA\Social\Service\PostDecorationService;
use OCP\AppFramework\Http;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/** The routes of Bluesky's feeds and lists: who may call them, and what they answer. */
#[AllowMockObjectsWithoutExpectations]
class AtprotoFeedsControllerTest extends TestCase {
	private BlueskyFeeds&MockObject $feeds;
	private PostDecorationService&MockObject $cards;
	private StarterPacks&MockObject $packs;
	private BlueskyDiscovery&MockObject $discovery;
	private bool $enabled = true;
	private bool $signedIn = true;

	private ?AccountService $accounts = null;

	private function controller(): AtprotoFeedsController {
		$session = $this->createStub(IUserSession::class);
		$user = $this->createStub(IUser::class);
		$user->method('getUID')->willReturn('alice');
		$session->method('getUser')->willReturnCallback(fn (): ?IUser => $this->signedIn ? $user : null);
		$config = $this->createStub(AtprotoConfig::class);
		$config->method('isEnabled')->willReturnCallback(fn (): bool => $this->enabled);
		$accounts = $this->createStub(AccountService::class);
		$accounts->method('getActorFromUserId')->willReturn((new Person())->setUserId('alice')->setId('https://cloud.example/users/alice'));
		$accounts = $this->accounts ?? $accounts;

		return new AtprotoFeedsController(
			$this->createStub(IRequest::class), $session, $config, $accounts, $this->feeds, $this->packs, $this->discovery, $this->cards, new NullLogger(),
		);
	}

	/** Bluesky's feeds for somebody who has not set up their account here: where to do it, not a failure of Bluesky's. */
	public function testAViewerWithoutAnAccountIsToldWhereToSetItUp(): void {
		$this->accounts = $this->createStub(AccountService::class);
		$this->accounts->method('getActorFromUserId')->willThrowException(new ActorDoesNotExistException('Actor not found for user: alice'));
		$this->feeds->expects($this->never())->method('saved');

		$response = $this->controller()->saved();

		$this->assertSame(Http::STATUS_FORBIDDEN, $response->getStatus());
		$this->assertSame('account-not-set-up', $response->getData()['code']);
	}

	protected function setUp(): void {
		$this->feeds = $this->createMock(BlueskyFeeds::class);
		$this->cards = $this->createMock(PostDecorationService::class);
		$this->packs = $this->createMock(StarterPacks::class);
		$this->discovery = $this->createMock(BlueskyDiscovery::class);
	}

	public function testTrendsAndSuggestionsAreBlueskysAnswer(): void {
		$this->discovery->method('trends')->willReturn([['topic' => 'cats', 'label' => 'Cats', 'feed' => '', 'search' => 'cats']]);
		$this->discovery->expects($this->once())->method('suggestions')->with($this->anything(), 8, 'next')->willReturn(['accounts' => [['acct' => 'bob.test']], 'cursor' => 'further']);

		$this->assertSame(['trends' => [['topic' => 'cats', 'label' => 'Cats', 'feed' => '', 'search' => 'cats']]], $this->controller()->trends()->getData());
		$this->assertSame(['accounts' => [['acct' => 'bob.test']], 'cursor' => 'further'], $this->controller()->suggestions(8, 'next')->getData());
	}

	public function testSuggestionsFailureReturnsAnErrorInsteadOfAnEmptyList(): void {
		$this->discovery->method('suggestions')->willThrowException(new AtprotoException('upstream down'));
		$response = $this->controller()->suggestions(8, 'next');
		$this->assertSame(Http::STATUS_BAD_GATEWAY, $response->getStatus());
		$this->assertSame(['error' => 'Bluesky did not answer'], $response->getData());
	}

	public function testAStarterPackIsReadAndItsMembersFollowedOnlyAsStrings(): void {
		$this->packs->method('read')->with($this->anything(), 'https://bsky.app/starter-pack/bob.test/3ks')->willReturn(['name' => 'Start here']);
		$this->packs->expects($this->once())->method('follow')->with($this->anything(), 'https://bsky.app/starter-pack/bob.test/3ks', ['did:plc:a'], true)->willReturn(['followed' => ['did:plc:a'], 'failed' => []]);

		$this->assertSame(['pack' => ['name' => 'Start here']], $this->controller()->starterPack('https://bsky.app/starter-pack/bob.test/3ks')->getData());
		$this->assertSame(['followed' => ['did:plc:a'], 'failed' => []], $this->controller()->followStarterPack('https://bsky.app/starter-pack/bob.test/3ks', ['did:plc:a', ['nested']], true)->getData());
	}

	public function testNothingIsAnsweredWhileBlueskyIsOffOrNoOneIsSignedIn(): void {
		$this->feeds->expects($this->never())->method('saved');
		$this->discovery->expects($this->never())->method('suggestions');
		$this->enabled = false;
		$this->assertSame(Http::STATUS_NOT_FOUND, $this->controller()->saved()->getStatus());
		$disabled = $this->controller()->suggestions(8, 'next');
		$this->assertSame(Http::STATUS_NOT_FOUND, $disabled->getStatus());
		$this->assertSame(['error' => 'Bluesky is not enabled on this server'], $disabled->getData());
		$this->enabled = true;
		$this->signedIn = false;
		$this->assertSame(Http::STATUS_NOT_FOUND, $this->controller()->saved()->getStatus());
		$this->assertSame(Http::STATUS_NOT_FOUND, $this->controller()->suggestions(8, 'next')->getStatus());
	}

	public function testTheSavedOnesAndTheOneAdded(): void {
		$cats = ['uri' => 'at://did:plc:bob/app.bsky.feed.generator/cats', 'type' => 'feed', 'name' => 'Cats', 'description' => '', 'avatar' => '', 'creator' => 'bob.test', 'pinned' => true];
		$this->feeds->method('saved')->willReturn([$cats]);
		$this->feeds->method('add')->with($this->anything(), 'https://bsky.app/profile/bob.test/feed/cats')->willReturn($cats);

		$this->assertSame(['feeds' => [$cats]], $this->controller()->saved()->getData());
		$this->assertSame(['feed' => $cats], $this->controller()->add('https://bsky.app/profile/bob.test/feed/cats')->getData());
	}

	public function testWhatThePersonGotWrongIsTheirsAndWhatBlueskyDidNotAnswerIsNot(): void {
		$this->feeds->method('add')->willThrowException(new InvalidArgumentException('That is not the address of a Bluesky feed or list'));
		$this->feeds->method('page')->willThrowException(new AtprotoException('upstream down'));

		$wrong = $this->controller()->add('cats');
		$this->assertSame(Http::STATUS_UNPROCESSABLE_ENTITY, $wrong->getStatus());
		$this->assertSame(['error' => 'That is not the address of a Bluesky feed or list'], $wrong->getData());
		$down = $this->controller()->timeline('at://did:plc:bob/app.bsky.feed.generator/cats');
		$this->assertSame(Http::STATUS_BAD_GATEWAY, $down->getStatus());
		$this->assertSame(['error' => 'Bluesky did not answer'], $down->getData(), 'nothing of the upstream error');
	}

	public function testAPageIsTheFeedsPostsWithTheirCards(): void {
		$post = new Note();
		$this->feeds->expects($this->once())->method('page')->with($this->anything(), 'at://did:plc:bob/app.bsky.graph.list/3kl', '77', 10)->willReturn([$post]);
		$this->cards->expects($this->once())->method('decorate')->with([$post], 'https://cloud.example/users/alice');

		$this->assertSame([$post], $this->controller()->timeline('at://did:plc:bob/app.bsky.graph.list/3kl', 10, '77')->getData());
	}

	public function testAnIncompleteFeedPageAsksTheTimelineToContinueFilling(): void {
		$this->feeds->method('page')->willReturn([]);
		$this->feeds->method('hasFeedPagePending')->willReturn(true);
		$request = $this->createStub(IRequest::class);
		$request->method('getId')->willReturn('test-request');
		\OC::$server->register(IRequest::class, $request);
		\OC::$server->register(IUserSession::class, $this->createStub(IUserSession::class));

		$response = $this->controller()->timeline('at://did:plc:bob/app.bsky.feed.generator/cats');

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame('1', $response->getHeaders()['X-Social-Filling']);
	}

	public function testRemovingAnswersNothing(): void {
		$this->feeds->expects($this->once())->method('remove')->with($this->anything(), 'at://did:plc:bob/app.bsky.feed.generator/cats');

		$this->assertSame([], $this->controller()->remove('at://did:plc:bob/app.bsky.feed.generator/cats')->getData());
	}
}
