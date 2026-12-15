<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Service;

use Exception;
use OCA\Social\AP;
use OCA\Social\Atproto\Chat\ChatSender;
use OCA\Social\Db\ReactionsRequest;
use OCA\Social\Db\StreamRequest;
use OCA\Social\Exceptions\ActionDoesNotExistException;
use OCA\Social\Exceptions\BlockedByException;
use OCA\Social\Exceptions\ItemUnknownException;
use OCA\Social\Exceptions\StreamNotFoundException;
use OCA\Social\Model\ActivityPub\ACore;
use OCA\Social\Model\ActivityPub\Activity\Undo;
use OCA\Social\Model\ActivityPub\Actor\Person;
use OCA\Social\Model\ActivityPub\Object\EmojiReact;
use OCA\Social\Model\ActivityPub\Stream;
use OCA\Social\Model\CustomEmoji;
use OCA\Social\Model\InstancePath;
use OCA\Social\Service\BlockedBy\BlockedByService;
use OCA\Social\Tools\Traits\TStringTools;
use Psr\Log\LoggerInterface;

/**
 * Reacting to a post with an emoji, and taking it back, built like
 * `LikeService`, as a reaction is a like with an emoji.
 *
 * Unicode emoji and bounded custom shortcode labels are accepted on input.
 * A remote custom reaction's image is never fetched or rendered, as it could
 * track readers. Outbound custom reactions use only emoji this instance owns.
 */
class ReactionService {
	use TStringTools;

	/**
	 * How long an emoji may be, in bytes: room for the longest real sequences
	 * (a ZWJ family with skin tones is about 30), not for text. The column is
	 * 63.
	 */
	public const MAX_LENGTH = 63;

	/**
	 * NodeInfo software names whose servers take an `EmojiReact` and show it
	 * as a reaction.
	 */
	private const EMOJI_REACT_TAKEN = [
		'akkoma', 'calckey', 'catodon', 'cherrypick', 'fedibird', 'firefish', 'foundkey',
		'iceshrimp', 'iceshrimp.net', 'misskey', 'pleroma', 'sharkey',
	];

	/**
	 * NodeInfo software names whose servers drop an `EmojiReact` as an unknown
	 * activity: the author there never learns of the reaction.
	 */
	private const EMOJI_REACT_DROPPED = [
		'glitchcafe', 'gotosocial', 'hometown', 'lemmy', 'mastodon', 'peertube', 'pixelfed',
	];

	public function __construct(
		private ReactionsRequest $reactionsRequest,
		// the DB layer rather than StreamService, which attaches reaction bars
		// to the pages it serves and would otherwise depend on this in turn
		private StreamRequest $streamRequest,
		private SignatureService $signatureService,
		private ActivityService $activityService,
		private CacheActorService $cacheActorService,
		private ModerationService $moderationService,
		private LoggerInterface $logger,
		private EmojiService $emojiService,
		private ChatSender $chatSender,
		private ?BlockedByService $blockedBy = null,
	) {
	}

