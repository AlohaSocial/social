<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Interop;

use OCA\Social\Db\FollowsRequest;
use OCA\Social\Db\StreamRequest;
use OCA\Social\Db\VideoViewsRequest;
use OCA\Social\Model\ActivityPub\Actor\Person;
use OCA\Social\Model\ActivityPub\Stream;
use OCA\Social\Model\Client\MediaAttachment;
use OCA\Social\Model\Post;
use OCA\Social\Service\AccountService;
use OCA\Social\Service\ActivityService;
use OCA\Social\Service\ChannelService;
use OCA\Social\Service\ConfigService;
use OCA\Social\Service\PostService;
use OCA\Social\Service\RequestQueueService;
use OCA\Social\Service\StreamService;
use OCP\IUserManager;
use OCP\Server;
use PHPUnit\Framework\TestCase;

/**
 * A video published here, ingested by a real PeerTube.
 *
 * This is the one that had never been run and the one that mattered most.
 * PeerTube refuses a video it cannot make sense of **silently and on its own
 * side**: "Cannot find associated video channel" goes into *their* log, the
 * delivery from here answers 204, and nothing on this side is any the wiser.
 * Reading their validator told us what they want; only this tells us whether
 * we send it.
 *
 * Nothing is stubbed: the post is written through `PostService`, a channel is
 * made the way one is made for anybody, the delivery is the real queue signed
 * by the real signer, and the assertion is what PeerTube's own REST API
 * answers.
 *
 * Skipped, with a reason, when there is no PeerTube to talk to: see
 * `tests/Interop/README.md`.
 */
class PeerTubeDeliveryTest extends TestCase {
	private PeerTube $peertube;
	private Person $actor;
	private string $channelHandle = '';
	/** what `publish_video_objects` was before the test, put back after it */
	private string $previousVideoObjectMode = ConfigService::VIDEO_OBJECTS_AUTO;

	/** @var string[] the posts this test wrote */
	private array $written = [];

	protected function setUp(): void {
		$peertube = PeerTube::fromEnvironment();
		if ($peertube === null) {
			$this->markTestSkipped(
				'no PeerTube to talk to: set PEERTUBE_BASE_URL, PEERTUBE_USER and PEERTUBE_PASSWORD'
			);
		}

		$this->peertube = $peertube;

		// the default, `auto`, is what is tested: the delivery job asks the
		// PeerTube's NodeInfo and sends it the `Video`, as nobody here has
		// told this instance what it runs
		$config = Server::get(ConfigService::class);
		$this->previousVideoObjectMode = (string)$config->getAppValue(ConfigService::SOCIAL_PUBLISH_VIDEO);
		$config->deleteAppValue(ConfigService::SOCIAL_PUBLISH_VIDEO);
		$this->assertSame(ConfigService::VIDEO_OBJECTS_AUTO, $config->videoObjectMode());

		$this->actor = $this->localActor();
		$channel = Server::get(ChannelService::class)->defaultFor($this->actor);
		$this->channelHandle = $channel->getHandle() . '@' . $this->cloudHost();

		$this->peertube->resolveAccount($this->channelHandle);
		$this->peertube->follow($this->channelHandle);

		// PeerTube sends the Follow from a job queue, a moment after the API
		// call returns; a video written before it lands has no PeerTube among
		// the channel's followers and goes to nobody there
		$followsRequest = Server::get(FollowsRequest::class);
		$channelId = $channel->getActorId();
		$arrived = $this->peertube->await(
			static fn (): ?bool => ($followsRequest->countFollowers($channelId) > 0) ? true : null
		);
		$this->assertTrue($arrived, 'PeerTube never managed to follow the channel');
		$this->drainQueue();
	}

	protected function tearDown(): void {
		if ($this->previousVideoObjectMode !== ConfigService::VIDEO_OBJECTS_AUTO) {
			Server::get(ConfigService::class)->setAppValue(ConfigService::SOCIAL_PUBLISH_VIDEO, $this->previousVideoObjectMode);
		}

		$streamRequest = Server::get(StreamRequest::class);
		foreach ($this->written as $id) {
			try {
				$streamRequest->deleteById($id);
			} catch (\Throwable $e) {
				// the test that deleted it got there first
			}
		}
	}

