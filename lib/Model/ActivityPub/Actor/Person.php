<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2018 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Model\ActivityPub\Actor;

use DateTime;
use DateTimeZone;
use Exception;
use JsonSerializable;
use OCA\Social\AP;
use OCA\Social\AppInfo\Application as SocialApp;
use OCA\Social\Db\ActorsRequest;
use OCA\Social\Exceptions\InvalidOriginException;
use OCA\Social\Exceptions\ItemUnknownException;
use OCA\Social\Exceptions\SocialAppConfigException;
use OCA\Social\Exceptions\UrlCloudException;
use OCA\Social\Model\ActivityPub\ACore;
use OCA\Social\Model\ActivityPub\Object\Document;
use OCA\Social\Model\ActivityPub\Object\Image;
use OCA\Social\Model\Details;
use OCA\Social\Model\ProfileLayout;
use OCA\Social\Security\HtmlSanitizer;
use OCA\Social\Service\ConfigService;
use OCA\Social\Service\VerificationService;
use OCA\Social\Tools\IQueryRow;
use OCA\Social\Traits\TDetails;
use OCP\IURLGenerator;
use OCP\IUserSession;
use OCP\Server;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Class Actor
 *
 * @package OCA\Social\Model\ActivityPub
 */
class Person extends ACore implements IQueryRow, JsonSerializable {
	use TDetails;

	public const TYPE = 'Person';

	/**
	 * The actor types the fediverse serves an automated account as, and which
	 * Mastodon reports as `bot`: a `Service` is a bot account, an `Application`
	 * is a server's own actor. Nothing else on the wire states it.
	 */
	private const BOT_TYPES = [Service::TYPE, Application::TYPE];

	/** what marks the id of the document caching a remote banner (`bannerDocumentId()`) */
	private const BANNER_FRAGMENT = '#banner-';

	public const LINK_VIEWER = 'viewer';
	public const LINK_REMOTE = 'remote';
	public const LINK_LOCAL = 'local';

	/** @var array<string, string> the Nextcloud user of each local username asked about */
	private static array $userIds = [];

	/** @var array<string, true> local usernames read without their user, to ask for together */
	private static array $userIdsWanted = [];

	private string $userId = '';
	private string $name = '';
	private string $preferredUsername = '';
	private string $displayName = '';
	private string $description = '';
	private string $publicKey = '';
	private string $privateKey = '';
	private int $creation = 0;
	private int $deleted = 0;
	private string $account = '';
	private string $following = '';
	private string $followers = '';
	private string $inbox = '';
	private string $outbox = '';
	private string $sharedInbox = '';
	private string $featured = '';
	private string $avatar = '';
	private string $header = '';
	/** The banner's type as its own document stated it; '' when nothing did. */
	private string $headerMediaType = '';
	private bool $locked = false;
	private array $emojis = [];
	private bool $bot = false;
	/**
	 * Who this actor belongs to, as ActivityPub's `attributedTo`; empty for
	 * an ordinary account. A channel must name its owner here, or PeerTube
	 * refuses its videos ("Cannot find account attributed to video channel").
	 *
	 * @var array<int, array{type: string, id: string}>
	 */
	private array $attributedToActors = [];
	private bool $discoverable = false;
	private bool $indexable = false;
	/** Mastodon's `hide_collections`, where the controller answering knows it; null otherwise */
	private ?bool $hideCollections = null;
	private array $profileLayout = ProfileLayout::DEFAULT;
	private string $privacy = 'public';
	private bool $sensitive = false;
	private string $language = 'en';
	private int $avatarVersion = -1;
	private int $headerVersion = -1;
	private string $viewerLink = '';

	#[\Override]
	protected function activityPubContextExtensions(): array {
		$extensions = parent::activityPubContextExtensions();
		if (!$this->shouldPublishProfileLayout()) {
			return $extensions;
		}

		return array_merge($extensions, [
			'profileDefaultTab' => 'https://nextcloud.com/ns/social#profileDefaultTab',
			'profileTabs' => ['@id' => 'https://nextcloud.com/ns/social#profileTabs', '@container' => '@list'],
		]);
	}

	private function shouldPublishProfileLayout(): bool {
		return $this->getType() === self::TYPE
			&& ($this->isLocal() || $this->profileLayout !== ProfileLayout::DEFAULT);
	}

	/**
	 * The `id_prim` of a local account's row, as stored. It is the md5 of the
	 * id the row was made under, which is not the id read back once the
	 * social URL has changed.
	 */
	private string $storedIdPrim = '';

	/** @var string[] */
	private array $alsoKnownAs = [];

	/** The actor this account moved to, if it has; `movedTo` on the wire. */
	private string $movedTo = '';

	/** The cached copy of the `movedTo` actor, when whoever hydrated this one had it. */
	private ?Person $movedToActor = null;

	/** @var array[] profile metadata, [['name' => string, 'value' => string], …] */
	private array $fields = [];

	public function __construct($parent = null) {
		parent::__construct($parent);

		$this->setType(self::TYPE);
	}

	/**
	 * @return string
	 */
	public function getUserId(): string {
		return $this->userId;
	}

	/**
	 * @param string $userId
	 *
	 * @return Person
	 */
	public function setUserId(string $userId): self {
		$this->userId = $userId;

		return $this;
	}

	/**
	 * @return string
	 */
	public function getPreferredUsername(): string {
		return $this->preferredUsername;
	}

	/**
	 * @param string $preferredUsername
	 *
	 * @return Person
	 */
	public function setPreferredUsername(string $preferredUsername): self {
		$this->preferredUsername = $preferredUsername;

		return $this;
	}

	/**
	 * @return string
	 */
	public function getDisplayName(): string {
		if ($this->displayName === '') {
			return $this->getPreferredUsername();
		}

		return $this->displayName;
	}

	/**
	 * @param string $displayName
	 *
	 * @return $this
	 */
	public function setDisplayName(string $displayName): self {
		$this->displayName = $displayName;

		return $this;
	}

	/**
	 * @return string
	 */
	public function getDescription(): string {
		return $this->description;
	}

	/**
	 * @param string $description
	 *
	 * @return Person
	 */
	public function setDescription(string $description): self {
		$this->description = $description;

		return $this;
	}

	/**
	 * The address of the account's picture: its icon's, which for a local
	 * avatar is the address it is published at (`iconUrl()`).
	 */
	public function getAvatar(): string {
		if ($this->hasIcon()) {
			$icon = $this->getIcon();

			return ($icon->getLocalCopy() === Document::COPY_LOCAL_AVATAR)
				? $this->iconUrl($icon, Server::get(IURLGenerator::class))
				: $icon->getUrl();
		}

		return $this->avatar;
	}

	/**
	 * @param string $avatar
	 *
	 * @return $this
	 */
	public function setAvatar(string $avatar): self {
		$this->avatar = $avatar;

		return $this;
	}

	/**
	 * The banner, or `''`. A local account's stored header that is its own
	 * Nextcloud avatar is not a banner.
	 */
	public function getHeader(): string {
		if ($this->hasOwnAvatarAsHeader()) {
			return '';
		}

		return $this->header;
	}

	/**
	 * Where this instance serves the banner, or `''` while it serves none. A
	 * local account's banner is stored here already; a remote account's is
	 * the copy cached here (`Details::HEADER_COPY`), never its address on its
	 * own server, which the web interface's content policy will not load and
	 * which would learn who is looking.
	 */
	public function servedHeader(IURLGenerator $urlGenerator): string {
		$header = $this->getHeader();
		if ($header === '' || $this->isLocal()) {
			return $header;
		}

		$copy = $this->getDetails(Details::HEADER_COPY);
		$name = $copy['copy'] ?? '';
		if (($copy['url'] ?? '') !== $header || !is_string($name) || !Document::isStoredName($name)) {
			return '';
		}

		return $urlGenerator->linkToRouteAbsolute('social.MediaApi.mediaOpen', ['uuid' => $name]);
	}

