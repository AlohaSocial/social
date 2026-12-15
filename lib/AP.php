<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2018 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social;

use OCA\Social\Exceptions\ItemUnknownException;
use OCA\Social\Exceptions\RedundancyLimitException;
use OCA\Social\Interfaces\Activity\AcceptInterface;
use OCA\Social\Interfaces\Activity\AddInterface;
use OCA\Social\Interfaces\Activity\ApproveReplyInterface;
use OCA\Social\Interfaces\Activity\BlockInterface;
use OCA\Social\Interfaces\Activity\CreateInterface;
use OCA\Social\Interfaces\Activity\DeleteInterface;
use OCA\Social\Interfaces\Activity\InteractionRequestInterface;
use OCA\Social\Interfaces\Activity\MoveInterface;
use OCA\Social\Interfaces\Activity\QuoteRequestInterface;
use OCA\Social\Interfaces\Activity\RejectInterface;
use OCA\Social\Interfaces\Activity\RemoveInterface;
use OCA\Social\Interfaces\Activity\ReplyRequestInterface;
use OCA\Social\Interfaces\Activity\StoryAnswerInterface;
use OCA\Social\Interfaces\Activity\UndoInterface;
use OCA\Social\Interfaces\Activity\UpdateInterface;
use OCA\Social\Interfaces\Actor\ApplicationInterface;
use OCA\Social\Interfaces\Actor\GroupInterface;
use OCA\Social\Interfaces\Actor\OrganizationInterface;
use OCA\Social\Interfaces\Actor\PersonInterface;
use OCA\Social\Interfaces\Actor\ServiceInterface;
use OCA\Social\Interfaces\IActivityPubInterface;
use OCA\Social\Interfaces\Internal\SocialAppNotificationInterface;
use OCA\Social\Interfaces\Object\AnnounceInterface;
use OCA\Social\Interfaces\Object\DislikeInterface;
use OCA\Social\Interfaces\Object\DocumentInterface;
use OCA\Social\Interfaces\Object\EmojiReactInterface;
use OCA\Social\Interfaces\Object\FlagInterface;
use OCA\Social\Interfaces\Object\FollowInterface;
use OCA\Social\Interfaces\Object\ImageInterface;
use OCA\Social\Interfaces\Object\LikeInterface;
use OCA\Social\Interfaces\Object\NoteInterface;
use OCA\Social\Interfaces\Object\PlaylistInterface;
use OCA\Social\Interfaces\Object\StoryInterface;
use OCA\Social\Model\ActivityPub\ACore;
use OCA\Social\Model\ActivityPub\Activity\Accept;
use OCA\Social\Model\ActivityPub\Activity\Add;
use OCA\Social\Model\ActivityPub\Activity\AnnounceRequest;
use OCA\Social\Model\ActivityPub\Activity\ApproveReply;
use OCA\Social\Model\ActivityPub\Activity\Block;
use OCA\Social\Model\ActivityPub\Activity\Create;
use OCA\Social\Model\ActivityPub\Activity\Delete;
use OCA\Social\Model\ActivityPub\Activity\LikeRequest;
use OCA\Social\Model\ActivityPub\Activity\Move;
use OCA\Social\Model\ActivityPub\Activity\QuoteRequest;
use OCA\Social\Model\ActivityPub\Activity\Reject;
use OCA\Social\Model\ActivityPub\Activity\Remove;
use OCA\Social\Model\ActivityPub\Activity\ReplyRequest;
use OCA\Social\Model\ActivityPub\Activity\StoryReaction;
use OCA\Social\Model\ActivityPub\Activity\StoryReply;
use OCA\Social\Model\ActivityPub\Activity\Undo;
use OCA\Social\Model\ActivityPub\Activity\Update;
use OCA\Social\Model\ActivityPub\Activity\View;
use OCA\Social\Model\ActivityPub\Actor\Application;
use OCA\Social\Model\ActivityPub\Actor\Group;
use OCA\Social\Model\ActivityPub\Actor\Organization;
use OCA\Social\Model\ActivityPub\Actor\Person;
use OCA\Social\Model\ActivityPub\Actor\Service;
use OCA\Social\Model\ActivityPub\Internal\SocialAppNotification;
use OCA\Social\Model\ActivityPub\Object\Announce;
use OCA\Social\Model\ActivityPub\Object\Dislike;
use OCA\Social\Model\ActivityPub\Object\Document;
use OCA\Social\Model\ActivityPub\Object\EmojiReact;
use OCA\Social\Model\ActivityPub\Object\Flag;
use OCA\Social\Model\ActivityPub\Object\Follow;
use OCA\Social\Model\ActivityPub\Object\Image;
use OCA\Social\Model\ActivityPub\Object\Like;
use OCA\Social\Model\ActivityPub\Object\Note;
use OCA\Social\Model\ActivityPub\Object\Playlist;
use OCA\Social\Model\ActivityPub\Object\Question;
use OCA\Social\Model\ActivityPub\Object\ReplyAuthorization;
use OCA\Social\Model\ActivityPub\Object\Story;
use OCA\Social\Model\ActivityPub\Object\Tombstone;
use OCA\Social\Model\ActivityPub\OrderedCollection;
use OCA\Social\Model\ActivityPub\Stream;
use OCA\Social\Model\Details;
use OCA\Social\Security\HtmlSanitizer;
use OCA\Social\Service\ConfigService;
use OCA\Social\Service\PeerTubeService;
use OCA\Social\Service\ReactionService;
use OCA\Social\Tools\Traits\TArrayTools;
use OCP\Server;

