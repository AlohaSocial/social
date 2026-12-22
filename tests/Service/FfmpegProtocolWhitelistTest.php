<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Service;

use OCA\Social\Service\ConfigService;
use OCA\Social\Service\VideoLadderService;
use OCA\Social\Service\VideoThumbnailService;
use OCA\Social\Service\VideoTranscodeService;
use OCP\IBinaryFinder;
use OCP\ITempManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * Every ffmpeg and ffprobe this app starts is told to read local files only.
 *
 * A video somebody uploaded is a container, and a container can name other
 * inputs: an HLS playlist or a concat list pointing at `http://`, a device,
 * another file on the server. `-protocol_whitelist file` keeps the network
 * out, and `-format_whitelist` refuses a file that is a playlist or a list
 * rather than one of the containers accepted here. The binaries are replaced
 * by a script that records its arguments, and every call is held to both
 * options, ahead of the input they govern; where the real ones are
 * installed, a file of each container goes through them.
 */
class FfmpegProtocolWhitelistTest extends TestCase {
	private string $log = '';
	private string $binary = '';
	private string $video = '';
	/** @var string[] */
	private array $tempFiles = [];
	/** @var string[] */
	private array $tempFolders = [];

	protected function setUp(): void {
		if (!function_exists('proc_open') || !is_executable('/bin/sh')) {
			$this->markTestSkipped('no shell to stand in for ffmpeg');
		}

		$this->log = $this->tempFile();
		$this->video = $this->tempFile();
		file_put_contents($this->video, 'not really a video');

		$this->binary = $this->tempFile();
		file_put_contents($this->binary, "#!/bin/sh\nfor arg in \"\$@\"; do printf '%s\\n' \"\$arg\" >> '" . $this->log . "'; done\necho '--end--' >> '" . $this->log . "'\necho 720\nexit 0\n");
		chmod($this->binary, 0o755);
	}

	protected function tearDown(): void {
		foreach ($this->tempFiles as $path) {
			@unlink($path);
		}
		foreach ($this->tempFolders as $folder) {
			foreach (glob($folder . '/*') ?: [] as $file) {
				@unlink($file);
			}
			@rmdir($folder);
		}
	}

	public function testThePosterAndItsDurationProbeReadLocalFilesOnly(): void {
		$service = new VideoThumbnailService($this->binaries(), $this->temp(), new NullLogger());

		$service->poster($this->video);
		$service->duration($this->video);

		$this->assertEveryCallReadsLocalFilesOnly(2);
	}

	public function testTheTranscodeAndItsCodecProbeReadLocalFilesOnly(): void {
		$service = new VideoTranscodeService($this->binaries(), $this->temp(), $this->config(), new NullLogger());

		$service->videoCodec($this->video);
		$service->convert($this->video);

		$this->assertEveryCallReadsLocalFilesOnly(2);
	}

	public function testTheLadderAndItsHeightProbeReadLocalFilesOnly(): void {
		$service = new VideoLadderService($this->binaries(), $this->temp(), $this->config(), new NullLogger());

		$service->heightOf($this->video);
		$service->encode($this->video, 360);

		$this->assertEveryCallReadsLocalFilesOnly(2);
	}

	private function assertEveryCallReadsLocalFilesOnly(int $atLeast): void {
		$calls = array_values(array_filter(array_map(
			static fn (string $call): array => array_values(array_filter(explode("\n", $call), static fn (string $arg): bool => $arg !== '')),
			explode("--end--\n", (string)file_get_contents($this->log))
		)));

		$this->assertGreaterThanOrEqual($atLeast, count($calls), 'the binaries were run');
		foreach ($calls as $argv) {
			$input = array_search('-i', $argv, true);
			$input = ($input === false) ? array_search($this->video, $argv, true) : $input;
			$this->assertNotFalse($input, 'no input in: ' . implode(' ', $argv));

			foreach (['-protocol_whitelist', '-format_whitelist', '-max_alloc', '-threads'] as $name) {
				$option = array_search($name, $argv, true);
				$this->assertNotFalse($option, 'no ' . $name . ' in: ' . implode(' ', $argv));
				$this->assertLessThan($input, $option, $name . ' comes after the input it should govern: ' . implode(' ', $argv));
			}
			$this->assertSame('file', $argv[(int)array_search('-protocol_whitelist', $argv, true) + 1], implode(' ', $argv));
			$formats = explode(',', $argv[(int)array_search('-format_whitelist', $argv, true) + 1]);
			$this->assertSame([], array_intersect($formats, ['hls', 'dash', 'concat', 'image2', 'lavfi', 'tee', 'sdp', 'rtsp']));
		}
	}

	/** @return array<string, array{0: string, 1: string}> the file's extension, what writes it */
	public static function videos(): array {
		return [
			'an MP4' => ['.mp4', '-c:v libx264 -pix_fmt yuv420p'],
			'a QuickTime movie' => ['.mov', '-c:v libx264 -pix_fmt yuv420p'],
			'a WebM' => ['.webm', '-c:v libvpx'],
			'a Matroska file' => ['.mkv', '-c:v libx264 -pix_fmt yuv420p'],
			'an Ogg video' => ['.ogv', '-c:v libvpx -f ogg'],
			'an AVI' => ['.avi', '-c:v mpeg4'],
			'an MPEG program stream' => ['.mpg', '-c:v mpeg2video'],
			'an MPEG video stream' => ['.m2v', '-c:v mpeg2video'],
		];
	}

