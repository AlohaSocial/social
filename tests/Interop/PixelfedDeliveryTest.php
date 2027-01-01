<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Interop;

use PHPUnit\Framework\TestCase;

/**
 * What this app sends, as a real Pixelfed takes it in.
 *
 * Pixelfed is stricter on the way in than anything else this app talks to:
 * a `Note` without an attachment it can verify is dropped whole, a story is
 * fetched through a capability rather than read from the activity, and none
 * of it says so to the sender — the delivery answers 200 either way. So every
 * assertion here is made on Pixelfed's own client API, as a Pixelfed user
 * would see it.
 *
 * Skipped, with a reason, when there is no Pixelfed to talk to: see
 * `tests/Interop/README.md` and `.github/workflows/interop-pixelfed.yml`.
 */
class PixelfedDeliveryTest extends TestCase {
	use PixelfedPair;

	private string $previousVideoObjectMode = '0';
	private bool $videoObjectModeChanged = false;

	protected function setUp(): void {
		$this->setUpPair();
		$config = \OCP\Server::get(\OCA\Social\Service\ConfigService::class);
		$this->previousVideoObjectMode = (string)$config->getAppValue(\OCA\Social\Service\ConfigService::SOCIAL_PUBLISH_VIDEO);
		// Pixelfed accepts a Note with a video attachment; unlike PeerTube it
		// drops an ActivityPub Video object. Exercise the compatible wire form.
		$config->setAppValue(\OCA\Social\Service\ConfigService::SOCIAL_PUBLISH_VIDEO, '0');
		$this->videoObjectModeChanged = true;
	}

	protected function tearDown(): void {
		if ($this->videoObjectModeChanged) {
			\OCP\Server::get(\OCA\Social\Service\ConfigService::class)
				->setAppValue(\OCA\Social\Service\ConfigService::SOCIAL_PUBLISH_VIDEO, $this->previousVideoObjectMode);
		}
		$this->tearDownPair();
	}

	/**
	 * Our `Follow` is one Pixelfed accepts, and its `Accept` is one we read:
	 * both ends have to agree the follow stands.
	 */
	public function testOurFollowIsAcceptedByPixelfed(): void {
		$this->aloha->post('/api/v1/accounts/' . $this->theirIdHere . '/unfollow');
		$this->drainQueue();
		$this->assertTrue(
			$this->pixelfed->await(fn (): ?bool => ($this->pixelfed->relationship($this->ourIdThere)['followed_by'] === false) ? true : null),
			'Pixelfed still lists ' . $this->ourHandle . ' as a follower after the unfollow'
		);

		$this->weFollowPixelfed();

		$this->assertTrue(
			$this->pixelfed->await(fn (): ?bool => ($this->pixelfed->relationship($this->ourIdThere)['followed_by'] === true) ? true : null),
			'this side counts the follow as accepted, Pixelfed does not list ' . $this->ourHandle . ' as a follower'
		);
	}

	/**
	 * A locked Pixelfed account: our follow waits as a request until it is
	 * approved there, and Pixelfed's `AcceptFollow` then completes it here.
	 */
	public function testOurFollowOfALockedPixelfedAccountWaitsForItsApproval(): void {
		$this->aloha->post('/api/v1/accounts/' . $this->theirIdHere . '/unfollow');
		$this->drainQueue();
		$this->assertTrue(
			$this->pixelfed->await(fn (): ?bool => ($this->pixelfed->relationship($this->ourIdThere)['followed_by'] === false) ? true : null),
			'Pixelfed still lists ' . $this->ourHandle . ' as a follower after the unfollow'
		);
		$this->pixelfed->setLocked(true);
		try {
			$this->aloha->post('/api/v1/accounts/' . $this->theirIdHere . '/follow');
			$this->drainQueue();
			$this->assertTrue(
				$this->pixelfed->await(fn (): ?bool => in_array($this->ourIdThere, $this->pixelfed->followRequests(), true) ? true : null),
				'Pixelfed has no follow request from ' . $this->ourHandle
			);
			$this->assertFalse($this->aloha->relationship($this->theirIdHere)['following'] ?? true, 'the request counts as a follow before it was approved');
			$this->assertTrue($this->aloha->relationship($this->theirIdHere)['requested'] ?? false, 'this side does not show the request as waiting');

			$this->pixelfed->authorizeFollowRequest($this->ourIdThere);

			$this->assertTrue(
				$this->aloha->await(fn (): ?bool => ($this->aloha->relationship($this->theirIdHere)['following'] === true) ? true : null),
				'Pixelfed approved the request and this side never heard'
			);
		} finally {
			$this->pixelfed->setLocked(false);
		}
	}

