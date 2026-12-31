<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Where an import got to (`state`) and when it goes on (`resume_at`), so a
 * run that has to wait, or whose process was killed, continues instead of
 * starting over.
 */
class Version1000Date20261231000001 extends SimpleMigrationStep {
	/**
	 * @param Closure(): ISchemaWrapper $schemaClosure
	 */
	#[\Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		$schema = $schemaClosure();
		if (!$schema->hasTable('social_import')) {
			return null;
		}

		$table = $schema->getTable('social_import');
		if ($table->hasColumn('state')) {
			return null;
		}
		$table->addColumn('state', Types::TEXT, ['notnull' => false]);
		$table->addColumn('resume_at', Types::DATETIME, ['notnull' => false]);

		return $schema;
	}
}