	/** Every container taken here still gets its poster, its H.264 copy and its rung. */
	#[DataProvider('videos')]
	public function testARealVideoOfEachContainerIsStillRead(string $suffix, string $codec): void {
		$source = $this->generated('testsrc=duration=2:size=320x240:rate=25', $codec, $suffix);
		$binaries = $this->installed();

		$poster = (new VideoThumbnailService($binaries, $this->temp(), new NullLogger()))->poster($source);
		$this->assertSame(320, $poster['width'] ?? null);

		$transcoder = new VideoTranscodeService($binaries, $this->temp(), $this->config(), new NullLogger());
		$converted = $transcoder->convert($source);
		$this->assertNotNull($converted);
		$this->tempFiles[] = $converted;
		$this->assertSame('h264', $transcoder->videoCodec($converted));

		$ladder = new VideoLadderService($binaries, $this->temp(), $this->config(), new NullLogger());
		$this->assertSame(240, $ladder->heightOf($converted));
		$rung = $ladder->encode($source, 144);
		$this->assertNotNull($rung);
		$this->assertStringStartsWith('#EXTM3U', $rung['playlist']);
		// a rung is an MP4 of its own, and may be read again
		$this->assertSame(144, $ladder->heightOf($rung['file']));
	}

	/** @return array<string, array{0: string, 1: string, 2: string}> */
	public static function sounds(): array {
		return [
			'an MP3' => ['.mp3', '', 'audio/mpeg'],
			'an M4A' => ['.m4a', '-c:a aac', 'audio/mp4'],
			'an Ogg Vorbis or FLAC' => ['.ogg', '', 'audio/ogg'],
			'an Opus file' => ['.opus', '-c:a libopus', 'audio/opus'],
			'a WAV' => ['.wav', '', 'audio/x-wav'],
			'a FLAC' => ['.flac', '', 'audio/flac'],
			'an ADTS stream' => ['.aac', '-c:a aac', 'audio/aac'],
		];
	}

	#[DataProvider('sounds')]
	public function testARealSoundFileOfEachContainerIsStillRewritten(string $suffix, string $codec, string $mime): void {
		$source = $this->generated('sine=duration=1', $codec, $suffix);
		$transcoder = new VideoTranscodeService($this->installed(), $this->temp(), $this->config(), new NullLogger());

		$rewritten = $transcoder->withoutMetadata($source, $mime);

		$this->assertNotNull($rewritten);
		$this->tempFiles[] = $rewritten;
	}

	/** A list naming another file on the server, sent under a video's name. */
	public function testAListOfOtherFilesIsNotRead(): void {
		$other = $this->generated('testsrc=duration=2:size=320x240:rate=25', '-c:v libx264 -pix_fmt yuv420p', '.mp4');
		$list = $this->tempFile('.mp4');
		file_put_contents($list, "ffconcat version 1.0\nfile " . basename($other) . "\n");
		$binaries = $this->installed();

		$this->assertNull((new VideoThumbnailService($binaries, $this->temp(), new NullLogger()))->poster($list));
		$this->assertSame(0, (new VideoThumbnailService($binaries, $this->temp(), new NullLogger()))->duration($list));
		$transcoder = new VideoTranscodeService($binaries, $this->temp(), $this->config(), new NullLogger());
		$this->assertNull($transcoder->convert($list));
		$this->assertNull($transcoder->withoutMetadata($list, 'video/mp4'));
	}

	/** A short file written by the installed ffmpeg, or a skip when it cannot. */
	private function generated(string $source, string $codec, string $suffix): string {
		$path = $this->tempFile($suffix);
		$ffmpeg = $this->installed()->findBinaryPath('ffmpeg');
		exec(escapeshellarg((string)$ffmpeg) . ' -v error -nostdin -f lavfi -i ' . $source . ' ' . $codec
			. ' -y ' . escapeshellarg($path) . ' 2>&1', $out, $status);
		if ($status !== 0) {
			$this->markTestSkipped('this ffmpeg cannot write ' . $suffix . ': ' . implode(' ', $out));
		}

		return $path;
	}

	private function installed(): IBinaryFinder {
		$paths = [];
		foreach (['ffmpeg', 'ffprobe'] as $name) {
			$paths[$name] = trim((string)shell_exec('command -v ' . $name . ' 2>/dev/null'));
			if ($paths[$name] === '') {
				$this->markTestSkipped('no ' . $name . ' here');
			}
		}
		$finder = $this->createStub(IBinaryFinder::class);
		$finder->method('findBinaryPath')->willReturnCallback(static fn (string $name): string => $paths[$name]);

		return $finder;
	}

	private function binaries(): IBinaryFinder {
		$finder = $this->createStub(IBinaryFinder::class);
		$finder->method('findBinaryPath')->willReturn($this->binary);

		return $finder;
	}

	private function temp(): ITempManager {
		$temp = $this->createStub(ITempManager::class);
		$temp->method('getTemporaryFile')->willReturnCallback(fn (string $suffix = ''): string => $this->tempFile($suffix));
		$temp->method('getTemporaryFolder')->willReturnCallback(function (): string {
			$folder = sys_get_temp_dir() . '/social-ffmpeg-' . bin2hex(random_bytes(4));
			mkdir($folder);
			$this->tempFolders[] = $folder;

			return $folder;
		});

		return $temp;
	}

	private function config(): ConfigService {
		$config = $this->createStub(ConfigService::class);
		$config->method('getAppValue')->willReturn('');
		$config->method('getAppValueInt')->willReturn(0);

		return $config;
	}

	private function tempFile(string $suffix = ''): string {
		$path = tempnam(sys_get_temp_dir(), 'social-ffmpeg-') . $suffix;
		$this->tempFiles[] = $path;

		return $path;
	}
}
