<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Service;

use OCA\Social\AP;
use OCA\Social\Db\CacheActorsRequest;
use OCA\Social\Db\CacheDocumentsRequest;
use OCA\Social\Exceptions\CacheActorDoesNotExistException;
use OCA\Social\Exceptions\CacheDocumentDoesNotExistException;
use OCA\Social\Exceptions\ItemUnknownException;
use OCA\Social\Interfaces\Object\ImageInterface;
use OCA\Social\Model\ActivityPub\Actor\Person;
use OCA\Social\Model\ActivityPub\Object\Document;
use OCA\Social\Model\ActivityPub\Object\Image;
use OCA\Social\Model\Details;
use OCA\Social\Service\ActorService;
use OCA\Social\Service\CacheActorService;
use OCA\Social\Service\RemoteEmojiService;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

#[AllowMockObjectsWithoutExpectations]
class ActorServiceTest extends TestCase {
	private const ALICE = 'https://cloud.example.com/apps/social/@alice';
	private const ICON_URL = 'https://cloud.example.com/avatar/alice/128';

	private CacheActorsRequest|MockObject $cacheActorsRequest;
	private CacheDocumentsRequest|MockObject $cacheDocumentsRequest;
	private AP|MockObject $ap;
	private ActorService $service;

	protected function setUp(): void {
		$this->cacheActorsRequest = $this->createMock(CacheActorsRequest::class);
		$this->cacheDocumentsRequest = $this->createMock(CacheDocumentsRequest::class);
		$this->ap = $this->createMock(AP::class);
		AP::set($this->ap);

		$this->service = new ActorService(
			$this->cacheActorsRequest,
			$this->cacheDocumentsRequest,
		);
	}

	protected function tearDown(): void {
		AP::set(null);
	}

	private function alice(bool $withIcon = false): Person {
		$alice = new Person();
		$alice->setId(self::ALICE);
		$alice->setPreferredUsername('alice');
		if ($withIcon) {
			$icon = new Image();
			$icon->setUrl(self::ICON_URL);
			$icon->setMediaType('image/png');
			$alice->setIcon($icon);
		}

		return $alice;
	}

	public function testCachingALocalActorMakesTheNextReadInTheRequestTheNewCopy(): void {
		$alice = $this->alice();
		$this->cacheActorsRequest->method('getFromId')->willThrowException(new CacheActorDoesNotExistException());
		$memo = $this->createMock(CacheActorService::class);
		$memo->expects($this->once())->method('forget')->with(self::ALICE);
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->with(CacheActorService::class)->willReturn($memo);
		$service = new ActorService($this->cacheActorsRequest, $this->cacheDocumentsRequest, $container);

		$service->cacheLocalActor($alice);
	}

	public function testCacheLocalActorUpdatesAnAlreadyCachedActor(): void {
		$alice = $this->alice();
		$this->cacheActorsRequest->method('getFromId')->with(self::ALICE)->willReturn(new Person());
		$this->cacheActorsRequest->expects($this->once())->method('update')->with($this->identicalTo($alice))->willReturn(1);
		$this->cacheActorsRequest->expects($this->never())->method('save');

		$this->service->cacheLocalActor($alice);

		$this->assertTrue($alice->isLocal());
		$source = json_decode($alice->getSource(), true);
		$this->assertSame(self::ALICE, $source['id']);
		$this->assertSame('alice', $source['preferredUsername']);
	}

	/**
	 * The ticks on a profile survive a write to that profile.
	 *
	 * A local actor is rebuilt from the `actors` row, which carries no details,
	 * and `update()` writes the details column whole — so saving a bio, a flag
	 * or one field used to erase every verdict `ProfileLinkVerifier` had
	 * reached, and the profile said nobody had proved anything until the next
	 * cron pass fetched all those pages again.
	 */
	public function testCacheLocalActorKeepsTheVerdictOnAFieldThatIsStillThere(): void {
		$alice = $this->alice();
		$alice->setFields([
			['name' => 'Website', 'value' => 'https://alice.example'],
			['name' => 'Pronouns', 'value' => 'she/her'],
		]);
		$this->cacheActorsRequest->method('getFromId')->willReturn($this->cachedAlice([
			'https://alice.example' => '2026-09-01T10:00:00+00:00',
		]));
		$this->cacheActorsRequest->method('update')->willReturn(1);

		$this->service->cacheLocalActor($alice);

		$details = $alice->getDetailsAll();
		$this->assertSame(
			['https://alice.example' => '2026-09-01T10:00:00+00:00'],
			$details['fields_verified']
		);
	}

