<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Service;

use Closure;
use OCA\Social\Exceptions\ImportPausedException;
use OCA\Social\Model\ImportJob;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Files\NotFoundException;
use OCP\Files\SimpleFS\ISimpleFolder;

/**
 * One slice of a background import: the progress callback the importers are
 * handed, and the place they keep where they got to.
 *
 * What an importer `set()`s is written with the row, so a run that pauses, or
 * whose process is killed, goes on from there. Lists too long for the row are
 * kept as files next to the uploads.
 */
class ImportRun {
	/** How many items between two writes of the row, at most. */
	private const WRITE_EVERY = 10;
	/** How many seconds between two writes of the row, at most. */
	private const WRITE_SECONDS = 2;
	/** Where the state counts how often the run was found dead without having got any further. */
	public const RESTARTS = 'restarts';

	private int $base = 0;
	private int $overall = 0;
	private int $lastCount = 0;
	private int $lastTime;
	private int $until;

	/**
	 * @param Closure(ImportJob): void $write writes the row
	 * @param Closure(): ISimpleFolder $folder where the uploads are kept
	 * @param int $seconds how long this slice may take
	 */
	public function __construct(
		private ImportJob $job,
		private Closure $write,
		private Closure $folder,
		int $seconds,
		private ITimeFactory $time,
	) {
		$this->lastTime = $time->getTime();
		$this->until = $this->lastTime + $seconds;
		$this->lastCount = $job->getDone();
	}

	/** Reports that `$done` of `$total` are handled. */
	public function __invoke(int $done, int $total): void {
		$done += $this->base;
		$this->job->setTotal(max($total, $this->overall))->setDone($done);
		if (abs($done - $this->lastCount) >= self::WRITE_EVERY || $this->now() - $this->lastTime >= self::WRITE_SECONDS) {
			$this->save();
		}
	}

	/** Counts what is reported from now on as one part of a longer run. */
	public function partOf(int $before, int $overall): void {
		$this->base = $before;
		$this->overall = $overall;
	}

	public function get(string $key, mixed $default = null): mixed {
		return $this->job->getState()[$key] ?? $default;
	}

	/** Remembers where the run is. Called only once it got further. */
	public function set(string $key, mixed $value): void {
		$state = $this->job->getState();
		unset($state[self::RESTARTS]);
		$this->job->setState([$key => $value] + $state);
	}

	/**
	 * Says what the run is doing, for the page.
	 *
	 * @param int $count how many it has read so far
	 * @param int $percent how much of the list that is, 0 when the list does not say how long it is
	 */
	public function step(string $step, int $count = 0, int $percent = 0): void {
		$this->job->setState(['step' => $step, 'step_count' => $count, 'step_percent' => $percent] + $this->job->getState());
		if ($this->now() - $this->lastTime >= self::WRITE_SECONDS) {
			$this->save();
		}
	}

	public function save(): void {
		($this->write)($this->job);
		$this->lastCount = $this->job->getDone();
		$this->lastTime = $this->now();
	}

	public function isOver(): bool {
		return $this->now() >= $this->until;
	}

	public function now(): int {
		return $this->time->getTime();
	}

	/**
	 * Ends the slice: the run goes on in `$seconds` seconds.
	 *
	 * @param string $reason one of ImportPausedException's
	 * @throws ImportPausedException
	 */
	public function pause(int $seconds, string $reason): never {
		throw new ImportPausedException($this->now() + $seconds, $reason);
	}

	/**
	 * Ends the slice once its time is up. Called where stopping loses nothing.
	 *
	 * @throws ImportPausedException
	 */
	public function breathe(): void {
		if ($this->isOver()) {
			$this->pause(0, ImportPausedException::SLICE);
		}
	}

	/** Keeps a list beside the uploads until the run is over or drops it. */
	public function keep(string $name, array $list): void {
		$file = $this->fileOf($name);
		$folder = ($this->folder)();
		$contents = (string)json_encode($list, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
		try {
			$folder->getFile($file)->putContent($contents);
		} catch (NotFoundException) {
			$folder->newFile($file, $contents);
		}

		$state = $this->job->getState();
		$state['files'] = array_values(array_unique(array_merge((array)($state['files'] ?? []), [$file])));
		$this->job->setState($state);
	}

	/** @return array<int, mixed>|null a kept list, or null when it is gone */
	public function kept(string $name): ?array {
		try {
			$list = json_decode(($this->folder)()->getFile($this->fileOf($name))->getContent(), true);
		} catch (NotFoundException) {
			return null;
		}

		return is_array($list) ? array_values($list) : null;
	}

	public function drop(string $name): void {
		$file = $this->fileOf($name);
		try {
			($this->folder)()->getFile($file)->delete();
		} catch (NotFoundException) {
		}

		$state = $this->job->getState();
		$state['files'] = array_values(array_diff((array)($state['files'] ?? []), [$file]));
		$this->job->setState($state);
	}

	private function fileOf(string $name): string {
		return 'run-' . $this->job->getId() . '-' . $name . '.json';
	}
}
