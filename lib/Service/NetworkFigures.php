<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Service;

use OCA\Social\Cron\RefreshNetworkFigures;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;

/**
 * What the network surveys answered last, for `NetworkStatsService` and
 * `NetworkGrowthService`. A page reads the figures held here, however old, and
 * never waits for a survey: figures past their time are asked for again by
 * `Cron\RefreshNetworkFigures`, queued by the read that found them so.
 *
 * Nothing is queued or asked while `network_stats` is `0`.
 */
class NetworkFigures {
	/** The app value that turns the whole thing off. */
	public const CONFIG_KEY = 'network_stats';

	/** The `DurableCache` namespace: the job writes what a web request reads. */
	private const CACHE_NAMESPACE = 'social.network';

	/** How long figures nobody could renew are still shown. */
	private const KEPT = 30 * 86400;

	private bool $queued = false;

	public function __construct(
		private DurableCache $durableCache,
		private ConfigService $configService,
		private IJobList $jobList,
		private ITimeFactory $time,
	) {
	}

	public function isEnabled(): bool {
		return trim((string)$this->configService->getAppValue(self::CONFIG_KEY)) !== '0';
	}

	/**
	 * The figures last answered under a name, or null when there are none;
	 * queues the job when they are due.
	 */
	public function last(string $name): ?array {
		if (!$this->isEnabled()) {
			return null;
		}

		$held = $this->held($name);
		if ($held['due'] <= $this->time->getTime()) {
			$this->queueRefresh();
		}

		return $held['figures'];
	}

	/**
	 * Asks for the figures under a name if they are due. No answer leaves the
	 * last figures in place and is not asked for again before `$retryAfter`.
	 *
	 * @param int $freshFor seconds an answer counts as current
	 * @param callable(): ?array $ask the figures, or null when there was no answer
	 */
	public function refresh(string $name, int $freshFor, int $retryAfter, callable $ask): void {
		if (!$this->isEnabled()) {
			return;
		}

		$held = $this->held($name);
		if ($held['due'] > $this->time->getTime()) {
			return;
		}

		$figures = $ask();
		$this->durableCache->setBuffer(self::CACHE_NAMESPACE, $name, [
			'figures' => $figures ?? $held['figures'],
			'due' => $this->time->getTime() + ($figures === null ? $retryAfter : $freshFor),
		], self::KEPT);
	}

	/** @return array{figures: ?array, due: int} */
	private function held(string $name): array {
		$held = $this->durableCache->getBuffer(self::CACHE_NAMESPACE, $name);
		$figures = is_array($held) ? ($held['figures'] ?? null) : null;

		return [
			'figures' => is_array($figures) ? $figures : null,
			'due' => is_array($held) ? (int)($held['due'] ?? 0) : 0,
		];
	}

	private function queueRefresh(): void {
		if ($this->queued) {
			return;
		}

		$this->queued = true;
		if (!$this->jobList->has(RefreshNetworkFigures::class, null)) {
			$this->jobList->add(RefreshNetworkFigures::class);
		}
	}
}
