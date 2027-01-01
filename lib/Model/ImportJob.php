<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Model;

use JsonSerializable;
use OCA\Social\Exceptions\ImportPausedException;

/**
 * One import an account asked for: a file it uploaded, or a server it named,
 * run in the background with its progress, as the Migration section of
 * Settings shows. The file stays in appdata under `file` until it has been
 * read.
 */
class ImportJob implements JsonSerializable {
	public const STATUS_QUEUED = 'queued';
	public const STATUS_RUNNING = 'running';
	public const STATUS_DONE = 'done';
	public const STATUS_FAILED = 'failed';

	public const KIND_FOLLOWS = 'follows';
	public const KIND_BLOCKS = 'blocks';
	public const KIND_MUTES = 'mutes';
	public const KIND_LISTS = 'lists';
	public const KIND_POSTS = 'posts';
	public const KIND_MOVE_IN = 'move_in';
	public const KIND_BOOKMARKS = 'bookmarks';
	public const KIND_DOMAIN_BLOCKS = 'domain_blocks';
	/** following from here whom a Bluesky account follows, read from its public records */
	public const KIND_BLUESKY_FOLLOWS = 'bluesky_follows';
	/** an archive from the export button read back (`MigrationArchiveService::import()`) */
	public const KIND_ARCHIVE = 'archive';

	public const KINDS = [
		self::KIND_FOLLOWS, self::KIND_BLOCKS, self::KIND_MUTES, self::KIND_LISTS,
		self::KIND_POSTS, self::KIND_MOVE_IN, self::KIND_BOOKMARKS, self::KIND_DOMAIN_BLOCKS,
		self::KIND_BLUESKY_FOLLOWS, self::KIND_ARCHIVE,
	];

	/** the kinds that follow accounts */
	public const KINDS_FOLLOWING = [
		self::KIND_FOLLOWS, self::KIND_MOVE_IN, self::KIND_BLUESKY_FOLLOWS, self::KIND_ARCHIVE,
	];

	private int $id = 0;
	private string $userId = '';
	private string $kind = '';
	private string $status = self::STATUS_QUEUED;
	private int $total = 0;
	private int $done = 0;
	private int $skipped = 0;
	private int $failed = 0;
	/** @var array<string, mixed> */
	private array $report = [];
	/** @var array<string, mixed> */
	private array $options = [];
	private string $file = '';
	private int $creation = 0;
	private int $updated = 0;
	/** @var array<string, mixed> where an unfinished run got to, for the run that goes on */
	private array $state = [];
	/** when a waiting run goes on, 0 for one that is not waiting */
	private int $resumeAt = 0;

	public function getId(): int {
		return $this->id;
	}

	public function setId(int $id): self {
		$this->id = $id;

		return $this;
	}

	public function getUserId(): string {
		return $this->userId;
	}

	public function setUserId(string $userId): self {
		$this->userId = $userId;

		return $this;
	}

	public function getKind(): string {
		return $this->kind;
	}

	public function setKind(string $kind): self {
		$this->kind = $kind;

		return $this;
	}

	public function getStatus(): string {
		return $this->status;
	}

	public function setStatus(string $status): self {
		$this->status = $status;

		return $this;
	}

	/** Whether the run is still ahead or under way. */
	public function isActive(): bool {
		return in_array($this->status, [self::STATUS_QUEUED, self::STATUS_RUNNING], true);
	}

	public function getTotal(): int {
		return $this->total;
	}

	public function setTotal(int $total): self {
		$this->total = $total;

		return $this;
	}

	public function getDone(): int {
		return $this->done;
	}

	public function setDone(int $done): self {
		$this->done = $done;

		return $this;
	}

	public function getSkipped(): int {
		return $this->skipped;
	}

	public function setSkipped(int $skipped): self {
		$this->skipped = $skipped;

		return $this;
	}

	public function getFailed(): int {
		return $this->failed;
	}

	public function setFailed(int $failed): self {
		$this->failed = $failed;

		return $this;
	}

	/** @return array<string, mixed> */
	public function getReport(): array {
		return $this->report;
	}

	/** @param array<string, mixed> $report */
	public function setReport(array $report): self {
		$this->report = $report;

		return $this;
	}

	/** @return array<string, mixed> */
	public function getOptions(): array {
		return $this->options;
	}

	/** @param array<string, mixed> $options */
	public function setOptions(array $options): self {
		$this->options = $options;

		return $this;
	}

