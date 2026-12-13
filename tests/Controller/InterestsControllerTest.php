<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Controller;

use OCA\Social\Controller\InterestsController;
use OCA\Social\Exceptions\ItemNotFoundException;
use OCA\Social\Model\ActivityPub\Actor\Person;
use OCA\Social\Service\AccountService;
use OCA\Social\Service\ClientService;
use OCA\Social\Service\InterestService;
use OCA\Social\Service\RecommendationTimelineService;
use OCP\AppFramework\Http;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/** The routes of For you: who may call them, and what they answer. */
#[AllowMockObjectsWithoutExpectations]
class InterestsControllerTest extends TestCase {
	private InterestService|MockObject $interestService;
	private RecommendationTimelineService|MockObject $timelineService;
	private bool $signedIn = true;
	private bool $enabled = true;
	/** @var array{enabled: bool, learning: bool, paused: bool, instancePaused: bool, languages: string[], noticeAcknowledged: bool, active: bool} */
	private array $settings = ['enabled' => true, 'learning' => true, 'paused' => false, 'instancePaused' => false, 'languages' => [], 'noticeAcknowledged' => true, 'active' => true];
	private array $params = [];
	private string $uri = '/index.php/apps/social/api/v1/timelines/interests?limit=2';

	private function controller(): InterestsController {
		$request = $this->createStub(IRequest::class);
		$request->method('getHeader')->willReturn('');
		$request->method('passesCSRFCheck')->willReturn(true);
		$request->method('getParam')->willReturnCallback(fn (string $key, $default = null) => $this->params[$key] ?? $default);
		$request->method('getRequestUri')->willReturnCallback(fn (): string => $this->uri);
		// Response::getHeaders() asks the server for the request
		\OC::$server->register(IRequest::class, $request);

		$session = $this->createStub(IUserSession::class);
		$user = $this->createStub(IUser::class);
		$user->method('getUID')->willReturn('alice');
		$session->method('getUser')->willReturnCallback(fn () => $this->signedIn ? $user : null);

		$accounts = $this->createStub(AccountService::class);
		$accounts->method('getActorFromUserId')->willReturn(
			(new Person())->setId('https://cloud.example/users/alice')->setUserId('alice')
		);

		$this->interestService ??= $this->createMock(InterestService::class);
		$this->interestService->method('isEnabled')->willReturnCallback(fn (): bool => $this->enabled);
		$this->interestService->method('settingsFor')->willReturnCallback(fn (): array => $this->settings);
		$this->timelineService ??= $this->createMock(RecommendationTimelineService::class);

		return new InterestsController(
			$request, $session, new NullLogger(), $accounts, $this->createStub(ClientService::class),
			$this->interestService, $this->timelineService
		);
	}

	protected function setUp(): void {
		$this->interestService = $this->createMock(InterestService::class);
		$this->timelineService = $this->createMock(RecommendationTimelineService::class);
	}

	public function testTheStateIsTheReadersOwn(): void {
		$this->interestService->method('state')->willReturnCallback(
			fn (Person $actor): array => ['owner' => $actor->getUserId()]
		);

		$response = $this->controller()->index();

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame(['owner' => 'alice'], $response->getData());
	}

	public function testNobodySignedInIsA401(): void {
		$this->signedIn = false;

		$this->assertSame(Http::STATUS_UNAUTHORIZED, $this->controller()->index()->getStatus());
	}

	public function testSwitchedOffEveryRouteIsA404AndNothingIsLearned(): void {
		$this->enabled = false;
		$this->interestService->expects($this->never())->method('recordEvents');
		$controller = $this->controller();

		$this->assertSame(Http::STATUS_NOT_FOUND, $controller->index()->getStatus());
		$this->assertSame(Http::STATUS_NOT_FOUND, $controller->signals([['status_id' => '1', 'kind' => 'open']])->getStatus());
		$this->assertSame(Http::STATUS_NOT_FOUND, $controller->timeline()->getStatus());
		$this->assertSame(Http::STATUS_NOT_FOUND, $controller->less('1')->getStatus());
	}

	public function testSignalsAreHandedOnAndAnsweredWithNoContent(): void {
		$events = [['status_id' => '1', 'kind' => 'dwell', 'ms' => 4000]];
		$this->interestService->expects($this->once())->method('recordEvents')
			->with($this->isInstanceOf(Person::class), $events);

		$this->assertSame(Http::STATUS_NO_CONTENT, $this->controller()->signals($events)->getStatus());
	}

	public function testSignalsWhileNotLearningAreA403WithTheReason(): void {
		$this->interestService->expects($this->never())->method('recordEvents');
		$event = [['status_id' => '1', 'kind' => 'open']];

		foreach ([
			'learning_off' => ['learning' => false],
			'learning_paused' => ['paused' => true],
			'notice_pending' => ['noticeAcknowledged' => false],
		] as $reason => $override) {
			$this->settings = array_merge($this->settings, $override, ['active' => false]);
			$response = $this->controller()->signals($event);

			$this->assertSame(Http::STATUS_FORBIDDEN, $response->getStatus(), $reason);
			$this->assertSame($reason, $response->getData()['reason']);
			$this->settings = array_merge($this->settings, ['learning' => true, 'paused' => false, 'noticeAcknowledged' => true]);
		}
	}

	public function testSignalsThatAreNotAListAreNothing(): void {
		$this->interestService->expects($this->once())->method('recordEvents')
			->with($this->isInstanceOf(Person::class), []);

		$this->controller()->signals('garbage');
	}

	public function testOnlyTheSwitchesARequestNamesAreSaved(): void {
		$this->params = ['paused' => true, 'unrelated' => 'x'];
		$this->interestService->expects($this->once())->method('saveSettings')
			->with($this->isInstanceOf(Person::class), ['paused' => true])
			->willReturn([]);

		$this->controller()->settings();
	}

