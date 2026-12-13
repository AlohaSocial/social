<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Migration;

use Closure;
use OCA\Social\AppInfo\Application;
use OCA\Social\Service\ConfigService;
use OCP\IAppConfig;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * For you has one switch, `interests`. An instance that had only the ranked
 * feed on (`rec_v4_enabled`) keeps For you on; the ranked feed's own switch
 * and the one that served the hashtag feed in its place
 * (`rec_force_legacy_feed`) are removed.
 */
class Version1000Date20261213000001 extends SimpleMigrationStep {
	private const RANKED = 'rec_v4_enabled';
	private const FORCE_HASHTAG_FEED = 'rec_force_legacy_feed';

	public function __construct(
		private IAppConfig $appConfig,
	) {
	}

	/**
	 * @param Closure(): \OCP\DB\ISchemaWrapper $schemaClosure
	 * @param array<string, mixed> $options
	 */
	#[\Override]
	public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
		if ($this->appConfig->getValueString(Application::APP_ID, self::RANKED, '0') === '1') {
			$this->appConfig->setValueString(Application::APP_ID, ConfigService::SOCIAL_INTERESTS, '1');
		}
		$this->appConfig->deleteKey(Application::APP_ID, self::RANKED);
		$this->appConfig->deleteKey(Application::APP_ID, self::FORCE_HASHTAG_FEED);
	}
}
