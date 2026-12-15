<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Migration;

use Closure;
use OCA\Social\Db\CoreRequestBuilder;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * `rev` on `social_atproto_record` and `social_atproto_block`: the
 * repository revision whose commit wrote the record or block, so that
 * `com.atproto.sync.getRepo` with `since` serves only what was written after
 * that revision. NULL for what was written before, which such a request
 * always gets.
 */
class Version1000Date20261215060001 extends SimpleMigrationStep {
	/**
	 * @param Closure(): ISchemaWrapper $schemaClosure
	 */
	#[\Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		$schema = $schemaClosure();
		$changed = false;
		foreach ([CoreRequestBuilder::TABLE_ATPROTO_RECORD, CoreRequestBuilder::TABLE_ATPROTO_BLOCK] as $name) {
			if (!$schema->hasTable($name)) {
				continue;
			}
			$table = $schema->getTable($name);
			if ($table->hasColumn('rev')) {
				continue;
			}
			$table->addColumn('rev', Types::STRING, ['notnull' => false, 'length' => 16, 'default' => null]);
			$changed = true;
		}

		return $changed ? $schema : null;
	}
}
