<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Model\ActivityPub\Actor;

use OCA\Social\AP;
use OCA\Social\Db\ActorsRequest;
use OCA\Social\Exceptions\InvalidOriginException;
use OCA\Social\Model\ActivityPub\ACore;
use OCA\Social\Model\ActivityPub\Actor\Person;
use OCA\Social\Model\ActivityPub\Object\Document;
use OCA\Social\Model\ActivityPub\Object\Image;
use OCA\Social\Model\Details;
use OCA\Social\Service\RemoteEmojiService;
use OCA\Social\Tests\Model\TActivityPubMocks;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../TActivityPubMocks.php';

#[AllowMockObjectsWithoutExpectations]
class PersonTest extends TestCase {
	use TActivityPubMocks;

	private const PEM = "-----BEGIN PUBLIC KEY-----\nMIIBIjANBgkqhkiG9w0BAQEFAAOCAQ8AMIIBCgKCAQEA0\n-----END PUBLIC KEY-----\n";

	private string $timezone;
	/** @var IURLGenerator&MockObject */
	private $urlGenerator;

	public function testProfilePresentationSurvivesAnActivityPubRoundTrip(): void {
		$layout = ['default_tab' => 'photos', 'tabs' => ['posts', 'photos']];
		$actor = new Person();
		$actor->setId('https://remote.example/@alice')->setPreferredUsername('alice');
		$actor->setProfileLayout($layout);
		$copy = new Person();
		$copy->import($actor->exportAsActivityPub());

		self::assertSame($layout, $copy->getProfileLayout());
	}

	protected function setUp(): void {
		$this->timezone = date_default_timezone_get();
		date_default_timezone_set('UTC');

		$this->installActivityPub();
		$this->urlGenerator = $this->createMock(IURLGenerator::class);
		\OC::$server->register(IURLGenerator::class, $this->urlGenerator);
	}

	protected function tearDown(): void {
		date_default_timezone_set($this->timezone);
		AP::set(null);
		\OC::$server->reset();
	}

	/** An actor document as served by Mastodon. */
	private function mastodonActor(): array {
		return [
			'@context' => [ACore::CONTEXT_ACTIVITYSTREAMS, ACore::CONTEXT_SECURITY],
			'id' => 'https://mastodon.social/users/alice',
			'type' => 'Person',
			'following' => 'https://mastodon.social/users/alice/following',
			'followers' => 'https://mastodon.social/users/alice/followers',
			'inbox' => 'https://mastodon.social/users/alice/inbox',
			'outbox' => 'https://mastodon.social/users/alice/outbox',
			'featured' => 'https://mastodon.social/users/alice/collections/featured',
			'preferredUsername' => 'alice',
			'name' => 'Alice <b>W.</b>',
			'summary' => '<p>Hello <script>alert(1)</script>world</p>',
			'url' => 'https://mastodon.social/@alice',
			'manuallyApprovesFollowers' => true,
			'discoverable' => true,
			'published' => '2019-01-01T00:00:00Z',
			'publicKey' => [
				'id' => 'https://mastodon.social/users/alice#main-key',
				'owner' => 'https://mastodon.social/users/alice',
				'publicKeyPem' => self::PEM,
			],
			'endpoints' => ['sharedInbox' => 'https://mastodon.social/inbox'],
			'icon' => ['type' => 'Image', 'mediaType' => 'image/png', 'url' => 'https://files.mastodon.social/accounts/avatars/001/original/avatar.png'],
			'image' => ['type' => 'Image', 'mediaType' => 'image/jpeg', 'url' => 'https://files.mastodon.social/accounts/headers/001/original/header.jpg'],
		];
	}

	/** Mastodon's `roles` is always a list; the model knows no role, so an empty one. */
	public function testAnAccountCarriesAnEmptyListOfRoles(): void {
		$person = new Person();
		$person->setPreferredUsername('alice')->setId('https://cloud.example/users/alice');

		$this->assertSame([], $person->exportAsLocal()['roles']);
	}

	/**
	 * `last_status_at` is a calendar date in Mastodon's entity, which is what
	 * a client shows as it comes: a value stored with a time is cut to its
	 * date, and nothing is null.
	 */
	public function testLastStatusAtIsADate(): void {
		$this->assertSame('2026-10-13', Person::lastStatusDate('2026-10-13'));
		$this->assertSame('2026-10-13', Person::lastStatusDate('2026-10-13T09:12:04Z'));
		$this->assertSame('2026-10-13', Person::lastStatusDate('2026-10-13 09:12:04'));
		$this->assertNull(Person::lastStatusDate(''));
		$this->assertNull(Person::lastStatusDate('yesterday'));

		$person = new Person();
		$person->setPreferredUsername('alice')->setId('https://cloud.example/users/alice');
		$person->setDetail('last_post_creation', '2026-10-13T09:12:04Z');

		$this->assertSame('2026-10-13', $person->exportAsLocal()['last_status_at']);
	}

	public function testConstructorSetsTheType(): void {
		$this->assertSame('Person', (new Person())->getType());
	}

	public function testImportReadsAlsoKnownAs(): void {
		$person = new Person();
		$actor = $this->mastodonActor();
		$actor['alsoKnownAs'] = ['https://old.example/users/alice', 42, ['nested']];

		$person->import($actor);

		$this->assertSame(['https://old.example/users/alice'], $person->getAlsoKnownAs(), 'non-strings are dropped');
	}

	public function testAlsoKnownAsSurvivesTheActorCache(): void {
		$person = new Person();

		$person->importFromDatabase([
			'id' => 'https://mastodon.social/users/alice',
			'source' => '{"alsoKnownAs":["https://old.example/users/alice"]}',
		]);

		$this->assertSame(['https://old.example/users/alice'], $person->getAlsoKnownAs());
	}

	public function testAlsoKnownAsIsExportedOnlyWhenSet(): void {
		$person = new Person();
		$person->setUrlSocial('https://cloud.example.org/apps/social/');

		$this->assertArrayNotHasKey('alsoKnownAs', $person->exportAsActivityPub());

		$person->setAlsoKnownAs(['https://old.example/users/alice']);
		$this->assertSame(['https://old.example/users/alice'], $person->exportAsActivityPub()['alsoKnownAs']);
	}

	public function testImportReadsAMastodonActorDocument(): void {
		$person = new Person();

		$person->import($this->mastodonActor());

		$this->assertSame('https://mastodon.social/users/alice', $person->getId());
		$this->assertSame('https://mastodon.social/@alice', $person->getUrl());
		$this->assertSame('alice', $person->getPreferredUsername());
		$this->assertSame('Alice W.', $person->getName(), 'name is stripped of tags');
		$this->assertSame('<p>Hello world</p>', $person->getDescription(), 'summary is sanitized');
		$this->assertSame('https://mastodon.social/users/alice/inbox', $person->getInbox());
		$this->assertSame('https://mastodon.social/users/alice/outbox', $person->getOutbox());
		$this->assertSame('https://mastodon.social/users/alice/followers', $person->getFollowers());
		$this->assertSame('https://mastodon.social/users/alice/following', $person->getFollowing());
		$this->assertSame('https://mastodon.social/users/alice/collections/featured', $person->getFeatured());
		$this->assertSame('https://mastodon.social/inbox', $person->getSharedInbox());
		$this->assertSame(self::PEM, $person->getPublicKey());
		$this->assertSame('2019-01-01T00:00:00Z', $person->getPublished());
		$this->assertTrue($person->isLocked(), 'manuallyApprovesFollowers marks the account locked');

		$this->assertTrue($person->hasIcon());
		$this->assertInstanceOf(Image::class, $person->getIcon());
		$this->assertSame($person, $person->getIcon()->getParent());
		$this->assertSame('image/png', $person->getIcon()->getMediaType());
		$this->assertSame('https://files.mastodon.social/accounts/avatars/001/original/avatar.png', $person->getAvatar());
		$this->assertSame('https://files.mastodon.social/accounts/headers/001/original/header.jpg', $person->getHeader());
	}

	/**
	 * `account` is not an ActivityPub field. Read off the document, it let any
	 * server hand out a handle belonging to any other — and it is the handle
	 * `getFromAccount()` then answers with.
	 */
	public function testImportDerivesTheAccountAndIgnoresTheOneInTheDocument(): void {
		$person = new Person();
		$actor = $this->mastodonActor();
		$actor['account'] = 'Gargron@mastodon.social';

		$person->import($actor);

		$this->assertSame('alice@mastodon.social', $person->getAccount());
	}

	public function testImportWithoutAPreferredUsernameHasNoAccount(): void {
		$person = new Person();
		$actor = $this->mastodonActor();
		unset($actor['preferredUsername']);

		$person->import($actor);

		$this->assertSame('', $person->getAccount());
	}

	/**
	 * What is stored against an actor is the key its requests are verified
	 * with, so a document naming somebody else as the key's owner is a
	 * takeover written out in full.
	 */
	public function testImportRefusesAKeyOwnedBySomebodyElse(): void {
		$person = new Person();
		$actor = $this->mastodonActor();
		$actor['publicKey']['owner'] = 'https://mastodon.social/users/Gargron';

		$this->expectException(InvalidOriginException::class);

		$person->import($actor);
	}

	/**
	 * A follow subscribes to the followed actor's followers collection: an
	 * actor naming another server's collection would show its followers
	 * whatever is addressed to that collection.
	 */
	public function testImportIgnoresCollectionsOnAnotherServer(): void {
		$person = new Person();
		$actor = $this->mastodonActor();
		$actor['followers'] = 'https://victim.example/users/v/followers';
		$actor['following'] = 'https://mastodon.social:8443/users/alice/following';

		$person->import($actor);

		$this->assertSame('', $person->getFollowers());
		$this->assertSame('', $person->getFollowing(), 'another port is another server');
		$this->assertSame('', $person->getOwnFollowers());
	}

	public function testACachedCollectionOnAnotherServerIsIgnoredToo(): void {
		$person = new Person();

		$person->importFromDatabase([
			'id' => 'https://mastodon.social/users/alice',
			'followers' => 'https://victim.example/users/v/followers',
			'following' => 'https://MASTODON.social/users/alice/following',
		]);

		$this->assertSame('', $person->getFollowers());
		$this->assertSame('https://MASTODON.social/users/alice/following', $person->getFollowing(), 'the host is compared without case');
	}