	/**
	 * The id of the document that caches a remote account's banner: the
	 * account's own with a fragment naming the picture, so it is found again
	 * by the indexed id, and a new banner is a new document.
	 */
	public static function bannerDocumentId(string $actorId, string $banner): string {
		return $actorId . self::BANNER_FRAGMENT . md5($banner);
	}

	public static function isBannerDocumentId(string $id): bool {
		return str_contains($id, self::BANNER_FRAGMENT);
	}

	/**
	 * Notes a stored copy of this remote account's banner in its details, so
	 * `servedHeader()` hands it out.
	 *
	 * @return bool whether the document is a copy of the banner the account
	 *              has now, and was noted
	 */
	public function recordBannerCopy(Document $document): bool {
		$header = $this->getHeader();
		if ($this->isLocal() || $header === '' || $document->getParentId() !== $this->getId()
			|| $document->getId() !== self::bannerDocumentId($this->getId(), $header)
			|| $document->getError() > 0 || !Document::isStoredName($document->getLocalCopy())
			|| !str_starts_with($document->getMediaType(), 'image/')) {
			return false;
		}

		$this->setDetailArray(Details::HEADER_COPY, ['url' => $header, 'copy' => $document->getLocalCopy()]);

		return true;
	}

	/**
	 * Whether the stored header of a local account is its own avatar: the
	 * address of its icon, or Nextcloud's avatar route of its user.
	 */
	public function hasOwnAvatarAsHeader(): bool {
		if (!$this->isLocal() || $this->header === '') {
			return false;
		}

		if ($this->hasIcon() && $this->getIcon()->getUrl() === $this->header) {
			return true;
		}

		return self::isAvatarRouteOf($this->header, [$this->getPreferredUsername(), $this->getUserId()]);
	}

	/**
	 * Whether a URL is Nextcloud's avatar route of one of these users, at any
	 * size: `/index.php/avatar/{user}/{size}`, or `/avatar/{user}/{size}` with
	 * pretty URLs, each with an optional `/dark`.
	 *
	 * @param string[] $users
	 */
	public static function isAvatarRouteOf(string $url, array $users): bool {
		$path = (string)parse_url($url, PHP_URL_PATH);
		if (preg_match('#/avatar/([^/]+)/\d+(?:/dark)?/?$#', $path, $match) !== 1) {
			return false;
		}

		$user = rawurldecode($match[1]);

		return $user !== '' && in_array($user, array_filter($users, static fn (string $name): bool => $name !== ''), true);
	}

	/**
	 * @param string $header
	 *
	 * @return $this
	 */
	public function setHeader(string $header): self {
		$this->header = $header;
		// whatever was said about the picture this replaces is not about this one
		$this->headerMediaType = '';

		return $this;
	}

	/**
	 * @return string
	 */
	public function getPublicKey(): string {
		return $this->publicKey;
	}

	/**
	 * @param string $publicKey
	 *
	 * @return Person
	 */
	public function setPublicKey(string $publicKey): self {
		$this->publicKey = $publicKey;

		return $this;
	}

	/**
	 * @return string
	 */
	public function getPrivateKey(): string {
		return $this->privateKey;
	}

	/**
	 * @param string $privateKey
	 *
	 * @return Person
	 */
	public function setPrivateKey(string $privateKey): self {
		$this->privateKey = $privateKey;

		return $this;
	}

	/**
	 * @return int
	 */
	public function getCreation(): int {
		return $this->creation;
	}

	/**
	 * @param int $creation
	 *
	 * @return Person
	 */
	public function setCreation(int $creation): self {
		$this->creation = $creation;

		return $this;
	}

	/**
	 * @return int
	 */
	public function getDeleted(): int {
		return $this->deleted;
	}

	/**
	 * @param int $deleted
	 *
	 * @return Person
	 */
	public function setDeleted(int $deleted): self {
		$this->deleted = $deleted;

		return $this;
	}

	/**
	 * @return string
	 */
	public function getFollowing(): string {
		return $this->following;
	}

	/**
	 * @param string $following
	 *
	 * @return Person
	 */
	public function setFollowing(string $following): self {
		$this->following = $following;

		return $this;
	}

	/**
	 * @return string
	 */
	public function getFollowers(): string {
		return $this->followers;
	}

	/**
	 * @param string $followers
	 *
	 * @return Person
	 */
	public function setFollowers(string $followers): self {
		$this->followers = $followers;

		return $this;
	}

	/**
	 * The followers collection a follow of this actor subscribes to, or ''
	 * when it is not on the actor's own server.
	 */
	public function getOwnFollowers(): string {
		return self::isOnHostOf($this->getFollowers(), $this->getId()) ? $this->getFollowers() : '';
	}

	/** Whether `$url` is on the server, host and port, of the actor `$actorId`. */
	public static function isOnHostOf(string $url, string $actorId): bool {
		$authority = strtolower(ConfigService::authorityOf($url));

		return $authority !== '' && $authority === strtolower(ConfigService::authorityOf($actorId));
	}

	/**
	 * Clears a followers or following collection that is not on the actor's
	 * own server. A follow subscribes to the followed actor's followers
	 * collection, so an actor naming another account's would show whoever
	 * follows it that account's followers-only posts. Every server this app
	 * federates with keeps these collections beside the actor.
	 */
	private function dropForeignCollections(bool $log): void {
		foreach (['followers' => $this->getFollowers(), 'following' => $this->getFollowing()] as $field => $collection) {
			if ($collection === '' || self::isOnHostOf($collection, $this->getId())) {
				continue;
			}

			if ($log) {
				Server::get(LoggerInterface::class)->info('an actor names a collection on another server, which is ignored', [
					'actor' => $this->getId(), $field => $collection,
				]);
			}
			($field === 'followers') ? $this->setFollowers('') : $this->setFollowing('');
		}
	}

	/**
	 * @return string
	 */
	public function getAccount(): string {
		return $this->account;
	}

	/**
	 * @param string $account
	 *
	 * @return Person
	 */
	public function setAccount(string $account): self {
		if ($account !== '' && substr($account, 0, 1) === '@') {
			$account = substr($account, 1);
		}

		$this->account = $account;

		return $this;
	}

	/**
	 * @return string
	 */
	public function getInbox(): string {
		return $this->inbox;
	}

	/**
	 * @param string $inbox
	 *
	 * @return Person
	 */
	public function setInbox(string $inbox): self {
		$this->inbox = $inbox;

		return $this;
	}

	/**
	 * @return string
	 */
	public function getOutbox(): string {
		return $this->outbox;
	}

	/**
	 * @param string $outbox
	 *
	 * @return Person
	 */
	public function setOutbox(string $outbox): self {
		$this->outbox = $outbox;

		return $this;
	}

	/**
	 * @return string
	 */
	public function getSharedInbox(): string {
		return $this->sharedInbox;
	}

	/**
	 * @param string $sharedInbox
	 *
	 * @return Person
	 */
	public function setSharedInbox(string $sharedInbox): self {
		$this->sharedInbox = $sharedInbox;

		return $this;
	}

	/**
	 * @return string
	 */
	public function getName(): string {
		if ($this->name === '') {
			return $this->preferredUsername;
		}

		return $this->name;
	}

	/**
	 * @param string $name
	 *
	 * @return Person
	 */
	public function setName(string $name): self {
		$this->name = $name;

		return $this;
	}

	/**
	 * @return string
	 */
	public function getFeatured(): string {
		return $this->featured;
	}

	/**
	 * @param string $featured
	 *
	 * @return Person
	 */
	public function setFeatured(string $featured): self {
		$this->featured = $featured;

		return $this;
	}