class AP {
	use TArrayTools;

	public const REDUNDANCY_LIMIT = 10;

	/**
	 * Object types other servers `Create` into a timeline that this app has no
	 * model of its own for: PeerTube's `Video`, Plume and WriteFreely's
	 * `Article`, Mobilizon's `Event`, Lemmy's `Page` and Funkwhale's `Audio`.
	 * They are modelled as a `Note`, which everything downstream understands,
	 * with the wire type kept in `subtype`. Article and Page titles become an
	 * escaped heading before a non-empty body.
	 */
	public const NOTE_LIKE_TYPES = ['Video', 'Article', 'Page', 'Event', 'Audio'];

	/**
	 * Resolved on first use by instance(), so autoloading the class builds
	 * none of the interface services.
	 */
	private static ?AP $instance = null;

	public function __construct(
		public AcceptInterface $acceptInterface,
		public AddInterface $addInterface,
		public StoryAnswerInterface $storyAnswerInterface,
		public AnnounceInterface $announceInterface,
		public BlockInterface $blockInterface,
		public CreateInterface $createInterface,
		public DeleteInterface $deleteInterface,
		public DocumentInterface $documentInterface,
		public FlagInterface $flagInterface,
		public FollowInterface $followInterface,
		public ImageInterface $imageInterface,
		public LikeInterface $likeInterface,
		public EmojiReactInterface $emojiReactInterface,
		public StoryInterface $storyInterface,
		public MoveInterface $moveInterface,
		public NoteInterface $noteInterface,
		public SocialAppNotificationInterface $notificationInterface,
		public PersonInterface $personInterface,
		public ServiceInterface $serviceInterface,
		public GroupInterface $groupInterface,
		public OrganizationInterface $organizationInterface,
		public ApplicationInterface $applicationInterface,
		public RejectInterface $rejectInterface,
		public RemoveInterface $removeInterface,
		public UndoInterface $undoInterface,
		public UpdateInterface $updateInterface,
		public QuoteRequestInterface $quoteRequestInterface,
		public ReplyRequestInterface $replyRequestInterface,
		public ConfigService $configService,
		public ApproveReplyInterface $approveReplyInterface,
		public DislikeInterface $dislikeInterface,
		public PlaylistInterface $playlistInterface,
		public PeerTubeService $peerTubeService,
		public ?InteractionRequestInterface $interactionRequestInterface = null,
	) {
	}

