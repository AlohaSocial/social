<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2018 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Model\ActivityPub\Object;

use JsonSerializable;
use OCA\Social\AP;
use OCA\Social\Db\RenditionsRequest;
use OCA\Social\Db\VideoViewsRequest;
use OCA\Social\Exceptions\ItemAlreadyExistsException;
use OCA\Social\Exceptions\ItemNotFoundException;
use OCA\Social\Model\ActivityPub\ACore;
use OCA\Social\Model\ActivityPub\Actor\Person;
use OCA\Social\Model\ActivityPub\Stream;
use OCA\Social\Model\Client\MediaAttachment;
use OCA\Social\Model\Details;
use OCA\Social\Service\ChannelService;
use OCA\Social\Service\ConfigService;
use OCA\Social\Service\PeerTubeService;
use OCA\Social\Tools\ActivityPubEvent;
use OCP\IURLGenerator;
use OCP\Server;
use Throwable;

class Note extends Stream implements JsonSerializable {
	#[\Override]
	protected function activityPubContextExtensions(): array {
		$extensions = parent::activityPubContextExtensions();
		if (ActivityPubEvent::fromStream($this) !== null) {
			$extensions['ical'] = 'http://www.w3.org/2002/12/cal/ical#';
		}
		return $extensions;
	}
	private string $name = '';
	/** @var ?bool A per-recipient wire-format override; never persisted. */
	private ?bool $videoRepresentationOverride = null;
	public const TYPE = 'Note';

	private array $hashtags = [];

	public function __construct(?ACore $parent = null) {
		parent::__construct($parent);

		$this->setType(self::TYPE);
	}

	#[\Override]
	public function getHashtags(): array {
		return $this->hashtags;
	}

	public function setHashtags(array $hashtags): Note {
		$this->hashtags = $hashtags;

		return $this;
	}

	public function fillMentions(): void {
		$personInterface = AP::instance()->getInterfaceFromType(Person::TYPE);
		$mentions = [];

		foreach ($this->getTags('Mention') as $item) {
			$username = ltrim($this->get('name', $item), '@');
			$url = $this->get('href', $item);
			$acct = $username;
			// Some implementations name a remote mention without its host;
			// the actor URL still tells which server the account is on.
			if (!str_contains($username, '@') && $username !== '') {
				$host = parse_url($url, PHP_URL_HOST);
				if (is_string($host) && $host !== '') {
					$acct = $username . '@' . $host;
				}
			}
			$mention = [
				'id' => 0,
				'username' => $username,
				'url' => $url,
				'acct' => $acct,
			];

			try {
				/** @var Person $actor */
				$actor = $personInterface->getItemById($url);
				$mention = self::mentionOf($actor, $url);
			} catch (ItemNotFoundException $e) {
			}

			$mentions[] = $mention;
		}

		$this->setDetailArray(Details::MENTIONS, $mentions);
	}

	/**
	 * Adds a known account to the client's `mentions`, once. What a post
	 * written here is given as each Mention tag is added to it.
	 */
	public function addMention(Person $actor, string $url): void {
		$mentions = $this->getDetails(Details::MENTIONS);
		$entry = self::mentionOf($actor, $url);
		foreach ($mentions as $mention) {
			if (!is_array($mention)) {
				continue;
			}
			if (($mention['url'] ?? '') === $entry['url'] || ($mention['url'] ?? '') === $url
				|| ($entry['id'] !== '0' && (string)($mention['id'] ?? '') === $entry['id'])) {
				return;
			}
		}

		$mentions[] = $entry;
		$this->setDetailArray(Details::MENTIONS, $mentions);
	}

	/**
	 * One entry of Mastodon's `Status.mentions` for a known account: bare
	 * `acct` for an account of this instance, as `Account.acct` is.
	 *
	 * @return array{id: string, username: string, url: string, acct: string}
	 */
	public static function mentionOf(Person $actor, string $url): array {
		$profile = $actor->getUrl();

		return [
			'id' => (string)$actor->getNid(),
			'username' => $actor->getPreferredUsername(),
			'url' => ($profile !== '') ? $profile : $url,
			'acct' => $actor->isLocal() ? $actor->getPreferredUsername() : $actor->getAccount(),
		];
	}

	public function fillHashtags(): void {
		$tags = $this->getTags('Hashtag');
		$hashtags = [];
		foreach ($tags as $tag) {
			$hashtag = $tag['name'];
			if (substr($hashtag, 0, 1) === '#') {
				$hashtag = substr($hashtag, 1);
			}
			$hashtags[] = trim($hashtag);
		}

		$this->setHashtags($hashtags);
	}