	/**
	 * The verdict is about a value, not about a row, so a value that has been
	 * edited away takes its tick with it — and the moment it was last looked at
	 * goes too, so the next pass checks the new address at once rather than in
	 * a day's time.
	 */
	public function testCacheLocalActorDropsTheVerdictOfAnEditedValue(): void {
		$alice = $this->alice();
		$alice->setFields([['name' => 'Website', 'value' => 'https://elsewhere.example']]);
		$this->cacheActorsRequest->method('getFromId')->willReturn($this->cachedAlice([
			'https://alice.example' => '2026-09-01T10:00:00+00:00',
		]));
		$this->cacheActorsRequest->method('update')->willReturn(1);

		$this->service->cacheLocalActor($alice);

		$details = $alice->getDetailsAll();
		$this->assertArrayNotHasKey('fields_verified', $details);
		$this->assertArrayNotHasKey('fields_checked', $details);
	}

	public function testCacheLocalActorSavesANewActor(): void {
		$alice = $this->alice();
		$this->cacheActorsRequest->method('getFromId')->willThrowException(new CacheActorDoesNotExistException());
		$this->cacheActorsRequest->expects($this->once())->method('save')->with($this->identicalTo($alice));
		$this->cacheActorsRequest->expects($this->never())->method('update');

		$this->service->cacheLocalActor($alice);
	}

	/**
	 * The cached copy as the verifier leaves it: the verdicts, and when the
	 * fields were last looked at.
	 *
	 * @param array<string, string> $verified
	 */
	private function cachedAlice(array $verified): Person {
		$cached = new Person();
		$cached->setId(self::ALICE);
		$cached->setDetailArray('fields_verified', $verified);
		$cached->setDetailInt('fields_checked', 1789000000);

		return $cached;
	}

	public function testCacheLocalActorDetailsDelegates(): void {
		$alice = $this->alice();
		$this->cacheActorsRequest->expects($this->once())->method('updateDetails')->with($this->identicalTo($alice));

		$this->service->cacheLocalActorDetails($alice);
	}

	public function testSaveReusesAnAlreadyCachedIcon(): void {
		$alice = $this->alice(true);
		$cachedIcon = new Image();
		$cachedIcon->setUrl(self::ICON_URL);
		$cachedIcon->setLocalCopy('local-copy');
		$this->cacheDocumentsRequest->expects($this->once())->method('getByUrl')->with(self::ICON_URL)->willReturn($cachedIcon);
		$this->ap->expects($this->never())->method('getInterfaceFromType');
		$this->cacheActorsRequest->expects($this->once())->method('save')->with($this->identicalTo($alice));

		$this->service->save($alice);

		$this->assertSame($cachedIcon, $alice->getIcon());
		$this->assertSame($alice, $cachedIcon->getParent());
	}

	public function testSaveCachesAnUnknownIconThroughItsInterface(): void {
		$alice = $this->alice(true);
		$originalIcon = $alice->getIcon();
		$this->cacheDocumentsRequest->method('getByUrl')->willThrowException(new CacheDocumentDoesNotExistException());
		$imageInterface = $this->createMock(ImageInterface::class);
		$imageInterface->expects($this->once())->method('save')->with($this->identicalTo($originalIcon));
		$this->ap->expects($this->once())->method('getInterfaceFromType')->with(Image::TYPE)->willReturn($imageInterface);
		$this->cacheActorsRequest->expects($this->once())->method('save');

		$this->service->save($alice);

		$this->assertSame($originalIcon, $alice->getIcon());
	}

	public function testSaveToleratesAnIconTypeWithoutInterface(): void {
		$alice = $this->alice(true);
		$this->cacheDocumentsRequest->method('getByUrl')->willThrowException(new CacheDocumentDoesNotExistException());
		$this->ap->method('getInterfaceFromType')->willThrowException(new ItemUnknownException());
		$this->cacheActorsRequest->expects($this->once())->method('save');

		$this->service->save($alice);
	}

	public function testSaveWithoutIconSkipsTheDocumentCache(): void {
		$this->cacheDocumentsRequest->expects($this->never())->method('getByUrl');
		$this->cacheActorsRequest->expects($this->once())->method('save');

		$this->service->save($this->alice());
	}

	private function bob(): Person {
		$bob = new Person();
		$bob->setId('https://remote.example/users/bob');
		$bob->setPreferredUsername('bob');
		$bob->setHeader('https://remote.example/banners/bob.jpg');

		return $bob;
	}

