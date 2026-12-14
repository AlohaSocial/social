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
 * Drops the `social_a2_*` tables of Nextcloud Social 0.2, where they exist.
 * The `Version0002*` migrations created them: the released 0.2.x versions
 * under the long names, development builds of late 2019 and early 2020 under
 * the short ones and with `social_a2_stream_tags` and `social_a2_stream_dest`.
 * Nothing has read them since 0.3 moved to the `social_3_*` tables.
 */
class Version1000Date20261215090001 extends SimpleMigrationStep {
	public const TABLES = [
		'social_a2_actions',
		'social_a2_actors',
		'social_a2_cache_actors',
		'social_a2_cache_docum',
		'social_a2_cache_documts',
		'social_a2_follows',
		'social_a2_hashtags',
		'social_a2_likes',
		'social_a2_req_queue',
		'social_a2_request_queue',
		'social_a2_stream',
		'social_a2_stream_act',
		'social_a2_stream_action',
		'social_a2_stream_dest',
		'social_a2_stream_queue',
		'social_a2_stream_tags',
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