	/**
	 * The registry, built on first use. A container exception is let out,
	 * since it says what could not be built.
	 */
	public static function instance(): self {
		return self::$instance ??= Server::get(self::class);
	}

	/**
	 * Replace the registry, or clear it with null so the next instance()
	 * rebuilds. For the unit suite, which installs a double here.
	 */
	public static function set(?self $instance): void {
		self::$instance = $instance;
	}

	/**
	 * Builds an item from a document somebody else wrote. `actor_info`, this
	 * app's own `FORMAT_LOCAL` field, is not read here: `getActorId()` would
	 * trust it, so a peer could hand over an unchecked actor. Who acted is the
	 * `actor` id and what the actor cache says about it.
	 */
	public function getItemFromData(array $data, ?ACore $parent = null, int $level = 0, array $atprotoStreamedBlobs = [], bool $deferAttachmentDownloads = false): ACore {
		if (++$level > self::REDUNDANCY_LIMIT) {
			throw new RedundancyLimitException((string)$level);
		}

		$item = $this->getSimpleItemFromData($data, $atprotoStreamedBlobs, $deferAttachmentDownloads);
		if ($parent !== null) {
			$item->setParent($parent);
		}

		$this->getObjectFromData($data, $item, $level, $atprotoStreamedBlobs, $deferAttachmentDownloads);

		return $item;
	}

	public function getObjectFromData(array $data, ACore &$item, int $level, array $atprotoStreamedBlobs = [], bool $deferAttachmentDownloads = false) {
		$objectData = $this->getArray('object', $data, []);
		if ($objectData === []) {
			$objectId = $this->get('object', $data, '');
			if ($objectId !== '') {
				$item->setObjectId($objectId);
			}

			return;
		}

		try {
			$item->setObject($this->getItemFromData($objectData, $item, $level, $atprotoStreamedBlobs, $deferAttachmentDownloads));
		} catch (ItemUnknownException $e) {
			// a type this app has no model for: keep the id so the inbox can
			// log it and a later pass resolve it
			$objectId = $this->get('id', $objectData, '');
			if ($objectId !== '') {
				$item->setObjectId($objectId);
			}
		}
	}

	public function getSimpleItemFromData(array $data, array $atprotoStreamedBlobs = [], bool $deferAttachmentDownloads = false): Acore {
		$type = $this->get('type', $data, '');
		// Misskey sends an emoji reaction as a Like with `_misskey_reaction`;
		// those become EmojiReact, ordinary Likes stay Likes
		$misskeyReaction = $data['_misskey_reaction']
			?? $data['misskey:_misskey_reaction']
			?? $data['https://misskey-hub.net/ns#_misskey_reaction']
			?? null;
		if ($type === Like::TYPE && is_string($misskeyReaction)
			&& ReactionService::isUsableEmoji($misskeyReaction)) {
			$type = EmojiReact::TYPE;
			$data['type'] = $type;
			$data['content'] = $misskeyReaction;
		}
		$item = $this->getItemFromType($type);
		if ($item instanceof Stream) {
			$item->setDeferAttachmentDownloads($deferAttachmentDownloads);
		}
		if ($item instanceof Stream && $atprotoStreamedBlobs !== []) {
			// This allowlist comes from PostMapper, not the incoming ActivityPub
			// document. Set it before import(): attachments are saved during import.
			$item->setAtprotoStreamedBlobs($atprotoStreamedBlobs);
		}
		$item->import($data);

		if (in_array($type, self::NOTE_LIKE_TYPES, true)) {
			$item->setSubType($type);
			$item->setType(Note::TYPE);

			if ($type === PeerTubeService::TYPE) {
				$this->fillVideo($item, $data);
			} else {
				$this->fillNoteLikeContent($item, $data);
			}
		}

		$item->setSource(json_encode($data, JSON_UNESCAPED_SLASHES));

		return $item;
	}

