<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Db;

use DateTime;
use OCA\Social\Model\ImportJob;
use OCA\Social\Tools\DbTime;
use OCP\DB\QueryBuilder\IQueryBuilder;

/**
 * The imports an account asked for, and where each one got to: by id for the
 * job, one account's recent rows for the page, and whether one of a kind is
 * already under way, so a second press does not queue the file twice.
 */
class ImportsRequest extends CoreRequestBuilder {
	/** How many of an account's imports the page is shown, newest first. */
	public const RECENT = 20;

	public function create(ImportJob $job): void {
		$now = time();
		$job->setCreation($now)->setUpdated($now);

		$qb = $this->getQueryBuilder();
		$qb->insert(self::TABLE_IMPORTS)
			->setValue('user_id', $qb->createNamedParameter($job->getUserId()))
			->setValue('kind', $qb->createNamedParameter($job->getKind()))
			->setValue('status', $qb->createNamedParameter($job->getStatus()))
			->setValue('total', $qb->createNamedParameter($job->getTotal(), IQueryBuilder::PARAM_INT))
			->setValue('done', $qb->createNamedParameter($job->getDone(), IQueryBuilder::PARAM_INT))
			->setValue('skipped', $qb->createNamedParameter($job->getSkipped(), IQueryBuilder::PARAM_INT))
			->setValue('failed', $qb->createNamedParameter($job->getFailed(), IQueryBuilder::PARAM_INT))
			->setValue('report', $qb->createNamedParameter(json_encode($job->getReport())))
			->setValue('options', $qb->createNamedParameter(json_encode($job->getOptions())))
			->setValue('file', $qb->createNamedParameter($job->getFile()))
			->setValue('creation', $qb->createNamedParameter(new DateTime('@' . $now), IQueryBuilder::PARAM_DATE))
			->setValue('updated', $qb->createNamedParameter(new DateTime('@' . $now), IQueryBuilder::PARAM_DATE));
		$qb->executeStatement();

		$job->setId($qb->getLastInsertId());
	}