	/**
	 * Whether an inbound reaction is something the app will store and draw.
	 *
	 * Unicode emoji are accepted without a fixed list, so new Unicode releases
	 * do not need code changes. A custom shortcode is accepted only in a bounded
	 * ASCII label form, optionally qualified by its origin domain as Misskey
	 * does. The label stays plain text; its remote image is never fetched.
	 */
	public static function isUsableEmoji(string $emoji): bool {
		$emoji = trim($emoji);

		if ($emoji === '' || strlen($emoji) > self::MAX_LENGTH) {
			return false;
		}
		if (preg_match('/^:[A-Za-z0-9_+-]{1,48}(?:@([A-Za-z0-9.-]+))?:$/D', $emoji, $match) === 1) {
			if (isset($match[1]) && $match[1] !== ''
				&& filter_var($match[1], FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === false) {
				return false;
			}

			return true;
		}

		// no letters, digits, punctuation or whitespace anywhere in it
		if (preg_match('/[\p{L}\p{N}\p{P}\s]/u', $emoji) === 1) {
			return false;
		}

		// and at least one character that is actually an emoji. Regional
		// indicators count too: flags are made of them and are not
		// Extended_Pictographic.
		return self::isUnicodeEmoji($emoji);
	}

	/** The metadata-free outbound path accepts Unicode only, never a bare shortcode. */
	public static function isUsableOutboundEmoji(string $emoji): bool {
		$emoji = trim($emoji);
		if ($emoji === '' || strlen($emoji) > self::MAX_LENGTH
			|| preg_match('/[\p{L}\p{N}\p{P}\s]/u', $emoji) === 1) {
			return false;
		}

		return self::isUnicodeEmoji($emoji);
	}

	private static function isUnicodeEmoji(string $emoji): bool {
		return preg_match('/[\p{Extended_Pictographic}\p{Regional_Indicator}]/u', $emoji) === 1;
	}

	/**
	 * Reacts to a post.
	 *
	 * @throws StreamNotFoundException when there is no such post
	 * @throws ItemUnknownException when the emoji is not one this app will draw
	 * @throws BlockedByException when the post's author blocked the reader
	 */
	public function create(Person $actor, string $postId, string $emoji, string &$token = ''): ACore {
		$this->moderationService->assertNotSuspended($actor->getId());

		$emoji = trim($emoji);
		$customEmoji = null;
		if (!self::isUsableOutboundEmoji($emoji)) {
			if (preg_match('/^:([a-z0-9_]{2,64}):$/iD', $emoji, $match) === 1) {
				$customEmoji = $this->emojiService->byShortcode($match[1]);
			}
		}
		if (!self::isUsableOutboundEmoji($emoji) && !($customEmoji instanceof CustomEmoji)) {
			throw new ItemUnknownException('not an emoji this app can draw');
		}

		$post = $this->streamRequest->getStreamById($postId, true);
		// a reaction is for the author to see, and an author who blocked the
		// reader asked not to
		$this->blockedBy?->assertNotBlocked($actor, [$post->getAttributedTo()]);
		if ($this->chatSender->react($actor, $post, $emoji, true) === true) {
			$reaction = $this->localReaction($actor, $post, $emoji);
			if (!$this->reactionsRequest->save($reaction)) {
				return $this->reactionsRequest->getReaction($actor->getId(), $post->getId(), $emoji);
			}

			return $reaction;
		}

		/** @var EmojiReact $reaction */
		$reaction = AP::instance()->getItemFromType(EmojiReact::TYPE);
		$reaction->setId($actor->getId() . '#emojireact/' . $this->uuid(8));
		$reaction->setActor($actor);
		$reaction->setObjectId($post->getId());
		$reaction->setContent($emoji);
		if ($customEmoji instanceof CustomEmoji) {
			// Only publish a custom shortcode this instance owns. Its verified,
			// locally served Emoji tag is what lets peers render it without us
			// fetching or trusting a remote tracking image.
			$reaction->addTag($customEmoji->asTag());
		}
		$reaction->setTo($post->getAttributedTo());
		$this->assignInstance($reaction, $post);

		$reaction->setPublished(date('c'));

		// stored before it is sent, so the reader sees their own reaction at
		// once whatever the peer does with it
		$this->reactionsRequest->save($reaction);
		if ($this->reachesAuthor($post) === false) {
			// kept here and not sent: the author's server would drop it, and
			// the client API tells the reader so
			return $reaction;
		}

		$this->signatureService->signObject($actor, $reaction);
		$token = $this->activityService->request($reaction);

		return $reaction;
	}

	/**
	 * Whether an emoji reaction to the post reaches its author: true on this
	 * server and on software known to show `EmojiReact`, false on software
	 * known to drop it (Mastodon, GoToSocial and others without reactions),
	 * null when the post's server is not in the NodeInfo cache, in which case
	 * the reaction is sent anyway.
	 */
	public function reachesAuthor(Stream $post): ?bool {
		if ($post->isLocal()) {
			return true;
		}

		// the directory keys a peer by its authority, port included
		$authority = ConfigService::authorityOf($post->getAttributedTo());
		$software = ($authority === '') ? '' : $this->activityService->peerSoftware($authority);
		if (in_array($software, self::EMOJI_REACT_TAKEN, true)) {
			return true;
		}
		if (in_array($software, self::EMOJI_REACT_DROPPED, true)) {
			return false;
		}

		return null;
	}

	/**
	 * Takes a reaction back. The row is removed even if the `Undo` cannot be
	 * sent, so the reader's action always takes effect here.
	 *
	 * @throws StreamNotFoundException when there is no such post
	 */
	public function delete(Person $actor, string $postId, string $emoji, string &$token = ''): ACore {
		$emoji = trim($emoji);
		$post = $this->streamRequest->getStreamById($postId, true);
		if ($this->chatSender->react($actor, $post, $emoji, false) === true) {
			try {
				$reaction = $this->reactionsRequest->getReaction($actor->getId(), $post->getId(), $emoji);
				$this->reactionsRequest->delete($reaction);
			} catch (ActionDoesNotExistException) {
				$reaction = null;
			}
			$undo = new Undo();
			$undo->setActor($actor);
			if ($reaction instanceof EmojiReact) {
				$undo->setId($reaction->getId() . '/undo');
				$undo->setObject($reaction);
			}
			$undo->setPublished(date('c'));

			return $undo;
		}

		$undo = new Undo();
		$undo->setActor($actor);
		$this->assignInstance($undo, $post);

		try {
			$reaction = $this->reactionsRequest->getReaction($actor->getId(), $post->getId(), $emoji);

			$undo->setId($reaction->getId() . '/undo');
			$undo->setObject($reaction);
			$undo->setPublished(date('c'));

			$this->reactionsRequest->delete($reaction);
			if ($this->reachesAuthor($post) === false) {
				return $undo;
			}

			$this->signatureService->signObject($actor, $undo);
			$token = $this->activityService->request($undo);
		} catch (ActionDoesNotExistException $e) {
		} catch (Exception $e) {
			$this->logger->warning('could not undo a reaction', [
				'postId' => $postId, 'exception' => $e,
			]);
			$this->reactionsRequest->deleteReaction($actor->getId(), $post->getId(), $emoji);
		}

		return $undo;
	}

	private function assignInstance(ACore $item, Stream $post): void {
		try {
			$target = $this->cacheActorService->getFromId($post->getAttributedTo());
			$item->addInstancePath(
				new InstancePath(
					$target->getInbox(), InstancePath::TYPE_INBOX, InstancePath::PRIORITY_LOW
				)
			);
		} catch (Exception $e) {
			$item->addInstancePath(
				new InstancePath(
					$post->getAttributedTo(), InstancePath::TYPE_INBOX, InstancePath::PRIORITY_LOW
				)
			);
		}
	}

	private function localReaction(Person $actor, Stream $post, string $emoji): EmojiReact {
		$reaction = new EmojiReact();
		$reaction->setId($actor->getId() . '#emojireact/' . $this->uuid(8));
		$reaction->setActor($actor);
		$reaction->setObjectId($post->getId());
		$reaction->setContent($emoji);
		$reaction->setTo($post->getAttributedTo());
		$reaction->setPublished(date('c'));

		return $reaction;
	}
}