	public function testTheOwnFollowersAreTheOnesOnTheActorsServer(): void {
		$person = new Person();
		$person->setId('https://mastodon.social/users/alice');

		$person->setFollowers('https://mastodon.social/users/alice/followers');
		$this->assertSame('https://mastodon.social/users/alice/followers', $person->getOwnFollowers());

		$person->setFollowers('https://victim.example/users/v/followers');
		$this->assertSame('', $person->getOwnFollowers());
	}

	public function testImportAcceptsADocumentThatNamesNoKeyOwner(): void {
		$person = new Person();
		$actor = $this->mastodonActor();
		unset($actor['publicKey']['owner']);

		$person->import($actor);

		$this->assertSame(self::PEM, $person->getPublicKey());
	}

	public function testImportWithoutIconOrImageLeavesAvatarAndHeaderEmpty(): void {
		$person = new Person();
		$actor = $this->mastodonActor();
		unset($actor['icon'], $actor['image']);

		$person->import($actor);

		$this->assertFalse($person->hasIcon());
		$this->assertSame('', $person->getAvatar());
		$this->assertSame('', $person->getHeader());
	}

	/** @return array<string, array{string}> */
	public static function bannerUrlsThatAreNotHttp(): array {
		return [
			'javascript' => ['javascript:alert(1)'],
			'data' => ['data:image/svg+xml;base64,PHN2Zz48L3N2Zz4='],
			'relative' => ['/media/header.jpg'],
			'ftp' => ['ftp://files.example/header.jpg'],
		];
	}

	/**
	 * A remote banner is drawn as a picture by every client: only an http(s)
	 * address is kept, anything else leaves the account without a banner.
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider('bannerUrlsThatAreNotHttp')]
	public function testABannerThatIsNotAnHttpUrlIsDropped(string $url): void {
		$person = new Person();
		$actor = $this->mastodonActor();
		$actor['image']['url'] = $url;

		$person->import($actor);

		$this->assertSame('', $person->getHeader());
		$this->assertArrayNotHasKey('image', $person->exportAsActivityPub());
	}

	/** The same holds for a banner read back out of a cached actor's source document. */
	#[\PHPUnit\Framework\Attributes\DataProvider('bannerUrlsThatAreNotHttp')]
	public function testACachedBannerThatIsNotAnHttpUrlIsDropped(string $url): void {
		$person = new Person();

		$person->importFromDatabase([
			'id' => 'https://mastodon.social/users/alice',
			'source' => json_encode(['image' => ['type' => 'Image', 'url' => $url]]),
		]);

		$this->assertSame('', $person->getHeader());
	}

	public function testAnHttpBannerIsKept(): void {
		$person = new Person();
		$person->import($this->mastodonActor());

		$this->assertSame('https://files.mastodon.social/accounts/headers/001/original/header.jpg', $person->getHeader());

		$cached = new Person();
		$cached->importFromDatabase([
			'id' => 'https://mastodon.social/users/alice',
			'source' => json_encode(['image' => ['type' => 'Image', 'url' => 'http://plain.example/header.png']]),
		]);
		$this->assertSame('http://plain.example/header.png', $cached->getHeader());
	}

	/** A remote actor's published layout is kept; a local one always opens on Posts with every tab. */
	public function testOnlyARemoteCachedActorKeepsItsProfileLayout(): void {
		$source = json_encode(['profileDefaultTab' => 'photos', 'profileTabs' => ['posts', 'photos']]);

		$remote = new Person();
		$remote->importFromDatabase(['id' => 'https://other.example/users/bob', 'source' => $source]);
		$this->assertSame(['default_tab' => 'photos', 'tabs' => ['posts', 'photos']], $remote->getProfileLayout());

		$local = new Person();
		$local->importFromDatabase(['id' => 'https://cloud.example/users/alice', 'local' => 1, 'source' => $source]);
		$this->assertSame(\OCA\Social\Model\ProfileLayout::DEFAULT, $local->getProfileLayout());
	}

	/**
	 * The header used to fall back to the avatar, and the cached copy of a
	 * local actor handed that fallback back as if it were a banner: every
	 * client drew the person's face across the top of the profile.
	 */
	public function testHeaderNeverFallsBackToTheAvatar(): void {
		$person = new Person();
		$person->setAvatar('https://a.example/avatar.png');

		$this->assertSame('', $person->getHeader());

		$person->setHeader('https://a.example/header.jpg');
		$this->assertSame('https://a.example/header.jpg', $person->getHeader());
	}

	/** alohasocial/social#2468: a local account that set no picture. */
	public function testALocalAccountWithoutPicturesGetsItsNextcloudAvatarAndAHeaderPlaceholder(): void {
		$this->routerThatRefusesAnEmptyUuid();
		$person = new Person();
		$person->setPreferredUsername('alice')->setUserId('alice')->setLocal(true);

		$account = $person->exportAsLocal();

		$this->assertSame('https://cloud.example.org/social.Avatar.avatar/alice/128', $account['avatar']);
		$this->assertSame($account['avatar'], $account['avatar_static']);
		$this->assertSame('https://cloud.example.org/apps/social/img/header-missing.png', $account['header']);
		$this->assertSame($account['header'], $account['header_static']);
	}

	public function testARemoteAccountWithoutABannerGetsTheHeaderPlaceholderNotItsAvatar(): void {
		$this->routerThatRefusesAnEmptyUuid();
		$person = new Person();
		$person->setPreferredUsername('bob')->setAccount('bob@mastodon.social')
			->setAvatar('https://files.mastodon.social/avatars/bob.png');

		$account = $person->exportAsLocal();

		$this->assertSame('https://files.mastodon.social/avatars/bob.png', $account['avatar']);
		$this->assertSame('https://cloud.example.org/apps/social/img/header-missing.png', $account['header']);
	}

	/**
	 * A remote banner is the copy cached here, and the placeholder until
	 * there is one: never its address on its own server.
	 */
	public function testARemoteBannerIsTheCopyServedHereNeverTheOrigin(): void {
		$this->routerThatRefusesAnEmptyUuid();
		$person = new Person();
		$person->setId('https://mastodon.social/users/bob');
		$person->setPreferredUsername('bob')->setAccount('bob@mastodon.social')
			->setHeader('https://files.mastodon.social/headers/bob.jpg');

		$account = $person->exportAsLocal();
		$this->assertSame('https://cloud.example.org/apps/social/img/header-missing.png', $account['header'], 'not cached yet');
		$this->assertTrue($account['header_default']);

		$banner = (new Image())->setUrl('https://files.mastodon.social/headers/bob.jpg');
		$banner->setId(Person::bannerDocumentId($person->getId(), $person->getHeader()));
		$banner->setParentId($person->getId());
		$banner->setLocalCopy('aaaaaaaa-1111-4111-8111-111111111111')->setMediaType('image/jpeg');
		$this->assertTrue($person->recordBannerCopy($banner));

		$account = $person->exportAsLocal();
		$this->assertSame('https://cloud.example.org/social.MediaApi.mediaOpen/aaaaaaaa-1111-4111-8111-111111111111', $account['header']);
		$this->assertSame($account['header'], $account['header_static']);
		$this->assertFalse($account['header_default']);

		$person->setHeader('https://files.mastodon.social/headers/bob-new.jpg');
		$this->assertSame(
			'https://cloud.example.org/apps/social/img/header-missing.png',
			$person->exportAsLocal()['header'],
			'a copy of the banner it had before is not this one'
		);
	}

	/** Only a stored picture that is the account's own banner is noted. */
	public function testOnlyACopyOfTheAccountsOwnBannerIsNoted(): void {
		$person = new Person();
		$person->setId('https://mastodon.social/users/bob');
		$person->setHeader('https://files.mastodon.social/headers/bob.jpg');
		$copy = static function (string $id, string $parent, string $mediaType = 'image/jpeg', string $localCopy = 'aaaaaaaa-1111-4111-8111-111111111111'): Image {
			$image = (new Image())->setUrl('https://files.mastodon.social/headers/bob.jpg');
			$image->setId($id);
			$image->setParentId($parent);
			$image->setLocalCopy($localCopy)->setMediaType($mediaType);

			return $image;
		};
		$id = Person::bannerDocumentId($person->getId(), $person->getHeader());

		$this->assertFalse($person->recordBannerCopy($copy($id, 'https://mastodon.social/users/eve')), 'another account\'s document');
		$this->assertFalse($person->recordBannerCopy($copy('https://mastodon.social/media/1', $person->getId())), 'not the banner\'s document');
		$this->assertFalse($person->recordBannerCopy($copy($id, $person->getId(), 'application/pdf')), 'not a picture');
		$this->assertFalse($person->recordBannerCopy($copy($id, $person->getId(), 'image/jpeg', '')), 'not stored');
		$this->assertSame([], $person->getDetails(Details::HEADER_COPY));
	}

	/**
	 * alohasocial/social#2487: the cached copy of a local actor kept the avatar
	 * the old fallback stored as its header. Until the repair step has taken
	 * it out, it is read as no header at all, on the client API and on the
	 * wire.
	 */
	public function testALocalHeaderThatIsTheAccountsOwnAvatarIsNoHeader(): void {
		$this->routerThatRefusesAnEmptyUuid();
		$icon = new Image();
		$icon->setUrl('https://cloud.example.org/index.php/avatar/u-1/128');
		$person = new Person();
		$person->setPreferredUsername('alice')->setLocal(true);
		$person->setIcon($icon);
		$person->setHeader('https://cloud.example.org/index.php/avatar/u-1/128');

		$this->assertTrue($person->hasOwnAvatarAsHeader());
		$this->assertSame('', $person->getHeader());
		$this->assertArrayNotHasKey('image', $person->exportAsActivityPub());

		$account = $person->exportAsLocal();
		$this->assertSame('https://cloud.example.org/apps/social/img/header-missing.png', $account['header']);
		$this->assertTrue($account['header_default']);
	}