	/**
	 * The one that proves the whole thing. Before channels existed this failed
	 * on PeerTube's side with "Cannot find associated video channel", and
	 * nothing here could tell.
	 */
	public function testAVideoPostArrivesAsAVideo(): void {
		$words = 'interop ' . bin2hex(random_bytes(4));
		$post = $this->publishVideo($words);

		$video = $this->peertube->awaitVideo($this->channelHandle, $post->getId());

		$this->assertNotNull($video, 'PeerTube never took the video in');
		$this->assertStringContainsString($words, (string)($video['name'] ?? ''));
	}

	/**
	 * The channel is not decoration: it is the field PeerTube resolves the
	 * video's owner from, and it has to come back naming the channel we
	 * published under.
	 */
	public function testTheVideoIsFiledUnderOurChannel(): void {
		$post = $this->publishVideo('interop ' . bin2hex(random_bytes(4)));

		$video = $this->peertube->awaitVideo($this->channelHandle, $post->getId());

		$this->assertNotNull($video, 'PeerTube never took the video in');
		$this->assertSame(
			explode('@', $this->channelHandle)[0],
			(string)($video['channel']['name'] ?? '')
		);
	}

	/**
	 * `isRemoteVideoUrlValid()` drops a file link with no `size` or `height`,
	 * and a video with no files left is one nobody can play. What comes back
	 * says whether the link survived.
	 */
	public function testTheVideoArrivesWithSomethingToPlay(): void {
		$post = $this->publishVideo('interop ' . bin2hex(random_bytes(4)));

		$video = $this->peertube->awaitVideo($this->channelHandle, $post->getId());

		$this->assertNotNull($video, 'PeerTube never took the video in');
		$this->assertGreaterThan(0, (int)($video['duration'] ?? 0), 'the duration was lost');
		$this->assertNotSame([], $video['files'] ?? [], 'the file link was dropped');
	}

	/**
	 * A category and a licence as the composer takes them, free text, reach
	 * PeerTube as its own ids: PeerTube's validator wants
	 * `{identifier, name}` with a numeric identifier, and refuses the whole
	 * video over a bare string.
	 */
	public function testCategoryAndLicenceArriveAsPeerTubesOwn(): void {
		$post = $this->publishVideo('interop ' . bin2hex(random_bytes(4)), ['category' => 'Science', 'licence' => 'CC BY-SA 4.0']);

		$found = $this->peertube->awaitVideo($this->channelHandle, $post->getId());
		$this->assertNotNull($found, 'PeerTube never took the video in');

		$video = $this->peertube->video((string)$found['uuid']);
		$this->assertSame(15, (int)($video['category']['id'] ?? 0), 'the category was lost: ' . json_encode($video['category'] ?? null));
		$this->assertSame(2, (int)($video['licence']['id'] ?? 0), 'the licence was lost: ' . json_encode($video['licence'] ?? null));
	}

	/**
	 * Somebody watching our video on PeerTube is a view here: PeerTube sends
	 * its origin a `View` signed by its instance actor, with the video as
	 * `object`, which moves the video's public count.
	 */
	public function testAWatchOnPeerTubeIsCountedHere(): void {
		$post = $this->publishVideo('interop ' . bin2hex(random_bytes(4)));
		$found = $this->peertube->awaitVideo($this->channelHandle, $post->getId());
		$this->assertNotNull($found, 'PeerTube never took the video in');

		$views = Server::get(VideoViewsRequest::class);
		$before = $views->countsFor([$post->getId()])[md5($post->getId())] ?? 0;

		$this->peertube->watch((string)$found['uuid'], 11);

		$this->assertNotNull(
			$this->peertube->await(fn (): ?bool => (($views->countsFor([$post->getId()])[md5($post->getId())] ?? 0) > $before) ? true : null),
			'a watch on PeerTube was not counted here'
		);
	}

	/** An edit reaches PeerTube as an `Update` of the video, and its title follows the text. */
	public function testAnEditReachesPeerTube(): void {
		$words = 'interop ' . bin2hex(random_bytes(4));
		$post = $this->publishVideo($words);
		$video = $this->peertube->awaitVideo($this->channelHandle, $post->getId());
		$this->assertNotNull($video, 'PeerTube never took the video in');

		$changed = 'edited ' . bin2hex(random_bytes(4));
		Server::get(PostService::class)->editPost($post->getNid(), $this->actor, $changed);
		$this->drainQueue();

		$edited = $this->peertube->await(function () use ($video, $changed): ?array {
			$now = $this->peertube->video((string)$video['uuid']);

			return str_contains((string)($now['name'] ?? '') . ' ' . (string)($now['description'] ?? ''), $changed) ? $now : null;
		});
		$this->assertNotNull($edited, 'PeerTube still shows the video as it was before the edit');
	}

