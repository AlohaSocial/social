<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Federation;

use OCA\Social\AP;
use OCA\Social\Model\ActivityPub\ACore;
use OCA\Social\Model\ActivityPub\Activity\Create;
use OCA\Social\Model\ActivityPub\Activity\Delete;
use OCA\Social\Model\ActivityPub\Activity\Undo;
use OCA\Social\Model\ActivityPub\Actor\Person;
use OCA\Social\Model\ActivityPub\Object\Announce;
use OCA\Social\Model\ActivityPub\Object\Follow;
use OCA\Social\Model\ActivityPub\Object\Note;
use OCA\Social\Model\ActivityPub\Object\Story;
use OCA\Social\Model\ActivityPub\Stream;
use OCA\Social\Tests\Model\TActivityPubMocks;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../Model/TActivityPubMocks.php';

/**
 * Wire-format regression suite: real-world ActivityPub documents, verbatim as
 * Mastodon and Pleroma deliver them, driven through AP::getItemFromData(). Every
 * assertion pins a piece of on-the-wire compatibility — the type resolution, the
 * embedded-object chain, recipients, content warnings, tags and counts — so a
 * refactor of the import layer cannot silently stop understanding the Fediverse.
 */
class WireCompatibilityTest extends TestCase {
	use TActivityPubMocks;

	protected function setUp(): void {
		$this->installActivityPub();
		\OC::$server->register(\OCP\IURLGenerator::class, $this->createStub(\OCP\IURLGenerator::class));
		// mentioned actors are not in the (mocked) cache: keep the wire values
		$this->apInterface(\OCA\Social\Interfaces\Actor\PersonInterface::class)
			->method('getItemById')
			->willThrowException(new \OCA\Social\Exceptions\ItemNotFoundException());
	}

	protected function tearDown(): void {
		AP::set(null);
		\OC::$server->reset();
	}

	private function fixture(string $name): array {
		$json = file_get_contents(__DIR__ . '/fixtures/' . $name . '.json');
		$this->assertIsString($json, $name . ' fixture exists');

		return json_decode($json, true, 128, JSON_THROW_ON_ERROR);
	}

	public function testAMastodonCreateNoteResolvesWithItsFullObjectChain(): void {
		$item = AP::instance()->getItemFromData($this->fixture('mastodon-create-note'));

		$this->assertInstanceOf(Create::class, $item);
		$this->assertSame('https://mastodon.social/users/alice', $item->getActorId());
		$this->assertTrue($item->hasObject());

		/** @var Note $note */
		$note = $item->getObject();
		$this->assertInstanceOf(Note::class, $note);
		$this->assertSame('https://mastodon.social/users/alice/statuses/113000000000000001', $note->getId());
		$this->assertSame($item->getObjectId(), $note->getId(), 'the activity adopts its object id');
		$this->assertSame('https://mastodon.social/users/alice', $note->getAttributedTo());
		$this->assertSame('https://cloud.example.org/apps/social/@bob/97', $note->getInReplyTo());
		$this->assertTrue($note->isPublic(), 'Public in to');
		$this->assertTrue($note->isSensitive());
		$this->assertContains('https://cloud.example.org/apps/social/@bob', $note->getCcArray());
	}

	public function testAMastodonContentWarningReachesTheClientAsSpoilerText(): void {
		/** @var Create $item */
		$item = AP::instance()->getItemFromData($this->fixture('mastodon-create-note'));
		/** @var Note $note */
		$note = $item->getObject();

		$this->assertSame('CW: long post about cats', $note->getSpoilerText());
		$note->setExportFormat(ACore::FORMAT_LOCAL);
		$this->assertSame('CW: long post about cats', $note->exportAsLocal()['spoiler_text']);
	}

	public function testMastodonTagsAndCountsSurviveTheImport(): void {
		/** @var Create $item */
		$item = AP::instance()->getItemFromData($this->fixture('mastodon-create-note'));
		/** @var Note $note */
		$note = $item->getObject();

		$mentions = $note->getTags('Mention');
		$this->assertCount(1, $mentions);
		$this->assertSame('@bob@cloud.example.org', $mentions[0]['name']);

		$hashtags = $note->getTags('Hashtag');
		$this->assertCount(1, $hashtags);
		$this->assertSame('#cat', $hashtags[0]['name']);

		$this->assertSame(7, $note->getDetailInt('likes'));
		$this->assertSame(3, $note->getDetailInt('boosts'));
		$this->assertSame(2, $note->getDetailInt('replies'));
	}