	/**
	 * The one that matters most: a photo with its description. Pixelfed drops
	 * the whole post when an attachment fails its checks, so arriving at all
	 * is half of this test.
	 */
	public function testAPhotoPostArrivesWithItsImageAndDescription(): void {
		$words = $this->words();
		$ours = $this->wePostPhotos($words, 1, [], 'a description for ' . $words);

		$theirs = $this->awaitOnPixelfed($ours);

		$this->assertStringContainsString($words, (string)($theirs['content'] ?? ''));
		$media = $theirs['media_attachments'] ?? [];
		$this->assertCount(1, $media, 'the picture did not come with the post');
		$this->assertSame('image', $media[0]['type'] ?? '');
		$this->assertNotSame('', (string)($media[0]['url'] ?? ''), 'the picture has nothing to show');
		$this->assertSame('a description for ' . $words . ' 1', $media[0]['description'] ?? null, 'the description was lost');
	}

	/**
	 * A picture over 5000 pixels on an edge reaches Pixelfed: its
	 * `verifyAttachments()` drops a post whose attachment states more, so the
	 * size is left out.
	 */
	public function testAPictureWiderThanPixelfedsLimitArrives(): void {
		$words = $this->words();
		$media = $this->aloha->uploadPhoto($this->picture(5200, 400), 'a wide one ' . $words);
		$ours = $this->aloha->publish(['status' => $words, 'media_ids' => [$media], 'visibility' => 'public']);
		$this->drainQueue();

		$theirs = $this->awaitOnPixelfed($ours);

		$this->assertCount(1, $theirs['media_attachments'] ?? [], 'the picture did not come with the post');
	}

	/**
	 * A post of ours that keeps the public's replies out turns Pixelfed's
	 * comments off (`commentsEnabled: false`), so Pixelfed offers no comment
	 * this side would drop.
	 */
	public function testAPostThatTakesNoRepliesHasCommentsOffThere(): void {
		$words = $this->words();
		$ours = $this->wePostPhotos($words, 1, ['reply_policy' => 'nobody']);

		$theirs = $this->pixelfed->pixelfedStatus((string)$this->awaitOnPixelfed($ours)['id']);

		$this->assertNotNull($theirs, 'Pixelfed does not serve ' . $ours['uri'] . ' in its own format');
		$this->assertTrue((bool)($theirs['comments_disabled'] ?? false), 'Pixelfed still offers a comment box');
	}

	/**
	 * An album is one post with every picture, in the order it was made.
	 *
	 * Pixelfed stores the pictures one after another and keeps the list it is
	 * first asked for for six hours, so an album read a moment too early stays
	 * short there however long this waits. Such an album is posted anew; one
	 * that really loses a picture is short every time.
	 */
	public function testAnAlbumArrivesWithEveryPictureInOrder(): void {
		for ($attempt = 1; $attempt <= 3; $attempt++) {
			$words = $this->words();
			$expected = ['album ' . $words . ' 1', 'album ' . $words . ' 2', 'album ' . $words . ' 3'];
			$theirs = $this->awaitOnPixelfed($this->wePostPhotos($words, 3, [], 'album ' . $words));
			$descriptions = array_map(static fn (array $media): string => (string)($media['description'] ?? ''), $theirs['media_attachments'] ?? []);
			if (count($descriptions) >= 3) {
				break;
			}
		}

		$this->assertSame($expected, $descriptions, 'the album did not arrive whole and in order');
	}

