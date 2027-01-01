<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Service;

use OCA\Social\Exceptions\SettingRefusedException;
use OCA\Social\Model\Client\DirectorySource;

/**
 * The settings most servers never change: limits, lifetimes, the tuning of
 * For you and the services behind Bluesky. One table says what each may be,
 * so the page, the endpoint and the tests agree. `AdvancedSection.vue` names
 * and groups them.
 */
class AdvancedSettings {
	public const NUMBER = 'number';
	public const SWITCH = 'switch';
	public const CHOICE = 'choice';
	public const TAGS = 'tags';
	/** An origin, such as https://api.bsky.app */
	public const ADDRESS = 'address';
	public const DID = 'did';
	/** One server a line, with the kind of its API; null asks the built-in ones */
	public const DIRECTORIES = 'directories';

	private const YEARS = 3650;
	private const MAX_MB = 10485760;
	private const MAX_COUNT = 100000000;
	private const MAX_TAGS = 4000;
	private const MAX_DIRECTORIES = 50;

	/** What each setting may be. `empty` allows none, which stands for the automatic choice or for none at all. */
	private const SETTINGS = [
		ConfigService::SOCIAL_FOLLOW_LIMIT => ['type' => self::NUMBER, 'min' => 0, 'max' => 100000],
		ConfigService::SOCIAL_IMPORT_FOLLOW_LIMIT => ['type' => self::NUMBER, 'min' => 0, 'max' => 100000],
		ConfigService::SOCIAL_RATE_LIMIT_USER => ['type' => self::NUMBER, 'min' => 0, 'max' => 1000000],
		ConfigService::SOCIAL_RATE_LIMIT_ANON => ['type' => self::NUMBER, 'min' => 0, 'max' => 1000000],
		ConfigService::SOCIAL_RATE_LIMIT_WINDOW => ['type' => self::NUMBER, 'min' => 1, 'max' => 86400],
		ConfigService::SOCIAL_DOMAIN_MEDIA_QUOTA => ['type' => self::NUMBER, 'min' => 0, 'max' => self::MAX_MB],
		ConfigService::SOCIAL_TOKEN_IDLE_DAYS => ['type' => self::NUMBER, 'min' => 1, 'max' => self::YEARS],
		ConfigService::SOCIAL_TOKEN_MAX_DAYS => ['type' => self::NUMBER, 'min' => 0, 'max' => self::YEARS],
		ConfigService::SOCIAL_REFRESHED_TOKEN_HOURS => ['type' => self::NUMBER, 'min' => 0, 'max' => 8760],
		ConfigService::SOCIAL_CACHE_ACTOR_DAYS => ['type' => self::NUMBER, 'min' => 0, 'max' => self::YEARS],
		ConfigService::SOCIAL_NOTIFICATION_RETENTION_DAYS => ['type' => self::NUMBER, 'min' => 0, 'max' => self::YEARS],
		ConfigService::SOCIAL_SEARCH_WINDOW_DAYS => ['type' => self::NUMBER, 'min' => 0, 'max' => self::YEARS],
		'federate_blocks' => ['type' => self::SWITCH],
		ConfigService::SOCIAL_PUBLISH_VIDEO => ['type' => self::CHOICE, 'choices' => [
			ConfigService::VIDEO_OBJECTS_AUTO, ConfigService::VIDEO_OBJECTS_ON, ConfigService::VIDEO_OBJECTS_OFF,
		]],
		ConfigService::SOCIAL_AI_TAGS => ['type' => self::TAGS],
		NetworkFigures::CONFIG_KEY => ['type' => self::SWITCH],
		FediverseDirectoryService::CONFIG_KEY => ['type' => self::DIRECTORIES],
		FediverseDirectoryService::CONFIG_PEERS => ['type' => self::NUMBER, 'min' => 0, 'max' => 50, 'empty' => true],
		FediverseDirectoryService::CONFIG_DISCOVERY => ['type' => self::CHOICE, 'choices' => ['', '1', '0']],
		ConfigService::SOCIAL_INTERESTS_HALF_LIFE => ['type' => self::NUMBER, 'min' => 1, 'max' => 365],
		ConfigService::SOCIAL_INTERESTS_THRESHOLD => ['type' => self::NUMBER, 'min' => 0.5, 'max' => 20, 'decimals' => true],
		ConfigService::SOCIAL_INTERESTS_CAP => ['type' => self::NUMBER, 'min' => 5, 'max' => 100],
		ConfigService::SOCIAL_INTERESTS_WINDOW => ['type' => self::NUMBER, 'min' => 1, 'max' => 30],
		ConfigService::ATPROTO_KEPT_RECORDS => ['type' => self::NUMBER, 'min' => 0, 'max' => self::MAX_COUNT],
		ConfigService::ATPROTO_KEPT_MB => ['type' => self::NUMBER, 'min' => 0, 'max' => self::MAX_MB],
		ConfigService::ATPROTO_OPAQUE_RECORDS => ['type' => self::NUMBER, 'min' => 0, 'max' => self::MAX_COUNT],
		ConfigService::ATPROTO_OPAQUE_MB => ['type' => self::NUMBER, 'min' => 0, 'max' => self::MAX_MB],
		ConfigService::ATPROTO_MOVE_REPO_MB => ['type' => self::NUMBER, 'min' => 0, 'max' => self::MAX_MB],
		ConfigService::ATPROTO_APPVIEW_AUTH => ['type' => self::ADDRESS],
		ConfigService::ATPROTO_APPVIEW_DID => ['type' => self::DID],
		ConfigService::ATPROTO_MODERATION_DID => ['type' => self::DID],
		ConfigService::ATPROTO_MODERATION_ENDPOINT => ['type' => self::ADDRESS, 'empty' => true],
		ConfigService::ATPROTO_VIDEO_SERVICE => ['type' => self::ADDRESS, 'empty' => true],
		ConfigService::ATPROTO_VIDEO_SERVICE_DID => ['type' => self::DID],
	];

