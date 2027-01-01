<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Controller;

use OCA\Social\Controller\MediaApiController;
use OCA\Social\Exceptions\MediaNotArrivedException;
use OCA\Social\Middleware\AnonymousRateLimit;
use OCA\Social\Model\ActivityPub\Object\Document;
use OCA\Social\Service\AccountService;
use OCA\Social\Service\ArrivingPictureService;
use OCA\Social\Service\CacheActorService;
use OCA\Social\Service\CacheDocumentService;
use OCA\Social\Service\ClientService;
use OCA\Social\Service\ConfigService;
use OCA\Social\Service\DocumentService;
use OCA\Social\Service\FileCommentsService;
use OCA\Social\Service\FollowService;
use OCA\Social\Service\GifService;
use OCA\Social\Service\InstanceService;
use OCA\Social\Service\StreamService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\AppFramework\Http\DataDisplayResponse;
use OCP\AppFramework\Http\RedirectResponse;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Files\IRootFolder;
use OCP\Files\NotFoundException;
use OCP\Files\SimpleFS\ISimpleFile;
use OCP\IRequest;
use OCP\ITempManager;
use OCP\IURLGenerator;
use OCP\IUserSession;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use ReflectionClass;
use ReflectionMethod;

/**
 * What the routes of `MediaApiController` promise, read off the attributes themselves.
 *
 * Nothing here calls the controller. These are the guards that are easy to
 * leave off a new route and impossible to notice missing afterwards, which is
 * exactly what happened to `/media/{uuid}`.
 */
class MediaApiControllerTest extends TestCase {
	/**
	 * Every method of the controller with the routes declared on it.
	 *
	 * @return array<string, string[]> method name => the urls it answers
	 */
	private function routes(): array {
		$routes = [];

		foreach ((new ReflectionClass(MediaApiController::class))->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
			foreach ($method->getAttributes(FrontpageRoute::class) as $attribute) {
				$arguments = $attribute->getArguments();
				$url = (string)($arguments['url'] ?? $arguments[1] ?? '');
				if ($url !== '') {
					$routes[$method->getName()][] = $url;
				}
			}
		}

		return $routes;
	}

	private function has(string $method, string $attribute): bool {
		return (new ReflectionMethod(MediaApiController::class, $method))->getAttributes($attribute) !== [];
	}

	/**
	 * Every route that hands back stored bytes carries a ceiling.
	 *
	 * `/media/{uuid}` was the one that did not, while the six beside it — the
	 * stream, the playlists and the ladder — all did. A uuid is unguessable but
	 * not secret: it travels with the post it belongs to, so one harvested from
	 * a public timeline could be asked for in a loop, with a `Range` header
	 * each time, for as long as anybody cared to.
	 *
	 * Asserted over *every* `/media/` GET rather than over a list of names, so
	 * that the next one added is covered without anybody remembering to add it
	 * here.
	 */
	public function testEveryByteRouteCarriesARateLimit(): void {
		$bare = [];

		foreach ($this->routes() as $method => $urls) {
			foreach ($urls as $url) {
				if (!str_starts_with($url, '/media/')) {
					continue;
				}

				if (!$this->has($method, AnonymousRateLimit::class) || !$this->has($method, UserRateLimit::class)) {
					$bare[] = $method . ' (' . $url . ')';
				}
			}
		}

		$this->assertSame(
			[],
			$bare,
			'these routes serve stored bytes to anybody holding the address, with no ceiling'
		);
	}

	/**
	 * A write without a ceiling is a write anybody with a token can repeat.
	 *
	 * `mediaUpdate()` was one: its POST sibling has carried a limit since it
	 * was written, and the PUT beside it had none.
	 */
	public function testEveryWriteCarriesARateLimit(): void {
		$bare = [];

		foreach ($this->routes() as $method => $urls) {
			foreach ($urls as $url) {
				$verb = $this->verbOf($method, $url);
				if (!in_array($verb, ['POST', 'PUT', 'DELETE'], true)) {
					continue;
				}

				if (!$this->has($method, AnonymousRateLimit::class) || !$this->has($method, UserRateLimit::class)) {
					$bare[] = $verb . ' ' . $url;
				}
			}
		}

		$this->assertSame([], $bare, 'these writes have no ceiling');
	}

