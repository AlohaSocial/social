<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Model\Client;

use OCA\Social\Model\ActivityPub\ACore;
use OCA\Social\Model\ActivityPub\Object\Document;
use OCA\Social\Model\Client\AttachmentMeta;
use OCA\Social\Model\Client\MediaAttachment;
use OCA\Social\Tests\Helper\PredictableArrivingPictureLink;
use OCP\IURLGenerator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class MediaAttachmentTest extends TestCase {
	protected function tearDown(): void {
		\OC::$server->reset();
	}

	/** Registers a URL generator that builds links for this instance. */
	private function withUrlGenerator(): void {
		$urlGenerator = $this->createStub(IURLGenerator::class);
		$urlGenerator->method('linkToRouteAbsolute')->willReturnCallback(
			fn (string $route, array $args): string => isset($args['nid'])
				? 'https://cloud.example.org/media/' . ($route === 'social.MediaApi.mediaPlaylist' ? 'playlist/' : 'stream/') . $args['nid']
				: 'https://cloud.example.org/media/' . ($args['uuid'] ?? '')
		);
		\OC::$server->register(IURLGenerator::class, $urlGenerator);
	}

	private function mastodonAttachment(): array {
		return [
			'id' => '55',
			'type' => 'image',
			'url' => 'https://files.mastodon.social/media/cat.jpg',
			'preview_url' => 'https://files.mastodon.social/media/small/cat.jpg',
			'remote_url' => 'https://remote.example/media/cat.jpg',
			'text_url' => null,
			'description' => 'A cat',
			'blurhash' => 'UBL_:rOp',
			'meta' => [
				'original' => ['width' => 1200, 'height' => 800, 'size' => '1200x800'],
				'small' => ['width' => 600, 'height' => 400, 'size' => '600x400'],
				'focus' => ['x' => 0, 'y' => 0],
			],
		];
	}

	public function testImportReadsAMastodonMediaAttachment(): void {
		$media = new MediaAttachment();

		$result = $media->import($this->mastodonAttachment());

		$this->assertSame($media, $result);
		$this->assertSame('55', $media->getId());
		$this->assertSame('image', $media->getType());
		$this->assertSame('https://files.mastodon.social/media/cat.jpg', $media->getUrl());
		$this->assertSame('https://files.mastodon.social/media/small/cat.jpg', $media->getPreviewUrl());
		$this->assertSame('https://remote.example/media/cat.jpg', $media->getRemoteUrl());
		$this->assertSame('A cat', $media->getDescription());
		$this->assertSame('UBL_:rOp', $media->getBlurHash());
		$this->assertInstanceOf(AttachmentMeta::class, $media->getMeta());
		$this->assertSame(1200, $media->getMeta()->getOriginal()->getWidth());
		$this->assertSame(400, $media->getMeta()->getSmall()->getHeight());
	}

	/**
	 * Mastodon sends every one of these keys on every attachment, so a client
	 * is entitled to declare them non-optional. They used to be run through
	 * `array_filter()` with no callback, which drops every *falsy* value: an
	 * attachment with no alt text lost `description`, one with no preview lost
	 * `preview_url`, and the first attachment ever cached (id `"0"`) lost its
	 * `id` — and the status carrying it then failed to decode too.
	 */
	public function testAsLocalNullsEmptyFieldsRatherThanDroppingThem(): void {
		$media = new MediaAttachment();
		$media->import($this->mastodonAttachment());
		$media->setDescription('');

		$local = $media->asLocal();

		$this->assertSame('55', $local['id']);
		$this->assertSame('image', $local['type']);
		$this->assertSame('https://files.mastodon.social/media/cat.jpg', $local['url']);
		$this->assertSame('https://remote.example/media/cat.jpg', $local['remote_url']);
		$this->assertNull($local['cache_error']);
		$this->assertSame('UBL_:rOp', $local['blurhash']);
		$this->assertArrayHasKey('description', $local);
		$this->assertNull($local['description']);
		$this->assertSame(
			['id', 'type', 'media_type', 'url', 'preview_url', 'hls_url', 'remote_url', 'cache_error', 'pending', 'meta', 'description', 'blurhash', 'ai_generated'],
			array_keys($local)
		);
	}

	public function testAsLocalExplainsARejectedRemoteCacheWithoutItsRemoteErrorText(): void {
		$media = (new MediaAttachment())->setCacheError(1);

		$this->assertSame(1, $media->asLocal()['cache_error']);
	}

	/**
	 * The stored row is what a post is served from for ever after, and the
	 * Document it is served as has to state its mime: Pixelfed refuses an
	 * attachment without one. Mastodon's entity has no such key, so it is
	 * this app's own, and a row from before it was written gets a guess.
	 */
	public function testTheMimeSurvivesTheStoredRow(): void {
		$media = (new MediaAttachment())->import($this->mastodonAttachment());
		$media->setMediaType('image/png');

		$stored = $media->asLocal();
		$this->assertSame('image/png', $stored['media_type']);

		$again = (new MediaAttachment())->import($stored);
		$this->assertSame('image/png', $again->getMediaType());
		$this->assertSame('image/png', $again->asDocument()['mediaType']);
	}

	public function testARowWithoutTheMimeGetsAGuessRatherThanNothing(): void {
		// a Mastodon entity, or a row written before media_type was stored
		$media = (new MediaAttachment())->import($this->mastodonAttachment());
		$this->assertSame('image/jpeg', $media->getMediaType(), 'from the .jpg');

		$this->assertSame('video/quicktime', MediaAttachment::guessMediaType('video', 'https://x.example/a/b.MOV?x=1'));
		$this->assertSame('image/jpeg', MediaAttachment::guessMediaType('image', 'https://x.example/media/uuid'));
		$this->assertSame('video/mp4', MediaAttachment::guessMediaType('gifv', 'https://x.example/media/uuid'));
		$this->assertSame('audio/mpeg', MediaAttachment::guessMediaType('audio', ''));
		$this->assertSame('application/pdf', MediaAttachment::guessMediaType('unknown', 'https://x.example/media/report.pdf'));
		$this->assertSame('', MediaAttachment::guessMediaType('unknown', ''));
	}

	public function testTheMetaIsAnObjectOnTheWire(): void {
		$media = new MediaAttachment();
		$media->import($this->mastodonAttachment());

		$json = json_decode((string)json_encode($media->asLocal()), false);

		$this->assertIsObject($json->meta, 'meta is a dictionary, never a list');
		$this->assertSame(1200, $json->meta->original->width);
	}

	public function testAnAttachmentWithNoMetaAtAllReportsItAsNull(): void {
		// an AttachmentMeta holding nothing json-encodes as `[]`, which a client
		// decoding a dictionary rejects; null is what Mastodon sends instead
		$this->assertNull((new MediaAttachment())->asLocal()['meta']);
	}

	public function testAnAttachmentWithIdZeroKeepsIt(): void {
		$media = new MediaAttachment();
		$media->import(['id' => '0', 'type' => 'image', 'url' => 'https://a.example/x.png']);

		$this->assertSame('0', $media->asLocal()['id']);
	}

	public function testAsDocumentBuildsAnActivityPubDocument(): void {
		$media = new MediaAttachment();
		$media->import($this->mastodonAttachment());

		$this->assertSame([
			'type' => 'Document',
			// Mastodon's entity carries no mime; the .jpg says what it is
			'mediaType' => 'image/jpeg',
			'url' => 'https://files.mastodon.social/media/cat.jpg',
			// the wire carries the alt text as `name`
			'name' => 'A cat',
			'blurhash' => 'UBL_:rOp',
			'width' => 1200,
			'height' => 800,
		], $media->asDocument());
	}

	/**
	 * A dimension nobody knows is left out rather than sent as a zero.
	 * `"width": 0` is a false statement about a picture, and a receiver is
	 * entitled to act on it: Pixelfed validates `width`/`height`/`blurhash` as
	 * `nullable|min:…` **when the key is present** and drops the whole post
	 * when one fails, so an attachment with no stored dimensions took the post
	 * with it, silently, on the other side.
	 */
	public function testAsDocumentLeavesOutWhatItDoesNotKnow(): void {
		$document = (new MediaAttachment())->asDocument();

		$this->assertArrayNotHasKey('width', $document);
		$this->assertArrayNotHasKey('height', $document);
		$this->assertArrayNotHasKey('blurhash', $document);
	}

	public function testAsDocumentWithoutDimensionsLeavesThemOut(): void {
		$media = new MediaAttachment();
		$media->import(['id' => '1', 'url' => 'https://a.example/x.png']);

		$document = $media->asDocument();

		$this->assertArrayNotHasKey('width', $document);
		$this->assertArrayNotHasKey('height', $document);
	}

	/** Half a pair of dimensions is not a pair, and says nothing useful. */
	public function testASingleDimensionIsNotStatedOnItsOwn(): void {
		$media = new MediaAttachment();
		$media->import([
			'id' => '1', 'url' => 'https://a.example/x.png',
			'meta' => ['original' => ['width' => 1200, 'height' => 0]],
		]);

		$document = $media->asDocument();

		$this->assertArrayNotHasKey('width', $document);
		$this->assertArrayNotHasKey('height', $document);
	}

	/**
	 * Pixelfed's `verifyAttachments()` refuses a `width` or `height` over
	 * 5000 (at 472b4c4) and drops the whole post. An original that large,
	 * which `image_max_edge = 0` keeps, goes without its size; one at the
	 * limit keeps it.
	 *
	 * @return iterable<string, array{int, int, bool}>
	 */
	public static function largeOriginals(): iterable {
		yield 'a wide panorama' => [8000, 2000, false];
		yield 'a tall phone photo' => [3024, 5040, false];
		yield 'at the limit' => [5000, 5000, true];
	}

	#[DataProvider('largeOriginals')]
	public function testAnOriginalPastPixelfedsLimitGoesWithoutItsSize(int $width, int $height, bool $stated): void {
		$media = new MediaAttachment();
		$media->import([
			'id' => '1', 'url' => 'https://a.example/x.jpg',
			'meta' => ['original' => ['width' => $width, 'height' => $height]],
		]);

		$document = $media->asDocument();

		$this->assertSame($stated ? $width : null, $document['width'] ?? null);
		$this->assertSame($stated ? $height : null, $document['height'] ?? null);
	}

	/**
	 * Media links are stored absolute, so a row written before the instance
	 * moved — or written by cron under a different overwrite.cli.url than a
	 * web request would have used — points at a host that no longer serves it.
	 * The uuid is the only part still worth keeping.
	 */
	public function testAMediaLinkFromAnOldAddressIsRebuiltForThisInstance(): void {
		$this->withUrlGenerator();
		$media = new MediaAttachment();
		$media->import([
			'id' => '190',
			'type' => 'image',
			'url' => 'http://localhost:8099/index.php/apps/social/media/a0a962e5-7e98-433b-80e2-09106a0b074f.png',
			'preview_url' => 'http://localhost/nextcloud/index.php/apps/social/media/272c3a32-c626-45a0-b08f-a03e7bb4ab2d.png',
		]);

		$local = $media->asLocal();

		$this->assertSame(
			'https://cloud.example.org/media/a0a962e5-7e98-433b-80e2-09106a0b074f.png',
			$local['url'],
		);
		$this->assertSame(
			'https://cloud.example.org/media/272c3a32-c626-45a0-b08f-a03e7bb4ab2d.png',
			$local['preview_url'],
		);
	}

	/**
	 * A federated video's `url` names a cache row rather than a copy, so there
	 * is no uuid in it -- and it has the same problem the uuid links had: it
	 * was written under whichever `overwrite.cli.url` the inbox request ran
	 * under, which on many instances is not the address a reader is on.
	 */
	public function testAStreamedVideoLinkIsRebuiltForThisInstanceToo(): void {
		$this->withUrlGenerator();
		$media = new MediaAttachment();
		$media->import([
			'id' => '711',
			'type' => 'video',
			'url' => 'http://devel/nextcloud/index.php/apps/social/media/stream/711',
			'preview_url' => 'http://localhost/nextcloud/index.php/apps/social/media/272c3a32-c626-45a0-b08f-a03e7bb4ab2d.png',
		]);

		$local = $media->asLocal();

		$this->assertSame('https://cloud.example.org/media/stream/711', $local['url']);
		$this->assertSame(
			'https://cloud.example.org/media/272c3a32-c626-45a0-b08f-a03e7bb4ab2d.png',
			$local['preview_url'],
		);
	}

	/**
	 * A video that is nothing but an HLS playlist is played through the route
	 * that points the addresses in it back through this server, including a
	 * stored attachment that still names the byte route.
	 */
	public function testAStreamedPlaylistIsLinkedToThePlaylistRoute(): void {
		$this->withUrlGenerator();
		$media = new MediaAttachment();
		$media->import([
			'id' => '712',
			'type' => 'video',
			'media_type' => 'application/x-mpegURL',
			'url' => 'http://devel/nextcloud/index.php/apps/social/media/stream/712',
		]);

		$this->assertSame('https://cloud.example.org/media/playlist/712', $media->asLocal()['url']);

		$document = new Document();
		$document->setNid(712);
		$document->setMediaType('application/vnd.apple.mpegurl');
		$this->assertSame('https://cloud.example.org/media/playlist/712', $document->streamUrl(\OCP\Server::get(IURLGenerator::class)));
		$document->setMediaType('video/mp4');
		$this->assertSame('https://cloud.example.org/media/stream/712', $document->streamUrl(\OCP\Server::get(IURLGenerator::class)));
	}

	/** Somebody else's path that happens to end that way is not ours. */
	public function testARemoteLinkEndingInStreamIsLeftAlone(): void {
		$this->withUrlGenerator();
		$media = new MediaAttachment();
		$media->import(['id' => '1', 'url' => 'https://peertube.example/live/stream/42']);
		$this->assertSame('https://peertube.example/live/stream/42', $media->asLocal()['url']);

		$media = new MediaAttachment();
		$media->import(['id' => '1', 'url' => 'https://peertube.example/live/stream/42x']);

		$this->assertSame('https://peertube.example/live/stream/42x', $media->asLocal()['url']);
	}

	public function testALinkThatIsNotOneOfOurUuidsIsLeftAlone(): void {
		$this->withUrlGenerator();
		$media = new MediaAttachment();
		$media->import($this->mastodonAttachment());

		$local = $media->asLocal();

		$this->assertSame('https://files.mastodon.social/media/cat.jpg', $local['url']);
		$this->assertSame('https://files.mastodon.social/media/small/cat.jpg', $local['preview_url']);
		$this->assertSame('https://remote.example/media/cat.jpg', $local['remote_url']);
	}

	public function testAnAttachmentWithoutLinksReportsThemAsNull(): void {
		$this->withUrlGenerator();

		$local = (new MediaAttachment())->asLocal();

		$this->assertArrayHasKey('url', $local);
		$this->assertNull($local['url']);
		$this->assertArrayHasKey('preview_url', $local);
		$this->assertNull($local['preview_url']);
	}

	public function testJsonSerializeFollowsTheExportFormat(): void {
		$media = new MediaAttachment();
		$media->import($this->mastodonAttachment());

		$this->assertSame(ACore::FORMAT_LOCAL, $media->getExportFormat());
		$this->assertEquals($media->asLocal(), $media->jsonSerialize());

		$media->setExportFormat(ACore::FORMAT_ACTIVITYPUB);
		$this->assertSame($media->asDocument(), $media->jsonSerialize());
	}

	/**
	 * A client is told there is nothing here rather than handed a link to it.
	 * `url` used to be the empty string once the document stopped inventing
	 * one, and `""` is not a url either — Mastodon sends null.
	 */
	public function testAnAttachmentWithNoCopyHereSendsNullRatherThanAnEmptyUrl(): void {
		$media = new MediaAttachment();
		$media->setId('7')
			->setType('image')
			->setMediaType('image/jpeg')
			->setUrl('')
			->setPreviewUrl('')
			->setRemoteUrl('https://files.remote.example/media/cat.jpg')
			->setCacheError(1);

		$local = $media->asLocal();

		$this->assertNull($local['url']);
		$this->assertNull($local['preview_url']);
		$this->assertSame('https://files.remote.example/media/cat.jpg', $local['remote_url']);
		$this->assertSame(1, $local['cache_error']);
	}

	private function onItsWay(string $type = 'image', string $mediaType = 'image/jpeg'): MediaAttachment {
		return (new MediaAttachment())->setId('7')->setType($type)->setMediaType($mediaType)
			->setUrl('')->setPreviewUrl('')->setRemoteUrl('https://files.remote.example/media/cat.jpg');
	}

	/** A picture nobody fetched yet has an address that fetches it, so every client shows it. */
	public function testAPictureStillOnItsWayHasAnAddressThatFetchesIt(): void {
		$local = $this->onItsWay()->asLocal();

		$this->assertTrue($local['pending']);
		$this->assertStringEndsWith('/media/arriving/7/' . PredictableArrivingPictureLink::KEY . '/original', $local['url']);
		$this->assertStringEndsWith('/media/arriving/7/' . PredictableArrivingPictureLink::KEY . '/small', $local['preview_url']);
	}

	/** The address is stored with the post, and is still no copy when it is read back. */
	public function testAStoredAddressOfAnArrivingPictureIsNotTakenForACopy(): void {
		$again = (new MediaAttachment())->import($this->onItsWay()->asLocal());

		$this->assertSame('', $again->getUrl());
		$this->assertSame('', $again->getPreviewUrl());
		$this->assertTrue($again->isPending());
		$this->assertSame('https://files.remote.example/media/cat.jpg', $again->asDocument()['url']);
	}

	/** A video is too much to fetch while somebody waits; it says that it is on its way. */
	public function testAVideoStillOnItsWayHasNoAddress(): void {
		$local = $this->onItsWay('video', 'video/mp4')->asLocal();

		$this->assertTrue($local['pending']);
		$this->assertNull($local['url']);
		$this->assertNull($local['preview_url']);
	}

	public function testARefusedPictureIsNotOnItsWay(): void {
		$local = $this->onItsWay()->setCacheError(1)->asLocal();

		$this->assertFalse($local['pending']);
		$this->assertNull($local['url']);
	}

	/**
	 * The wire is the other way round: a peer asking for the bytes has to be
	 * told a host that serves them, and this instance serves none. Naming the
	 * origin there raises none of the questions it would in `asLocal()`,
	 * because no reader's browser is doing the fetching.
	 */
	public function testTheWireNamesTheOriginWhenThereIsNoCopyHere(): void {
		$media = new MediaAttachment();
		$media->setType('image')
			->setMediaType('image/jpeg')
			->setUrl('')
			->setRemoteUrl('https://files.remote.example/media/cat.jpg');

		$this->assertSame(
			'https://files.remote.example/media/cat.jpg',
			$media->asDocument()['url']
		);
	}

	/** A copy that is here is still named, on both sides. */
	public function testACopyHereIsNamedAsBefore(): void {
		$media = new MediaAttachment();
		$media->setType('image')
			->setMediaType('image/jpeg')
			->setUrl('https://cloud.example.org/index.php/apps/social/media/abc.jpeg')
			->setRemoteUrl('https://files.remote.example/media/cat.jpg');

		$this->assertNotNull($media->asLocal()['url']);
		$this->assertSame(
			'https://cloud.example.org/index.php/apps/social/media/abc.jpeg',
			$media->asDocument()['url']
		);
	}

	public function testTheEntityStatesWhetherThePictureSaidAModelMadeIt(): void {
		$this->withUrlGenerator();
		$attachment = (new MediaAttachment())->import($this->mastodonAttachment());

		$this->assertFalse($attachment->asLocal()['ai_generated']);
		$this->assertTrue($attachment->setAiGenerated(true)->asLocal()['ai_generated']);
	}

	public function testTheProvenanceFlagIsReadBackOffAStoredEntity(): void {
		$this->assertFalse((new MediaAttachment())->import($this->mastodonAttachment())->isAiGenerated());
		$this->assertTrue(
			(new MediaAttachment())->import(array_merge($this->mastodonAttachment(), ['ai_generated' => true]))->isAiGenerated()
		);
	}

	/**
	 * A Document that named no media type — nothing is known of it until
	 * the file is fetched — was sent with `type: ""`, which is none of
	 * Mastodon's five, and a client with a closed enum dropped the status.
	 */
	public function testAnAttachmentOfNoKnownKindIsUnknown(): void {
		$this->assertSame('unknown', (new MediaAttachment())->asLocal()['type']);
		$this->assertSame('unknown', (new MediaAttachment())->setType('application')->asLocal()['type']);
		$this->assertSame('video', (new MediaAttachment())->setType('video')->asLocal()['type']);
	}
}