	public function __construct(
		private ConfigService $configService,
	) {
	}

	/** @return list<string> */
	public static function keys(): array {
		return array_keys(self::SETTINGS);
	}

	/**
	 * Every setting by its key: what it is, what it is when nobody changed it,
	 * and what it may be.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public function current(): array {
		$settings = [];
		foreach (self::SETTINGS as $key => $rule) {
			$settings[$key] = [
				'value' => $this->typed($key, (string)$this->configService->getAppValue($key)),
				'default' => $this->typed($key, $this->configService->getAppDefault($key)),
			] + $rule;
		}

		return $settings;
	}

	/**
	 * Writes the settings given, all of them or none. null puts one back to
	 * its default.
	 *
	 * @param array<array-key, mixed> $values by key
	 * @return array<string, array<string, mixed>> what current() answers afterwards
	 * @throws SettingRefusedException naming the setting that was refused, with its code
	 */
	public function save(array $values): array {
		$accepted = [];
		foreach ($values as $key => $value) {
			if (!isset(self::SETTINGS[$key])) {
				throw new SettingRefusedException($key . ' is not one of these settings', 'setting-unknown', null, ['field' => (string)$key]);
			}
			$accepted[$key] = $value === null ? null : $this->accepted($key, $value);
		}

		foreach ($accepted as $key => $value) {
			if ($value === null) {
				$this->configService->deleteAppValue($key);
			} else {
				$this->configService->setAppValue($key, $value);
			}
		}

		return $this->current();
	}

	/** A stored value as the page shows it. */
	private function typed(string $key, string $stored): int|float|bool|string|array|null {
		$rule = self::SETTINGS[$key];

		return match ($rule['type']) {
			self::NUMBER => match (true) {
				trim($stored) === '' => null,
				($rule['decimals'] ?? false) => (float)$stored,
				default => (int)$stored,
			},
			self::SWITCH => trim($stored) !== '0',
			self::CHOICE => match ($key) {
				ConfigService::SOCIAL_PUBLISH_VIDEO => ConfigService::videoObjects($stored),
				default => in_array($stored, $rule['choices'], true) ? $stored : '1',
			},
			self::DIRECTORIES => self::directoryLines($stored),
			default => $stored,
		};
	}

	/** A value as it is stored, once it is known to be one the setting takes. */
	private function accepted(string $key, mixed $value): string {
		$rule = self::SETTINGS[$key];

		return match ($rule['type']) {
			self::NUMBER => $this->number($key, $value, $rule['min'], $rule['max'], $rule['decimals'] ?? false),
			self::SWITCH => filter_var($value, FILTER_VALIDATE_BOOL) ? '1' : '0',
			self::CHOICE => $this->choice($key, $value, $rule['choices']),
			self::TAGS => $this->tags($key, $value),
			self::ADDRESS => $this->address($key, $value, $rule['empty'] ?? false),
			self::DID => $this->did($key, $value),
			self::DIRECTORIES => $this->directories($key, $value),
		};
	}