	public function testAvifImagesAreInlineAndUnsupportedImageFormatsAreDownloads(): void {
		$method = new ReflectionMethod(MediaApiController::class, 'isDownloadOnly');
		$streamed = static fn (string $mime): Document => (new Document())
			->setLocalCopy(Document::COPY_STREAMED)
			->setMediaType($mime);

		$this->assertFalse($method->invoke(null, $streamed('image/avif')));
		$this->assertTrue($method->invoke(null, $streamed('image/heic')));
		$this->assertTrue($method->invoke(null, $streamed('application/pdf')));
		$this->assertFalse($method->invoke(null, $streamed('video/mp4')));
	}

	private function storedFile(string $bytes): ISimpleFile {
		$file = $this->createStub(ISimpleFile::class);
		$file->method('read')->willReturnCallback(static function () use ($bytes) {
			$stream = fopen('php://temp', 'r+');
			fwrite($stream, $bytes);
			rewind($stream);

			return $stream;
		});

		return $file;
	}

	public function testEachCopyIsServedAsWhatItIs(): void {
		$method = new ReflectionMethod(MediaApiController::class, 'servedMediaType');
		$webp = 'RIFF' . pack('V', 100) . 'WEBPVP8 ' . str_repeat("\0", 20);
		$png = "\x89PNG\r\n\x1a\n" . str_repeat("\0", 20);
		$icon = (new Document())->setLocalCopy('local')->setResizedCopy('small');
		$icon->setMediaType('image/png');

		$this->assertSame('image/png', $method->invoke(null, $icon, 'local', $this->storedFile($png)));
		$this->assertSame('image/webp', $method->invoke(null, $icon, 'small', $this->storedFile($webp)), 'an icon thumbnail is WebP');
		$this->assertSame('image/png', $method->invoke(null, $icon, 'small', $this->storedFile($png)));

		$upload = (new Document())->setLocalCopy('local')->setResizedCopy('small');
		$upload->setMediaType('image/png');
		$upload->setAccount('alice');
		$this->assertSame('image/png', $method->invoke(null, $upload, 'small', $this->storedFile($webp)), 'an upload is not sniffed');

		$video = (new Document())->setLocalCopy('local')->setResizedCopy('poster');
		$video->setMediaType('video/mp4');
		$this->assertSame('image/jpeg', $method->invoke(null, $video, 'poster', $this->storedFile($png)));
		$this->assertSame('video/mp4', $method->invoke(null, $video, 'local', $this->storedFile($png)));
	}

	protected function tearDown(): void {
		\OC::$server->reset();
	}

	/** The controller over a mocked `DocumentService`, with every other collaborator a stub. */
	private function controller(DocumentService $documentService, ?ArrivingPictureService $arrivingPictures = null): MediaApiController {
		// Response::getHeaders() reads both from the container
		\OC::$server->register(IRequest::class, $this->createStub(IRequest::class));
		$clock = $this->createStub(ITimeFactory::class);
		$clock->method('getDateTime')->willReturn(new \DateTime('@1760000000'));
		\OC::$server->register(ITimeFactory::class, $clock);
		$urlGenerator = $this->createStub(IURLGenerator::class);
		$urlGenerator->method('linkToRouteAbsolute')->willReturnCallback(
			static fn (string $route, array $args): string => 'https://cloud.example/' . $route . '?' . http_build_query($args)
		);

		return new MediaApiController(
			$this->createStub(IRequest::class),
			$urlGenerator,
			$this->createStub(IUserSession::class),
			$this->createStub(LoggerInterface::class),
			$this->createStub(ClientService::class),
			$this->createStub(AccountService::class),
			$this->createStub(CacheActorService::class),
			$this->createStub(StreamService::class),
			$this->createStub(FollowService::class),
			$this->createStub(InstanceService::class),
			$this->createStub(CacheDocumentService::class),
			$documentService,
			$this->createStub(ConfigService::class),
			$this->createStub(IRootFolder::class),
			$this->createStub(ITempManager::class),
			$this->createStub(GifService::class),
			$this->createStub(FileCommentsService::class),
			$this->createStub(\OCA\Social\Service\MediaPurgeService::class),
			$arrivingPictures ?? $this->createStub(ArrivingPictureService::class),
		);
	}

	private function arrivingPictures(Document|\Exception $outcome): ArrivingPictureService {
		$pictures = $this->createStub(ArrivingPictureService::class);
		if ($outcome instanceof Document) {
			$pictures->method('open')->willReturn($outcome);
		} else {
			$pictures->method('open')->willThrowException($outcome);
		}

		return $pictures;
	}