	public function testADeleteTakesTheVideoAwayThere(): void {
		$post = $this->publishVideo('interop ' . bin2hex(random_bytes(4)));
		$this->assertNotNull(
			$this->peertube->awaitVideo($this->channelHandle, $post->getId()),
			'PeerTube never took the video in'
		);

		Server::get(StreamService::class)->deleteLocalItem($post);
		$this->drainQueue();

		$this->assertTrue(
			$this->peertube->awaitVideoGone($this->channelHandle, $post->getId()),
			'PeerTube is still showing a deleted video'
		);
	}

	// --- the harness ------------------------------------------------------

	/**
	 * Writes a post that is one video and delivers it.
	 *
	 * The attachment is a `MediaAttachment` built here rather than an upload,
	 * because what is being tested is the wire form and not the uploader — but
	 * every field PeerTube's validator reads is a real one: the duration, the
	 * poster and the byte size all have to be there or `asVideo()` refuses to
	 * make a `Video` at all.
	 *
	 * @param array<string, string> $videoMeta what the composer would say about the video
	 */
	private function publishVideo(string $words, array $videoMeta = []): Stream {
		$post = new Post($this->actor);
		$post->setContent($words);
		$post->setType(Stream::TYPE_PUBLIC);
		$post->setMedias([$this->videoAttachment()]);
		$post->setVideoMeta($videoMeta);

		$token = '';
		// the Create activity comes back; the note is read back the way the
		// status API reads it, which also gives it its nid
		$activity = Server::get(PostService::class)->createPost($post, $token);
		$this->assertNotNull($activity, 'the post was not written');
		$note = Server::get(StreamService::class)->getStreamById($activity->getObjectId());
		$this->assertInstanceOf(Stream::class, $note, 'the post was not written');

		$this->written[] = $note->getId();
		$this->drainQueue();

		return $note;
	}

	private function videoAttachment(): MediaAttachment {
		$meta = new \OCA\Social\Model\Client\AttachmentMeta();
		$meta->setDuration(11.0);
		$meta->setOriginal(new \OCA\Social\Model\Client\AttachmentMetaDim([640, 360]));
		$meta->setSmall(new \OCA\Social\Model\Client\AttachmentMetaDim([320, 180]));

		// a file name of its own per video: PeerTube keys a remote file on
		// the last part of its URL, unique across every video it holds
		$name = 'interop-' . bin2hex(random_bytes(6));
		$media = new MediaAttachment();
		$media->setId('1')
			->setType('video')
			->setMediaType('video/mp4')
			->setUrl($this->cloudUrl() . '/apps/social/media/' . $name . '.mp4')
			->setPreviewUrl($this->cloudUrl() . '/apps/social/media/' . $name . '.jpg')
			->setDescription('an interop test video')
			->setSizeBytes(1_048_576);

		return $media->setMeta($meta);
	}

	/** Sends whatever is waiting, here and now; cron is not a thing to wait for. */
	private function drainQueue(): void {
		$queueService = Server::get(RequestQueueService::class);
		$activityService = Server::get(ActivityService::class);
		$activityService->manageInit();

		$total = 0;
		foreach ($queueService->getRequestStandby($total) as $request) {
			$activityService->manageRequest($request);
		}
	}

	private function localActor(): Person {
		$users = Server::get(IUserManager::class)->search('', 1);
		if ($users === []) {
			$this->markTestSkipped('no account on this instance to post as');
		}

		// the way the app makes an account, so the actor is cached too:
		// webfinger and the actor document are answered from the cache
		return Server::get(AccountService::class)->getActorFromUserId((string)array_key_first($users), true);
	}

	/** `host[:port]`, as a handle has to name a server on a non-default port. */
	private function cloudHost(): string {
		return Server::get(ConfigService::class)->getCloudAuthority();
	}

	private function cloudUrl(): string {
		return rtrim(Server::get(ConfigService::class)->getCloudUrl(), '/');
	}
}