	private function number(string $key, mixed $value, int|float $min, int|float $max, bool $decimals): string {
		$number = filter_var($value, $decimals ? FILTER_VALIDATE_FLOAT : FILTER_VALIDATE_INT);
		if (is_bool($value) || $number === false || $number < $min || $number > $max) {
			throw new SettingRefusedException(
				sprintf('%s must be between %s and %s', $key, $min, $max), 'setting-out-of-range', null,
				['field' => $key, 'min' => $min, 'max' => $max]
			);
		}

		return (string)$number;
	}

	/** @param list<string> $choices */
	private function choice(string $key, mixed $value, array $choices): string {
		if (!is_string($value) || !in_array($value, $choices, true)) {
			throw new SettingRefusedException(
				$key . ' must be one of ' . implode(', ', $choices), 'setting-not-choice', null,
				['field' => $key, 'choices' => implode(', ', $choices)]
			);
		}

		return $value;
	}

	private function tags(string $key, mixed $value): string {
		$words = preg_split('/[\s,]+/', is_string($value) ? $value : '', -1, PREG_SPLIT_NO_EMPTY) ?: [];
		$tags = implode(', ', array_unique(array_filter(array_map(static fn (string $word): string => ltrim($word, '#'), $words))));
		if (mb_strlen($tags) > self::MAX_TAGS) {
			throw new SettingRefusedException(
				$key . ' is too long', 'setting-too-long', null, ['field' => $key, 'max' => self::MAX_TAGS]
			);
		}

		return $tags;
	}

	private function address(string $key, mixed $value, bool $mayBeEmpty): string {
		$address = is_string($value) ? rtrim(trim($value), '/') : ' ';
		if ($address === '' && $mayBeEmpty) {
			return '';
		}
		if (preg_match('#^https?://[^/?\#@\s]+$#', $address) !== 1 || filter_var($address, FILTER_VALIDATE_URL) === false) {
			throw new SettingRefusedException($key . ' must be an address like https://example.org', 'setting-not-address', null, ['field' => $key]);
		}

		return $address;
	}

	private function did(string $key, mixed $value): string {
		$did = is_string($value) ? trim($value) : '';
		if (preg_match('/^did:(plc:[a-z2-7]{24}|web:[a-zA-Z0-9.\-]+(%3A\d+)?)$/', $did) !== 1) {
			throw new SettingRefusedException($key . ' must be a DID', 'setting-not-did', null, ['field' => $key]);
		}

		return $did;
	}

	/** @throws SettingRefusedException naming the line it cannot read */
	private function directories(string $key, mixed $lines): string {
		$directories = [];
		foreach (is_array($lines) ? $lines : [] as $line) {
			$parts = preg_split('/\s+/', is_string($line) ? trim($line) : '', 3, PREG_SPLIT_NO_EMPTY) ?: [];
			if ($parts === []) {
				continue;
			}
			$host = strtolower($parts[0]);
			$kind = strtolower($parts[1] ?? DirectorySource::KIND_MASTODON);
			if (preg_match('/^[a-z0-9-]+(\.[a-z0-9-]+)+$/', $host) !== 1
				|| $kind === DirectorySource::KIND_LOCAL || !in_array($kind, DirectorySource::KINDS, true)) {
				throw new SettingRefusedException(
					'cannot read this line of ' . $key . ': ' . implode(' ', $parts), 'setting-not-directory', null,
					['field' => $key, 'line' => implode(' ', $parts)]
				);
			}
			$directories[] = ['host' => $host, 'kind' => $kind] + (isset($parts[2]) ? ['label' => $parts[2]] : []);
		}
		if (count($directories) > self::MAX_DIRECTORIES) {
			throw new SettingRefusedException(
				$key . ' has too many lines', 'setting-too-many', null, ['field' => $key, 'max' => self::MAX_DIRECTORIES]
			);
		}

		return json_encode($directories, JSON_THROW_ON_ERROR);
	}

	/** @return list<string>|null null while the built-in directories are asked */
	private static function directoryLines(string $stored): ?array {
		$directories = json_decode($stored, true);
		if (!is_array($directories)) {
			return null;
		}

		$lines = [];
		foreach ($directories as $directory) {
			if (is_array($directory) && is_string($directory['host'] ?? null)) {
				$lines[] = trim($directory['host'] . ' ' . ($directory['kind'] ?? DirectorySource::KIND_MASTODON) . ' ' . ($directory['label'] ?? ''));
			}
		}

		return $lines;
	}
}