	public function testAMastodonActorImportsTheFieldsFederationDependsOn(): void {
		/** @var Person $person */
		$person = AP::instance()->getItemFromData($this->fixture('mastodon-actor'));

		$this->assertInstanceOf(Person::class, $person);
		$this->assertSame('alice', $person->getPreferredUsername());
		$this->assertSame('https://mastodon.social/users/alice/inbox', $person->getInbox());
		$this->assertSame('https://mastodon.social/inbox', $person->getSharedInbox());
		$this->assertSame('https://mastodon.social/users/alice/followers', $person->getFollowers());
		$this->assertStringStartsWith('-----BEGIN PUBLIC KEY-----', $person->getPublicKey());
		$this->assertSame(['https://old.example/users/alice'], $person->getAlsoKnownAs(), 'the Move guard depends on this');
	}

	/**
	 * A locked Pixelfed account and the follow lifecycle around it, as
	 * Pixelfed writes each document at 472b4c4: `ProfileTransformer`,
	 * `FollowerController::sendFollow()`/`sendUndoFollow()`, and the
	 * `AcceptFollow`/`RejectFollow` transformers. The `Undo` names the
	 * follow with `#follows/` where the `Follow` said `#follow/`, which
	 * `FollowInterface` matches up.
	 */
	public function testALockedPixelfedAccountAndItsFollowLifecycleAreRead(): void {
		/** @var Person $carol */
		$carol = AP::instance()->getItemFromData($this->fixture('pixelfed-locked-actor'));
		$this->assertInstanceOf(Person::class, $carol);
		$this->assertTrue($carol->isLocked(), 'a follow request would look like a follow');
		$this->assertSame('https://pixelfed.social/f/inbox', $carol->getSharedInbox());

		$follow = AP::instance()->getItemFromData($this->fixture('pixelfed-follow'));
		$this->assertInstanceOf(Follow::class, $follow);
		$this->assertSame('https://pixelfed.social/users/carol#follow/42', $follow->getId());
		$this->assertSame('https://cloud.example/apps/social/@alice', $follow->getObjectId());

		$undo = AP::instance()->getItemFromData($this->fixture('pixelfed-undo-follow'));
		$this->assertInstanceOf(Undo::class, $undo);
		$this->assertInstanceOf(Follow::class, $undo->getObject());
		$this->assertSame('https://pixelfed.social/users/carol#follows/42', $undo->getObject()->getId());

		foreach (['pixelfed-accept-follow', 'pixelfed-reject-follow'] as $name) {
			$answer = AP::instance()->getItemFromData($this->fixture($name));
			$this->assertInstanceOf(Follow::class, $answer->getObject(), $name);
			$this->assertSame('https://cloud.example/apps/social/@alice#follows/0f5c2e', $answer->getObject()->getId(), $name);
			$this->assertSame('https://cloud.example/apps/social/@alice', $answer->getObject()->getActorId(), $name);
		}
	}

	public function testAMastodonAnnounceKeepsTheBoostedObjectId(): void {
		/** @var Announce $announce */
		$announce = AP::instance()->getItemFromData($this->fixture('mastodon-announce'));

		$this->assertInstanceOf(Announce::class, $announce);
		$this->assertSame('https://mastodon.social/users/alice', $announce->getActorId());
		$this->assertSame('https://remote.example/users/carol/statuses/42', $announce->getObjectId());
	}

	public function testAMastodonDeleteWithAnEmbeddedTombstoneNamesTheDeletedPost(): void {
		/** @var Delete $delete */
		$delete = AP::instance()->getItemFromData($this->fixture('mastodon-delete-tombstone'));

		$this->assertInstanceOf(Delete::class, $delete);
		// Tombstone has no interface of its own: the id fallback is what makes
		// remote deletions work at all (the #2029 regression)
		$this->assertSame(
			'https://mastodon.social/users/alice/statuses/113000000000000001',
			$delete->getObjectId()
		);
	}

	public function testAMastodonUnfollowResolvesToUndoOverFollow(): void {
		/** @var Undo $undo */
		$undo = AP::instance()->getItemFromData($this->fixture('mastodon-undo-follow'));

		$this->assertInstanceOf(Undo::class, $undo);
		$this->assertTrue($undo->hasObject());
		$follow = $undo->getObject();
		$this->assertInstanceOf(Follow::class, $follow);
		$this->assertSame('https://cloud.example.org/apps/social/@bob', $follow->getObjectId());
	}

	public function testAMastodonLikeCarriesActorAndLikedObject(): void {
		$like = AP::instance()->getItemFromData($this->fixture('mastodon-like'));

		$this->assertInstanceOf(\OCA\Social\Model\ActivityPub\Object\Like::class, $like);
		$this->assertSame('https://mastodon.social/users/alice', $like->getActorId());
		$this->assertSame('https://cloud.example.org/apps/social/@bob/97', $like->getObjectId());
	}