	/** The Pixelfed-compatible Note form must arrive with a playable video. */
	public function testAVideoNoteArrivesAndCanBeEditedAndDeleted(): void {
		$words = $this->words('video');
		$mediaId = $this->aloha->uploadVideo(__DIR__ . '/fixtures/shorts-landscape.mp4', 'interop video');
		$ours = $this->aloha->publish([
			'status' => $words,
			'media_ids' => [$mediaId],
			'visibility' => 'public',
		]);
		$this->drainQueue();

		$theirs = $this->awaitOnPixelfed($ours);
		$media = $theirs['media_attachments'] ?? [];
		$this->assertCount(1, $media, 'Pixelfed did not retain the video attachment');
		$this->assertSame('video', $media[0]['type'] ?? '', 'Pixelfed did not render the Note as a video');
		$this->assertNotEmpty($media[0]['url'] ?? '', 'Pixelfed has no playable video URL');

		$changed = $words . ' edited';
		$this->aloha->put('/api/v1/statuses/' . rawurlencode((string)$ours['id']), ['status' => $changed]);
		$this->drainQueue();
		$lastStatus = null;
		$edited = $this->pixelfed->await(function () use ($theirs, $changed, &$lastStatus): ?array {
			$this->drainQueue();
			$status = $this->pixelfed->status((string)$theirs['id']);
			$lastStatus = $status;

			return $status !== null && str_contains((string)($status['content'] ?? ''), $changed) ? $status : null;
		});
		$this->assertNotNull($edited, 'Pixelfed did not render the video post edit: ' . json_encode([
			'content' => substr((string)($lastStatus['content'] ?? ''), 0, 300),
			'edited_at' => $lastStatus['edited_at'] ?? null,
		]));

		$this->aloha->delete('/api/v1/statuses/' . rawurlencode((string)$ours['id']));
		$this->drainQueue();
		$gone = $this->pixelfed->awaitStatusGone($this->ourIdThere, (string)$theirs['id'], (string)$ours['uri']);
		if (!$gone) {
			$direct = $this->pixelfed->status((string)$theirs['id']);
			$timeline = array_values(array_filter(
				$this->pixelfed->statusesOf($this->ourIdThere),
				static fn (array $status): bool => ($status['uri'] ?? '') === ($ours['uri'] ?? ''),
			));
			$visible = static fn (array $status): array => array_intersect_key($status, array_flip(['id', 'uri', 'visibility', 'deleted', 'type']));
			$this->fail('Pixelfed still serves the deleted video post: ' . json_encode([
				'direct_status' => $direct === null ? null : $visible($direct),
				'author_timeline' => array_map($visible, $timeline),
			]));
		}
		$this->assertTrue($gone, 'Pixelfed still serves the deleted video post');
	}

	/** Hashtags in a caption are what Pixelfed's discovery is built on. */
	public function testCaptionHashtagsArriveAsTags(): void {
		$tag = 'interop' . bin2hex(random_bytes(4));
		$ours = $this->wePostPhotos($this->words() . ' #' . $tag);

		$this->awaitOnPixelfed($ours);
		$tagged = $this->pixelfed->await(function () use ($ours, $tag): ?array {
			foreach ($this->pixelfed->statusesOf($this->ourIdThere) as $status) {
				if (($status['uri'] ?? '') !== $ours['uri']) {
					continue;
				}
				$names = array_map(static fn (array $t): string => strtolower((string)($t['name'] ?? '')), $status['tags'] ?? []);

				return in_array($tag, $names, true) ? $status : null;
			}

			return null;
		});

		$this->assertNotNull($tagged, 'Pixelfed holds the post but not the hashtag #' . $tag);
	}

