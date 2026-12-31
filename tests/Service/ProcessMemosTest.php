<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Service;

use FilesystemIterator;
use OCA\Social\AP;
use OCA\Social\Atproto\Identity\Mnemonic;
use OCA\Social\Atproto\Protocol\Tid;
use OCA\Social\Db\CoreRequestBuilder;
use OCA\Social\Migration\SchemaStep;
use OCA\Social\Security\RemoteAddress;
use OCA\Social\Service\ActionService;
use OCA\Social\Service\ProcessMemos;
use OCA\Social\Service\RecommendationTopicCatalog;
use OCA\Social\Tools\SearchTerms;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use ReflectionProperty;

/**
 * A static property outlives the request that filled it wherever one process
 * serves many, so each one in `lib/` is either emptied by
 * `ProcessMemos::reset()` or listed here with the reason it may stay.
 */
class ProcessMemosTest extends TestCase {
	/** Not a memo of anything stored: class, property => why it may stay. */
	private const MAY_STAY = [
		AP::class . '::instance' => 'the container-built singleton',
		SearchTerms::class . '::stopSet' => 'built from a constant',
		RemoteAddress::class . '::resolver' => 'the seam tests replace the DNS lookups through',
		Mnemonic::class . '::words' => 'a word list shipped with the app',
		Tid::class . '::last' => 'has to outlive a request: ids only grow',
		Tid::class . '::clockId' => 'the identity of this process',
		CoreRequestBuilder::class . '::tables' => 'the table list, never written',
		RecommendationTopicCatalog::class . '::topicIndex' => 'built from a constant',
		ActionService::class . '::availableStatusAction' => 'a constant list',
		SchemaStep::class . '::pending' => 'set for the length of an upgrade',
		SchemaStep::class . '::known' => 'set for the length of an upgrade',
		SchemaStep::class . '::make' => 'the seam tests make the steps through',
	];

	public function testEveryStaticPropertyIsEmptiedOrMayStay(): void {
		$properties = self::staticProperties();
		$this->assertNotEmpty($properties);

		$before = [];
		foreach ($properties as $name => $property) {
			if (isset(self::MAY_STAY[$name])) {
				continue;
			}
			$before[$name] = $property->getValue();
			$property->setValue(null, self::filled($property));
		}
		ProcessMemos::reset();

		$kept = [];
		foreach (array_keys($before) as $name) {
			if ($properties[$name]->getValue() !== $properties[$name]->getDefaultValue()) {
				$kept[] = $name;
				$properties[$name]->setValue(null, $before[$name]);
			}
		}

		$this->assertSame([], $kept, 'empty these in ProcessMemos::reset(), or say in MAY_STAY why they may outlive a request');
	}

	public function testTheListNamesOnlyWhatExists(): void {
		$this->assertSame([], array_diff_key(self::MAY_STAY, self::staticProperties()));
	}

	/** A value the property's type takes and its default is not. */
	private static function filled(ReflectionProperty $property): mixed {
		return match (ltrim((string)$property->getType(), '?')) {
			'array' => ['memo' => ['a', 'b']],
			'int' => 7,
			'bool' => $property->getDefaultValue() !== true,
			'string', '' => 'memo',
			default => self::fail($property->class . '::$' . $property->name . ' has a type this test cannot fill'),
		};
	}

	/** @return array<string, ReflectionProperty> by `class::property`, each where it is declared */
	private static function staticProperties(): array {
		$lib = dirname(__DIR__, 2) . '/lib/';
		$properties = [];
		foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($lib, FilesystemIterator::SKIP_DOTS)) as $file) {
			if ($file->getExtension() !== 'php'
				|| preg_match('/^\s*(?:(?:public|protected|private)\s+static|static\s+(?:public|protected|private))\s+(?!function\b)[^(]*\$/m', (string)file_get_contents($file->getPathname())) !== 1) {
				continue;
			}

			/** @var class-string $class */
			$class = 'OCA\\Social\\' . strtr(substr($file->getPathname(), strlen($lib), -4), '/', '\\');
			foreach ((new ReflectionClass($class))->getProperties(ReflectionProperty::IS_STATIC) as $property) {
				if ($property->class === $class) {
					$properties[$class . '::' . $property->name] = $property;
				}
			}
		}

		return $properties;
	}
}