	/**
	 * @return bool
	 */
	/**
	 * @return array[] Mastodon CustomEmoji entries used in the display name/bio
	 */
	public function getEmojis(): array {
		return $this->emojis;
	}

	public function setEmojis(array $emojis): self {
		$this->emojis = $emojis;

		return $this;
	}

	public function isLocked(): bool {
		return $this->locked;
	}

	/**
	 * @param bool $locked
	 *
	 * @return Person
	 */
	public function setLocked(bool $locked): self {
		$this->locked = $locked;

		return $this;
	}

	/**
	 * @return bool
	 */
	public function isBot(): bool {
		return $this->bot;
	}

	/**
	 * The type this actor is served as, for the column that stores it: `''`
	 * when the `bot` flag decides between `Person` and `Service`, as for an
	 * ordinary account.
	 */
	/**
	 * `attributedTo` as a list of typed references, however the document wrote
	 * it: PeerTube sends objects with a `type`, and a bare id is read as a
	 * `Person` because that is the only thing an actor is ever attributed to.
	 *
	 * @param array<string, mixed> $source
	 * @return array<int, array{type: string, id: string}>
	 */
	private function attributedToFrom(array $source): array {
		$raw = $source['attributedTo'] ?? [];
		if (is_string($raw)) {
			$raw = [$raw];
		}
		if (!is_array($raw)) {
			return [];
		}

		$actors = [];
		foreach ($raw as $entry) {
			if (is_string($entry) && $entry !== '') {
				$actors[] = ['type' => self::TYPE, 'id' => $entry];
				continue;
			}

			$id = is_array($entry) ? (string)($entry['id'] ?? '') : '';
			if ($id !== '') {
				$actors[] = ['type' => (string)($entry['type'] ?? self::TYPE), 'id' => $id];
			}
		}

		return $actors;
	}

	/**
	 * @return array<int, array{type: string, id: string}>
	 */
	public function getAttributedToActors(): array {
		return $this->attributedToActors;
	}

	/**
	 * @param array<int, array{type: string, id: string}> $actors
	 */
	public function setAttributedToActors(array $actors): self {
		$this->attributedToActors = $actors;

		return $this;
	}

	/**
	 * Whether `$actorId` is the account this actor belongs to: named in its
	 * `attributedTo` and on its own server, the way a PeerTube channel names
	 * the account behind it. Only the channel's server can speak for it.
	 */
	public function isRunBy(string $actorId): bool {
		$host = parse_url($actorId, PHP_URL_HOST);
		if (!is_string($host) || $host === '' || $host !== parse_url($this->getId(), PHP_URL_HOST)) {
			return false;
		}

		foreach ($this->getAttributedToActors() as $owner) {
			if ($owner['id'] === $actorId) {
				return true;
			}
		}

		return false;
	}

	public function getStoredIdPrim(): string {
		return $this->storedIdPrim;
	}

	public function setStoredIdPrim(string $storedIdPrim): self {
		$this->storedIdPrim = $storedIdPrim;

		return $this;
	}

	public function storedActorType(): string {
		$type = $this->getType();

		return ($type === self::TYPE || $type === Service::TYPE) ? '' : $type;
	}

	/**
	 * @param bool $bot
	 *
	 * @return Person
	 */
	public function setBot(bool $bot): self {
		$this->bot = $bot;

		// The flag and the actor type are one fact: peers read `type`, clients
		// `bot`. Only between these two; an `Application` stays one.
		if ($this->getType() === self::TYPE || $this->getType() === Service::TYPE) {
			$this->setType($bot ? Service::TYPE : self::TYPE);
		}

		return $this;
	}

	/**
	 * @return bool
	 */
	public function isDiscoverable(): bool {
		return $this->discoverable;
	}

	/**
	 * @param bool $discoverable
	 *
	 * @return Person
	 */
	public function setDiscoverable(bool $discoverable): self {
		$this->discoverable = $discoverable;

		return $this;
	}

	/**
	 * Whether the account's public posts may be full-text indexed by other
	 * servers (`toot:indexable`). Opt-in, like `discoverable`.
	 */
	/** @return array{default_tab: string, tabs: list<string>} */
	public function getProfileLayout(): array {
		return $this->profileLayout;
	}

	public function setProfileLayout(array $layout): self {
		$this->profileLayout = ProfileLayout::normalize($layout);

		return $this;
	}

	public function isIndexable(): bool {
		return $this->indexable;
	}

	public function getHideCollections(): ?bool {
		return $this->hideCollections;
	}

	/** Whether the account hides its follower and following lists, for the client API to report. */
	public function setHideCollections(?bool $hideCollections): self {
		$this->hideCollections = $hideCollections;

		return $this;
	}

	public function setIndexable(bool $indexable): self {
		$this->indexable = $indexable;

		return $this;
	}

	/**
	 * @return string
	 */
	public function getPrivacy(): string {
		return $this->privacy;
	}

	/**
	 * @param string $privacy
	 *
	 * @return Person
	 */
	public function setPrivacy(string $privacy): self {
		$this->privacy = $privacy;

		return $this;
	}

	/**
	 * @return bool
	 */
	public function isSensitive(): bool {
		return $this->sensitive;
	}

	/**
	 * @param bool $sensitive
	 *
	 * @return Person
	 */
	public function setSensitive(bool $sensitive): self {
		$this->sensitive = $sensitive;

		return $this;
	}

	/**
	 * @return string
	 */
	public function getLanguage(): string {
		return $this->language;
	}

	/**
	 * @param string $language
	 *
	 * @return $this
	 */
	public function setLanguage(string $language): self {
		$this->language = $language;

		return $this;
	}

	/**
	 * @return int
	 */
	public function getAvatarVersion(): int {
		return $this->avatarVersion;
	}

	/**
	 * @param int $avatarVersion
	 *
	 * @return Person
	 */
	public function setAvatarVersion(int $avatarVersion): self {
		$this->avatarVersion = $avatarVersion;

		return $this;
	}

	/**
	 * @return int
	 */
	public function getHeaderVersion(): int {
		return $this->headerVersion;
	}

	/**
	 * @param int $headerVersion
	 *
	 * @return Person
	 */
	public function setHeaderVersion(int $headerVersion): self {
		$this->headerVersion = $headerVersion;

		return $this;
	}

	/**
	 * @return string
	 */
	public function getViewerLink(): string {
		return $this->viewerLink;
	}

	/**
	 * @param string $viewerLink
	 *
	 * @return Person
	 */
	public function setViewerLink(string $viewerLink): self {
		$this->viewerLink = $viewerLink;

		return $this;
	}

	/**
	 * The actor ids this actor also answers to — a `Move` is only valid when
	 * its target lists the moving actor here.
	 *
	 * @return string[]
	 */
	public function getAlsoKnownAs(): array {
		return $this->alsoKnownAs;
	}

	/**
	 * @param string[] $alsoKnownAs
	 */
	public function setAlsoKnownAs(array $alsoKnownAs): self {
		$this->alsoKnownAs = array_values(array_filter($alsoKnownAs, 'is_string'));

		return $this;
	}

	/**
	 * The id of the actor this account moved to; empty while it has not.
	 */
	public function getMovedTo(): string {
		return $this->movedTo;
	}

	public function setMovedTo(string $movedTo): self {
		$this->movedTo = $movedTo;

		return $this;
	}

	/**
	 * The account behind `movedTo`, when it is known. What the client entity
	 * shows as `moved`; without it, a stub is derived from the id alone.
	 */
	public function getMovedToActor(): ?Person {
		return $this->movedToActor;
	}

	public function setMovedToActor(?Person $movedToActor): self {
		$this->movedToActor = $movedToActor;

		return $this;
	}

