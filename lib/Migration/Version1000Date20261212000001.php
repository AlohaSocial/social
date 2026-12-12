<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Drops the `social_3_*` tables of Nextcloud Social 0.3 to 0.5, where they
 * exist. Their migrations (`Version0003Date20200611000001` and
 * `Version0003Date20200823023911`) created these fourteen; from 0.6 on nothing
 * reads them, and their data is not carried over.
 */
class Version1000Date20261212000001 extends SimpleMigrationStep {
	public const TABLES = [
		'social_3_action',
		'social_3_actor',
		'social_3_cache_actor',
		'social_3_cache_doc',
		'social_3_client',
		'social_3_follow',
		'social_3_hashtag',
		'social_3_instance',
		'social_3_req_queue',
		'social_3_stream',
		'social_3_stream_act',
		'social_3_stream_dest',
		'social_3_stream_queue',
		'social_3_stream_tag',
	];

	#[\Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		$dropped = false;
		foreach (self::TABLES as $table) {
			if ($schema->hasTable($table)) {
				$schema->dropTable($table);
				$dropped = true;
			}
		}

		return $dropped ? $schema : null;
	}
}
