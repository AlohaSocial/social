<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Notification;

use OCA\Social\Db\CacheActorsRequest;
use OCA\Social\Db\FollowsRequest;
use OCA\Social\Model\ActivityPub\Actor\Person;
use OCA\Social\Model\ActivityPub\Object\Follow;
use OCA\Social\Model\Details;
use OCA\Social\Notification\FollowerDetails;
use OCA\Social\Notification\Notifier;
use OCA\Social\Service\NotificationService;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\L10N\IFactory;
use OCP\Notification\IAction;
use OCP\Notification\INotification;
use OCP\Notification\NotificationPreloadReason;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/** What the notification about a new follower says about them, and the one that counts a wave. */
#[AllowMockObjectsWithoutExpectations]
class NewFollowerTest extends TestCase {
	private const ALICE = 'https://cloud.example/users/alice';
	private const BOB = 'https://remote.example/users/bob';
	private const CAROL = 'https://remote.example/users/carol';

	/** @var array<string, Person> */
	private array $persons = [];
	/** @var array<string, Follow> whom Alice follows */
	private array $following = [];
	private int $queries = 0;
	private bool $broken = false;
	private int $arrived = 0;
	/** @var array<int, array{int, int}> */
	private array $counted = [];
	private Notifier $notifier;

	/** @var array<string, string> */
	private array $rendered = [];
	/** @var array<int, array<string, mixed>> the buttons the bell shows, which are the parsed ones only */
	private array $actions = [];
	/** @var array<int, array<string, mixed>> every button made, by object id */
	private array $made = [];

	protected function setUp(): void {
		$this->persons = [self::BOB => $this->person(self::BOB, 'bob@remote.example', 42)];

		$actors = $this->createStub(CacheActorsRequest::class);
		$actors->method('getFromIds')->willReturnCallback(function (array $ids): array {
			$this->queries++;
			if ($this->broken) {
				throw new \RuntimeException('no database');
			}

			return array_intersect_key($this->persons, array_flip($ids));
		});
		$follows = $this->createStub(FollowsRequest::class);
		$follows->method('getBetweenMany')->willReturnCallback(fn (string $me, array $ids): array => [
			'following' => ($me === self::ALICE) ? array_intersect_key($this->following, array_flip($ids)) : [],
			'followedBy' => [],
		]);
		$follows->method('countFollowersBetween')->willReturnCallback(function (string $me, int $since, int $until): int {
			if ($this->broken) {
				throw new \RuntimeException('no database');
			}
			$this->counted[] = [$since, $until];

			return $this->arrived;
		});

		$l10n = $this->createStub(IL10N::class);
		$l10n->method('t')->willReturnCallback(
			static fn (string $text, $params = []): string => ((array)$params === []) ? $text : vsprintf($text, (array)$params)
		);
		$l10n->method('n')->willReturnCallback(
			static fn (string $one, string $many, int $count): string => str_replace('%n', (string)$count, ($count === 1) ? $one : $many)
		);
		$factory = $this->createStub(IFactory::class);
		$factory->method('get')->willReturn($l10n);
		$url = $this->createStub(IURLGenerator::class);
		$url->method('getAbsoluteURL')->willReturnCallback(static fn (string $path): string => 'https://cloud.example' . $path);
		$url->method('linkToRouteAbsolute')->willReturnCallback(
			static fn (string $route, array $params = []): string => 'https://cloud.example/' . $route . '/' . implode('/', $params)
		);

		$this->notifier = new Notifier($l10n, $factory, $url, new FollowerDetails($actors, $follows, new NullLogger()));
	}

	private function person(string $id, string $account, int $nid): Person {
		$person = new Person();
		$person->setId($id);
		$person->setAccount($account);
		$person->setNid($nid);

		return $person;
	}

	private function follow(bool $accepted): Follow {
		$follow = new Follow();
		$follow->setAccepted($accepted);

		return $follow;
	}

	private function notification(string $subject, array $params): INotification {
		$notification = $this->createMock(INotification::class);
		$notification->method('getApp')->willReturn('social');
		$notification->method('getSubject')->willReturn($subject);
		$notification->method('getSubjectParameters')->willReturn($params);
		foreach (['setParsedSubject' => 'subject', 'setParsedMessage' => 'message', 'setLink' => 'link'] as $method => $field) {
			$notification->method($method)->willReturnCallback(function (string $value) use ($notification, $field): INotification {
				$this->rendered[$field] = $value;

				return $notification;
			});
		}
		$notification->method('createAction')->willReturnCallback(function (): IAction {
			$action = $this->createMock(IAction::class);
			$index = spl_object_id($action);
			$this->made[$index] = ['object' => $action];
			$action->method('setLabel')->willReturnSelf();
			$action->method('setPrimary')->willReturnSelf();
			$action->method('setParsedLabel')->willReturnCallback(function (string $label) use ($index, $action): IAction {
				$this->made[$index]['label'] = $label;

				return $action;
			});
			$action->method('setLink')->willReturnCallback(function (string $link, string $method) use ($index, $action): IAction {
				$this->made[$index] += ['link' => $link, 'method' => $method];

				return $action;
			});

			return $action;
		});
		$notification->method('addParsedAction')->willReturnCallback(function (IAction $action) use ($notification): INotification {
			$this->actions[] = array_diff_key($this->made[spl_object_id($action)], ['object' => true]);

			return $notification;
		});

		return $notification;
	}

	private function bobFollows(string $subject = 'follow'): INotification {
		return $this->notification($subject, [
			'account' => 'Bob', 'link' => 'https://cloud.example/@bob', 'actor' => self::BOB, 'recipient' => self::ALICE, 'nid' => 42,
		]);
	}