	/**
	 * Profile metadata (the name/value table under the bio), federated as
	 * `attachment` entries of type PropertyValue. Mastodon-compatible: at most
	 * four fields, both halves required.
	 *
	 * @return array[]
	 */
	public function getFields(): array {
		return $this->fields;
	}

	/**
	 * The names a profile field goes by when it holds somebody's pronouns, or
	 * a link for supporting them. These stay ordinary `PropertyValue` rows,
	 * as other servers write and read them; this app only recognises them to
	 * draw them beside the name. Matched case- and accent-insensitively.
	 */
	private const PRONOUN_NAMES = [
		'pronouns', 'pronoun', 'pronomen', 'pronoms', 'pronombres', 'pronomi',
		'voornaamwoorden', 'zaimki', 'местоимения',
	];

	/** the names a field goes by when it holds the account's website */
	private const WEBSITE_NAMES = [
		'website', 'web', 'homepage', 'home page', 'site', 'blog', 'webseite',
		'site web', 'sitio web', 'sito web', 'strona',
	];

	private const SUPPORT_NAMES = [
		'support', 'donate', 'donation', 'donations', 'tip', 'tips', 'sponsor',
		'funding', 'unterstützen', 'spenden', 'soutien', 'apoyo', 'doar',
	];

	/**
	 * The account's pronouns, or `''`; anything longer than a few characters
	 * is not shown, as it would push the name off the line.
	 */
	public function getPronouns(): string {
		$value = $this->fieldNamed(self::PRONOUN_NAMES);

		return (mb_strlen($value) <= 40) ? $value : '';
	}

	/**
	 * Where to support this account, or `''`: only an `https://` address from
	 * the account's own profile, as it is drawn as a button.
	 */
	public function getSupportLink(): string {
		$value = $this->fieldNamed(self::SUPPORT_NAMES);

		return (str_starts_with($value, 'https://') && filter_var($value, FILTER_VALIDATE_URL) !== false)
			? $value : '';
	}

	/**
	 * The account's website, or `''`: the field named for one, else the
	 * first field that is an address and nothing else — the one link a
	 * Bluesky profile has room for.
	 */
	public function getWebsite(): string {
		$named = $this->fieldNamed(self::WEBSITE_NAMES);
		if (self::isAddress($named)) {
			return $named;
		}
		foreach ($this->fields as $field) {
			$value = trim(strip_tags((string)($field['value'] ?? '')));
			if (self::isAddress($value)) {
				return $value;
			}
		}

		return '';
	}

	/**
	 * The fields with the pronoun and website rows set as a Bluesky app saves
	 * the profile: an existing row rewritten in place, a new one added while
	 * there is room, `''` removing it, `null` leaving it alone.
	 *
	 * @param array[] $fields [['name' => string, 'value' => string], …]
	 * @return array[]
	 */
	public static function withProfileRows(array $fields, ?string $pronouns, ?string $website): array {
		foreach ([[self::PRONOUN_NAMES, 'Pronouns', $pronouns], [self::WEBSITE_NAMES, 'Website', $website]] as [$names, $label, $value]) {
			if ($value === null) {
				continue;
			}
			$value = trim($value);
			$found = false;
			foreach ($fields as $i => $field) {
				if (in_array(self::fieldKey((string)($field['name'] ?? '')), $names, true)) {
					$found = true;
					if ($value === '') {
						unset($fields[$i]);
					} else {
						$fields[$i]['value'] = $value;
					}
					break;
				}
			}
			$fields = array_values($fields);
			if (!$found && $value !== '' && count($fields) < 4) {
				$fields[] = ['name' => $label, 'value' => $value];
			}
		}

		return $fields;
	}

	private static function isAddress(string $value): bool {
		return preg_match('~^https?://\S+$~i', $value) === 1 && filter_var($value, FILTER_VALIDATE_URL) !== false;
	}

	/**
	 * A field's name as it is matched: lowercase, without the colon or the
	 * mark it is often written with.
	 */
	private static function fieldKey(string $name): string {
		return trim(mb_strtolower(trim($name)), " \t:：*-–—_#");
	}

	/**
	 * The value of the first field whose name is one of these.
	 *
	 * @param string[] $names
	 */
	private function fieldNamed(array $names): string {
		foreach ($this->fields as $field) {
			if (in_array(self::fieldKey((string)($field['name'] ?? '')), $names, true)) {
				return trim(strip_tags((string)($field['value'] ?? '')));
			}
		}

		return '';
	}

	/**
	 * @param array[] $fields [['name' => string, 'value' => string], …]
	 */
	public function setFields(array $fields): self {
		$this->fields = [];
		foreach ($fields as $field) {
			if (!is_array($field)) {
				continue;
			}
			$name = trim((string)($field['name'] ?? ''));
			$value = trim((string)($field['value'] ?? ''));
			if ($name === '' || $value === '') {
				continue;
			}
			$this->fields[] = [
				'name' => mb_substr($name, 0, 255),
				'value' => mb_substr($value, 0, 500)
			];
			if (count($this->fields) === 4) {
				break;
			}
		}

		return $this;
	}

	/**
	 * A local field's value as HTML for `PropertyValue.value`, which peers
	 * render as HTML: a lone address becomes a `rel="me"` link (Mastodon
	 * verifies fields only from links), everything else is escaped.
	 */
	private static function fieldValueAsHtml(string $value): string {
		$escaped = htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
		if (preg_match('~^https?://\S+$~i', $value) !== 1 || filter_var($value, FILTER_VALIDATE_URL) === false) {
			return $escaped;
		}

		return '<a href="' . $escaped . '" target="_blank" rel="nofollow noopener noreferrer me" translate="no">'
			. $escaped . '</a>';
	}

	/**
	 * The value as typed, from what `fieldValueAsHtml()` made of it, since a
	 * local actor's cached copy reads its fields back from its served
	 * document. Only a value that renders back to exactly what is stored is
	 * decoded; anything else is the typed value already.
	 */
	private static function fieldValueFromHtml(string $value): string {
		$typed = html_entity_decode(strip_tags($value), ENT_QUOTES | ENT_HTML401, 'UTF-8');

		return (self::fieldValueAsHtml($typed) === $value) ? $typed : $value;
	}

	/**
	 * A remote field as it is served: the name as plain text and the value
	 * as sanitised HTML, which is what `PropertyValue` and Mastodon's Account
	 * entity say they are.
	 *
	 * @param array{name: string, value: string} $field
	 * @return array{name: string, value: string}
	 */
	private function remoteField(array $field): array {
		return [
			'name' => self::withoutMarkup($field['name']),
			'value' => HtmlSanitizer::sanitize($field['value'], $this->getId()),
		];
	}

	/**
	 * @return array[] the PropertyValue entries of an actor's `attachment`
	 */
	private function extractFieldsFromAttachment(array $data): array {
		$fields = [];
		foreach (self::listOf('attachment', $data) as $entry) {
			if (!is_array($entry) || ($entry['type'] ?? '') !== 'PropertyValue') {
				continue;
			}
			// text, or nothing: an object where a field's name or value
			// belongs is no name and no value
			$fields[] = [
				'name' => $this->get('name', $entry),
				'value' => $this->get('value', $entry)
			];
		}

		return $fields;
	}

