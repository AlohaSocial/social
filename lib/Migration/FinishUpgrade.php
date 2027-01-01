<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Migration;

use OCP\Migration\IOutput;
use OCP\Migration\IRepairStep;

/** Ends what `PrepareUpgrade` began: a step that runs later changes its own tables again. */
class FinishUpgrade implements IRepairStep {
	#[\Override]
	public function getName(): string {
		return 'Finish the upgrade of the tables of Aloha Social';
	}

	#[\Override]
	public function run(IOutput $output): void {
		SchemaStep::end();
	}
}