	public function testItSaysWhoTheFollowerIsAndOffersToFollowBack(): void {
		$this->persons[self::BOB]->setDescription('<p>Developer from Hamburg.</p><p>Cats &amp; <b>trains</b></p>');
		$this->persons[self::BOB]->setDetailArray(Details::COUNT, ['followers' => 1240, 'post' => 1]);

		$this->notifier->prepare($this->bobFollows(), 'en');

		$this->assertSame('Bob is now following you', $this->rendered['subject']);
		$this->assertSame('@bob@remote.example · 1240 followers · 1 post — Developer from Hamburg. Cats & trains', $this->rendered['message']);
		$this->assertSame([['label' => 'Follow back', 'link' => 'https://cloud.example/social.AccountApi.accountFollow/42', 'method' => 'POST']], $this->actions);
	}

	public function testWhatIsNotKnownIsLeftOut(): void {
		$this->notifier->prepare($this->bobFollows(), 'en');

		$this->assertSame('@bob@remote.example', $this->rendered['message']);
	}

	public function testALongBioIsCut(): void {
		$this->persons[self::BOB]->setDescription(str_repeat('word ', 200));

		$this->notifier->prepare($this->bobFollows(), 'en');

		$this->assertLessThanOrEqual(150, mb_strlen($this->rendered['message']));
		$this->assertStringEndsWith('…', $this->rendered['message']);
	}

	public function testSomebodyFollowedAlreadyIsNotOfferedAgain(): void {
		$this->following[self::BOB] = $this->follow(true);
		$this->notifier->prepare($this->bobFollows(), 'en');
		$this->assertSame('@bob@remote.example · You follow each other', $this->rendered['message']);

		$this->following[self::BOB] = $this->follow(false);
		$this->notifier->prepare($this->bobFollows(), 'en');
		$this->assertSame('@bob@remote.example · You asked to follow this account', $this->rendered['message']);

		$this->assertSame([], $this->actions);
	}

	public function testAFollowRequestSaysWhoAsksAndKeepsItsOwnButtons(): void {
		$this->following[self::BOB] = $this->follow(true);

		$this->notifier->prepare($this->bobFollows('follow_request'), 'en');

		$this->assertSame('@bob@remote.example · You follow this account', $this->rendered['message']);
		$this->assertSame(['Accept', 'Decline'], array_column($this->actions, 'label'));
	}

	public function testAFollowerThisServerHoldsNothingAboutIsNamedAsBefore(): void {
		$this->persons = [];
		$this->notifier->prepare($this->bobFollows(), 'en');
		// one from before the follower's id was kept with it
		$this->notifier->prepare($this->notification('follow', ['account' => 'Bob']), 'en');

		$this->assertSame('Bob is now following you', $this->rendered['subject']);
		$this->assertArrayNotHasKey('message', $this->rendered);
		$this->assertSame([], $this->actions);
	}

	public function testADatabaseThatFailsDoesNotTakeTheNotificationsDown(): void {
		$this->broken = true;

		$this->notifier->prepare($this->bobFollows(), 'en');
		$this->assertSame('Bob is now following you', $this->rendered['subject']);

		$this->notifier->prepare($this->notification(NotificationService::SUBJECT_FOLLOWERS, ['recipient' => self::ALICE, 'since' => 1000]), 'en');
		$this->assertSame('1 more person is now following you', $this->rendered['subject']);
	}

	public function testAPageOfFollowersIsReadAtOnce(): void {
		$this->persons[self::CAROL] = $this->person(self::CAROL, 'carol@remote.example', 43);
		$carol = $this->notification('follow', ['account' => 'Carol', 'actor' => self::CAROL, 'recipient' => self::ALICE]);
		$like = $this->notification('favourite', ['account' => 'Carol']);

		$this->notifier->preloadDataForParsing([$this->bobFollows(), $carol, $like], 'en', NotificationPreloadReason::EndpointController);
		$this->notifier->prepare($this->bobFollows(), 'en');
		$this->assertSame('@bob@remote.example', $this->rendered['message']);
		$this->notifier->prepare($carol, 'en');
		$this->assertSame('@carol@remote.example', $this->rendered['message']);

		$this->assertSame(1, $this->queries);
	}

	public function testThoseToldOneByOneAreNotCountedAgain(): void {
		$this->arrived = 30;
		$this->notifier->prepare($this->notification(NotificationService::SUBJECT_FOLLOWERS, [
			'recipient' => self::ALICE, 'since' => 1000, 'told' => 20,
		]), 'en');

		$this->assertSame('10 more people are now following you', $this->rendered['subject']);
	}

	public function testAWaveIsCountedWhenItIsShown(): void {
		$wave = $this->notification(NotificationService::SUBJECT_FOLLOWERS, [
			'recipient' => self::ALICE, 'since' => 1000, 'link' => 'https://cloud.example/apps/social/@alice/followers',
		]);

		$this->arrived = 12;
		$this->notifier->prepare($wave, 'en');
		$this->assertSame('12 more people are now following you', $this->rendered['subject']);

		$this->arrived = 4640;
		$this->notifier->prepare($wave, 'en');
		$this->assertSame('4640 more people are now following you', $this->rendered['subject']);
		$this->assertSame('https://cloud.example/apps/social/@alice/followers', $this->rendered['link']);
		$this->assertSame([1000, 1000 + NotificationService::FOLLOWERS_WAVE], $this->counted[0]);
	}
}