	/**
	 * @param array $data
	 *
	 * @throws ItemUnknownException
	 * @throws SocialAppConfigException
	 * @throws UrlCloudException
	 * @throws InvalidOriginException
	 */
	#[\Override]
	public function import(array $data) {
		parent::import($data);
		$this->setEmojis($this->extractEmojisFromTag($data));
		$this->setDescription($this->validate(ACore::AS_CONTENT, 'summary', $data, ''))
			->setPreferredUsername($this->validate(ACore::AS_USERNAME, 'preferredUsername', $data, ''))
			->setPublicKey($this->get('publicKey.publicKeyPem', $data))
			->setSharedInbox($this->validate(ACore::AS_URL, 'endpoints.sharedInbox', $data))
			->setName($this->validate(ACore::AS_USERNAME, 'name', $data, ''))
			->setInbox($this->validate(ACore::AS_URL, 'inbox', $data, ''))
			->setOutbox($this->validate(ACore::AS_URL, 'outbox', $data, ''))
			->setFollowers($this->validate(ACore::AS_URL, 'followers', $data, ''))
			->setFollowing($this->validate(ACore::AS_URL, 'following', $data, ''))
			->setFeatured($this->validate(ACore::AS_URL, 'featured', $data, ''))
			->setAlsoKnownAs(self::listOf('alsoKnownAs', $data))
			->setMovedTo($this->validate(ACore::AS_URL, 'movedTo', $data, ''));
		$this->dropForeignCollections(true);
		// A key that names an owner must name this actor; anything else would
		// be a key takeover.
		$keyOwner = $this->get('publicKey.owner', $data, '');
		if ($keyOwner !== '' && $keyOwner !== $this->getId()) {
			throw new InvalidOriginException(
				'Person::import - id: ' . $this->getId() . ' - publicKey.owner: ' . $keyOwner
			);
		}

		// `account` is not an ActivityPub field: the handle comes from the
		// actor's own `preferredUsername` and the host of its id, so no server
		// can claim a handle on another
		$this->setAccount($this->canonicalAccount());

		$this->setLocked($this->getBool('manuallyApprovesFollowers', $data, false));
		$this->setBot(in_array($this->getType(), self::BOT_TYPES, true));
		// Mastodon serialises an unset preference as null; getBool() reads that as the default
		$this->setDiscoverable($this->getBool('discoverable', $data, false));
		$this->setIndexable($this->getBool('indexable', $data, false));
		$this->setProfileLayout(['default_tab' => $data['profileDefaultTab'] ?? 'posts', 'tabs' => $data['profileTabs'] ?? ProfileLayout::TABS]);
		$this->setFields($this->extractFieldsFromAttachment($data));

		/** @var Image $icon */
		$icon = AP::instance()->getItemFromType(Image::TYPE);
		$icon->setParent($this);
		$icon->import(self::largestImage($data, 'icon'));

		if ($icon->getType() === Image::TYPE) {
			$this->setIcon($icon);
		}

		$banner = self::largestImage($data, 'image');
		$image = $this->validate(self::AS_URL, 'url', $banner, '');
		if ($image !== '') {
			$this->setHeader($image);
			$this->headerMediaType = $this->validate(self::AS_STRING, 'mediaType', $banner, '');
		}
	}

	/**
	 * The banner's `mediaType` for the actor's `image`: a remote banner keeps
	 * its declared type, a local one is named by its `/media/{uuid}.{subtype}`
	 * address; anything else is left unstated (GoToSocial stores what is
	 * declared).
	 */
	private function headerMediaType(): string {
		if ($this->headerMediaType !== '') {
			return $this->headerMediaType;
		}

		$extension = strtolower(pathinfo((string)parse_url($this->header, PHP_URL_PATH), PATHINFO_EXTENSION));

		return match ($extension) {
			'jpg', 'jpeg' => 'image/jpeg',
			'png', 'gif', 'webp', 'avif' => 'image/' . $extension,
			default => '',
		};
	}

	/**
	 * The one image to keep out of an `icon` or `image`. Mastodon sends one
	 * `Image`, PeerTube a list of sizes; the largest is taken, as
	 * `PeerTubeService::thumbnail()` does for a video's poster.
	 *
	 * @param array<array-key, mixed> $data
	 *
	 * @return array<array-key, mixed> the `Image`, or [] when there is none
	 */
	private static function largestImage(array $data, string $k): array {
		$best = [];
		$bestArea = -1;
		foreach (self::listOf($k, $data) as $candidate) {
			// an untyped picture is still one; anything else typed is not
			if (!is_array($candidate) || ($candidate['type'] ?? Image::TYPE) !== Image::TYPE) {
				continue;
			}

			$area = (int)($candidate['width'] ?? 0) * (int)($candidate['height'] ?? 0);
			if ($area > $bestArea) {
				$bestArea = $area;
				$best = $candidate;
			}
		}

		return $best;
	}

	/**
	 * `preferredUsername@host`, the handle an actor document states about
	 * itself, or `''` while either half is missing.
	 */
	public function canonicalAccount(): string {
		$host = parse_url($this->getId(), PHP_URL_HOST);
		if ($this->getPreferredUsername() === '' || !is_string($host) || $host === '') {
			return '';
		}

		return $this->getPreferredUsername() . '@' . $host;
	}

	/**
	 * @param array $data
	 *
	 * @return $this
	 */
	#[\Override]
	public function importFromLocal(array $data): self {
		parent::importFromLocal($data);

		$this->setId($this->get('url', $data));
		$this->setPreferredUsername($this->get('username', $data));
		$this->setAccount($this->get('acct', $data));
		$this->setDisplayName($this->get('display_name', $data));
		$this->setLocked($this->getBool('locked', $data));
		$this->setBot($this->getBool('bot', $data));
		$this->setDiscoverable($this->getBool('discoverable', $data));
		$this->setIndexable($this->getBool('indexable', $data));
		$this->setProfileLayout(is_array($data['profile_layout'] ?? null) ? $data['profile_layout'] : []);
		$this->setMovedTo($this->get('moved.url', $data, ''));
		$this->setDescription($this->get('note', $data));
		$this->setUrl($this->get('url', $data));

		$this->setAvatar($this->get('avatar', $data));
		$this->setHeader($this->get('header', $data));

		$this->setPrivacy($this->get('source.privacy', $data));
		$this->setSensitive($this->getBool('source.sensitive', $data));
		$this->setLanguage($this->get('source.language', $data));
		$this->setFields($this->getArray('fields', $data, []));

		try {
			$dTime = new DateTime($this->get('created_at', $data, 'yesterday'));
			$this->setCreation($dTime->getTimestamp());
		} catch (Exception $e) {
		}

		$count = [
			'followers' => $this->getInt('followers_count', $data),
			'following' => $this->getInt('following_count', $data),
			'post' => $this->getInt('statuses_count', $data),
			'last_post_creation' => $this->get('last_status_at', $data)
		];
		$this->setDetailArray(Details::COUNT, $count);

		return $this;
	}

	/**
	 * The three counters, laid over what `details` says. They have their own
	 * columns so one can move without recomputing the others, so every path
	 * that turns a row into an actor must overlay them; doing it here covers
	 * all of them. `-1` means never counted and leaves the JSON alone, as does
	 * a row without the columns (the local actor table).
	 */
	private function overlayStoredCounts(array $data): void {
		if (!array_key_exists('count_followers', $data) || (int)$data['count_followers'] < 0) {
			return;
		}

		$count = $this->getDetails(Details::COUNT);
		$count['followers'] = (int)$data['count_followers'];
		$count['following'] = max(0, (int)($data['count_following'] ?? 0));
		$count['post'] = max(0, (int)($data['count_posts'] ?? 0));

		$this->setDetailArray(Details::COUNT, $count);
	}

