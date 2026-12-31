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

/**
 * Drops the unused `social_portfolio` table, where it exists.
 */
class Version1000Date20261114000001 extends SchemaStep {
	#[\Override]
	protected function change(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		if (!$schema->hasTable('social_portfolio')) {
			return null;
		}

		$schema->dropTable('social_portfolio');

		return $schema;
	}
}
