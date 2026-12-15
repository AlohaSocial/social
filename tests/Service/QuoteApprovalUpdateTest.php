<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Service;

use OCA\Social\Db\ActorsRequest;
use OCA\Social\Model\ActivityPub\Actor\Person;
use OCA\Social\Model\ActivityPub\Object\Note;
use OCA\Social\Model\ActivityPub\Stream;
use OCA\Social\Model\InstancePath;
use OCA\Social\Service\ActivityService;
use OCA\Social\Service\QuoteApprovalUpdate;
use OCA\Social\Service\StreamService;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * FEP-044f: once the quoted author approves (or takes back) a quote, the
 * quote's author sends an `Update` with the new `quoteAuthorization`, as
 * Mastodon 4.5 does after an `Accept{QuoteRequest}`.
 */
class QuoteApprovalUpdateTest extends TestCase {
	private const ALICE = 'https://cloud.example/apps/social/@alice';
	private const POST = 'https://cloud.example/apps/social/@alice/1';

	private function post(string $visibility): Note {
		$note = new Note();
		$note->setId(self::POST);
		$note->setAttributedTo(self::ALICE);
		$note->setLocal(true);
		$note->setVisibility($visibility);
		$note->setUpdated('2026-12-01T10:00:00Z');
		$note->setQuote('https://mastodon.example/users/bob/statuses/1');
		$note->setQuoteAuthorization('https://mastodon.example/users/bob/quote_authorizations/1');
		// the quoted author's inbox, stored with the post when it was written
		$note->addInstancePath(new InstancePath('https://mastodon.example/inbox', InstancePath::TYPE_INBOX, InstancePath::PRIORITY_HIGH));

		return $note;
	}

	/**
	 * @return array{0: QuoteApprovalUpdate, 1: list<array{0: Stream, 1: string}>}
	 */
	private function service(Note $stored, bool $reachesFollowers, int $expectedSends): array {
		$alice = new Person();
		$alice->setId(self::ALICE);
		$actors = $this->createStub(ActorsRequest::class);
		$actors->method('getFromId')->willReturn($alice);
		$streams = $this->createStub(StreamService::class);
		$streams->method('getStreamById')->willReturn($stored);
		$streams->method('reachesFollowers')->willReturn($reachesFollowers);
		$sent = new \ArrayObject();
		$activity = $this->createMock(ActivityService::class);
		$activity->expects($this->exactly($expectedSends))->method('updateActivity')
			->willReturnCallback(static function (Person $actor, Stream $item, int $hold, string $serial) use ($sent): string {
				$sent[] = [$item, $serial];

				return 'token';
			});

		return [new QuoteApprovalUpdate($streams, $actors, $activity, new NullLogger()), $sent];
	}

	public function testTheUpdateGoesToTheFollowersAndToWhoeverThePostWasSentTo(): void {
		$stored = $this->post(Stream::TYPE_PUBLIC);
		[$service, $sent] = $this->service($stored, true, 1);

		$service->federate($stored);

		[$item, $serial] = $sent[0];
		$paths = array_map(static fn (InstancePath $path): array => [$path->getType(), $path->getUri()], $item->getInstancePaths());
		$this->assertContains([InstancePath::TYPE_INBOX, 'https://mastodon.example/inbox'], $paths);
		$this->assertContains([InstancePath::TYPE_FOLLOWERS, self::ALICE], $paths);
		// its own activity id, not the one of the last edit, which peers would
		// drop as a repeat
		$this->assertStringStartsWith('quote-', $serial);
		// not an edit: the post keeps the time it was last edited
		$this->assertSame('2026-12-01T10:00:00Z', $item->getUpdated());
	}

	public function testADirectMessageIsSentToWhomItNamesOnly(): void {
		$stored = $this->post(Stream::TYPE_DIRECT);
		[$service, $sent] = $this->service($stored, false, 1);

		$service->federate($stored);

		$types = array_map(static fn (InstancePath $path): int => $path->getType(), $sent[0][0]->getInstancePaths());
		$this->assertNotContains(InstancePath::TYPE_FOLLOWERS, $types);
	}

	public function testSomebodyElsesPostIsNotOursToUpdate(): void {
		$remote = $this->post(Stream::TYPE_PUBLIC);
		$remote->setLocal(false);
		[$service] = $this->service($remote, true, 0);

		$service->federate($remote);
	}
}