	/** A remote banner is cached as any remote media is: a document of the account, fetched later. */
	public function testARemoteBannerIsRegisteredForTheMediaSweep(): void {
		$bob = $this->bob();
		$id = Person::bannerDocumentId($bob->getId(), $bob->getHeader());
		$this->cacheDocumentsRequest->method('getById')->with($id)->willThrowException(new CacheDocumentDoesNotExistException());
		$this->cacheDocumentsRequest->expects($this->once())->method('save')->with($this->callback(
			function (Document $document) use ($bob, $id): bool {
				$this->assertSame($id, $document->getId());
				$this->assertSame('https://remote.example/banners/bob.jpg', $document->getUrl());
				$this->assertSame($bob->getId(), $document->getParentId());
				$this->assertTrue($document->isPublic());
				$this->assertSame('', $document->getLocalCopy(), 'nothing is fetched here');

				return true;
			}
		));

		$this->service->update($bob);

		$this->assertSame([], $bob->getDetails(Details::HEADER_COPY), 'not cached yet');
	}

	/** `update()` writes the details whole, so the copy already cached is noted again. */
	public function testACachedRemoteBannerIsNotedOnTheAccount(): void {
		$bob = $this->bob();
		$cached = new Image();
		$cached->setId(Person::bannerDocumentId($bob->getId(), $bob->getHeader()));
		$cached->setUrl($bob->getHeader());
		$cached->setParentId($bob->getId());
		$cached->setLocalCopy('aaaaaaaa-1111-4111-8111-111111111111')->setMediaType('image/jpeg');
		$this->cacheDocumentsRequest->method('getById')->willReturn($cached);
		$this->cacheDocumentsRequest->expects($this->never())->method('save');

		$this->service->update($bob);

		$this->assertSame(
			['url' => 'https://remote.example/banners/bob.jpg', 'copy' => 'aaaaaaaa-1111-4111-8111-111111111111'],
			$bob->getDetails(Details::HEADER_COPY)
		);
	}

	/** The emoji in a remote account's name and bio are stored whenever the account is. */
	public function testTheCustomEmojiOfARemoteAccountAreStoredToBeServedFromHere(): void {
		$wire = ['id' => 'https://remote.example/users/bob', 'type' => 'Person', 'tag' => [
			['type' => 'Emoji', 'name' => ':verified:', 'icon' => ['url' => 'https://remote.example/emoji/verified.png']],
		]];
		$bob = new Person();
		$bob->setId('https://remote.example/users/bob');
		$bob->setSource((string)json_encode($wire));
		$emojis = $this->createMock(RemoteEmojiService::class);
		$emojis->expects($this->once())->method('register')->with('https://remote.example/users/bob', $wire);
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->with(RemoteEmojiService::class)->willReturn($emojis);

		(new ActorService($this->cacheActorsRequest, $this->cacheDocumentsRequest, $container))->update($bob);
	}

	public function testALocalBannerIsNotCachedAgain(): void {
		$alice = $this->alice();
		$alice->setLocal(true);
		$alice->setHeader('https://cloud.example.com/apps/social/media/aaaaaaaa-1111-4111-8111-111111111111.png');
		$this->cacheDocumentsRequest->expects($this->never())->method('save');

		$this->service->update($alice);
	}

	public function testUpdateReturnsTheNumberOfTouchedRows(): void {
		$alice = $this->alice(true);
		$this->cacheDocumentsRequest->method('getByUrl')->willReturn(new Image());
		$this->cacheActorsRequest->expects($this->once())->method('update')->with($this->identicalTo($alice))->willReturn(1);

		$this->assertSame(1, $this->service->update($alice));
	}

	public function testGetCachedHeaderReadsTheLocalCache(): void {
		$cached = new Person();
		$cached->setHeader('https://cloud.example.com/apps/social/media/header.jpg');
		$this->cacheActorsRequest->expects($this->once())->method('getFromLocalAccount')->with('alice')->willReturn($cached);

		$this->assertSame('https://cloud.example.com/apps/social/media/header.jpg', $this->service->getCachedHeader($this->alice()));
	}

	public function testGetCachedHeaderIsEmptyWhenNoneIsSet(): void {
		$this->cacheActorsRequest->method('getFromLocalAccount')->willReturn(new Person());

		$this->assertSame('', $this->service->getCachedHeader($this->alice()));
	}

	public function testGetCachedHeaderIsEmptyWhenTheActorIsNotCached(): void {
		$this->cacheActorsRequest->method('getFromLocalAccount')
			->willThrowException(new CacheActorDoesNotExistException());

		$this->assertSame('', $this->service->getCachedHeader($this->alice()));
	}
}