	public function testLessLikeThisOnAPostThatIsNotThereIsA404(): void {
		$this->interestService->method('lessLikeThis')->willThrowException(new ItemNotFoundException());

		$this->assertSame(Http::STATUS_NOT_FOUND, $this->controller()->less('404')->getStatus());
	}

	/** @param array<string, mixed> $override @return array<string, mixed> */
	private static function page(array $override = []): array {
		return array_replace([
			'items' => [], 'session_id' => 'snapshot', 'next_cursor' => null, 'mode' => 'RANKED',
			'algorithm_version' => 1, 'profile_version' => 0, 'cursor_expired' => false,
			'coverage' => ['state' => 'GOOD', 'known_eligible' => 2, 'returned' => 0, 'remote_refresh_queued' => false, 'counts_filling' => false],
		], $override);
	}

	public function testThePageIsTheRankedFeedAndLinksToTheNextByItsCursor(): void {
		$this->uri = '/index.php/apps/social/api/v1/timelines/interests?limit=2&cursor=first';
		$statuses = [['id' => '1'], ['id' => '2']];
		$this->timelineService->expects($this->once())->method('filteredPage')
			->with($this->callback(static fn (Person $viewer): bool => $viewer->getUserId() === 'alice'), 2, 'first', '')
			->willReturn(self::page(['items' => $statuses, 'next_cursor' => 'second']));

		$response = $this->controller()->timeline(2, 'first');

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame($statuses, $response->getData());
		$this->assertSame(
			'</index.php/apps/social/api/v1/timelines/interests?limit=2&cursor=second>; rel="next"',
			$response->getHeaders()['Link']
		);
		$this->assertArrayNotHasKey('X-Social-Filling', $response->getHeaders());
	}

	public function testTheLastPageHasNoLink(): void {
		$this->timelineService->method('filteredPage')->willReturn(self::page(['items' => [['id' => '5']]]));

		$this->assertArrayNotHasKey('Link', $this->controller()->timeline(20)->getHeaders());
	}

	/** A place in a hashtag ranking from before cannot be continued. */
	public function testAMaxIdWithoutACursorIsAnEmptyPage(): void {
		$this->timelineService->expects($this->never())->method('filteredPage');

		$response = $this->controller()->timeline(20, '', '1789000000000000001');

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame([], $response->getData());
		$this->assertArrayNotHasKey('Link', $response->getHeaders());
	}

	/**
	 * @return array<string, array{0: bool, 1: bool}>
	 */
	public static function filling(): array {
		return ['posts' => [true, false], 'counts' => [false, true]];
	}

	#[DataProvider('filling')]
	public function testFillingIsSaidWhilePostsOrCountsAreStillComing(bool $posts, bool $counts): void {
		$this->timelineService->method('filteredPage')->willReturn(self::page([
			'coverage' => ['state' => 'UNDERFILLED', 'known_eligible' => 0, 'returned' => 0, 'remote_refresh_queued' => $posts, 'counts_filling' => $counts],
		]));

		$this->assertSame('1', $this->controller()->timeline(20)->getHeaders()['X-Social-Filling'] ?? null);
	}

	/**
	 * `media` is photos or videos; Mastodon's `only_media` is the two together;
	 * anything else is the whole feed, as the other media parameters treat an
	 * unknown kind.
	 *
	 * @return array<string, array{0: string, 1: bool, 2: string}>
	 */
	public static function mediaParams(): array {
		return [
			'the whole feed' => ['', false, ''],
			'photos' => ['photos', false, 'photos'],
			'videos' => ['videos', false, 'videos'],
			'only_media' => ['', true, 'media'],
			'a kind named beats only_media' => ['videos', true, 'videos'],
			'unknown' => ['podcasts', false, ''],
			'unknown with only_media' => ['image', true, 'media'],
			'the internal name' => ['media', false, ''],
		];
	}

	/** `only_short` is the ranking of short videos, whatever else was sent. */
	public function testOnlyShortIsTheRankingOfShorts(): void {
		$this->timelineService->expects($this->once())->method('filteredPage')
			->with($this->isInstanceOf(Person::class), 20, '', 'shorts')
			->willReturn(self::page());

		$this->assertSame(Http::STATUS_OK, $this->controller()->timeline(20, '', '', 'videos', true, true)->getStatus());
	}

	/** The name the ranking is kept under is not a `media` a client may send. */
	public function testShortsIsNotAMediaParameter(): void {
		$this->timelineService->expects($this->once())->method('filteredPage')
			->with($this->isInstanceOf(Person::class), 20, '', '')
			->willReturn(self::page());

		$this->controller()->timeline(20, '', '', 'shorts');
	}

	#[DataProvider('mediaParams')]
	public function testTheFeedIsNarrowedOnlyToTheKindsItOffers(string $media, bool $onlyMedia, string $expected): void {
		$this->timelineService->expects($this->once())->method('filteredPage')
			->with($this->isInstanceOf(Person::class), 20, '', $expected)
			->willReturn(self::page());

		$this->assertSame(Http::STATUS_OK, $this->controller()->timeline(20, '', '', $media, $onlyMedia)->getStatus());
	}

	public function testTheNextPageKeepsTheKind(): void {
		$this->uri = '/index.php/apps/social/api/v1/timelines/interests?limit=1&media=photos';
		$this->timelineService->method('filteredPage')->willReturn(self::page(['items' => [['id' => '1']], 'next_cursor' => 'next']));

		$this->assertSame(
			'</index.php/apps/social/api/v1/timelines/interests?limit=1&media=photos&cursor=next>; rel="next"',
			$this->controller()->timeline(1, '', '', 'photos')->getHeaders()['Link']
		);
	}
}