	/**
	 * A `Video`, `Audio` or `Event` usually carries its title in `name` and
	 * nothing in `content`, so the title (and its link, when that is not the
	 * object id) becomes the content, as Mastodon does. The note's `name` is
	 * not set: on a Note it means the option a poll vote chose
	 * (PollService::handleIncomingVote).
	 */
	private function fillNoteLikeContent(ACore $item, array $data): void {
		if (!$item instanceof Note) {
			return;
		}

		$this->fillTitle($item, $data);
		$this->appendLinkAttachment($item, $data);
	}

	private function fillTitle(Note $item, array $data): void {
		$name = trim($this->get('name', $data, ''));
		if ($name === '') {
			return;
		}
		$type = $this->get('type', $data, '');
		if (in_array($type, ['Article', 'Page'], true)) {
			$title = self::articleTitle($name);
			if ($title !== '') {
				$item->setDetail(Details::ARTICLE_TITLE, $title);
			}
		}
		$content = $item->getContent();
		if ($content !== '') {
			if (in_array($type, ['Article', 'Page'], true)) {
				$this->prependArticleTitle($item, $name, $content);
			}

			return;
		}

		$content = '<p>' . htmlspecialchars($name, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</p>';

		$url = $item->getUrl();
		if ($url !== '' && $url !== $item->getId()) {
			$href = htmlspecialchars($url, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
			$content .= '<p><a href="' . $href . '">' . $href . '</a></p>';
		}

		$item->setContent($content);
	}

	private function prependArticleTitle(Note $item, string $title, string $content): void {
		if (preg_match('/^\s*<(h[1-6]|p)\b[^>]*>(.*?)<\/\1>/is', $content, $matches) === 1) {
			$firstBlock = html_entity_decode(strip_tags($matches[2]), ENT_QUOTES | ENT_HTML5, 'UTF-8');
			if (trim($firstBlock) === $title) {
				return;
			}
		}

		$escapedTitle = htmlspecialchars($title, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
		$item->setContent('<h2>' . $escapedTitle . '</h2>' . $content);
	}

	private static function articleTitle(string $title): string {
		$title = trim(preg_replace('/\\s+/u', ' ', $title) ?? '');

		return mb_substr($title, 0, 500, 'UTF-8');
	}

	/**
	 * The link a link post is about, which Lemmy sends only as the sole
	 * `attachment` of a `Page` (`{type: "Link", href: …}`). There is no model
	 * for a `Link` attachment, so it is appended to the content as a link,
	 * which the link preview is also made from.
	 */
	private function appendLinkAttachment(Note $item, array $data): void {
		foreach (ACore::listOf('attachment', $data) as $attachment) {
			if (!is_array($attachment) || ($attachment['type'] ?? '') !== 'Link') {
				continue;
			}

			$href = is_string($attachment['href'] ?? null) ? $attachment['href'] : '';
			$scheme = strtolower((string)parse_url($href, PHP_URL_SCHEME));
			if (($scheme !== 'https' && $scheme !== 'http') || !HtmlSanitizer::isAllowedUrl($href)) {
				continue;
			}

			$escaped = htmlspecialchars($href, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
			if (!str_contains($item->getContent(), 'href="' . $escaped . '"')) {
				$item->setContent(
					$item->getContent() . '<p><a href="' . $escaped . '">' . $escaped . '</a></p>'
				);
			}

			return;
		}
	}

	/**
	 * A PeerTube `Video` puts four things where a `Note` does not look: `url`
	 * is a list (watch page, one link per resolution, HLS, torrent, magnet),
	 * `attributedTo` lists the channel and the account, the title is in
	 * `name` with a markdown `content`, and the thumbnail is in `icon`. It
	 * becomes a post with a title linking to the video, its description, and
	 * one attachment: the video, streamed from its instance.
	 *
	 * @see PeerTubeService
	 */
	private function fillVideo(ACore $item, array $data): void {
		if (!$item instanceof Note) {
			return;
		}

		$attributedTo = $this->peerTubeService->attributedTo($data);
		if ($attributedTo !== '') {
			$item->setAttributedTo($attributedTo);
		}

		$watch = $this->peerTubeService->watchUrl($data);
		if ($watch !== '') {
			$item->setUrl($watch);
		}

		$item->setContent($this->peerTubeService->content($data));

		// a reply here to a moderated video is held on the other side; this
		// lets the client say so
		if ($this->peerTubeService->repliesNeedApproval($data)) {
			$item->setReplyPolicy(Stream::REPLY_POLICY_APPROVAL);
		}

		// a reply to a video with comments off is dropped there, so it is
		// refused here instead
		if ($this->peerTubeService->commentsClosed($data)) {
			$item->closeReplies();
		}

		// everything else a `Note` has nowhere to put: category, licence,
		// chapters, captions, counters
		$meta = $this->peerTubeService->videoMeta($data);
		if ($meta !== []) {
			$item->setVideoMeta($meta);
		}

		// stored when the attachments are first read, like any others
		$peerTubeService = $this->peerTubeService;
		$item->preferAttachments(
			static fn (): array => $peerTubeService->attachments($data, $item)
		);
	}

	public function getItemFromType(string $type): ACore {
		switch ($type) {
			case Accept::TYPE:
				$item = new Accept();
				break;

			case Add::TYPE:
				$item = new Add();
				break;

			case View::TYPE:
				$item = new View();
				break;

			case ApproveReply::TYPE:
				$item = new ApproveReply();
				break;

			case Dislike::TYPE:
				$item = new Dislike();
				break;

			case Playlist::TYPE:
				$item = new Playlist();
				break;

			case StoryReaction::TYPE:
				$item = new StoryReaction();
				break;

			case StoryReply::TYPE:
				$item = new StoryReply();
				break;

			case Announce::TYPE:
				$item = new Announce();
				$item->setFilterDuplicate(true);
				break;

			case Block::TYPE:
				$item = new Block();
				break;

			case Move::TYPE:
				$item = new Move();
				break;

			case Create::TYPE:
				$item = new Create();
				break;

			case Delete::TYPE:
				$item = new Delete();
				break;

			case Document::TYPE:
				$item = new Document();
				break;

			case Flag::TYPE:
				$item = new Flag();
				break;

			case Follow::TYPE:
				$item = new Follow();
				break;

			case Image::TYPE:
				$item = new Image();
				break;

			case Like::TYPE:
				$item = new Like();
				break;

			case EmojiReact::TYPE:
				$item = new EmojiReact();
				break;

			case Note::TYPE:
				$item = new Note();
				break;

			case Story::TYPE:
				$item = new Story();
				break;

			case Question::TYPE:
				$item = new Question();
				break;

			case QuoteRequest::TYPE:
				$item = new QuoteRequest();
				break;

			case ReplyRequest::TYPE:
				$item = new ReplyRequest();
				break;
			case LikeRequest::TYPE:
				$item = new LikeRequest();
				break;
			case AnnounceRequest::TYPE:
				$item = new AnnounceRequest();
				break;
			case ReplyAuthorization::TYPE:
				$item = new ReplyAuthorization();
				break;

			case OrderedCollection::TYPE:
				$item = new OrderedCollection();
				break;

			case SocialAppNotification::TYPE:
				$item = new SocialAppNotification();
				break;

			case Stream::TYPE:
				$item = new Stream();
				break;

			case Person::TYPE:
				$item = new Person();
				break;

			case Reject::TYPE:
				$item = new Reject();
				break;

			case Remove::TYPE:
				$item = new Remove();
				break;

			case Service::TYPE:
				$item = new Service();
				break;

			case Group::TYPE:
				$item = new Group();
				break;

			case Organization::TYPE:
				$item = new Organization();
				break;

			case Application::TYPE:
				$item = new Application();
				break;

			case Tombstone::TYPE:
				$item = new Tombstone();
				break;

			case Undo::TYPE:
				$item = new Undo();
				break;

			case Update::TYPE:
				$item = new Update();
				break;

			default:
				if (!in_array($type, self::NOTE_LIKE_TYPES, true)) {
					throw new ItemUnknownException();
				}

				// see self::NOTE_LIKE_TYPES; getSimpleItemFromData() moves the
				// wire type into `subtype` once the data has been imported
				$item = new Note();
				break;
		}

		$item->setUrlCloud($this->configService->getCloudUrl());

		return $item;
	}

	public function getInterfaceForItem(Acore $activity): IActivityPubInterface {
		return $this->getInterfaceFromType($activity->getType());
	}

	public function getInterfaceFromType(string $type): IActivityPubInterface {
		switch ($type) {
			case Accept::TYPE:
				return $this->acceptInterface;
			case Add::TYPE:
				return $this->addInterface;
			case View::TYPE:
			case StoryReaction::TYPE:
			case StoryReply::TYPE:
				return $this->storyAnswerInterface;
			case ApproveReply::TYPE:
				return $this->approveReplyInterface;
			case Dislike::TYPE:
				return $this->dislikeInterface;
			case Playlist::TYPE:
				return $this->playlistInterface;
			case Announce::TYPE:
				return $this->announceInterface;
			case Block::TYPE:
				return $this->blockInterface;
			case Create::TYPE:
				return $this->createInterface;
			case Delete::TYPE:
				return $this->deleteInterface;
			case Document::TYPE:
				return $this->documentInterface;
			case Flag::TYPE:
				return $this->flagInterface;
			case Follow::TYPE:
				return $this->followInterface;
			case Image::TYPE:
				return $this->imageInterface;
			case Like::TYPE:
				return $this->likeInterface;
			case EmojiReact::TYPE:
				return $this->emojiReactInterface;
			case Move::TYPE:
				return $this->moveInterface;
			case Note::TYPE:
			case Question::TYPE:
				return $this->noteInterface;
			case Story::TYPE:
				return $this->storyInterface;
			case SocialAppNotification::TYPE:
				return $this->notificationInterface;
			case Person::TYPE:
				return $this->personInterface;
			case Reject::TYPE:
				return $this->rejectInterface;
			case Remove::TYPE:
				return $this->removeInterface;
			case Service::TYPE:
				return $this->serviceInterface;
				// actor types that are not Person (Lemmy communities, groups,
				// instance and relay actors), so they reach the actor cache
			case Group::TYPE:
				return $this->groupInterface;
			case Organization::TYPE:
				return $this->organizationInterface;
			case Application::TYPE:
				return $this->applicationInterface;
			case Undo::TYPE:
				return $this->undoInterface;
			case Update::TYPE:
				return $this->updateInterface;
			case QuoteRequest::TYPE:
				return $this->quoteRequestInterface;
			case ReplyRequest::TYPE:
				return $this->replyRequestInterface;
			case LikeRequest::TYPE:
			case AnnounceRequest::TYPE:
				return $this->interactionRequestInterface ?? throw new ItemUnknownException($type);
			default:
				// an item built elsewhere than getSimpleItemFromData() can still
				// carry the wire type; it is handled as the Note it was modelled as
				if (in_array($type, self::NOTE_LIKE_TYPES, true)) {
					return $this->noteInterface;
				}

				throw new ItemUnknownException($type);
		}
	}

	public function isActor(ACore $item): bool {
		$types = [
			Person::TYPE,
			Service::TYPE,
			Group::TYPE,
			Organization::TYPE,
			Application::TYPE
		];

		return (in_array($item->getType(), $types, true));
	}
}