	/**
	 * A content warning has to arrive as one: Pixelfed blurs a sensitive post
	 * and shows its warning in place of the picture.
	 */
	public function testASensitivePhotoArrivesBehindItsWarning(): void {
		$warning = 'mind how you go ' . bin2hex(random_bytes(3));
		$ours = $this->wePostPhotos($this->words(), 1, ['sensitive' => true, 'spoiler_text' => $warning]);

		$theirs = $this->awaitOnPixelfed($ours);

		$this->assertTrue((bool)($theirs['sensitive'] ?? false), 'the post arrived unmarked');
		$this->assertSame($warning, $theirs['spoiler_text'] ?? '', 'the warning was lost');
	}

	/**
	 * A like from here is counted on the Pixelfed post and tells its author.
	 */
	public function testOurLikeIsCountedAndNotifiedThere(): void {
		$theirs = $this->pixelfedPostsPhotos($this->words());
		$ours = $this->awaitHere($theirs);

		$this->aloha->post('/api/v1/statuses/' . $ours['id'] . '/favourite');
		$this->drainQueue();

		$counted = $this->pixelfed->await(function () use ($theirs): ?bool {
			$this->drainQueue();

			return ((int)($this->pixelfed->status((string)$theirs['id'])['favourites_count'] ?? 0) >= 1) ? true : null;
		});
		$this->assertTrue($counted, 'Pixelfed never counted the like');

		$notified = $this->pixelfed->awaitNotification(fn (array $n): bool => ($n['type'] ?? '') === 'favourite'
			&& (string)($n['account']['id'] ?? '') === $this->ourIdThere
			&& (string)($n['status']['id'] ?? '') === (string)$theirs['id']);
		$this->assertNotNull($notified, 'the author on Pixelfed was never told about the like');
	}

	/** A comment from here is threaded under the Pixelfed post it answers. */
	public function testOurCommentIsThreadedUnderThePixelfedPost(): void {
		$theirs = $this->pixelfedPostsPhotos($this->words());
		$ours = $this->awaitHere($theirs);

		$words = $this->words('comment');
		$comment = $this->aloha->publish([
			'status' => '@' . $this->theirHandle . ' ' . $words,
			'in_reply_to_id' => $ours['id'],
			'visibility' => 'public',
		]);
		$this->drainQueue();

		$threaded = $this->pixelfed->await(function () use ($theirs, $comment): ?array {
			$this->drainQueue();
			foreach ($this->pixelfed->descendants((string)$theirs['id']) as $reply) {
				if (($reply['uri'] ?? '') === $comment['uri']) {
					return $reply;
				}
			}

			return null;
		});

		$this->assertNotNull($threaded, 'the comment never appeared under the Pixelfed post');
		$this->assertStringContainsString($words, (string)($threaded['content'] ?? ''));
		$this->assertSame((string)$theirs['id'], (string)($threaded['in_reply_to_id'] ?? ''));
	}

	/**
	 * A story from here reaches the story bar of a Pixelfed follower.
	 * Pixelfed reads nothing out of the activity: it fetches the story through
	 * the bearcap the activity carries, so this proves the capability, the
	 * route that honours it and the document behind it.
	 *
	 * The picture is 1080 by 1920, the frame Pixelfed's own composer crops
	 * every story to: Pixelfed drops a fetched story of any other size
	 * ("Image dimensions out of range").
	 */
	public function testOurStoryReachesPixelfedsStoryBar(): void {
		$media = $this->aloha->uploadPhoto($this->picture(1080, 1920), 'a story picture');
		$story = $this->aloha->post('/api/v1/stories', ['media_id' => $media, 'caption' => $this->words('story'), 'duration' => 5]);
		$this->assertNotSame('', (string)($story['id'] ?? ''), 'the story was not written: ' . json_encode($story));
		$this->drainQueue();

		$node = 'pfs:' . $this->ourIdThere;
		$shown = $this->pixelfed->await(function () use ($node): ?bool {
			$this->drainQueue();
			foreach ($this->pixelfed->get('/api/v1.2/stories/carousel')['nodes'] ?? [] as $entry) {
				if ((string)($entry['id'] ?? '') === $node && ($entry['stories'] ?? []) !== []) {
					return true;
				}
			}

			return null;
		});

		$this->assertTrue($shown, 'the story never reached the Pixelfed story bar');
	}