	/**
	 * @param array $data
	 */
	#[\Override]
	public function importFromDatabase(array $data) {
		parent::importFromDatabase($data);

		// A stored local bio is the typed plain text and is escaped wherever it
		// is rendered (`bioAsHtml()`), so it is not flattened again:
		// `strip_tags()` would turn `a<b and b>c` into `ac`. Remote bios are
		// read from `description`, which the sanitising pass below produces.
		$this->setSummary((string)($data['summary'] ?? ''));

		// the columns of a local actor row; a cache row has none of them and
		// carries the same facts in its source document, read just below
		$this->setLocked($this->getInt('locked', $data, 0) === 1);
		$this->setDiscoverable($this->getInt('discoverable', $data, 0) === 1);
		$this->setIndexable($this->getInt('indexable', $data, 0) === 1);
		$this->setMovedTo($this->get('moved_to', $data, ''));
		$storedAliases = json_decode($this->get('also_known_as', $data, ''), true);
		if (is_array($storedAliases)) {
			$this->setAlsoKnownAs($storedAliases);
		}

		$source = json_decode($this->getSource(), true);
		if (is_array($source)) {
			// a local profile always opens on Posts with every tab
			if (!$this->isLocal()) {
				$this->setProfileLayout(['default_tab' => $source['profileDefaultTab'] ?? 'posts', 'tabs' => $source['profileTabs'] ?? ProfileLayout::TABS]);
			}
			$banner = self::largestImage($source, 'image');
			$image = $this->validate(self::AS_URL, 'url', $banner, '');
			if ($image !== '') {
				$this->setHeader($image);
				$this->headerMediaType = $this->validate(self::AS_STRING, 'mediaType', $banner, '');
			}
			$this->setAlsoKnownAs(self::listOf('alsoKnownAs', $source));
			// Whose a channel is, read from the source document as the cached
			// copy has no column for it; PeerTube refuses videos of a `Group`
			// without an owner.
			$this->setAttributedToActors($this->attributedToFrom($source));
			$this->setMovedTo($this->validate(self::AS_URL, 'movedTo', $source, $this->getMovedTo()));
			$this->setLocked($this->getBool('manuallyApprovesFollowers', $source, $this->isLocked()));
			$this->setDiscoverable($this->getBool('discoverable', $source, $this->isDiscoverable()));
			$this->setIndexable($this->getBool('indexable', $source, $this->isIndexable()));
			$this->setEmojis($this->extractEmojisFromTag($source));
			$fields = $this->extractFieldsFromAttachment($source);
			if ($this->isLocal()) {
				$fields = array_map(
					static fn (array $field): array => [
						'name' => $field['name'],
						'value' => self::fieldValueFromHtml($field['value']),
					],
					$fields
				);
			}
			$this->setFields($fields);
		}

		// A cached remote row knows it is automated only from its actor type;
		// a local row has the flag itself, as the served type is derived from it.
		if (array_key_exists('bot', $data)) {
			$this->setBot($this->getInt('bot', $data, 0) === 1);
		} else {
			$this->setBot(in_array($this->getType(), self::BOT_TYPES, true));
		}

		// A local actor that is not a person (a channel is a `Group`, which
		// PeerTube looks for). Read after the bot flag, as `setBot()` moves the
		// type between Person and Service.
		$actorType = $this->get('actor_type', $data, '');
		if ($actorType !== '') {
			$this->setType($actorType);
		}

		// local actor rows carry the canonical fields in their own column
		$storedFields = json_decode($this->get('fields', $data, ''), true);
		if (is_array($storedFields)) {
			$this->setFields($storedFields);
		}

		$this->setPreferredUsername($this->validate(self::AS_USERNAME, 'preferred_username', $data, ''))
			->setUserId($this->get('user_id', $data, ''))
			->setName($this->validate(self::AS_USERNAME, 'name', $data, ''))
			->setDescription($this->storedDescription($data))
			->setAccount($this->validate(self::AS_ACCOUNT, 'account', $data, ''))
			->setPublicKey($this->get('public_key', $data, ''))
			->setPrivateKey($this->get('private_key', $data, ''))
			->setInbox($this->validate(self::AS_URL, 'inbox', $data, ''))
			->setOutbox($this->validate(self::AS_URL, 'outbox', $data, ''))
			->setFollowers($this->validate(self::AS_URL, 'followers', $data, ''))
			->setFollowing($this->validate(self::AS_URL, 'following', $data, ''))
			->setSharedInbox($this->validate(self::AS_URL, 'shared_inbox', $data, ''))
			->setFeatured($this->validate(self::AS_URL, 'featured', $data, ''))
			->setDetailsAll($this->getArray('details', $data, []));
		// a row cached before import() refused such a collection
		$this->dropForeignCollections(false);

		$this->overlayStoredCounts($data);

		// both columns are written in UTC, whatever zone the process reads in
		try {
			$cTime = new DateTime($this->get('creation', $data, 'yesterday'), new DateTimeZone('UTC'));
			$this->setCreation($cTime->getTimestamp());
		} catch (Exception $e) {
		}

		// a cached copy of a local account has no user column: its user is
		// asked for with the rest of the page's, the first time one is wanted
		if ($this->isLocal() && $this->getUserId() === '' && $this->getPreferredUsername() !== ''
			&& !array_key_exists($this->getPreferredUsername(), self::$userIds)) {
			self::$userIdsWanted[$this->getPreferredUsername()] = true;
		}

		try {
			$deletedValue = $this->get('deleted', $data);
			if ($deletedValue === '' || $deletedValue === '0000-00-00 00:00:00') {
				return;
			}
			$dTime = new DateTime($deletedValue, new DateTimeZone('UTC'));
			$deleted = $dTime->getTimestamp();
			if ($deleted > 0) {
				$this->setDeleted($deleted);
			}
		} catch (Exception $e) {
		}
	}

	/**
	 * The bio as the sanitizer makes it out of `summary`: the cached actor
	 * row stores it ready, stamped (`CacheActorsRequest`), and only a row
	 * under another stamp, or a row of another table, is sanitized here.
	 */
	private function storedDescription(array $data): string {
		if ($this->getInt('sanitized', $data, 0) === HtmlSanitizer::version()
			&& is_string($data['description'] ?? null)) {
			return $data['description'];
		}

		return $this->validate(self::AS_CONTENT, 'summary', $data);
	}

	/**
	 * @return array
	 */
	/**
	 * The bio of a local actor as HTML. It is stored as typed plain text
	 * (`AccountService::setSummary()`) so clients can edit it, but `summary`
	 * and `note` are HTML everywhere: a blank line starts a paragraph, a
	 * newline is `<br />`, everything else is escaped. Remote bios are
	 * sanitised on import and passed on as they are.
	 */
	private function bioAsHtml(): string {
		$plain = trim(str_replace(["\r\n", "\r"], "\n", $this->getSummary()));
		if ($plain === '') {
			return '';
		}

		$html = '';
		foreach (preg_split('/\n{2,}/', $plain) ?: [] as $paragraph) {
			$escaped = htmlspecialchars($paragraph, ENT_QUOTES | ENT_HTML5, 'UTF-8');
			$html .= '<p>' . str_replace("\n", '<br />', $escaped) . '</p>';
		}

		return $html;
	}