	/**
	 * @throws ItemAlreadyExistsException
	 */
	#[\Override]
	public function import(array $data): void {
		parent::import($data);
		if (($data['type'] ?? '') === 'Event') {
			$this->setSubType('Event');
			$event = ActivityPubEvent::metadata($data);
			$this->setDetailArray(Details::EVENT, $event);
		}

		$this->fillHashtags();
		$this->fillMentions();
		$this->setName($this->voteOption($data));
	}

	/**
	 * The option a poll vote chose: Mastodon votes with a `Note` that has a
	 * `name`, an `inReplyTo` and no `content`. Anything else with a `name` — a
	 * PeerTube video's title, say — is not a vote and keeps none here.
	 */
	private function voteOption(array $data): string {
		if (($data['type'] ?? '') !== self::TYPE
			|| ($data['content'] ?? '') !== ''
			|| ($data['inReplyTo'] ?? '') === '') {
			return '';
		}

		$name = $data['name'] ?? '';

		return is_string($name) ? trim($name) : '';
	}

	#[\Override]
	public function importFromDatabase(array $data): void {
		parent::importFromDatabase($data);

		$this->setHashtags($this->getArray('hashtags', $data, []));
	}

	public function getName(): string {
		return $this->name;
	}

	public function setName(string $name): self {
		$this->name = $name;

		return $this;
	}

	/** Keep a post as a Note, or publish it as Video, for one recipient only. */
	public function setVideoRepresentationOverride(?bool $useVideo): self {
		$this->videoRepresentationOverride = $useVideo;

		return $this;
	}

	#[\Override]
	public function jsonSerialize(): array {
		$result = parent::jsonSerialize();

		if ($this->getName() !== '') {
			// a poll vote: the chosen option travels in `name`
			$result['name'] = $this->getName();
		}

		// `hashtags` is this app's own shape and predates the client API.
		// Mastodon's `tags: [{name, url}]` carries the same data and is what a
		// client reads, so the bare-string version stays out of that format.
		if ($this->isCompleteDetails() && $this->getExportFormat() !== self::FORMAT_LOCAL) {
			$result['hashtags'] = $this->getHashtags();
		}

		$result = $this->asVideoIfItIsOne($result);
		$result = $this->asEventIfItIsOne($result);

		$this->cleanArray($result);

		return $result;
	}

	/** Publish locally authored event details using ActivityStreams' Event shape. */
	private function asEventIfItIsOne(array $result): array {
		if ($this->getExportFormat() === self::FORMAT_LOCAL
			|| !$this->isLocal()
			|| $this->getSubType() !== 'Event') {
			return $result;
		}

		$event = ActivityPubEvent::fromStream($this);
		if ($event === null || $event['start_time'] === null) {
			return $result;
		}

		$result['type'] = 'Event';
		// Mastodon converts Event objects into statuses using `content`, or
		// `name` only when content is absent. Keep the title in `name` for
		// Event-aware servers and append readable details for status clients.
		$escape = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
		$details = [];
		if ($event['name'] !== '') {
			$details[] = '<strong>' . $escape($event['name']) . '</strong>';
		}
		$details[] = 'Starts: ' . substr($event['start_time'], 0, 10) . ' ' . substr($event['start_time'], 11, 5) . ' UTC';
		if ($event['end_time'] !== null) {
			$details[] = 'Ends: ' . substr($event['end_time'], 0, 10) . ' ' . substr($event['end_time'], 11, 5) . ' UTC';
		}
		if ($event['location'] !== '') {
			$details[] = 'Location: ' . $escape($event['location']);
		}
		$result['content'] = (string)($result['content'] ?? '') . '<p>' . implode('<br>', $details) . '</p>';
		$language = $this->getLanguage();
		if ($language !== '' && isset($result['contentMap'][$language])) {
			$result['contentMap'][$language] = $result['content'];
		}
		$result['name'] = $event['name'];
		$result['startTime'] = $event['start_time'];
		if (isset($event['status'])) {
			$result['ical:status'] = strtoupper($event['status']);
		}
		if ($event['end_time'] !== null) {
			$result['endTime'] = $event['end_time'];
		}
		if ($event['location'] !== '') {
			$result['location'] = ['type' => 'Place', 'name' => $event['location']];
		}

		return $result;
	}