	/** Writes where a run got to and what it came to; everything but who asked and for what. */
	public function update(ImportJob $job): void {
		$job->setUpdated(time());

		$qb = $this->getQueryBuilder();
		$qb->update(self::TABLE_IMPORTS)
			->set('status', $qb->createNamedParameter($job->getStatus()))
			->set('total', $qb->createNamedParameter($job->getTotal(), IQueryBuilder::PARAM_INT))
			->set('done', $qb->createNamedParameter($job->getDone(), IQueryBuilder::PARAM_INT))
			->set('skipped', $qb->createNamedParameter($job->getSkipped(), IQueryBuilder::PARAM_INT))
			->set('failed', $qb->createNamedParameter($job->getFailed(), IQueryBuilder::PARAM_INT))
			->set('report', $qb->createNamedParameter(json_encode($job->getReport())))
			->set('file', $qb->createNamedParameter($job->getFile()))
			->set('state', $qb->createNamedParameter(json_encode($job->getState(), JSON_INVALID_UTF8_SUBSTITUTE)))
			->set('resume_at', $qb->createNamedParameter(
				$job->getResumeAt() > 0 ? new DateTime('@' . $job->getResumeAt()) : null, IQueryBuilder::PARAM_DATE
			))
			->set('updated', $qb->createNamedParameter(new DateTime('@' . $job->getUpdated()), IQueryBuilder::PARAM_DATE))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($job->getId(), IQueryBuilder::PARAM_INT)));
		$qb->executeStatement();
	}

	/**
	 * Marks a queued import as running, for one caller alone: a job that was
	 * queued twice finds it taken.
	 */
	public function claim(int $id): bool {
		$qb = $this->getQueryBuilder();
		$qb->update(self::TABLE_IMPORTS)
			->set('status', $qb->createNamedParameter(ImportJob::STATUS_RUNNING))
			->set('updated', $qb->createNamedParameter(new DateTime('@' . time()), IQueryBuilder::PARAM_DATE))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('status', $qb->createNamedParameter(ImportJob::STATUS_QUEUED)));

		return $qb->executeStatement() > 0;
	}

	public function getById(int $id): ?ImportJob {
		$qb = $this->getQueryBuilder();
		$this->select($qb)
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)));

		return $this->rows($qb)[0] ?? null;
	}

	/** @return ImportJob[] one account's imports, newest first */
	public function getByUser(string $userId, int $limit = self::RECENT): array {
		$qb = $this->getQueryBuilder();
		$this->select($qb)
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->orderBy('id', 'desc')
			->setMaxResults($limit);

		return $this->rows($qb);
	}

	/** Whether an import of this kind is queued or running for this account. */
	public function hasActive(string $userId, string $kind): bool {
		$qb = $this->getQueryBuilder();
		$qb->select('id')
			->from(self::TABLE_IMPORTS)
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->eq('kind', $qb->createNamedParameter($kind)))
			->andWhere($qb->expr()->in('status', $qb->createNamedParameter(
				[ImportJob::STATUS_QUEUED, ImportJob::STATUS_RUNNING], IQueryBuilder::PARAM_STR_ARRAY
			)))
			->setMaxResults(1);
		$cursor = $qb->executeQuery();
		$found = $cursor->fetch();
		$cursor->closeCursor();

		return $found !== false;
	}

	/**
	 * The imports with this status that nothing has written to since
	 * `$before`, one account's or everybody's.
	 *
	 * @return ImportJob[]
	 */
	public function getUntouched(string $status, int $before, string $userId = ''): array {
		$qb = $this->getQueryBuilder();
		$this->select($qb)
			->where($qb->expr()->eq('status', $qb->createNamedParameter($status)))
			->andWhere($qb->expr()->lt('updated', $qb->createNamedParameter(new DateTime('@' . $before), IQueryBuilder::PARAM_DATE)));
		if ($userId !== '') {
			$qb->andWhere($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)));
		}

		return $this->rows($qb);
	}

	/** Whether an import that follows accounts worked for this account since then. */
	public function followedSince(string $userId, int $since): bool {
		$qb = $this->getQueryBuilder();
		$qb->select('id')
			->from(self::TABLE_IMPORTS)
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->in('kind', $qb->createNamedParameter(
				ImportJob::KINDS_FOLLOWING, IQueryBuilder::PARAM_STR_ARRAY
			)))
			->andWhere($qb->expr()->gte('updated', $qb->createNamedParameter(new DateTime('@' . $since), IQueryBuilder::PARAM_DATE)))
			->setMaxResults(1);
		$cursor = $qb->executeQuery();
		$found = $cursor->fetch();
		$cursor->closeCursor();

		return $found !== false;
	}

	/** @return ImportJob[] one account's imports that still keep an upload or a list */
	public function getKeepingFile(string $userId): array {
		$qb = $this->getQueryBuilder();
		$this->select($qb)
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)));

		// filtered here: Oracle stores the empty name as NULL, which no comparison matches
		return array_values(array_filter(
			$this->rows($qb),
			static fn (ImportJob $job): bool => $job->getFile() !== '' || ($job->getState()['files'] ?? []) !== []
		));
	}

	/** Deletes an import, unless a run has it: that would write to a row that is gone. */
	public function deleteUnlessRunning(int $id): bool {
		$qb = $this->getQueryBuilder();
		$qb->delete(self::TABLE_IMPORTS)
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->neq('status', $qb->createNamedParameter(ImportJob::STATUS_RUNNING)));

		return $qb->executeStatement() > 0;
	}

	/** Everything an account leaves behind here when it is deleted. */
	public function deleteByUser(string $userId): void {
		$qb = $this->getQueryBuilder();
		$qb->delete(self::TABLE_IMPORTS)
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)));
		$qb->executeStatement();
	}

	private function select(IQueryBuilder $qb): IQueryBuilder {
		return $qb->select(
			'id', 'user_id', 'kind', 'status', 'total', 'done', 'skipped', 'failed',
			'report', 'options', 'file', 'creation', 'updated', 'state', 'resume_at'
		)->from(self::TABLE_IMPORTS);
	}

	/**
	 * @return ImportJob[]
	 */
	private function rows(IQueryBuilder $qb): array {
		$jobs = [];
		$cursor = $qb->executeQuery();
		while ($data = $cursor->fetch()) {
			$report = json_decode((string)($data['report'] ?? ''), true);
			$options = json_decode((string)($data['options'] ?? ''), true);
			$state = json_decode((string)($data['state'] ?? ''), true);
			$job = new ImportJob();
			$job->setId((int)$data['id'])
				->setUserId((string)($data['user_id'] ?? ''))
				->setKind((string)($data['kind'] ?? ''))
				->setStatus((string)($data['status'] ?? ImportJob::STATUS_QUEUED))
				->setTotal((int)($data['total'] ?? 0))
				->setDone((int)($data['done'] ?? 0))
				->setSkipped((int)($data['skipped'] ?? 0))
				->setFailed((int)($data['failed'] ?? 0))
				->setReport(is_array($report) ? $report : [])
				->setOptions(is_array($options) ? $options : [])
				->setFile((string)($data['file'] ?? ''))
				->setCreation($this->timestampOf($data['creation'] ?? null))
				->setUpdated($this->timestampOf($data['updated'] ?? null))
				->setState(is_array($state) ? $state : [])
				->setResumeAt($this->timestampOf($data['resume_at'] ?? null));
			$jobs[] = $job;
		}
		$cursor->closeCursor();

		return $jobs;
	}

	private function timestampOf(mixed $value): int {
		return DbTime::toTimestamp($value);
	}
}
