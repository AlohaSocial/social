<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Service;

use OCA\Social\Db\ImportsRequest;
use OCA\Social\Model\ImportJob;
use OCA\Social\Service\ImportRun;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use OCP\Files\NotFoundException;
use OCP\Files\SimpleFS\ISimpleFile;
use OCP\Files\SimpleFS\ISimpleFolder;

/**
 * What a background import leans on, kept in memory: its rows, its kept
 * files, the job list, and a clock that only moves when it is told to.
 */
trait InMemoryImports {
	private int $clock = 1_800_000_000;
	/** @var array<string, string> the kept files, by name */
	private array $files = [];
	/** @var array<int, ImportJob> the rows as they were last written */
	private array $rows = [];
	/** @var array<int, int> when the job of each import runs, by import */
	private array $scheduled = [];
	/** Whether the process was killed: nothing it does from then on is written. */
	private bool $dead = false;
	/** @var (callable(ImportJob): void)|null called with each row written */
	private $onRow = null;

	private function time(): ITimeFactory {
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getTime')->willReturnCallback(fn (): int => $this->clock);

		return $time;
	}

	private function folder(): ISimpleFolder {
		$folder = $this->createMock(ISimpleFolder::class);
		$folder->method('newFile')->willReturnCallback(function (string $name, $content): ISimpleFile {
			$this->dead or $this->files[$name] = is_resource($content) ? (string)stream_get_contents($content) : (string)$content;

			return $this->file($name);
		});
		$folder->method('getFile')->willReturnCallback(
			fn (string $name): ISimpleFile => isset($this->files[$name]) ? $this->file($name) : throw new NotFoundException($name)
		);

		return $folder;
	}

	private function file(string $name): ISimpleFile {
		$file = $this->createMock(ISimpleFile::class);
		$file->method('getContent')->willReturnCallback(fn (): string => $this->files[$name]);
		$file->method('putContent')->willReturnCallback(function (string $content) use ($name): void {
			$this->dead or $this->files[$name] = $content;
		});
		$file->method('delete')->willReturnCallback(function () use ($name): void {
			if (!$this->dead) {
				unset($this->files[$name]);
			}
		});

		return $file;
	}

	private function importRun(ImportJob $job, int $seconds = 600): ImportRun {
		$folder = $this->folder();

		return new ImportRun($job, static function (): void {
		}, static fn (): ISimpleFolder => $folder, $seconds, $this->time());
	}

	private function importsRequest(): ImportsRequest {
		$request = $this->createMock(ImportsRequest::class);
		$request->method('create')->willReturnCallback(function (ImportJob $job): void {
			$job->setId(count($this->rows) + 1)->setUpdated($this->clock);
			$this->rows[$job->getId()] = clone $job;
		});
		$request->method('update')->willReturnCallback(function (ImportJob $job): void {
			if ($this->dead) {
				return;
			}
			$job->setUpdated($this->clock);
			$this->rows[$job->getId()] = clone $job;
			if ($this->onRow !== null) {
				($this->onRow)($job);
			}
		});
		$request->method('getById')->willReturnCallback(
			fn (int $id): ?ImportJob => isset($this->rows[$id]) ? clone $this->rows[$id] : null
		);
		$request->method('claim')->willReturnCallback(function (int $id): bool {
			if (($this->rows[$id] ?? null)?->getStatus() !== ImportJob::STATUS_QUEUED) {
				return false;
			}
			$this->rows[$id]->setStatus(ImportJob::STATUS_RUNNING)->setUpdated($this->clock);

			return true;
		});
		$request->method('getUntouched')->willReturnCallback(fn (string $status, int $before): array => array_values(array_map(
			static fn (ImportJob $job): ImportJob => clone $job,
			array_filter($this->rows, static fn (ImportJob $job): bool => $job->getStatus() === $status && $job->getUpdated() < $before)
		)));
		$request->method('deleteUnlessRunning')->willReturnCallback(function (int $id): bool {
			if (!isset($this->rows[$id]) || $this->rows[$id]->getStatus() === ImportJob::STATUS_RUNNING) {
				return false;
			}
			unset($this->rows[$id]);

			return true;
		});

		return $request;
	}

	private function jobList(): IJobList {
		$jobs = $this->createMock(IJobList::class);
		$jobs->method('add')->willReturnCallback(function (string $job, array $argument): void {
			$this->scheduled[$argument['import']] = $this->clock;
		});
		$jobs->method('scheduleAfter')->willReturnCallback(function (string $job, int $at, array $argument): void {
			$this->dead or $this->scheduled[$argument['import']] = $at;
		});
		$jobs->method('has')->willReturnCallback(fn (string $job, array $argument): bool => isset($this->scheduled[$argument['import']]));

		return $jobs;
	}
}