	public function getFile(): string {
		return $this->file;
	}

	public function setFile(string $file): self {
		$this->file = $file;

		return $this;
	}

	public function getCreation(): int {
		return $this->creation;
	}

	public function setCreation(int $creation): self {
		$this->creation = $creation;

		return $this;
	}

	public function getUpdated(): int {
		return $this->updated;
	}

	public function setUpdated(int $updated): self {
		$this->updated = $updated;

		return $this;
	}

	/** @return array<string, mixed> */
	public function getState(): array {
		return $this->state;
	}

	/** @param array<string, mixed> $state */
	public function setState(array $state): self {
		$this->state = $state;

		return $this;
	}

	public function getResumeAt(): int {
		return $this->resumeAt;
	}

	public function setResumeAt(int $resumeAt): self {
		$this->resumeAt = $resumeAt;

		return $this;
	}

	/**
	 * Why and until when the run waits, or null when it does not: a run that
	 * only gave up its time slice goes on at once and is not waiting.
	 *
	 * @return array{until: string, reason: string}|null
	 */
	private function waiting(): ?array {
		$reason = (string)($this->state['paused'] ?? '');
		if ($this->status !== self::STATUS_QUEUED || $reason === '' || $reason === ImportPausedException::SLICE) {
			return null;
		}

		return ['until' => gmdate('Y-m-d\TH:i:s\Z', $this->resumeAt), 'reason' => $reason];
	}

	/**
	 * How far each half of a move here has got while it is not over. They take
	 * turns, and the posts go ahead while the follows wait, so `done` of `total`
	 * says little about either. Empty for every other kind.
	 *
	 * @return list<array{name: string, phase: string, read: int, read_percent: int, done: int, total: int}>
	 */
	private function parts(): array {
		if ($this->kind !== self::KIND_MOVE_IN || !$this->isActive()) {
			return [];
		}

		$followed = (array)($this->state['followed'] ?? []);
		$handled = (int)($followed['at'] ?? 0);
		$parts = [];
		if (!empty($this->options['follows'])) {
			// whoever did not answer is asked once more, and not done until then
			$parts[] = $this->part('following', $handled - count((array)($followed['again'] ?? [])));
		}
		if (!empty($this->options['posts'])) {
			// the state moves on a batch at a time, the row's count every few posts
			$live = ($this->state['step'] ?? '') === 'writing-posts' ? $this->done - $handled : 0;
			$parts[] = $this->part('posts', max((int)($this->state['written']['at'] ?? 0), $live));
		}

		return $parts;
	}

	/**
	 * @return array{name: string, phase: string, read: int, read_percent: int, done: int, total: int}
	 */
	private function part(string $name, int $done): array {
		$list = (array)($this->state[$name] ?? []);
		$count = (int)($list['count'] ?? 0);
		if (!empty($list['done'])) {
			$done = max(0, min($done, $count));

			return [
				'name' => $name, 'phase' => $done < $count ? 'working' : 'done',
				'read' => $count, 'read_percent' => 100, 'done' => $done, 'total' => $count,
			];
		}

		$reading = ($this->state['step'] ?? '') === 'reading-' . $name;

		return [
			'name' => $name, 'phase' => $reading || $list !== [] ? 'reading' : 'waiting',
			'read' => $reading ? (int)($this->state['step_count'] ?? 0) : $count,
			'read_percent' => $reading ? (int)($this->state['step_percent'] ?? 0) : 0,
			'done' => 0, 'total' => 0,
		];
	}

	/**
	 * @return array<string, mixed>
	 */
	#[\Override]
	public function jsonSerialize(): array {
		return [
			'id' => $this->id,
			'kind' => $this->kind,
			'status' => $this->status,
			'total' => $this->total,
			'done' => $this->done,
			'skipped' => $this->skipped,
			'failed' => $this->failed,
			'report' => (object)$this->report,
			'options' => (object)$this->options,
			'step' => $this->isActive() ? (string)($this->state['step'] ?? '') : '',
			'step_count' => $this->isActive() ? (int)($this->state['step_count'] ?? 0) : 0,
			'parts' => $this->parts(),
			'waiting' => $this->waiting(),
			'created_at' => gmdate('Y-m-d\TH:i:s\Z', $this->creation),
			'updated_at' => gmdate('Y-m-d\TH:i:s\Z', $this->updated),
		];
	}
}
