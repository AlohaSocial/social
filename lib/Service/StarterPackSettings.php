<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Service;

use OCA\Social\Exceptions\SettingRefusedException;

/**
 * Which starter packs this server offers: whether it offers any, the packs an
 * administrator wrote, and where others are read from. Reads and writes the
 * two app values `StarterPackService` and `CollectionPackService` go by.
 */
class StarterPackSettings {
	private const MAX_PACKS = 50;
	private const MAX_NAME = 100;
	private const MAX_DESCRIPTION = 500;

	public function __construct(
		private ConfigService $configService,
		private CollectionPackService $collectionPacks,
	) {
	}

	/**
	 * `sources` is null while the shipped ones are read.
	 *
	 * @return array{offered: bool, packs: list<array<string, mixed>>, shipped: list<array<string, mixed>>, sources: list<string>|null, defaultSources: list<string>}
	 */
	public function current(): array {
		$stored = json_decode((string)$this->configService->getAppValue(StarterPackService::CONFIG_KEY), true);
		$packs = [];
		foreach (is_array($stored) ? $stored : [] as $pack) {
			if (is_array($pack)) {
				$packs[] = [
					'slug' => (string)($pack['slug'] ?? ''),
					'name' => (string)($pack['name'] ?? $pack['slug'] ?? ''),
					'description' => (string)($pack['description'] ?? ''),
					'language' => (string)($pack['language'] ?? ''),
					'handles' => array_values(array_filter((array)($pack['handles'] ?? []), is_string(...))),
				];
			}
		}
		$sources = json_decode((string)$this->configService->getAppValue(CollectionPackService::CONFIG_KEY), true);

		return [
			'offered' => $stored !== [],
			'packs' => $packs,
			'shipped' => StarterPackService::shipped(),
			'sources' => is_array($sources) ? $this->collectionPacks->sources() : null,
			'defaultSources' => CollectionPackService::DEFAULT_SOURCES,
		];
	}

	/**
	 * Writes all of it, or none.
	 *
	 * @param bool $offered whether anybody is suggested at all; without, no pack is kept
	 * @param array<array-key, mixed> $packs the packs of this server's own
	 * @param array<array-key, mixed>|null $sources accounts and collections to read packs from; null for the shipped ones
	 * @return array<string, mixed> what current() answers afterwards
	 * @throws SettingRefusedException naming what was refused, with its code
	 */
	public function save(bool $offered, array $packs, ?array $sources): array {
		$packs = $offered ? $this->packs($packs) : [];
		$sources = $sources === null ? null : $this->sources($sources);

		if ($offered && $packs === []) {
			$this->configService->deleteAppValue(StarterPackService::CONFIG_KEY);
		} else {
			$this->configService->setAppValue(StarterPackService::CONFIG_KEY, json_encode($packs, JSON_THROW_ON_ERROR));
		}
		if ($sources === null) {
			$this->configService->deleteAppValue(CollectionPackService::CONFIG_KEY);
		} else {
			$this->configService->setAppValue(CollectionPackService::CONFIG_KEY, json_encode($sources, JSON_THROW_ON_ERROR));
		}

		return $this->current();
	}

	/**
	 * @param array<array-key, mixed> $packs
	 * @return list<array<string, mixed>>
	 */
	private function packs(array $packs): array {
		if (count($packs) > self::MAX_PACKS) {
			throw new SettingRefusedException('too many starter packs', 'setting-too-many', null, ['field' => 'packs', 'max' => self::MAX_PACKS]);
		}

		$accepted = [];
		foreach ($packs as $pack) {
			$pack = is_array($pack) ? $pack : [];
			$name = trim((string)($pack['name'] ?? ''));
			if ($name === '' || mb_strlen($name) > self::MAX_NAME) {
				throw new SettingRefusedException('a starter pack needs a name', 'starter-pack-name', null, ['field' => 'packs', 'max' => self::MAX_NAME]);
			}
			$description = trim((string)($pack['description'] ?? ''));
			if (mb_strlen($description) > self::MAX_DESCRIPTION) {
				throw new SettingRefusedException('the description of a starter pack is too long', 'setting-too-long', null, ['field' => 'description', 'max' => self::MAX_DESCRIPTION]);
			}
			$slug = (string)($pack['slug'] ?? '');
			if (preg_match('/^[a-z0-9-]{1,64}$/', $slug) !== 1) {
				$slug = CollectionPackService::slug($name, $name . count($accepted));
			}
			$accepted[$slug] = [
				'slug' => $slug,
				'name' => $name,
				'description' => $description,
				'language' => preg_match('/^[a-z]{2,3}$/', (string)($pack['language'] ?? '')) === 1 ? $pack['language'] : '',
				'handles' => $this->handles($name, (array)($pack['handles'] ?? [])),
			];
		}

		return array_values($accepted);
	}

	/**
	 * @param array<array-key, mixed> $handles
	 * @return list<string>
	 */
	private function handles(string $pack, array $handles): array {
		$accepted = [];
		foreach ($handles as $handle) {
			$written = is_string($handle) ? trim($handle) : '';
			if ($written === '') {
				continue;
			}
			$handle = StarterPackService::handle($written);
			if ($handle === '') {
				throw new SettingRefusedException($written . ' is not an account address', 'starter-pack-handle', null, ['field' => 'packs', 'handle' => $written]);
			}
			$accepted[] = $handle;
		}
		$accepted = array_values(array_unique($accepted));
		if ($accepted === [] || count($accepted) > StarterPackService::MAX_HANDLES) {
			throw new SettingRefusedException(
				'a starter pack has 1 to ' . StarterPackService::MAX_HANDLES . ' accounts', 'starter-pack-size', null,
				['field' => 'packs', 'pack' => $pack, 'max' => StarterPackService::MAX_HANDLES]
			);
		}

		return $accepted;
	}

	/**
	 * @param array<array-key, mixed> $sources
	 * @return list<string>
	 */
	private function sources(array $sources): array {
		$accepted = [];
		foreach ($sources as $source) {
			$written = is_string($source) ? trim($source) : '';
			if ($written === '') {
				continue;
			}
			$source = CollectionPackService::source($written);
			if ($source === '') {
				throw new SettingRefusedException($written . ' is neither an account nor a collection', 'starter-pack-source', null, ['field' => 'sources', 'source' => $written]);
			}
			$accepted[] = $source;
		}
		$accepted = array_values(array_unique($accepted));
		if (count($accepted) > CollectionPackService::MAX_SOURCES) {
			throw new SettingRefusedException('too many sources', 'setting-too-many', null, ['field' => 'sources', 'max' => CollectionPackService::MAX_SOURCES]);
		}

		return $accepted;
	}
}