	public static function ownAvatarRoutes(): array {
		return [
			'the route' => ['https://cloud.example.org/index.php/avatar/alice/128'],
			'pretty URLs, another size' => ['https://cloud.example.org/avatar/alice/512'],
			'under a base path, dark' => ['https://cloud.example.org/nc/index.php/avatar/alice/64/dark'],
			'by the user id' => ['https://cloud.example.org/index.php/avatar/u-1/128'],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('ownAvatarRoutes')]
	public function testTheAvatarRouteOfTheAccountIsRecognisedWithoutAnIcon(string $header): void {
		$person = new Person();
		$person->setPreferredUsername('alice')->setUserId('u-1')->setLocal(true);
		$person->setHeader($header);

		$this->assertSame('', $person->getHeader());
	}

	public function testABannerOrSomebodyElsesAvatarIsKept(): void {
		$person = new Person();
		$person->setPreferredUsername('alice')->setLocal(true);

		$person->setHeader('https://cloud.example.org/apps/social/media/9f0c.png');
		$this->assertSame('https://cloud.example.org/apps/social/media/9f0c.png', $person->getHeader());

		$person->setHeader('https://cloud.example.org/index.php/avatar/bob/128');
		$this->assertSame('https://cloud.example.org/index.php/avatar/bob/128', $person->getHeader());

		// a remote account's banner is whatever its server says it is
		$remote = new Person();
		$remote->setPreferredUsername('alice');
		$remote->setHeader('https://other.example/index.php/avatar/alice/128');
		$this->assertSame('https://other.example/index.php/avatar/alice/128', $remote->getHeader());
	}

	public function testPlaceholdersAreFlaggedAsDefaults(): void {
		$this->routerThatRefusesAnEmptyUuid();
		$person = new Person();
		$person->setPreferredUsername('alice')->setLocal(true);

		$account = $person->exportAsLocal();

		$this->assertTrue($account['avatar_default']);
		$this->assertTrue($account['header_default']);
	}

	public function testPicturesTheAccountSetAreNotDefaults(): void {
		$this->routerThatRefusesAnEmptyUuid();
		$icon = new Image();
		$icon->setUrl('https://cloud.example.org/index.php/avatar/alice/128');
		$icon->setLocalCopy('abc123');
		$person = new Person();
		$person->setPreferredUsername('alice')->setLocal(true);
		$person->setIcon($icon);
		$person->setHeader('https://cloud.example.org/apps/social/media/9f0c.png');

		$account = $person->exportAsLocal();

		$this->assertFalse($account['avatar_default']);
		$this->assertFalse($account['header_default']);

		$remote = new Person();
		$remote->setPreferredUsername('bob')->setAccount('bob@mastodon.social')
			->setAvatar('https://files.mastodon.social/avatars/bob.png');
		$this->assertFalse($remote->exportAsLocal()['avatar_default']);
	}

	public function testAnIconWithoutALocalCopyIsAPlaceholderToo(): void {
		$this->routerThatRefusesAnEmptyUuid();
		$icon = new Image();
		$icon->setUrl('https://files.mastodon.social/avatars/bob.png');
		$person = new Person();
		$person->setPreferredUsername('bob')->setAccount('bob@mastodon.social');
		$person->setIcon($icon);

		$account = $person->exportAsLocal();

		$this->assertSame('https://cloud.example.org/apps/social/img/social.svg', $account['avatar']);
		$this->assertTrue($account['avatar_default']);
	}

	public function testNameAndDisplayNameFallBackToThePreferredUsername(): void {
		$person = new Person();
		$person->setPreferredUsername('alice');

		$this->assertSame('alice', $person->getName());
		$this->assertSame('alice', $person->getDisplayName());

		$person->setName('Alice');
		$person->setDisplayName('Alice W.');
		$this->assertSame('Alice', $person->getName());
		$this->assertSame('Alice W.', $person->getDisplayName());
	}

	public function testSetAccountStripsTheLeadingAt(): void {
		$person = new Person();

		$person->setAccount('@alice@mastodon.social');
		$this->assertSame('alice@mastodon.social', $person->getAccount());

		$person->setAccount('bob@mastodon.social');
		$this->assertSame('bob@mastodon.social', $person->getAccount());
	}

	private function localActor(): Person {
		$person = new Person();
		$person->setId('https://cloud.example.org/apps/social/@alice')
			->setPreferredUsername('alice')
			->setName('Alice')
			->setInbox('https://cloud.example.org/apps/social/@alice/inbox')
			->setOutbox('https://cloud.example.org/apps/social/@alice/outbox')
			->setFollowers('https://cloud.example.org/apps/social/@alice/followers')
			->setFollowing('https://cloud.example.org/apps/social/@alice/following')
			->setSharedInbox('https://cloud.example.org/apps/social/inbox')
			->setLocal(true)
			->setPublicKey(self::PEM)
			->setUrlSocial('https://cloud.example.org/apps/social/');

		return $person;
	}

	public function testExportAsActivityPubProducesTheKeyAndEndpointBlocks(): void {
		$export = $this->localActor()->exportAsActivityPub();

		$this->assertSame(
			[ACore::CONTEXT_ACTIVITYSTREAMS, ACore::CONTEXT_SECURITY, array_merge(ACore::CONTEXT_EXTENSIONS, [
				'profileDefaultTab' => 'https://nextcloud.com/ns/social#profileDefaultTab',
				'profileTabs' => ['@id' => 'https://nextcloud.com/ns/social#profileTabs', '@container' => '@list'],
			])],
			$export['@context']
		);
		$this->assertSame('Person', $export['type']);
		$this->assertSame('posts', $export['profileDefaultTab']);
		$this->assertSame('alice', $export['preferredUsername']);
		$this->assertSame('Alice', $export['name']);
		$this->assertSame('https://cloud.example.org/apps/social/@alice/inbox', $export['inbox']);
		$this->assertSame('https://cloud.example.org/apps/social/@alice/outbox', $export['outbox']);
		$this->assertSame('https://cloud.example.org/apps/social/@alice/followers', $export['followers']);
		$this->assertSame('https://cloud.example.org/apps/social/@alice/following', $export['following']);
		$this->assertSame(['sharedInbox' => 'https://cloud.example.org/apps/social/inbox'], $export['endpoints']);
		$this->assertSame([
			'id' => 'https://cloud.example.org/apps/social/@alice#main-key',
			'owner' => 'https://cloud.example.org/apps/social/@alice',
			'publicKeyPem' => self::PEM,
		], $export['publicKey']);
		$this->assertSame([
			'https://cloud.example.org/apps/social/@alice',
			'https://cloud.example.org/apps/social/users/alice',
		], $export['aliases']);
		$this->assertArrayNotHasKey('icon', $export);
		$this->assertArrayNotHasKey('image', $export);
		$this->assertArrayNotHasKey('details', $export);
	}

	public function testExportAsActivityPubWithoutPublicKeyKeepsThePlainContext(): void {
		$person = $this->localActor();
		$person->setPublicKey('');

		$this->assertSame(
			[ACore::CONTEXT_ACTIVITYSTREAMS, array_merge(ACore::CONTEXT_EXTENSIONS, [
				'profileDefaultTab' => 'https://nextcloud.com/ns/social#profileDefaultTab',
				'profileTabs' => ['@id' => 'https://nextcloud.com/ns/social#profileTabs', '@container' => '@list'],
			])],
			$person->exportAsActivityPub()['@context']
		);
	}

	public function testExportAsActivityPubDescribesIconAndHeaderImages(): void {
		$person = $this->localActor();
		$icon = new Image();
		$icon->setMediaType('image/png')
			->setUrl('https://cloud.example.org/avatar.png');
		$person->setIcon($icon);
		$person->setHeader('https://cloud.example.org/header.jpg');
		$person->setCompleteDetails(true);
		$person->setViewerLink(Person::LINK_LOCAL);
		$person->setDetailInt('followers', 3);

		$export = $person->exportAsActivityPub();

		$this->assertSame(['type' => 'Image', 'mediaType' => 'image/png', 'url' => 'https://cloud.example.org/avatar.png'], $export['icon']);
		$this->assertSame(['type' => 'Image', 'mediaType' => 'image/jpeg', 'url' => 'https://cloud.example.org/header.jpg'], $export['image']);
		$this->assertSame(['followers' => 3], $export['details']);
		$this->assertSame('local', $export['viewerLink']);
	}

	public function testExportAsLocalProducesAMastodonAccount(): void {
		$person = new Person();
		$person->setNid(3)
			->setId('https://mastodon.social/users/alice')
			->setPreferredUsername('alice')
			->setAccount('alice@mastodon.social')
			->setName('Alice')
			->setLocked(true)
			->setBot(false)
			->setDiscoverable(true)
			->setDescription('<p>bio</p>')
			->setAvatar('https://files.mastodon.social/avatars/alice.png')
			->setHeader('https://files.mastodon.social/headers/alice.jpg')
			->setCreation(1546300800)
			->setPrivacy('unlisted')
			->setSensitive(true)
			->setLanguage('fr');
		$person->setDetailArray('count', ['followers' => 10, 'following' => 5, 'post' => 42]);
		$person->setDetailArray(Details::HEADER_COPY, ['url' => 'https://files.mastodon.social/headers/alice.jpg', 'copy' => 'aaaaaaaa-1111-4111-8111-111111111111']);
		$this->urlGenerator->method('linkToRouteAbsolute')->willReturnCallback(
			static fn (string $route, array $parameters): string => 'https://cloud.example.org/' . $route . '/' . implode('/', $parameters)
		);

		$account = $person->exportAsLocal();

		$this->assertSame('3', $account['id']);
		$this->assertSame('alice', $account['username']);
		$this->assertSame('alice@mastodon.social', $account['acct']);
		$this->assertSame('Alice', $account['display_name']);
		$this->assertTrue($account['locked']);
		$this->assertFalse($account['bot']);
		$this->assertTrue($account['discoverable']);
		$this->assertFalse($account['group']);
		$this->assertSame('2019-01-01T00:00:00.000Z', $account['created_at']);
		$this->assertSame('<p>bio</p>', $account['note']);
		$this->assertSame('https://mastodon.social/users/alice', $account['url']);
		$this->assertSame('https://files.mastodon.social/avatars/alice.png', $account['avatar']);
		$this->assertSame('https://files.mastodon.social/avatars/alice.png', $account['avatar_static']);
		$this->assertSame('https://cloud.example.org/social.MediaApi.mediaOpen/aaaaaaaa-1111-4111-8111-111111111111', $account['header'], 'the copy cached here');
		$this->assertSame($account['header'], $account['header_static']);
		$this->assertSame(10, $account['followers_count']);
		$this->assertSame(5, $account['following_count']);
		$this->assertSame(42, $account['statuses_count']);
		$this->assertArrayNotHasKey(
			'source',
			$account,
			'source belongs to the credentials routes, not to every Account this app emits'
		);
		$this->assertSame(
			['privacy' => 'unlisted', 'sensitive' => true, 'language' => 'fr', 'note' => '<p>bio</p>', 'fields' => [], 'follow_requests_count' => 0],
			$person->exportSourceAsLocal()
		);
		$this->assertSame([], $account['emojis']);
		$this->assertSame([], $account['fields']);
	}

	public function testAFieldWhosePageLinksBackCarriesWhenItWasSeenDoingSo(): void {
		$person = new Person();
		$person->setId('https://cloud.example/users/alice');
		$person->setFields([['name' => 'Web', 'value' => 'https://alice.example/'], ['name' => 'City', 'value' => 'Berlin']]);
		$person->setDetailArray('fields_verified', ['https://alice.example/' => '2026-09-14T00:00:00+00:00']);

		$fields = $person->exportAsLocal()['fields'];

		$this->assertSame('2026-09-14T00:00:00+00:00', $fields[0]['verified_at']);
		$this->assertNull($fields[1]['verified_at'], 'not a link, never verified');
	}

	public function testLastStatusAtIsNullUntilSomethingWasPosted(): void {
		$person = new Person();
		$this->assertNull($person->exportAsLocal()['last_status_at'], 'a date-or-null field, never the empty string');

		$person->setDetail('last_post_creation', '2024-05-01');
		$this->assertSame('2024-05-01', $person->exportAsLocal()['last_status_at']);
	}

	public function testExportAsLocalUsesTheUsernameAsAcctForLocalAccounts(): void {
		$person = new Person();
		$person->setPreferredUsername('alice')
			->setAccount('alice@cloud.example.org')
			->setLocal(true);

		$this->assertSame('alice', $person->exportAsLocal()['acct']);
	}

	public function testExportAsLocalServesTheCachedIconThroughTheMediaRoute(): void {
		$this->urlGenerator->expects($this->once())->method('linkToRouteAbsolute')
			->with('social.MediaApi.mediaOpen', ['uuid' => 'abc123'])
			->willReturn('https://cloud.example.org/apps/social/media/abc123');
		$person = new Person();
		$icon = new Document();
		$icon->setLocalCopy('abc123')
			->setUrl('https://files.mastodon.social/avatars/alice.png');
		$person->setIcon($icon);

		$account = $person->exportAsLocal();

		$this->assertSame('https://cloud.example.org/apps/social/media/abc123', $account['avatar']);
		$this->assertSame('https://cloud.example.org/apps/social/media/abc123', $account['avatar_static']);
	}

	public function testACachedRemoteIconOffersItsThumbnailAsTheSmallAvatar(): void {
		$this->routerThatRefusesAnEmptyUuid();
		$icon = new Document();
		$icon->setLocalCopy('aaaaaaaa-1111-4111-8111-111111111111')
			->setResizedCopy('bbbbbbbb-2222-4222-8222-222222222222')
			->setUrl('https://files.mastodon.social/avatars/bob.png');
		$person = new Person();
		$person->setPreferredUsername('bob')->setAccount('bob@mastodon.social');
		$person->setIcon($icon);

		$account = $person->exportAsLocal();

		$this->assertSame('https://cloud.example.org/social.MediaApi.mediaOpen/aaaaaaaa-1111-4111-8111-111111111111', $account['avatar'], 'Mastodon apps keep the original');
		$this->assertSame('https://cloud.example.org/social.MediaApi.mediaOpen/bbbbbbbb-2222-4222-8222-222222222222', $account['avatar_small']);
	}

	public function testTheSmallAvatarIsTheAvatarWhereThereIsNoThumbnail(): void {
		$this->routerThatRefusesAnEmptyUuid();
		$icon = new Document();
		$icon->setLocalCopy('aaaaaaaa-1111-4111-8111-111111111111')
			->setUrl('https://files.mastodon.social/avatars/bob.png');
		$remote = new Person();
		$remote->setPreferredUsername('bob')->setAccount('bob@mastodon.social');
		$remote->setIcon($icon);
		$account = $remote->exportAsLocal();
		$this->assertSame($account['avatar'], $account['avatar_small']);

		// still being fetched: the placeholder, for both
		$fetching = new Document();
		$fetching->setResizedCopy('bbbbbbbb-2222-4222-8222-222222222222')
			->setUrl('https://files.mastodon.social/avatars/carol.png');
		$carol = new Person();
		$carol->setPreferredUsername('carol')->setAccount('carol@mastodon.social');
		$carol->setIcon($fetching);
		$account = $carol->exportAsLocal();
		$this->assertTrue($account['avatar_default']);
		$this->assertSame($account['avatar'], $account['avatar_small']);

		// no icon at all
		$dave = new Person();
		$dave->setPreferredUsername('dave')->setAccount('dave@mastodon.social')
			->setAvatar('https://cloud.example.org/apps/social/media/dave');
		$this->assertSame('https://cloud.example.org/apps/social/media/dave', $dave->exportAsLocal()['avatar_small']);
	}

	/** The integrations draw what this instance serves, and nothing in place of an origin. */
	public function testTheServedAvatarIsNeverTheOrigin(): void {
		$this->routerThatRefusesAnEmptyUuid();
		$icon = new Image();
		$icon->setUrl('https://files.mastodon.social/avatars/bob.png');
		$bob = new Person();
		$bob->setPreferredUsername('bob')->setAccount('bob@mastodon.social');
		$bob->setIcon($icon);
		$this->assertSame('', $bob->servedAvatar($this->urlGenerator), 'not fetched yet');

		$icon->setLocalCopy('aaaaaaaa-1111-4111-8111-111111111111')
			->setResizedCopy('bbbbbbbb-2222-4222-8222-222222222222');
		$this->assertSame('https://cloud.example.org/social.MediaApi.mediaOpen/bbbbbbbb-2222-4222-8222-222222222222', $bob->servedAvatar($this->urlGenerator));

		$alice = new Person();
		$alice->setPreferredUsername('alice')->setLocal(true);
		$alice->setIcon((new Image())->setUrl('https://cloud.example.org/index.php/avatar/alice/128')->setLocalCopy(Document::COPY_LOCAL_AVATAR));
		$this->assertSame('https://cloud.example.org/social.Avatar.avatar/alice/128', $alice->servedAvatar($this->urlGenerator));

		$carol = new Person();
		$carol->setPreferredUsername('carol')->setAccount('carol@mastodon.social')
			->setAvatar('https://files.mastodon.social/avatars/carol.png');
		$this->assertSame('', $carol->servedAvatar($this->urlGenerator), 'no icon, nothing served');
	}

	public function testALocalAccountsSmallAvatarIsItsAvatarRoute(): void {
		$this->routerThatRefusesAnEmptyUuid();
		$icon = new Image();
		$icon->setUrl('https://cloud.example.org/index.php/avatar/alice/128');
		$icon->setLocalCopy(Document::COPY_LOCAL_AVATAR);
		$person = new Person();
		$person->setPreferredUsername('alice')->setLocal(true);
		$person->setIcon($icon);

		$account = $person->exportAsLocal();

		$this->assertSame($account['avatar'], $account['avatar_small']);
	}

	/** The router refuses an empty route parameter, as the real one does. */
	private function routerThatRefusesAnEmptyUuid(): void {
		$this->urlGenerator->method('linkToRouteAbsolute')->willReturnCallback(
			function (string $route, array $parameters): string {
				if (($parameters['uuid'] ?? null) === '') {
					throw new \InvalidArgumentException('Parameter "uuid" for route "' . $route . '" must match');
				}

				return 'https://cloud.example.org/' . $route . '/' . implode('/', $parameters);
			}
		);
		$this->urlGenerator->method('imagePath')
			->willReturnCallback(static fn (string $app, string $file): string => '/apps/' . $app . '/img/' . $file);
		$this->urlGenerator->method('getAbsoluteURL')
			->willReturnCallback(fn (string $path): string => 'https://cloud.example.org' . $path);
	}

	/** Forgets the users `Person` looked up, which it keeps for the process. */
	private function forgetUserIds(): void {
		foreach (['userIds', 'userIdsWanted'] as $property) {
			(new \ReflectionProperty(Person::class, $property))->setValue(null, []);
		}
	}

	private function signedIn(bool $signedIn): void {
		$session = $this->createStub(IUserSession::class);
		$session->method('getUser')->willReturn($signedIn ? $this->createStub(IUser::class) : null);
		\OC::$server->register(IUserSession::class, $session);
	}

	/**
	 * The username is chosen when the account is made and need not be the
	 * user id. The face was drawn by the username, which is another
	 * Nextcloud user's or nobody's, and the client had no other name to
	 * draw it or link the Nextcloud profile page by.
	 */
	public function testALocalAccountNamedApartFromItsLoginIsDrawnByItsNextcloudUser(): void {
		$this->routerThatRefusesAnEmptyUuid();
		$this->signedIn(true);
		$person = new Person();
		$person->setPreferredUsername('aloha_al')->setUserId('alice')->setLocal(true);

		$account = $person->exportAsLocal();

		$this->assertSame('alice', $account['nextcloud_user']);
		$this->assertSame('https://cloud.example.org/social.Avatar.avatar/aloha_al/128', $account['avatar']);
	}

	/** A visitor is not told a login the account was named apart from. */
	public function testAVisitorIsNotToldTheLoginOfAnAccountNamedApartFromIt(): void {
		$this->routerThatRefusesAnEmptyUuid();
		$this->signedIn(false);
		$apart = new Person();
		$apart->setPreferredUsername('aloha_al')->setUserId('alice')->setLocal(true);
		$same = new Person();
		$same->setPreferredUsername('bob')->setUserId('bob')->setLocal(true);

		$account = $apart->exportAsLocal();

		$this->assertNull($account['nextcloud_user']);
		// the face is drawn by the username, which is public anyway
		$this->assertSame('https://cloud.example.org/social.Avatar.avatar/aloha_al/128', $account['avatar']);
		// nothing is given away where the login is the username anyway
		$this->assertSame('bob', $same->exportAsLocal()['nextcloud_user']);
	}

	/** The cached copy carries no user id: it is asked of the account's own row. */
	public function testTheCachedCopyOfALocalAccountIsToldItsNextcloudUser(): void {
		$this->forgetUserIds();
		$this->routerThatRefusesAnEmptyUuid();
		$this->signedIn(true);
		$actors = $this->createMock(ActorsRequest::class);
		$actors->expects($this->once())->method('userIdsOf')->with(['cached_al'])->willReturn(['cached_al' => 'carol']);
		\OC::$server->register(ActorsRequest::class, $actors);
		$person = new Person();
		$person->setPreferredUsername('cached_al')->setLocal(true);

		$this->assertSame('carol', $person->exportAsLocal()['nextcloud_user']);
		// and once: a page of posts names the same author many times
		$this->assertSame('carol', $person->nextcloudUser());
	}

	/**
	 * A page of posts is read in one query and then exported author by
	 * author: the users of every local author it read are asked for at once,
	 * and a username nobody holds is not asked for again.
	 */
	public function testTheUsersOfAPageOfCachedLocalAccountsAreAskedForInOneQuery(): void {
		$this->forgetUserIds();
		$this->signedIn(true);
		$actors = $this->createMock(ActorsRequest::class);
		$actors->expects($this->once())->method('userIdsOf')
			->with($this->callback(static function (array $usernames): bool {
				sort($usernames);

				return $usernames === ['cached_a', 'cached_b', 'cached_gone'];
			}))
			->willReturn(['cached_a' => 'anna', 'cached_b' => 'bert']);
		\OC::$server->register(ActorsRequest::class, $actors);

		$page = array_map(static function (string $username): Person {
			$person = new Person();
			$person->importFromDatabase(['preferred_username' => $username, 'local' => 1]);

			return $person;
		}, ['cached_a', 'cached_b', 'cached_gone', 'cached_a']);

		$this->assertSame(
			['anna', 'bert', null, 'anna'],
			array_map(static fn (Person $person): ?string => $person->nextcloudUser(), $page)
		);
		$this->assertNull($page[2]->nextcloudUser());
	}

	public function testOnlyALocalPersonHasANextcloudUser(): void {
		$this->signedIn(true);
		$team = new Person();
		$team->setPreferredUsername('crew')->setUserId('team/crew')->setLocal(true);
		$channel = new Person();
		$channel->setPreferredUsername('clips')->setUserId('channel/clips')->setLocal(true);
		$remote = new Person();
		$remote->setPreferredUsername('alice')->setUserId('alice');

		$this->assertNull($team->nextcloudUser());
		$this->assertNull($channel->nextcloudUser());
		$this->assertNull($remote->nextcloudUser());
	}

	/**
	 * Removing or renaming an avatar leaves the account's icon without a local
	 * copy until the cache job runs. Building its address with an empty uuid
	 * threw, and the account answered 500 everywhere it appeared: its own
	 * profile, sign-in, update_credentials after a name change, its posts.
	 */
	public function testALocalIconWithNoCopyYetShowsNextcloudsOwnAvatar(): void {
		$this->routerThatRefusesAnEmptyUuid();
		$person = $this->localActor();
		$person->setUserId('alice')->setLocal(true);
		$icon = new Image();
		$icon->setUrl('https://cloud.example.org/index.php/avatar/alice/128');
		$person->setIcon($icon);

		$account = $person->exportAsLocal();

		$this->assertSame('https://cloud.example.org/social.Avatar.avatar/alice/128', $account['avatar']);
		$this->assertSame($account['avatar'], $account['avatar_static']);
	}

	/**
	 * An icon stored with Nextcloud's own avatar route names the login. It is
	 * published, to a visitor and on the wire, as this app's avatar route of
	 * the username, keeping the picture's version.
	 */
	public function testALocalAvatarStoredUnderTheLoginIsPublishedUnderTheUsername(): void {
		$this->routerThatRefusesAnEmptyUuid();
		$this->signedIn(false);
		$person = new Person();
		$person->setPreferredUsername('sunflower')->setUserId('jane.doe')->setLocal(true);
		$icon = new Image();
		$icon->setUrl('https://cloud.example.org/index.php/avatar/jane.doe/128?v=7');
		$icon->setLocalCopy(Document::COPY_LOCAL_AVATAR);
		$icon->setMediaType('image/png');
		$person->setIcon($icon);

		$account = $person->exportAsLocal();
		$actor = $person->exportAsActivityPub();

		$this->assertSame('https://cloud.example.org/social.Avatar.avatar/sunflower/128/7', $account['avatar']);
		$this->assertSame($account['avatar'], $account['avatar_static']);
		$this->assertSame($account['avatar'], $actor['icon']['url']);
		// what the PeerTube API, the directory and the dashboard read
		$this->assertSame($account['avatar'], $person->getAvatar());
		$this->assertStringNotContainsString('jane.doe', json_encode([$account, $actor]));
	}

	/** The origin is not offered in its place: that hands the reader's address to another server. */
	public function testARemoteIconWithNoCopyYetShowsTheAppIcon(): void {
		$this->routerThatRefusesAnEmptyUuid();
		$person = new Person();
		$person->setPreferredUsername('bob')->setAccount('bob@mastodon.social');
		$icon = new Image();
		$icon->setUrl('https://files.mastodon.social/avatars/bob.png');
		$person->setIcon($icon);

		$this->assertSame(
			'https://cloud.example.org/apps/social/img/social.svg', $person->exportAsLocal()['avatar']
		);
	}

	public function testImportFromLocalReadsAMastodonAccount(): void {
		$person = new Person();

		$person->importFromLocal([
			'id' => '31',
			'username' => 'alice',
			'acct' => '@alice@mastodon.social',
			'display_name' => 'Alice W.',
			'locked' => 'true',
			'bot' => false,
			'discoverable' => true,
			'note' => '<p>bio</p>',
			'url' => 'https://mastodon.social/@alice',
			'avatar' => 'https://files.mastodon.social/avatars/alice.png',
			'header' => 'https://files.mastodon.social/headers/alice.jpg',
			'followers_count' => 10,
			'following_count' => 5,
			'statuses_count' => 42,
			'last_status_at' => '2024-05-01',
			'created_at' => '2019-01-01T00:00:00.000Z',
			'source' => ['privacy' => 'private', 'sensitive' => false, 'language' => 'de'],
		]);

		$this->assertSame(31, $person->getNid());
		$this->assertSame('https://mastodon.social/@alice', $person->getId());
		$this->assertSame('alice', $person->getPreferredUsername());
		$this->assertSame('alice@mastodon.social', $person->getAccount());
		$this->assertSame('Alice W.', $person->getDisplayName());
		$this->assertTrue($person->isLocked());
		$this->assertFalse($person->isBot());
		$this->assertTrue($person->isDiscoverable());
		$this->assertSame('<p>bio</p>', $person->getDescription());
		$this->assertSame('private', $person->getPrivacy());
		$this->assertFalse($person->isSensitive());
		$this->assertSame('de', $person->getLanguage());
		$this->assertSame(1546300800, $person->getCreation());
		$this->assertSame(
			['followers' => 10, 'following' => 5, 'post' => 42, 'last_post_creation' => '2024-05-01'],
			$person->getDetails('count')
		);
	}

	public function testImportWithoutManuallyApprovesFollowersLeavesTheAccountUnlocked(): void {
		$document = $this->mastodonActor();
		unset($document['manuallyApprovesFollowers']);

		$person = new Person();
		$person->import($document);

		$this->assertFalse($person->isLocked());
	}

	public function testLockedRoundTripsThroughTheActivityPubExport(): void {
		$person = new Person();
		$person->setId('https://social.example/@alice');
		$person->setLocked(true);

		$exported = $person->exportAsActivityPub();
		$this->assertTrue($exported['manuallyApprovesFollowers']);

		$copy = new Person();
		$copy->import(json_decode(json_encode($exported), true));
		$this->assertTrue($copy->isLocked());
	}

	public function testImportFromDatabaseReadsTheLockedColumn(): void {
		$person = new Person();
		$person->importFromDatabase(['id' => 'https://social.example/@alice', 'locked' => 1]);

		$this->assertTrue($person->isLocked());
	}

	public function testImportFromDatabaseReadsLockedFromTheCachedSource(): void {
		$person = new Person();
		$person->importFromDatabase([
			'id' => 'https://mastodon.social/users/alice',
			'source' => '{"manuallyApprovesFollowers":true}',
		]);

		$this->assertTrue($person->isLocked(), 'cache actor rows carry the flag in their source document');
	}

	public function testProfileFieldsRoundTripThroughTheActivityPubExport(): void {
		$person = new Person();
		$person->setId('https://social.example/@alice');
		$person->setFields([
			['name' => 'Website', 'value' => 'https://example.org'],
			['name' => 'Pronouns', 'value' => 'they/them'],
		]);

		$exported = $person->exportAsActivityPub();
		$this->assertSame([
			['type' => 'PropertyValue', 'name' => 'Website', 'value' => 'https://example.org'],
			['type' => 'PropertyValue', 'name' => 'Pronouns', 'value' => 'they/them'],
		], $exported['attachment']);

		$copy = new Person();
		$copy->import(json_decode(json_encode($exported), true));
		$this->assertSame($person->getFields(), $copy->getFields());
	}

	public function testSetFieldsDropsIncompleteEntriesAndCapsAtFour(): void {
		$person = new Person();
		$person->setFields([
			['name' => ' Website ', 'value' => ' https://example.org '],
			['name' => 'no value', 'value' => '  '],
			['value' => 'no name'],
			'not even an array',
			['name' => 'Two', 'value' => '2'],
			['name' => 'Three', 'value' => '3'],
			['name' => 'Four', 'value' => '4'],
			['name' => 'Five', 'value' => '5'],
		]);

		$fields = $person->getFields();
		$this->assertCount(4, $fields);
		$this->assertSame(['name' => 'Website', 'value' => 'https://example.org'], $fields[0]);
		$this->assertSame('Four', $fields[3]['name'], 'the fifth complete entry is dropped');
	}

	public function testImportIgnoresNonPropertyValueAttachments(): void {
		$person = new Person();
		$person->import([
			'id' => 'https://mastodon.social/users/alice',
			'type' => 'Person',
			'preferredUsername' => 'alice',
			'attachment' => [
				['type' => 'Document', 'url' => 'https://mastodon.social/media/1.png'],
				['type' => 'PropertyValue', 'name' => 'Website', 'value' => '<a href="https://example.org">example.org</a>'],
			],
		]);

		$this->assertSame(
			[['name' => 'Website', 'value' => '<a href="https://example.org">example.org</a>']],
			$person->getFields()
		);
	}

	/**
	 * Objects where text and flags belong, as fuzzed actors had them: a
	 * field's name or value that is an object is no text, and a
	 * `manuallyApprovesFollowers` that is one is not a yes. Each used to be
	 * cast and warn "Array to string conversion".
	 */
	public function testAnObjectWhereAFieldOrAFlagBelongsReadsAsNothing(): void {
		$person = new Person();
		$person->import([
			'id' => 'https://mastodon.social/users/alice',
			'type' => 'Person',
			'preferredUsername' => 'alice',
			'manuallyApprovesFollowers' => ['ization' => 'htn'],
			'attachment' => [
				['type' => 'PropertyValue', 'name' => ['Website'], 'value' => 'https://example.org'],
				['type' => 'PropertyValue', 'name' => 'Pronouns', 'value' => ['they' => 'them']],
			],
		]);

		$this->assertFalse($person->isLocked());
		$this->assertSame([], $person->getFields(), 'neither entry has both a name and a value');
	}

	public function testProfileFieldsSurviveTheActorCacheViaTheSource(): void {
		$person = new Person();
		$person->importFromDatabase([
			'id' => 'https://mastodon.social/users/alice',
			'source' => json_encode(['attachment' => [
				['type' => 'PropertyValue', 'name' => 'Website', 'value' => 'https://example.org'],
			]]),
		]);

		$this->assertSame([['name' => 'Website', 'value' => 'https://example.org']], $person->getFields());
	}

	public function testTheFieldsColumnOfTheActorRowWins(): void {
		$person = new Person();
		$person->importFromDatabase([
			'id' => 'https://social.example/@alice',
			'source' => json_encode(['attachment' => [
				['type' => 'PropertyValue', 'name' => 'Stale', 'value' => 'from the cache'],
			]]),
			'fields' => json_encode([['name' => 'Fresh', 'value' => 'from the actor row']]),
		]);

		$this->assertSame([['name' => 'Fresh', 'value' => 'from the actor row']], $person->getFields());
	}

	public function testFieldsReachTheAccountEntityWithAVerifiedAtKey(): void {
		$person = new Person();
		$person->setFields([['name' => 'Website', 'value' => 'https://example.org']]);

		$exported = $person->exportAsLocal();
		$this->assertSame(
			[['name' => 'Website', 'value' => 'https://example.org', 'verified_at' => null]],
			$exported['fields']
		);
		$this->assertSame(
			[['name' => 'Website', 'value' => 'https://example.org']],
			$person->exportSourceAsLocal()['fields']
		);
	}

	/**
	 * `source` carries `follow_requests_count`, which is how many people are
	 * waiting on an account's approval — nobody's business but that account's.
	 * It used to come out of `exportAsLocal()`, so every Account this app
	 * emitted carried it: somebody else's profile, a search result, a page of
	 * followers, and an anonymous read of any of them.
	 */
	public function testSourceIsNotPartOfAnOrdinaryAccountEntity(): void {
		$person = new Person();
		$person->setId('https://cloud.example.org/apps/social/@alice');
		$person->setLocal(true);
		$person->setDetailInt('count.follow_requests', 7);

		$this->assertArrayNotHasKey('source', $person->exportAsLocal());
		$this->assertSame(7, $person->exportSourceAsLocal()['follow_requests_count']);
	}

	public function testCustomEmojiInTheDisplayNameReachTheAccountEntity(): void {
		$person = new Person();
		$person->import([
			'id' => 'https://mastodon.social/users/alice',
			'type' => 'Person',
			'preferredUsername' => 'alice',
			'name' => 'Alice :verified:',
			'tag' => [
				['type' => 'Emoji', 'name' => ':verified:', 'icon' => ['url' => 'https://mastodon.social/emoji/verified.png']],
			],
		]);

		$this->assertSame('verified', $person->getEmojis()[0]['shortcode']);
		$served = [['shortcode' => 'verified', 'url' => 'https://cloud.example.org/apps/social/media/c0b1', 'static_url' => 'https://cloud.example.org/apps/social/media/c0b1', 'visible_in_picker' => false]];
		$emojis = $this->createMock(RemoteEmojiService::class);
		$emojis->expects($this->once())->method('served')
			->with('https://mastodon.social/users/alice', $person->getEmojis())
			->willReturn($served);
		\OC::$server->register(RemoteEmojiService::class, $emojis);

		$this->assertSame($served, $person->exportAsLocal()['emojis'], 'the copies served here, never mastodon.social\'s pictures');
	}

	public function testARemoteAccountHasNoEmojiWhereNoCopyCanBeAskedFor(): void {
		$person = new Person();
		$person->import([
			'id' => 'https://mastodon.social/users/alice',
			'type' => 'Person',
			'preferredUsername' => 'alice',
			'tag' => [
				['type' => 'Emoji', 'name' => ':verified:', 'icon' => ['url' => 'https://mastodon.social/emoji/verified.png']],
			],
		]);

		$this->assertSame([], $person->exportAsLocal()['emojis']);
	}

	public function testCustomEmojiSurviveTheActorCacheViaTheSource(): void {
		$person = new Person();
		$person->importFromDatabase([
			'id' => 'https://mastodon.social/users/alice',
			'source' => json_encode(['tag' => [
				['type' => 'Emoji', 'name' => ':verified:', 'icon' => ['url' => 'https://mastodon.social/emoji/verified.png']],
			]]),
		]);

		$this->assertSame('verified', $person->getEmojis()[0]['shortcode']);
	}

	public function testImportFromDatabaseReadsTheActorRow(): void {
		$person = new Person();

		$person->importFromDatabase([
			'nid' => 3,
			'id' => 'https://mastodon.social/users/alice',
			'type' => 'Person',
			'preferred_username' => 'alice',
			'user_id' => '',
			'name' => 'Alice',
			'summary' => '<p onclick="x()">bio</p>',
			'account' => 'alice@mastodon.social',
			'public_key' => self::PEM,
			'private_key' => '',
			'inbox' => 'https://mastodon.social/users/alice/inbox',
			'outbox' => 'https://mastodon.social/users/alice/outbox',
			'followers' => 'https://mastodon.social/users/alice/followers',
			'following' => 'https://mastodon.social/users/alice/following',
			'shared_inbox' => 'https://mastodon.social/inbox',
			'featured' => '',
			'details' => '{"count":{"followers":10}}',
			'creation' => '2019-01-01 00:00:00',
			'deleted' => '',
			'source' => '{"image":{"url":"https://files.mastodon.social/headers/alice.jpg"}}',
		]);

		$this->assertSame(3, $person->getNid());
		$this->assertSame('alice', $person->getPreferredUsername());
		$this->assertSame('Alice', $person->getName());
		$this->assertSame('<p>bio</p>', $person->getDescription());
		$this->assertSame('alice@mastodon.social', $person->getAccount());
		$this->assertSame(self::PEM, $person->getPublicKey());
		$this->assertSame('https://mastodon.social/inbox', $person->getSharedInbox());
		$this->assertSame(10, $person->getDetails('count')['followers']);
		$this->assertSame(1546300800, $person->getCreation());
		$this->assertSame(0, $person->getDeleted());
		$this->assertSame('https://files.mastodon.social/headers/alice.jpg', $person->getHeader(), 'header comes from the stored source');
	}

	public function testImportFromDatabaseParsesTheStoredDeletionTime(): void {
		$person = new Person();

		$person->importFromDatabase([
			'id' => 'https://mastodon.social/users/alice',
			'deleted' => '2019-01-01 00:00:00',
		]);

		$this->assertSame(1546300800, $person->getDeleted(), 'the stored time, not the current one');
	}

	/**
	 * The columns are written in UTC; read in another zone, a cached actor's
	 * `created_at` moved by that zone's offset.
	 */
	public function testImportFromDatabaseReadsTheStoredTimesAsUtcWhateverTheZone(): void {
		date_default_timezone_set('America/Los_Angeles');
		$person = new Person();

		$person->importFromDatabase([
			'id' => 'https://mastodon.social/users/alice',
			'creation' => '2019-01-01 00:00:00',
			'deleted' => '2019-01-02 00:00:00',
		]);

		$this->assertSame(1546300800, $person->getCreation());
		$this->assertSame(1546387200, $person->getDeleted());
	}

	// --- discoverable / indexable ---------------------------------------

	public function testImportReadsDiscoverableAndIndexable(): void {
		$actor = $this->mastodonActor();
		$actor['indexable'] = true;

		$person = new Person();
		$person->import($actor);

		$this->assertTrue($person->isDiscoverable(), 'Mastodon says the profile may be listed in directories');
		$this->assertTrue($person->isIndexable(), 'Mastodon says the posts may be full-text indexed');
	}

	public function testImportWithoutTheFlagsOrWithNullLeavesThemOff(): void {
		$actor = $this->mastodonActor();
		// Mastodon serialises an unset preference as null, not as false
		$actor['discoverable'] = null;
		unset($actor['indexable']);

		$person = new Person();
		$person->import($actor);

		$this->assertFalse($person->isDiscoverable());
		$this->assertFalse($person->isIndexable());
	}

	public function testTheFlagsAreAlwaysOnTheActorDocument(): void {
		$export = $this->localActor()->exportAsActivityPub();

		$this->assertFalse($export['discoverable'], 'opt-in: off until the user asks');
		$this->assertFalse($export['indexable']);

		$person = $this->localActor();
		$person->setDiscoverable(true)->setIndexable(true);
		$export = $person->exportAsActivityPub();

		$this->assertTrue($export['discoverable']);
		$this->assertTrue($export['indexable']);
	}

	public function testTheFlagsRoundTripThroughTheActivityPubExport(): void {
		$person = $this->localActor();
		$person->setDiscoverable(true)->setIndexable(true);

		$copy = new Person();
		$copy->import(json_decode(json_encode($person->exportAsActivityPub()), true));

		$this->assertTrue($copy->isDiscoverable());
		$this->assertTrue($copy->isIndexable());
	}

	public function testImportFromDatabaseReadsTheFlagColumnsOfTheActorRow(): void {
		$person = new Person();
		$person->importFromDatabase([
			'id' => 'https://social.example/@alice',
			'discoverable' => 1,
			'indexable' => 1,
		]);

		$this->assertTrue($person->isDiscoverable());
		$this->assertTrue($person->isIndexable());
	}

	public function testImportFromDatabaseReadsTheFlagsFromTheCachedSource(): void {
		$person = new Person();
		$person->importFromDatabase([
			'id' => 'https://mastodon.social/users/alice',
			'source' => '{"discoverable":true,"indexable":true}',
		]);

		$this->assertTrue($person->isDiscoverable(), 'cache actor rows carry the flag in their source document');
		$this->assertTrue($person->isIndexable());
	}

	public function testIndexableReachesTheAccountEntity(): void {
		$person = new Person();
		$this->assertFalse($person->exportAsLocal()['indexable']);

		$person->setIndexable(true);
		$this->assertTrue($person->exportAsLocal()['indexable']);
	}

	public function testImportFromLocalReadsIndexable(): void {
		$person = new Person();
		$person->importFromLocal(['id' => '1', 'username' => 'alice', 'indexable' => true]);

		$this->assertTrue($person->isIndexable());
	}

	// --- alsoKnownAs / movedTo -------------------------------------------

	public function testAlsoKnownAsIsReadFromTheActorRowColumn(): void {
		$person = new Person();
		$person->importFromDatabase([
			'id' => 'https://social.example/@alice',
			'also_known_as' => '["https://old.example/users/alice"]',
		]);

		$this->assertSame(['https://old.example/users/alice'], $person->getAlsoKnownAs());
	}

	public function testAnUnreadableAlsoKnownAsColumnIsIgnored(): void {
		$person = new Person();
		$person->importFromDatabase([
			'id' => 'https://social.example/@alice',
			'also_known_as' => 'not json',
		]);

		$this->assertSame([], $person->getAlsoKnownAs());
	}

	public function testImportReadsMovedTo(): void {
		$actor = $this->mastodonActor();
		$actor['movedTo'] = 'https://new.example/users/alice';

		$person = new Person();
		$person->import($actor);

		$this->assertSame('https://new.example/users/alice', $person->getMovedTo());
	}

	public function testImportWithoutMovedToLeavesItEmpty(): void {
		$person = new Person();
		$person->import($this->mastodonActor());

		$this->assertSame('', $person->getMovedTo());
	}

	public function testMovedToIsExportedOnlyWhenSet(): void {
		$person = $this->localActor();
		$this->assertArrayNotHasKey('movedTo', $person->exportAsActivityPub());

		$person->setMovedTo('https://new.example/users/alice');
		$this->assertSame('https://new.example/users/alice', $person->exportAsActivityPub()['movedTo']);
	}

	public function testMovedToSurvivesTheActorCache(): void {
		$person = new Person();
		$person->importFromDatabase([
			'id' => 'https://mastodon.social/users/alice',
			'source' => '{"movedTo":"https://new.example/users/alice"}',
		]);

		$this->assertSame('https://new.example/users/alice', $person->getMovedTo());
	}

	public function testMovedToIsReadFromTheActorRowColumn(): void {
		$person = new Person();
		$person->importFromDatabase([
			'id' => 'https://social.example/@alice',
			'moved_to' => 'https://new.example/users/alice',
		]);

		$this->assertSame('https://new.example/users/alice', $person->getMovedTo());
	}

	public function testAnAccountThatHasNotMovedHasNoMovedEntry(): void {
		$this->assertArrayNotHasKey('moved', (new Person())->exportAsLocal());
	}

	public function testMovedIsTheResolvedTargetAccountWhenKnown(): void {
		$target = new Person();
		$target->setNid(7)
			->setId('https://new.example/users/alice')
			->setPreferredUsername('alice')
			->setAccount('alice@new.example');

		$person = new Person();
		$person->setMovedTo($target->getId());
		$person->setMovedToActor($target);

		$moved = $person->exportAsLocal()['moved'];
		$this->assertSame('7', $moved['id']);
		$this->assertSame('alice@new.example', $moved['acct']);
		$this->assertSame('https://new.example/users/alice', $moved['url']);
	}

	public function testMovedIsDerivedFromTheTargetIdWhenTheTargetIsNotCached(): void {
		$person = new Person();
		$person->setMovedTo('https://new.example/users/alice');

		$moved = $person->exportAsLocal()['moved'];
		$this->assertSame('https://new.example/users/alice', $moved['url']);
		$this->assertSame('alice', $moved['username']);
		$this->assertSame('alice@new.example', $moved['acct']);
		$this->assertArrayHasKey('display_name', $moved, 'a full account entity, so a strict client does not choke');
		$this->assertArrayNotHasKey('moved', $moved, 'the stub does not chain');
	}

	public function testMovedNeverChainsPastTheFirstTarget(): void {
		$target = new Person();
		$target->setId('https://new.example/users/alice')->setMovedTo('https://newer.example/users/alice');

		$person = new Person();
		$person->setMovedTo($target->getId());
		$person->setMovedToActor($target);

		$this->assertArrayNotHasKey('moved', $person->exportAsLocal()['moved']);
	}

	public function testImportFromLocalReadsMovedFromTheTargetUrl(): void {
		$person = new Person();
		$person->importFromLocal([
			'id' => '1',
			'username' => 'alice',
			'moved' => ['id' => '9', 'url' => 'https://new.example/users/alice', 'acct' => 'alice@new.example'],
		]);

		$this->assertSame('https://new.example/users/alice', $person->getMovedTo());
	}

	// --- the bio -------------------------------------------------------

	/** A local actor as `ActorsRequestBuilder::parseActorsSelectSql()` hands it over. */
	private function localActorWithBio(string $storedBio): Person {
		$person = $this->localActor();
		// the order parseActorsSelectSql() uses: the row first, then the flag,
		// because a local actor row has no `local` column to carry it
		$person->importFromDatabase(['summary' => $storedBio]);
		$person->setLocal(true);

		return $person;
	}

	public function testALocalBioIsStoredAsPlainTextAndLeavesAsHtml(): void {
		$person = $this->localActorWithBio('I keep bees & goats.');

		$this->assertSame(
			'<p>I keep bees &amp; goats.</p>',
			$person->exportAsActivityPub()['summary'],
			'summary is HTML on the wire, so an & of the stored text has to be escaped'
		);
		$account = $person->exportAsLocal();
		$this->assertSame('<p>I keep bees &amp; goats.</p>', $account['note'], 'note is HTML, the client feeds it to v-html');
		$this->assertSame(
			'I keep bees & goats.',
			$person->exportSourceAsLocal()['note'],
			'source.note is the plain text a client puts back in its edit box'
		);
	}

	public function testALocalBioKeepsItsParagraphsAndLineBreaks(): void {
		$person = $this->localActorWithBio("Beekeeper.\nGoatherd.\n\nHe/him");

		$this->assertSame(
			'<p>Beekeeper.<br />Goatherd.</p><p>He/him</p>',
			$person->exportAsActivityPub()['summary']
		);
	}

	public function testAnEmptyLocalBioIsNotSentAtAll(): void {
		$person = $this->localActorWithBio('');

		$this->assertArrayNotHasKey('summary', $person->exportAsActivityPub());
		$this->assertSame('', $person->exportAsLocal()['note']);
		$this->assertSame('', $person->exportSourceAsLocal()['note']);
	}

	public function testALocalBioSurvivesTheActorCacheWithoutBeingEscapedTwice(): void {
		$person = $this->localActorWithBio('I keep bees & goats.');
		// what ActorService::cacheLocalActor() stores: the rendered document in
		// `source`, the plain text in the `summary` column, `local` set
		$stored = json_encode($person->exportAsActivityPub());

		$cached = new Person();
		$cached->importFromDatabase([
			'id' => 'https://cloud.example.org/apps/social/@alice',
			'summary' => 'I keep bees & goats.',
			'local' => 1,
			'source' => $stored,
		]);

		$this->assertSame('<p>I keep bees &amp; goats.</p>', $cached->exportAsActivityPub()['summary']);
		$this->assertSame('I keep bees & goats.', $cached->exportSourceAsLocal()['note']);
	}

	public function testARemoteBioIsPassedThroughAsTheHtmlItArrivedAs(): void {
		$person = new Person();
		$person->importFromDatabase([
			'id' => 'https://mastodon.social/users/alice',
			'summary' => '<p>I keep <b>bees</b>.</p>',
		]);

		$this->assertSame(
			'<p>I keep <b>bees</b>.</p>',
			$person->exportAsLocal()['note'],
			'a remote bio already is HTML and was sanitized on import; it is never re-rendered'
		);
	}

	// the two rows this app draws rather than tabulates

	/**
	 * Neither is a field of its own, and deliberately so: a pronoun row is
	 * what people already write, it already federates as a `PropertyValue`,
	 * and a property only this app understood would be a pronoun nobody else
	 * could read. What is added is recognising the row it is in.
	 */
	public function testThePronounsAreReadOutOfTheRowPeopleWriteThemIn(): void {
		foreach (['Pronouns', 'pronouns', 'PRONOUNS', 'Pronouns:', ' Pronomen ', 'pronoms'] as $name) {
			$person = new Person();
			$person->setFields([['name' => $name, 'value' => 'she/her']]);

			$this->assertSame('she/her', $person->getPronouns(), $name . ' is a pronoun row');
		}
	}

	public function testTheWebsiteIsTheRowNamedForItElseTheFirstAddress(): void {
		$person = new Person();
		$person->setFields([['name' => 'Code', 'value' => 'https://git.example/alice'], ['name' => 'Homepage:', 'value' => 'https://alice.example']]);
		$this->assertSame('https://alice.example', $person->getWebsite());

		$person->setFields([['name' => 'Pronouns', 'value' => 'she/her'], ['name' => 'Code', 'value' => 'https://git.example/alice']]);
		$this->assertSame('https://git.example/alice', $person->getWebsite(), 'the first address when no row is named for it');

		$person->setFields([['name' => 'Website', 'value' => 'somewhere nice'], ['name' => 'Mood', 'value' => 'javascript:alert(1)']]);
		$this->assertSame('', $person->getWebsite(), 'only an address is a website');
	}

	public function testABlueskyAppSetsThePronounAndWebsiteRowsAndLeavesTheRest(): void {
		$fields = [['name' => 'Pronouns', 'value' => 'she/her'], ['name' => 'Mastodon', 'value' => 'https://mastodon.example/@alice']];

		$this->assertSame(
			[['name' => 'Pronouns', 'value' => 'they/them'], ['name' => 'Mastodon', 'value' => 'https://mastodon.example/@alice'], ['name' => 'Website', 'value' => 'https://alice.example']],
			Person::withProfileRows($fields, 'they/them', 'https://alice.example'),
		);
		$this->assertSame([['name' => 'Mastodon', 'value' => 'https://mastodon.example/@alice']], Person::withProfileRows($fields, '', null), 'cleared is taken away');
		$this->assertSame($fields, Person::withProfileRows($fields, null, null), 'not said is left alone');

		$full = [['name' => 'A', 'value' => '1'], ['name' => 'B', 'value' => '2'], ['name' => 'C', 'value' => '3'], ['name' => 'D', 'value' => '4']];
		$this->assertSame($full, Person::withProfileRows($full, 'she/her', null), 'four rows are all a profile has');
	}

	public function testARowThatIsNotAboutPronounsIsNotReadAsOne(): void {
		$person = new Person();
		$person->setFields([['name' => 'Website', 'value' => 'https://alice.example']]);

		$this->assertSame('', $person->getPronouns());
	}

	/**
	 * A sentence in the wrong row would push the name off its own line, so it
	 * stays in the table where a sentence belongs.
	 */
	public function testASentenceInThePronounRowIsLeftInTheTable(): void {
		$person = new Person();
		$person->setFields([[
			'name' => 'Pronouns',
			'value' => 'whatever you like, I am really not fussed about it either way',
		]]);

		$this->assertSame('', $person->getPronouns());
	}

	/**
	 * The support row is drawn as a button, and a button is a stronger
	 * invitation than a row in a table — so only an address a reader would
	 * expect to be a link is drawn as one.
	 */
	public function testOnlyAnHttpsAddressBecomesASupportButton(): void {
		$cases = [
			'https://liberapay.com/alice' => 'https://liberapay.com/alice',
			'http://liberapay.com/alice' => '',
			'javascript:alert(1)' => '',
			'liberapay.com/alice' => '',
			'ask me' => '',
		];

		foreach ($cases as $value => $expected) {
			$person = new Person();
			$person->setFields([['name' => 'Support', 'value' => $value]]);

			$this->assertSame($expected, $person->getSupportLink(), $value);
		}
	}

	/** Both travel as ordinary fields as well, because that is what everybody else reads. */
	public function testBothAreSentBesideTheFieldsRatherThanInsteadOfThem(): void {
		$person = new Person();
		$person->setLocal(true);
		$person->setFields([
			['name' => 'Pronouns', 'value' => 'they/them'],
			['name' => 'Donate', 'value' => 'https://liberapay.com/alice'],
		]);

		$exported = $person->exportAsLocal();

		$this->assertSame('they/them', $exported['pronouns']);
		$this->assertSame('https://liberapay.com/alice', $exported['support_link']);
		$this->assertCount(2, $exported['fields'], 'and still in the table every other network reads');
	}

	/**
	 * The counters live in their own columns so that one can be moved without
	 * recomputing the other two, and `details` is still what is read — so the
	 * row's columns have to be laid over the JSON wherever an actor is parsed.
	 * The overlay used to live in one of the two query builders that do that,
	 * and that one did not select the columns: every profile showed whatever
	 * the cron's last walk had written, so a post count did not move when you
	 * posted.
	 */
	public function testTheStoredCountersAreLaidOverTheDetailsJson(): void {
		$person = new Person();

		$person->importFromDatabase([
			'id' => 'https://cloud.example/@alice',
			'details' => ['count' => ['followers' => 1, 'following' => 2, 'post' => 3]],
			'count_followers' => 10,
			'count_following' => 20,
			'count_posts' => 30,
		]);

		$this->assertSame(
			['followers' => 10, 'following' => 20, 'post' => 30], $person->getDetails('count')
		);
	}

	/** `-1` is "never counted", and leaves the JSON to say what it says. */
	public function testAnUncountedRowIsLeftToTheJson(): void {
		$person = new Person();

		$person->importFromDatabase([
			'id' => 'https://cloud.example/@alice',
			'details' => ['count' => ['followers' => 1, 'following' => 2, 'post' => 3]],
			'count_followers' => -1,
			'count_following' => -1,
			'count_posts' => -1,
		]);

		$this->assertSame(
			['followers' => 1, 'following' => 2, 'post' => 3], $person->getDetails('count')
		);
	}

	/** The local actor table has no such columns, and is unharmed by that. */
	public function testARowWithoutTheColumnsIsLeftAlone(): void {
		$person = new Person();

		$person->importFromDatabase([
			'id' => 'https://cloud.example/@alice',
			'details' => ['count' => ['followers' => 1]],
		]);

		$this->assertSame(['followers' => 1], $person->getDetails('count'));
	}
	public function testALocalFieldGoesOutAsHtmlWithAnAddressLinkedRelMe(): void {
		$person = new Person();
		$person->setId('https://social.example/@alice');
		$person->setLocal(true);
		$person->setFields([
			['name' => 'Website', 'value' => 'https://alice.example/?a=1&b=2'],
			['name' => 'Motto', 'value' => 'a <b> & c'],
			['name' => 'Not a link', 'value' => 'see https://alice.example'],
		]);

		$values = array_column($person->exportAsActivityPub()['attachment'], 'value');

		$this->assertSame([
			'<a href="https://alice.example/?a=1&amp;b=2" target="_blank" rel="nofollow noopener noreferrer me" translate="no">https://alice.example/?a=1&amp;b=2</a>',
			'a &lt;b&gt; &amp; c',
			'see https://alice.example',
		], $values);
	}

	public function testARemoteFieldIsServedAsSanitisedHtml(): void {
		$person = new Person();
		$person->setId('https://remote.example/users/bob');
		$person->setFields([['name' => 'Web', 'value' => '<a href="https://bob.example" rel="me">bob.example</a>']]);

		$this->assertSame(
			'<a href="https://bob.example" rel="nofollow noopener noreferrer" target="_blank">bob.example</a>',
			$person->exportAsActivityPub()['attachment'][0]['value']
		);
	}

	/**
	 * A remote field's name is plain text and its value HTML, as Mastodon's
	 * Account entity defines them: both come out of either export cleaned,
	 * and the verdict on a value is still found for it.
	 */
	public function testARemoteFieldsNameAndValueAreCleanedOnBothExports(): void {
		$this->routerThatRefusesAnEmptyUuid();
		$value = '<a href="https://bob.example" onclick="x()">bob.example</a><script>y()</script><img src="z" onerror="w()">';
		$person = new Person();
		$person->setId('https://remote.example/users/bob');
		$person->setPreferredUsername('bob')->setAccount('bob@remote.example');
		$person->setFields([['name' => '<b>Web</b>site', 'value' => $value]]);
		$person->setDetailArray('fields_verified', [$value => '2026-09-14T00:00:00+00:00']);

		$client = $person->exportAsLocal()['fields'][0];
		$wire = $person->exportAsActivityPub()['attachment'][0];

		foreach (['client' => $client, 'wire' => $wire] as $which => $field) {
			$this->assertSame('Website', $field['name'], $which);
			$this->assertStringContainsString('bob.example</a>', $field['value'], $which);
			foreach (['onclick', '<script', '<img', 'onerror'] as $needle) {
				$this->assertStringNotContainsString($needle, $field['value'], $which);
			}
		}
		$this->assertSame('2026-09-14T00:00:00+00:00', $client['verified_at']);
	}

	/**
	 * A local actor is served from its cached copy, whose `source` is the
	 * document it was served as, with the field values already rendered. Read
	 * back from there they are the values as typed, so they are rendered once
	 * on the wire and not a second time over the first rendering.
	 */
	public function testALocalFieldReadBackFromTheCacheIsRenderedOnce(): void {
		$typed = [
			['name' => 'Website', 'value' => 'https://alice.example/?a=1&b=2'],
			['name' => 'Motto', 'value' => 'a <b> & "c" \'d\''],
		];
		$person = new Person();
		$person->setId('https://social.example/@alice');
		$person->setLocal(true);
		$person->setFields($typed);
		$served = $person->exportAsActivityPub()['attachment'];

		$cached = new Person();
		$cached->importFromDatabase([
			'id' => 'https://social.example/@alice',
			'type' => 'Person',
			'local' => '1',
			'source' => json_encode($person, JSON_UNESCAPED_SLASHES),
		]);

		$this->assertSame($typed, $cached->getFields());
		$this->assertSame($served, $cached->exportAsActivityPub()['attachment']);
	}

	/** A cached copy written before values were rendered holds them as typed, and keeps them so. */
	public function testALocalFieldCachedUnrenderedIsReadAsItIs(): void {
		$cached = new Person();
		$cached->importFromDatabase([
			'id' => 'https://social.example/@alice',
			'type' => 'Person',
			'local' => '1',
			'source' => json_encode(['attachment' => [
				['type' => 'PropertyValue', 'name' => 'Maths', 'value' => 'a<b and b>c'],
				['type' => 'PropertyValue', 'name' => 'Website', 'value' => 'https://alice.example'],
			]]),
		]);

		$this->assertSame([
			['name' => 'Maths', 'value' => 'a<b and b>c'],
			['name' => 'Website', 'value' => 'https://alice.example'],
		], $cached->getFields());
	}

	/** @return iterable<string, array{string, bool}> */
	public static function channelOwners(): iterable {
		yield 'the account the channel names' => ['https://video.example/accounts/owner', true];
		yield 'another account of the same server' => ['https://video.example/accounts/mallory', false];
		yield 'the same name on another server' => ['https://other.example/accounts/owner', false];
		yield 'nobody' => ['', false];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('channelOwners')]
	public function testAChannelIsRunByTheAccountItNamesOnItsOwnServer(string $actorId, bool $runs): void {
		$channel = new Person();
		$channel->setId('https://video.example/video-channels/films');
		$channel->setAttributedToActors([
			['type' => Person::TYPE, 'id' => 'https://video.example/accounts/owner'],
			['type' => Person::TYPE, 'id' => 'https://other.example/accounts/owner'],
		]);

		$this->assertSame($runs, $channel->isRunBy($actorId));
	}
}
