<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Migration;

use OCA\Social\Db\CoreRequestBuilder;
use OCA\Social\Service\ConfigService;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use OCP\Migration\IRepairStep;

/**
 * Raises `dest_nid_filled` on an instance that was first installed with 0.24.1.
 *
 * Nextcloud recorded `Version1000Date20260917000001` as done there without its
 * `postSchemaChange()`, and `InstallBackfills` came later, so the timelines
 * stay on their slow queries. Every recipient row of such an instance was
 * written with its nid, so one look for a row without is usually all this
 * does; if there is one, the whole backfill runs.
 */
class RaiseRecipientNidFlag implements IRepairStep {
	public function __construct(
		private IDBConnection $connection,
		private ConfigService $configService,
		private Version1000Date20260917000001 $recipientNids,
	) {
	}

	#[\Override]
	public function getName(): string {
		return 'Let the timelines use their fast queries';
	}

	#[\Override]
	public function run(IOutput $output): void {
		if ($this->configService->getAppValueBool(ConfigService::SOCIAL_DEST_NID_FILLED)) {
			return;
		}

		if ($this->hasRowWithoutNid()) {
			$this->recipientNids->fill($output);

			return;
		}

		$this->configService->setAppValue(ConfigService::SOCIAL_DEST_NID_FILLED, '1');
	}

	private function hasRowWithoutNid(): bool {
		$cursor = $this->connection->executeQuery(
			'SELECT `id` FROM `*PREFIX*' . CoreRequestBuilder::TABLE_STREAM_DEST . '` WHERE `nid` = 0 LIMIT 1'
		);
		$found = $cursor->fetchOne();
		$cursor->closeCursor();

		return $found !== false;
	}
}
