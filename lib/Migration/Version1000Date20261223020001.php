<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Migration;

use Closure;
use OCA\Social\Cron\BackfillCardUrls;
use OCP\BackgroundJob\IJobList;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * What the trends are read by.
 *
 * `social_stream_card.url_prim`: the md5 of the card's address, indexed, as
 * MySQL cannot index the TEXT column itself whole. NULL until a row is
 * reached: new cards write their own, and `Cron\BackfillCardUrls`, queued
 * here, fills the rest; until it is done the reads also match a row with no
 * hash by its address.
 *
 * `social_action (creation, object_id_prim)`: the likes and boosts of a time
 * window and the post each is about, which is all the trending posts are
 * counted from.
 */
class Version1000Date20261223020001 extends SimpleMigrationStep {
	public function __construct(
		private IJobList $jobList,
	) {
	}

	/**
	 * @param Closure(): ISchemaWrapper $schemaClosure
	 */
	#[\Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		$schema = $schemaClosure();
		$changed = false;

		if ($schema->hasTable('social_stream_card')) {
			$table = $schema->getTable('social_stream_card');
			if (!$table->hasColumn('url_prim')) {
				$table->addColumn('url_prim', Types::STRING, ['length' => 32, 'notnull' => false]);
				$changed = true;
			}
			if (!$table->hasIndex('social_scard_url')) {
				$table->addIndex(['url_prim'], 'social_scard_url');
				$changed = true;
			}
		}

		if ($schema->hasTable('social_action')) {
			$table = $schema->getTable('social_action');
			if (!$table->hasIndex('social_a_crea')) {
				$table->addIndex(['creation', 'object_id_prim'], 'social_a_crea');
				$changed = true;
			}
		}

		return $changed ? $schema : null;
	}

	#[\Override]
	public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
		$this->fill();
	}

	/**
	 * Queues the backfill, which raises `stream_card_urls_filled` when it is
	 * done; `InstallBackfills` calls this on a fresh install, which runs
	 * migrations schema-only.
	 */
	public function fill(): void {
		BackfillCardUrls::queue($this->jobList);
	}
}
