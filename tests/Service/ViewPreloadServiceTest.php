<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Service;

use OCA\Social\Service\ViewPreloadService;
use OCP\App\IAppManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ViewPreloadServiceTest extends TestCase {
	private string $manifest;

	protected function setUp(): void {
		$this->manifest = (string)tempnam(sys_get_temp_dir(), 'social-views');
		$views = [];
		foreach (['Timeline', 'TimelineSinglePost', 'Profile', 'Discover', 'VideoShorts', 'Settings'] as $view) {
			$views[$view] = ['social-' . $view . '.js?v=1a2b'];
		}
		file_put_contents($this->manifest, json_encode($views));
	}

	protected function tearDown(): void {
		@unlink($this->manifest);
	}

	private function service(?string $manifest = null): ViewPreloadService {
		$appManager = $this->createStub(IAppManager::class);
		$appManager->method('getAppWebPath')->willReturn('/cloud/custom_apps/social');

		return new ViewPreloadService($appManager, $manifest ?? $this->manifest);
	}

	/** @return iterable<string, array{string, ?string}> */
	public static function paths(): iterable {
		yield 'home' => ['/apps/social/', 'Timeline'];
		yield 'home without the slash' => ['/apps/social', 'Timeline'];
		yield 'a timeline' => ['/apps/social/timeline/notifications', 'Timeline'];
		yield 'a hashtag' => ['/apps/social/timeline/tags/beach', 'Timeline'];
		yield 'a profile' => ['/apps/social/@maya', 'Profile'];
		yield 'a remote profile' => ['/apps/social/@noor@example.org', 'Profile'];
		yield 'a page of a profile' => ['/apps/social/@maya/followers', 'Profile'];
		yield 'a post' => ['/apps/social/@maya/1797591259000123457', 'TimelineSinglePost'];
		yield 'discover' => ['/apps/social/discover', 'Discover'];
		yield 'shorts' => ['/apps/social/shorts', 'VideoShorts'];
		yield 'settings' => ['/apps/social/settings', 'Settings'];
		// opens the profile's saved posts
		yield 'bookmarks, by their old address' => ['/apps/social/timeline/bookmarks', null];
		yield 'a page without a view here' => ['/apps/social/ostatus/follow', null];
		yield 'another app' => ['/apps/socials/', null];
	}

	#[DataProvider('paths')]
	public function testTheFilesAreThoseOfTheViewThePathOpens(string $path, ?string $view): void {
		$expected = $view === null ? [] : ['/cloud/custom_apps/social/js/social-' . $view . '.js?v=1a2b'];

		$this->assertSame($expected, $this->service()->forPath($path));
	}

	public function testAPageIsServedWithoutAUsableManifest(): void {
		$this->assertSame([], $this->service('/nonexistent/social-views.json')->forPath('/apps/social/'));

		file_put_contents($this->manifest, '{');
		$this->assertSame([], $this->service()->forPath('/apps/social/'));
	}
}