	/**
	 * A post that is a video goes onto the wire as a `Video`, not a `Note`,
	 * since PeerTube and other video-native servers ingest only `Video`. Only
	 * the serialisation changes; the row stays a `Note`.
	 *
	 * Only on the wire (the client API has no `Video`), only for local posts,
	 * and only when the post is one video (`PeerTubeService::soleVideo()`).
	 * Without an override it is a `Video` only where the administrator turned
	 * `Video` on for everybody (`ConfigService::videoObjectMode()`); the
	 * outbound queue and the object endpoint override it on a cloned post for
	 * a peer whose software is known (PeerTube gets `Video`, Pixelfed `Note`),
	 * and the queue signs each variant. `attachment` is present either way.
	 */
	private function asVideoIfItIsOne(array $result): array {
		if ($this->getExportFormat() === self::FORMAT_LOCAL || !$this->isLocal()) {
			return $result;
		}
		if ($this->getSubType() === 'Event') {
			return $result;
		}
		if ($this->videoRepresentationOverride === false) {
			return $result;
		}

		$video = PeerTubeService::soleVideo($this->getAttachments());
		if ($video === null) {
			return $result;
		}

		try {
			if ($this->videoRepresentationOverride !== true
				&& Server::get(ConfigService::class)->videoObjectMode() !== ConfigService::VIDEO_OBJECTS_ON) {
				return $result;
			}

			// The channel it is filed under: PeerTube looks for a `Group` and
			// refuses a video without one. Read, never created: the channel is
			// made when the post is written (`PostService::createPost()`), as
			// creating an actor while serialising would write on a read path.
			$attributedTo = Server::get(ChannelService::class)->attributionOf($this->getAttributedTo());
		} catch (Throwable $e) {
			// nothing to resolve it from: publish the post as it was rather
			// than lose it over a setting
			return $result;
		}

		$asVideo = PeerTubeService::asVideo(
			$result,
			$video,
			$this->getId(),
			$attributedTo,
			// how many times it was watched here, which is what PeerTube shows
			// under a video; one query, on the same single-post path as below
			$this->getLocalVideoViews() ?? self::viewsOf($this->getId()),
			// what the author said it is, where they said anything: a title
			// taken out of the first line is a guess, and a guess is only worth
			// making when nobody has answered
			$this->getVideoMeta(),
			// where the video has been laddered, the sizes it also exists at.
			// One query, on the wire-export path of a single post that has a
			// single video on it -- never on a timeline read.
			self::rungsOf($video)
		);

		// a post that cannot make a `Video` PeerTube would accept stays the
		// `Note` it was; see `PeerTubeService::asVideo()`
		return $asVideo ?? $result;
	}

	/**
	 * The rungs of a laddered video, addressed absolutely; empty for a video
	 * with no ladder. The attachment's `hls_url` is asked first, so the usual
	 * case costs no query.
	 *
	 * @return array<array{height: int, size: int, bandwidth: int, href: string}>
	 */
	/** How many times a video posted here was watched; 0 when that cannot be read. */
	private static function viewsOf(string $id): int {
		try {
			return Server::get(VideoViewsRequest::class)->countsFor([$id])[md5($id)] ?? 0;
		} catch (Throwable $e) {
			return 0;
		}
	}

	private static function rungsOf(MediaAttachment $video): array {
		if ($video->getHlsUrl() === '') {
			return [];
		}

		try {
			$renditions = Server::get(RenditionsRequest::class)->forDocument((int)$video->getId());
			$urlGenerator = Server::get(IURLGenerator::class);
		} catch (Throwable $e) {
			return [];
		}

		$rungs = [];
		foreach ($renditions as $rendition) {
			$rungs[] = [
				'height' => $rendition->getHeight(),
				'size' => $rendition->getSize(),
				'bandwidth' => $rendition->getBandwidth(),
				'href' => $urlGenerator->linkToRouteAbsolute('social.MediaApi.mediaLadderFile', [
					'uuid' => self::ladderUuid($video),
					'height' => $rendition->getHeight(),
				]),
			];
		}

		return $rungs;
	}

	/**
	 * The uuid the ladder routes are keyed on, read back out of the master
	 * url the attachment already carries — rather than fetched again from the
	 * document row it came from.
	 */
	private static function ladderUuid(MediaAttachment $video): string {
		$path = parse_url($video->getHlsUrl(), PHP_URL_PATH);

		return ($path === false || $path === null) ? '' : basename($path);
	}
}