	#[\Override]
	public function exportAsActivityPub(): array {
		if ($this->getPublicKey() !== '') {
			$this->setDisplayW3ContextSecurity(true);
		}

		$data = [
			'aliases' => [
				$this->getUrlSocial() . '@' . $this->getPreferredUsername(),
				$this->getUrlSocial() . 'users/' . $this->getPreferredUsername()
			],
			'preferredUsername' => $this->getPreferredUsername(),
			'name' => $this->getName(),
			'inbox' => $this->getInbox(),
			'outbox' => $this->getOutbox(),
			'account' => $this->getAccount(),
			'following' => $this->getFollowing(),
			'followers' => $this->getFollowers(),
			'endpoints' => ['sharedInbox' => $this->getSharedInbox()],
			'publicKey' => [
				'id' => $this->getId() . '#main-key',
				'owner' => $this->getId(),
				'publicKeyPem' => $this->getPublicKey()
			]
		];

		// a local bio is stored as plain text, and `summary` is HTML on the wire
		if ($this->isLocal() && ($bio = $this->bioAsHtml()) !== '') {
			$data['summary'] = $bio;
		}

		$data['manuallyApprovesFollowers'] = $this->isLocked();
		// Both default to false on the receiving side (Mastodon), so they must
		// be stated to opt in.
		$data['discoverable'] = $this->isDiscoverable();
		$data['indexable'] = $this->isIndexable();
		if ($this->shouldPublishProfileLayout()) {
			$data['profileDefaultTab'] = $this->profileLayout['default_tab'];
			$data['profileTabs'] = $this->profileLayout['tabs'];
		}

		if ($this->getFeatured() !== '') {
			$data['featured'] = $this->getFeatured();
		}

		// Whose this is. Only a channel sets it, and must: PeerTube refuses a
		// video whose `Group` attributes no `Person`.
		if ($this->getAttributedToActors() !== []) {
			$data['attributedTo'] = $this->getAttributedToActors();
		}

		if ($this->getAlsoKnownAs() !== []) {
			$data['alsoKnownAs'] = $this->getAlsoKnownAs();
		}

		if ($this->getMovedTo() !== '') {
			$data['movedTo'] = $this->getMovedTo();
		}

		if ($this->fields !== []) {
			$local = $this->isLocal();
			$data['attachment'] = array_map(
				fn (array $field): array => array_merge(
					['type' => 'PropertyValue'],
					$local
						? ['name' => $field['name'], 'value' => self::fieldValueAsHtml($field['value'])]
						: $this->remoteField($field)
				),
				$this->fields
			);
		}

		if ($this->hasIcon()) {
			$icon = $this->getIcon();
			$data['icon'] = [
				'type' => $icon->getType(),
				'mediaType' => $icon->getMediaType(),
				'url' => $this->getAvatar()
			];
		}

		if ($this->getHeader() !== '') {
			$data['image'] = array_filter([
				'type' => 'Image',
				'mediaType' => $this->headerMediaType(),
				'url' => $this->getHeader(),
			], static fn (string $value): bool => $value !== '');
		}

		$result = array_merge(
			parent::exportAsActivityPub(),
			$data
		);

		if ($this->isCompleteDetails()) {
			$result['details'] = $this->getDetailsAll();
			$result['viewerLink'] = $this->getViewerLink();
		}

		return $result;
	}

	/**
	 * The `source` half of Mastodon's CredentialAccount: an account's own
	 * editable copy of its settings. Not part of `exportAsLocal()`, as it
	 * carries private data such as `follow_requests_count`; as on Mastodon,
	 * only `verify_credentials` and `update_credentials` include it.
	 *
	 * @return array<string, mixed>
	 */
	public function exportSourceAsLocal(): array {
		$details = $this->getDetailsAll();

		return [
			'privacy' => $this->getPrivacy(),
			'sensitive' => $this->isSensitive(),
			'language' => $this->getLanguage(),
			// the account's own editable copy, so the bio is the plain text it
			// is stored as, never the rendered HTML
			'note' => $this->isLocal() ? $this->getSummary() : $this->getDescription(),
			'fields' => $this->getFields(),
			'follow_requests_count' => $this->getInt('count.follow_requests', $details),
		];
	}

	/**
	 * The banner of an account without one on the client API: a plain image of
	 * the right shape, as Mastodon's `missing.png`, as a PNG because some
	 * clients cannot draw an SVG. Never the avatar.
	 */
	public function placeholderHeader(IURLGenerator $urlGenerator): string {
		return $urlGenerator->getAbsoluteURL(
			$urlGenerator->imagePath(SocialApp::APP_ID, 'header-missing.png')
		);
	}

	/**
	 * The picture shown for an account that has none cached yet: for a local
	 * account its Nextcloud avatar, which every user has (generated from the
	 * initials when nothing was uploaded), the app icon otherwise.
	 */
	public function placeholderImage(IURLGenerator $urlGenerator): string {
		if ($this->localUserId() !== '') {
			return self::localAvatarUrl($urlGenerator, $this->getPreferredUsername());
		}

		return $urlGenerator->getAbsoluteURL(
			$urlGenerator->imagePath(SocialApp::APP_ID, 'social.svg')
		);
	}

	/**
	 * Where this app serves a local account's Nextcloud avatar: by username,
	 * never by login, which Nextcloud's own route (`AvatarController`) would
	 * expose. The avatar's version is in the address.
	 */
	public static function localAvatarUrl(IURLGenerator $urlGenerator, string $username, ?int $version = null): string {
		$parameters = ['username' => $username, 'size' => 128];
		if ($version !== null) {
			$parameters['v'] = $version;
		}

		return $urlGenerator->linkToRouteAbsolute('social.Avatar.avatar', $parameters);
	}

	/**
	 * The address the icon is published at; for a local account always this
	 * app's avatar route of the username, so the login is never published.
	 */
	private function iconUrl(Document $icon, IURLGenerator $urlGenerator): string {
		if (!$this->isLocal() || $icon->getLocalCopy() !== Document::COPY_LOCAL_AVATAR
			|| $this->getPreferredUsername() === '') {
			return $icon->getMediaUrl($urlGenerator);
		}

		parse_str((string)parse_url($icon->getUrl(), PHP_URL_QUERY), $query);
		$version = (isset($query['v']) && is_string($query['v']) && ctype_digit($query['v'])) ? (int)$query['v'] : null;

		return self::localAvatarUrl($urlGenerator, $this->getPreferredUsername(), $version);
	}

	/**
	 * Where this instance serves the thumbnail of a cached remote icon, or
	 * `$avatar` where there is none: a local account's avatar route is
	 * already small, and an icon without a resized copy has only the original.
	 */
	private function smallIconUrl(IURLGenerator $urlGenerator, string $avatar): string {
		if (!$this->hasIcon()) {
			return $avatar;
		}

		$icon = $this->getIcon();
		$resized = $icon->getResizedCopy();
		if (!Document::isStoredName($icon->getLocalCopy()) || !Document::isStoredName($resized)
			|| $resized === $icon->getLocalCopy()) {
			return $avatar;
		}

		return $icon->getResizedMediaUrl($urlGenerator);
	}

	/**
	 * Where this instance serves the account's picture, its thumbnail where
	 * there is one, or `''` while it serves none: never the origin of a remote
	 * icon, which the content policy blocks and which would tell the origin
	 * who is looking.
	 */
	public function servedAvatar(IURLGenerator $urlGenerator): string {
		if (!$this->hasIcon()) {
			return '';
		}

		$avatar = $this->iconUrl($this->getIcon(), $urlGenerator);

		return ($avatar === '') ? '' : $this->smallIconUrl($urlGenerator, $avatar);
	}