	public function testAMastodonProfileUpdateResolvesToUpdateOverPerson(): void {
		$update = AP::instance()->getItemFromData($this->fixture('mastodon-update-person'));

		$this->assertInstanceOf(\OCA\Social\Model\ActivityPub\Activity\Update::class, $update);
		$this->assertTrue($update->hasObject());
		/** @var Person $person */
		$person = $update->getObject();
		$this->assertInstanceOf(Person::class, $person);
		$this->assertSame('Alice (renamed)', $person->getName());
		$this->assertSame('<p>new bio</p>', $person->getDescription());
		$this->assertSame($update->getObjectId(), $person->getId());
	}

	public function testAMastodonNoteWithMediaImportsItsAttachment(): void {
		/** @var Note $note */
		$note = AP::instance()->getItemFromData($this->fixture('mastodon-note-with-media'));

		$this->assertInstanceOf(Note::class, $note);
		$attachments = $note->getAttachments();
		$this->assertCount(1, $attachments);
		$this->assertSame('image', $attachments[0]->getType());
		$this->assertSame('a cat sleeping on a laptop', $attachments[0]->getDescription(), 'the alt text survives');
		$this->assertSame('', $note->getSpoilerText(), 'a JSON null summary is no content warning');
	}

	/**
	 * GoToSocial types each attachment by its file (`Image`, `Video`, `Audio`,
	 * else `Document`; internal/typeutils/internaltoas.go), where Mastodon
	 * sends `Document` for all of them. Every one is kept, the alt text in
	 * `name` with it.
	 */
	public function testAGoToSocialPostKeepsEveryKindOfAttachment(): void {
		/** @var Create $item */
		$item = AP::instance()->getItemFromData($this->fixture('gotosocial-note-with-media'));
		/** @var Note $note */
		$note = $item->getObject();

		$attachments = $note->getAttachments();
		$this->assertSame(['image', 'video', 'audio', 'unknown'], array_map(static fn ($a): string => $a->getType(), $attachments));
		$this->assertSame('the bean rows in the morning', $attachments[0]->getDescription());
		$this->assertSame('the beans in the wind', $attachments[1]->getDescription());
		$this->assertSame('the bees in the beans', $attachments[2]->getDescription());
	}

	/**
	 * Pixelfed is the peer this app most resembles, and until this fixture
	 * existed it was the only major one with no test at all -- which is exactly
	 * why a one-line regression that emptied `mediaType` on the way out
	 * survived for weeks. Pixelfed validates an attachment with
	 * `in_array($media['mediaType'], $allowed)`, so an empty one meant every
	 * photo this app sent arrived there with no photo. Mastodon hid it by
	 * sniffing the URL.
	 *
	 * The Pixelfed fixtures follow Pixelfed's own transformer at 472b4c4
	 * (`app/Transformer/ActivityPub/Verb/CreateNote.php`, attachments from
	 * `MediaService::activitypub()`): `Document` attachments with a
	 * `focalPoint` of `[0, 0]` and `null` dimensions where Pixelfed has none,
	 * and `commentsEnabled`, `capabilities` and `location` on every post.
	 */
	public function testAPixelfedAlbumImportsEveryPicture(): void {
		/** @var Create $item */
		$item = AP::instance()->getItemFromData($this->fixture('pixelfed-create-note'));
		/** @var Note $note */
		$note = $item->getObject();

		$this->assertInstanceOf(Note::class, $note);
		$this->assertStringStartsWith('three from the coast', $note->getContent());
		$this->assertTrue($note->isPublic());

		$attachments = $note->getAttachments();
		$this->assertCount(3, $attachments, 'an album lost a picture');
		$this->assertSame('image', $attachments[0]->getType());
		$this->assertSame('a pier at low tide', $attachments[0]->getDescription());
		$this->assertSame('image', $attachments[1]->getType());
		$this->assertSame('video', $attachments[2]->getType(), 'a video in an album is not an image');
	}

	/**
	 * Pixelfed sends `focalPoint: [0, 0]` on every attachment, which is the
	 * centre, and `null` dimensions where it has none, which keep no picture
	 * out.
	 */
	public function testAPixelfedFocalPointIsTheCentre(): void {
		/** @var Create $item */
		$item = AP::instance()->getItemFromData($this->fixture('pixelfed-create-note'));
		/** @var Note $note */
		$note = $item->getObject();

		$attachments = $note->getAttachments();
		$this->assertSame(0.0, $attachments[0]->getMeta()?->getFocus()?->getX());
		$this->assertSame(0.0, $attachments[0]->getMeta()?->getFocus()?->getY());
		$this->assertCount(3, $attachments);
	}