	/**
	 * Collections are this app's and Pixelfed's both, but neither federates
	 * them in a way the other reads: Pixelfed's inbox takes `Add` for a story
	 * only, and its collections API lists only collections made on Pixelfed.
	 */
	public function testACollectionIsNotSomethingPixelfedFederates(): void {
		$this->markTestSkipped(
			'Pixelfed does not federate collections: its inbox handles `Add` only for a `Story`,'
			. ' and /api/v1.1/collections/accounts/{id} reads only collections written on that instance'
		);
	}

	/** A new display name and bio reach Pixelfed as an `Update` of the actor. */
	public function testAProfileUpdateReachesPixelfed(): void {
		$name = 'Interop ' . bin2hex(random_bytes(3));
		$bio = 'bio ' . bin2hex(random_bytes(4));
		$this->aloha->patch('/api/v1/accounts/update_credentials', ['display_name' => $name, 'note' => $bio]);
		$this->drainQueue();

		$updated = $this->pixelfed->await(function () use ($name): ?array {
			$this->drainQueue();
			$account = $this->pixelfed->account($this->ourIdThere);

			return (($account['display_name'] ?? '') === $name) ? $account : null;
		});

		$this->assertNotNull($updated, 'Pixelfed still shows the old display name');
		$this->assertStringContainsString($bio, (string)($updated['note'] ?? ''), 'the bio did not come with the name');
	}

	/**
	 * A direct message from here is a direct message there: in the
	 * conversation with us, not on anybody's timeline.
	 */
	public function testADirectMessageArrivesAsADirectMessage(): void {
		$words = $this->words('dm');
		$this->aloha->publish(['status' => '@' . $this->theirHandle . ' ' . $words, 'visibility' => 'direct']);
		$this->drainQueue();

		$message = $this->pixelfed->await(function () use ($words): ?array {
			$this->drainQueue();
			foreach ($this->pixelfed->get('/api/v1.1/direct/thread', ['pid' => $this->ourIdThere])['messages'] ?? [] as $message) {
				if (str_contains((string)($message['text'] ?? ''), $words)) {
					return $message;
				}
			}

			return null;
		});

		$this->assertNotNull($message, 'the direct message never reached the Pixelfed conversation');
		foreach ($this->pixelfed->statusesOf($this->ourIdThere) as $status) {
			$this->assertStringNotContainsString($words, (string)($status['content'] ?? ''), 'the direct message is on our public profile there');
		}
	}

	/** A post deleted here is gone from Pixelfed. */
	public function testADeleteTakesThePostAwayThere(): void {
		$ours = $this->wePostPhotos($this->words());
		$theirs = $this->awaitOnPixelfed($ours);

		$this->aloha->delete('/api/v1/statuses/' . $ours['id']);
		$this->drainQueue();

		$gone = $this->pixelfed->await(function () use ($theirs): ?bool {
			$this->drainQueue();

			return $this->pixelfed->status((string)$theirs['id']) === null ? true : null;
		});
		$this->assertTrue($gone, 'Pixelfed still serves a post deleted here');
	}

	/** Unfollowing from here takes us off the Pixelfed account's followers. */
	public function testOurUnfollowReachesPixelfed(): void {
		$this->aloha->post('/api/v1/accounts/' . $this->theirIdHere . '/unfollow');
		$this->drainQueue();

		$this->assertTrue(
			$this->pixelfed->await(function (): ?bool {
				$this->drainQueue();

				return ($this->pixelfed->relationship($this->ourIdThere)['followed_by'] === false) ? true : null;
			}),
			'Pixelfed still lists ' . $this->ourHandle . ' as a follower'
		);
	}
}