	/**
	 * @return array
	 */
	#[\Override]
	public function exportAsLocal(): array {
		$avatarDefault = false;
		if ($this->hasIcon()) {
			// an icon with no local copy yet -- fetched by the next cache run,
			// or replaced a moment ago by a removed or renamed avatar -- has
			// no address here, and the origin is not offered in its place
			$avatar = $this->iconUrl($this->getIcon(), Server::get(IURLGenerator::class));
			if ($avatar === '') {
				$avatar = $this->placeholderImage(Server::get(IURLGenerator::class));
				$avatarDefault = true;
			}
		} elseif ($this->getAvatar() === '') {
			// an account that never set a picture: the client API promises a
			// URL, and a local account always has Nextcloud's own avatar
			$avatar = $this->placeholderImage(Server::get(IURLGenerator::class));
			$avatarDefault = true;
		}

		$avatar ??= $this->getAvatar();
		$avatarSmall = $avatarDefault ? $avatar : $this->smallIconUrl(Server::get(IURLGenerator::class), $avatar);

		$headerUrl = $this->servedHeader(Server::get(IURLGenerator::class));
		$headerDefault = ($headerUrl === '');
		if ($headerDefault) {
			$headerUrl = $this->placeholderHeader(Server::get(IURLGenerator::class));
		}
		$details = $this->getDetailsAll();
		// when the page a field names was last seen linking back with rel="me"
		// (ProfileLinkVerifier); null until it has, as on Mastodon
		$verified = $details['fields_verified'] ?? [];
		$local = $this->isLocal();
		$fields = array_map(
			fn (array $field): array => array_merge($local ? $field : $this->remoteField($field), [
				'verified_at' => (isset($verified[$field['value']]) && is_string($verified[$field['value']])) ? $verified[$field['value']] : null,
			]),
			$this->getFields()
		);
		$result
			= [
				'id' => (string)$this->getNid(),
				'username' => $this->getPreferredUsername(),
				'acct' => $this->isLocal() ? $this->getPreferredUsername() : $this->getAccount(),
				'display_name' => $this->getName(),
				'locked' => $this->isLocked(),
				'bot' => $this->isBot(),
				'discoverable' => $this->isDiscoverable(),
				'indexable' => $this->isIndexable(),
				'profile_layout' => $this->getProfileLayout(),
				// Mastodon's flag for "this is not a person": a channel is a
				// `Group`, which clients should offer to subscribe to, not follow.
				'group' => $this->getType() === Group::TYPE,
				'created_at' => gmdate('Y-m-d\TH:i:s', $this->getCreation()) . '.000Z',
				'note' => $this->isLocal() ? $this->bioAsHtml() : $this->getDescription(),
				'url' => $this->getId(),
				'avatar' => $avatar,
				'avatar_static' => $avatar,
				// this app's own: the same picture at most
				// `CacheDocumentService::AVATAR_THUMBNAIL` px across where this
				// instance has one, `avatar` otherwise; what the web UI draws
				// at 64 px and less
				'avatar_small' => $avatarSmall,
				'header' => $headerUrl,
				'header_static' => $headerUrl,
				// this app's own: whether `avatar` and `header` are placeholders
				// rather than pictures the account set, which a client could
				// otherwise only guess from the shape of the URL
				'avatar_default' => $avatarDefault,
				'header_default' => $headerDefault,
				'followers_count' => $this->getInt('count.followers', $details),
				'following_count' => $this->getInt('count.following', $details),
				'statuses_count' => $this->getInt('count.post', $details),
				// null, not '', while nothing was posted: a date-or-null field in Mastodon's entity
				'last_status_at' => self::lastStatusDate($this->get('last_post_creation', $details)),
				// Mastodon's public roles, always a list; the credentials
				// routes put the account's own highlighted role in it
				'roles' => [],
				'emojis' => $this->servedEmojis($this->getEmojis()),
				'fields' => $fields,
				// the pronoun and support rows as their own keys, so a client
				// need not know the spellings; still left in `fields` for other
				// networks
				'pronouns' => $this->getPronouns(),
				'support_link' => $this->getSupportLink(),
				// a local account's Bluesky handle and DID, attached by the
				// controllers that know them (see LocalController::attachBluesky)
				'bluesky' => (isset($details[Details::BLUESKY]) && is_array($details[Details::BLUESKY])) ? $details[Details::BLUESKY] : null,
				// this app's own: this instance's verification of the account,
				// with who it is in the name of (VerificationService), or null
				'verification' => self::verificationOf($this->getId()),
				// this app's own: the Nextcloud user a local account belongs
				// to, which its face and its Nextcloud profile page go by
				'nextcloud_user' => $this->nextcloudUser(),
			];
		if ($this->shouldPublishProfileLayout()) {
			$result['profile_layout'] = $this->getProfileLayout();
		}

		if ($this->getMovedTo() !== '') {
			$result['moved'] = $this->exportMovedAccount();
		}

		if ($this->hideCollections !== null) {
			$result['hide_collections'] = $this->hideCollections;
		}

		return array_merge(parent::exportAsLocal(), $result);
	}

	/**
	 * Mastodon's `last_status_at` is a date (`YYYY-MM-DD`), never a time, as
	 * clients show it verbatim. A stored value with a time is cut to its date;
	 * anything that is not a date is null.
	 */
	public static function lastStatusDate(string $stored): ?string {
		if (preg_match('/^\d{4}-\d{2}-\d{2}/', $stored, $date) !== 1) {
			return null;
		}

		return $date[0];
	}

	/**
	 * The Nextcloud user a local account belongs to, or null for a remote
	 * account, team account or channel, or when this reader may not know it.
	 * Signed-in users are told; visitors only when it equals the username, so
	 * an account named apart from its login does not reveal the login.
	 */
	public function nextcloudUser(): ?string {
		$userId = $this->localUserId();
		if ($userId === '') {
			return null;
		}

		return ($userId === $this->getPreferredUsername() || self::readerIsSignedIn()) ? $userId : null;
	}

	/**
	 * The Nextcloud user of a local person account whoever reads it, or ''
	 * for a remote account, a team account or a channel.
	 */
	private function localUserId(): string {
		if (!$this->isLocal() || $this->getPreferredUsername() === '') {
			return '';
		}

		$userId = $this->getUserId() !== '' ? $this->getUserId() : self::userIdOf($this->getPreferredUsername());
		if ($userId === '' || str_starts_with($userId, 'team/') || str_starts_with($userId, 'channel/')) {
			return '';
		}

		return $userId;
	}

	/**
	 * The Nextcloud user of a local username, cached per process. Every local
	 * account read without its user since the last lookup is resolved in the
	 * same query (see importFromDatabase()), so a page by twenty authors costs
	 * one query. An unknown username is remembered as ''.
	 */
	private static function userIdOf(string $username): string {
		if (!array_key_exists($username, self::$userIds)) {
			self::$userIdsWanted[$username] = true;
			$usernames = array_map('strval', array_keys(self::$userIdsWanted));
			self::$userIdsWanted = [];
			try {
				$found = Server::get(ActorsRequest::class)->userIdsOf($usernames);
			} catch (Throwable) {
				return '';
			}
			foreach ($usernames as $name) {
				self::$userIds[$name] = $found[$name] ?? '';
			}
		}

		return self::$userIds[$username];
	}

	/** Forgets the users looked up so far; see `ProcessMemos`. */
	public static function forgetUserIds(): void {
		self::$userIds = [];
		self::$userIdsWanted = [];
	}

	private static function readerIsSignedIn(): bool {
		try {
			return Server::get(IUserSession::class)->getUser() !== null;
		} catch (Throwable) {
			return false;
		}
	}

	/**
	 * Read from the service rather than stored on the actor: a cached actor
	 * is rewritten whole whenever it is fetched again. Null where there is
	 * no service to ask, as in a unit test.
	 *
	 * @return array{by: string, issuer: string, created_at: string}|null
	 */
	private static function verificationOf(string $actorId): ?array {
		try {
			return Server::get(VerificationService::class)->exportOf($actorId);
		} catch (Throwable) {
			return null;
		}
	}

	/**
	 * The `moved` account entity behind the "has moved" banner: the cached
	 * target when known, otherwise a full-shaped stub derived from the id.
	 * Never follows a target that moved on again.
	 */
	private function exportMovedAccount(): array {
		$target = $this->movedToActor;
		if ($target === null) {
			$target = new Person();
			$path = (string)parse_url($this->movedTo, PHP_URL_PATH);
			$username = basename(rtrim($path, '/'));
			$username = ltrim($username, '@');
			$host = (string)parse_url($this->movedTo, PHP_URL_HOST);
			$target->setId($this->movedTo);
			$target->setUrl($this->movedTo);
			$target->setPreferredUsername($username)
				->setAccount($host === '' ? $username : $username . '@' . $host);
		}

		$export = $target->exportAsLocal();
		unset($export['moved']);

		return $export;
	}
}