	/** A Pixelfed post with comments on states nothing that keeps a reply out. */
	public function testAPixelfedPostWithCommentsOnTakesReplies(): void {
		/** @var Create $item */
		$item = AP::instance()->getItemFromData($this->fixture('pixelfed-create-note'));
		/** @var Note $note */
		$note = $item->getObject();

		$this->assertTrue($note->allowsInteraction(Stream::INTERACTION_REPLY, 'https://cloud.example/users/alice'));
		$this->assertNull($note->exportAsLocal()['interaction_policy']);
	}

	/**
	 * `commentsEnabled: false` is a post nobody may reply to: Pixelfed keeps
	 * such a reply but shows it to nobody and tells the author nothing. The
	 * client is told, as for GoToSocial's `canReply`, and a reply written
	 * here is refused before it is sent.
	 */
	public function testAPixelfedPostWithCommentsOffRefusesReplies(): void {
		/** @var Create $item */
		$item = AP::instance()->getItemFromData($this->fixture('pixelfed-create-note-comments-off'));
		/** @var Note $note */
		$note = $item->getObject();

		$this->assertSame(Stream::QUOTE_POLICY_NOBODY, $note->getInteractionPolicy(Stream::INTERACTION_REPLY));
		$this->assertFalse($note->allowsInteraction(Stream::INTERACTION_REPLY, 'https://cloud.example/users/alice'));
		$this->assertSame(['reply' => false], $note->exportAsLocal()['interaction_policy']);
	}

	/**
	 * The regression itself, pinned in the direction it broke: what this app
	 * hands back must carry a real mime, because that is the field Pixelfed
	 * validates before it will draw anything.
	 */
	public function testWhatGoesBackToPixelfedStatesItsMediaType(): void {
		/** @var Create $item */
		$item = AP::instance()->getItemFromData($this->fixture('pixelfed-create-note'));
		/** @var Note $note */
		$note = $item->getObject();

		foreach ($note->getAttachments() as $attachment) {
			$wire = $attachment->asDocument();

			$this->assertArrayHasKey('mediaType', $wire);
			$this->assertNotSame('', $wire['mediaType'], 'an empty mediaType is a photo Pixelfed will not draw');
			$this->assertMatchesRegularExpression('#^(image|video|audio)/#', $wire['mediaType']);
		}
	}

	/**
	 * Pixelfed's `location` (`CreateNote` at 472b4c4) is read as the place
	 * the post was taken at.
	 */
	public function testAPixelfedLocationIsRead(): void {
		/** @var Create $item */
		$item = AP::instance()->getItemFromData($this->fixture('pixelfed-create-note-place'));
		/** @var Note $note */
		$note = $item->getObject();

		$this->assertSame('Ordino, Andorra', $note->getPlace()?->getName());
		$this->assertSame('42.55623', $note->getPlace()?->getLat());
		$this->assertSame('1.53319', $note->getPlace()?->getLon());
	}

	/**
	 * Pixelfed's story `Add` (`CreateStory` at 472b4c4) carries nothing but
	 * the story's id and a bearcap to fetch it with; the bearcap is kept for
	 * `StoryService` to follow.
	 */
	public function testAPixelfedStoryAddKeepsItsBearcap(): void {
		$item = AP::instance()->getItemFromData($this->fixture('pixelfed-add-story'));
		$story = $item->getObject();

		$this->assertInstanceOf(Story::class, $story);
		$this->assertSame('https://pixelfed.social/stories/carol/712000000000000077', $story->getId());
		$this->assertStringStartsWith('bear:?t=Xq3vN8', $story->getBearcap());
		$this->assertNull($story->getAttachment());
	}

	/** A hashtag from Pixelfed is a hashtag here. */
	public function testAPixelfedHashtagIsRead(): void {
		/** @var Create $item */
		$item = AP::instance()->getItemFromData($this->fixture('pixelfed-create-note'));
		/** @var Note $note */
		$note = $item->getObject();

		$this->assertContains('coast', $note->getHashtags());
	}

	public function testAPleromaFollowersOnlyNoteImportsAsNonPublic(): void {
		/** @var Create $item */
		$item = AP::instance()->getItemFromData($this->fixture('pleroma-create-note'));
		/** @var Note $note */
		$note = $item->getObject();

		$this->assertInstanceOf(Note::class, $note);
		$this->assertSame('followers-only post from pleroma', $note->getContent());
		$this->assertFalse($note->isPublic(), 'followers-only stays non-public');
		$this->assertSame('', $note->getSpoilerText(), 'an empty Pleroma summary is no content warning');
		$this->assertSame('https://pleroma.example/users/dana', $note->getAttributedTo());
	}
}