	/** Once fetched, the reader is sent on to the copy of the size that was asked for. */
	public function testAPictureFetchedForItsReaderIsServedFromItsCopy(): void {
		$document = (new Document())->setMediaType('image/jpeg')->setLocalCopy('full')->setResizedCopy('small');
		$controller = $this->controller($this->createStub(DocumentService::class), $this->arrivingPictures($document));

		foreach (['original' => 'full', 'small' => 'small'] as $size => $copy) {
			$response = $controller->mediaArriving('7', 'key', $size);
			$this->assertInstanceOf(RedirectResponse::class, $response);
			$this->assertSame('https://cloud.example/social.MediaApi.mediaOpen?uuid=' . $copy . '.jpeg', $response->getRedirectURL());
		}
	}

	public function testAPictureStillOnItsWayIsWorthAskingForAgain(): void {
		$documents = $this->createStub(DocumentService::class);

		$later = $this->controller($documents, $this->arrivingPictures(new MediaNotArrivedException()))->mediaArriving('7', 'key', 'small');
		$this->assertSame(Http::STATUS_SERVICE_UNAVAILABLE, $later->getStatus());
		$this->assertSame('5', $later->getHeaders()['Retry-After'] ?? null);

		$never = $this->controller($documents, $this->arrivingPictures(new NotFoundException()))->mediaArriving('7', 'key', 'small');
		$this->assertSame(Http::STATUS_NOT_FOUND, $never->getStatus());
	}

	/**
	 * A live stream's playlist gains a segment every few seconds, so a player
	 * that may keep one for a year never sees the stream move on. Every
	 * playlist route has to be asked again each time.
	 */
	public function testEveryPlaylistIsRevalidatedOnEachRequest(): void {
		$documentService = $this->createStub(DocumentService::class);
		$documentService->method('openPlaylist')->willReturn(['document' => new Document(), 'playlist' => "#EXTM3U\n"]);
		$documentService->method('masterPlaylist')->willReturn("#EXTM3U\n");
		$documentService->method('rungPlaylist')->willReturn("#EXTM3U\n");
		$controller = $this->controller($documentService);

		$responses = [
			'the proxied playlist' => $controller->mediaPlaylist('42'),
			'a nested playlist out of it' => $controller->mediaPlaylistFile('42', 'https://peer.example/live/0.m3u8'),
			'a ladder\'s master playlist' => $controller->mediaLadder('uuid'),
			'a ladder rung\'s playlist' => $controller->mediaLadderRung('uuid', 720),
		];

		foreach ($responses as $what => $response) {
			$this->assertSame(Http::STATUS_OK, $response->getStatus(), $what);
			$this->assertSame('private, no-cache', $response->getHeaders()['Cache-Control'] ?? null, $what);
			$this->assertSame('application/vnd.apple.mpegurl', $response->getHeaders()['Content-Type'] ?? null, $what);
		}
	}

	/**
	 * A variant playlist names its segments relative to itself; passed through
	 * as it came, they resolved against the proxy's address and every one of
	 * them was a 404. It is read through `openPlaylist()` with its own address.
	 */
	public function testANestedPlaylistIsRewrittenAndASegmentIsStreamedLongCached(): void {
		$documentService = $this->createMock(DocumentService::class);
		$documentService->expects($this->once())->method('openPlaylist')
			->with('42', null, $this->isCallable(), 'https://peer.example/live/0.m3u8')
			->willReturn(['document' => new Document(), 'playlist' => "#EXTM3U\nrewritten\n"]);
		$documentService->expects($this->once())->method('openPlaylistFile')
			->with('42', null, 'https://peer.example/live/0-000012.mp4')
			->willReturn(['type' => 'video/mp4', 'stream' => fopen('php://memory', 'r'), 'status' => 200, 'headers' => []]);
		$controller = $this->controller($documentService);

		$nested = $controller->mediaPlaylistFile('42', 'https://peer.example/live/0.m3u8');
		$this->assertInstanceOf(DataDisplayResponse::class, $nested);
		$this->assertSame("#EXTM3U\nrewritten\n", $nested->getData());

		$segment = $controller->mediaPlaylistFile('42', 'https://peer.example/live/0-000012.mp4');
		$this->assertSame('private, max-age=31536000', $segment->getHeaders()['Cache-Control'] ?? null);
	}

	/** The verb a route was declared with. */
	private function verbOf(string $method, string $url): string {
		foreach ((new ReflectionMethod(MediaApiController::class, $method))->getAttributes(FrontpageRoute::class) as $attribute) {
			$arguments = $attribute->getArguments();
			if ((string)($arguments['url'] ?? $arguments[1] ?? '') === $url) {
				return strtoupper((string)($arguments['verb'] ?? $arguments[0] ?? ''));
			}
		}

		return '';
	}
}
