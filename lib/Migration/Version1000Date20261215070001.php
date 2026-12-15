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
 * `social_atproto_blob.unreferenced`: since when no record of its repository
 * names the blob, null while one does, for a scan-based sweep that the blob
 * lifecycle replaced; `Version1000Date20261216010001` drops it again.
 */
class Version1000Date20261215070001 extends SimpleMigrationStep {
	private const TABLE = CoreRequestBuilder::TABLE_ATPROTO_BLOB;

	/**
	 * @param Closure(): ISchemaWrapper $schemaClosure
	 */
	#[\Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		$schema = $schemaClosure();
		if (!$schema->hasTable(self::TABLE)) {
			return null;
		}
		$table = $schema->getTable(self::TABLE);
		if ($table->hasColumn('unreferenced')) {
			return null;
		}
		$table->addColumn('unreferenced', Types::DATETIME, ['notnull' => false]);

		return $schema;
	}
}
