<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Service;

use OCA\Social\Service\LibraryTranslations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class LibraryTranslationsTest extends TestCase {
	private string $directory;

	protected function setUp(): void {
		$this->directory = sys_get_temp_dir() . '/social-l10n-' . bin2hex(random_bytes(6)) . '/';
		mkdir($this->directory);
		foreach (['de', 'de_DE', 'pt_BR', 'zh_CN'] as $language) {
			touch($this->directory . 'social-l10n-' . $language . '.js');
		}
	}

	protected function tearDown(): void {
		array_map('unlink', glob($this->directory . '*') ?: []);
		rmdir($this->directory);
	}

	/** @return iterable<string, array{string, ?string}> */
	public static function languages(): iterable {
		yield 'German, informal' => ['de', 'social-l10n-de'];
		yield 'German, formal' => ['de_DE', 'social-l10n-de_DE'];
		yield 'Brazilian Portuguese' => ['pt_BR', 'social-l10n-pt_BR'];
		yield 'Simplified Chinese' => ['zh_CN', 'social-l10n-zh_CN'];
		// the libraries' own strings are English
		yield 'English' => ['en', null];
		yield 'a language the libraries have no strings for' => ['tlh', null];
		// not another country's Portuguese: the libraries would not use it
		yield 'a variant they have no strings for' => ['pt_PT', null];
	}

	#[DataProvider('languages')]
	public function testTheReadersLanguageIsTheOneLoaded(string $language, ?string $script): void {
		$this->assertSame($script, LibraryTranslations::scriptFor($language, $this->directory));
	}
}
