<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\SetupChecks;

use OCA\Social\Service\CheckService;
use OCP\IL10N;
use OCP\SetupCheck\ISetupCheck;
use OCP\SetupCheck\SetupResult;

/**
 * Whether a Mastodon client can reach this instance at all. Clients build
 * `https://<domain>/api/v1/...` and cannot use the `/index.php/apps/social`
 * prefix. Nextcloud answers there itself where it lets the app
 * (`CheckService::serverRoutesAtRoot()`) and its addresses need no
 * `index.php`; otherwise the web server must map the root paths onto the app.
 * The check says which of the two is missing.
 */
class ClientApiAtRoot implements ISetupCheck {
	public const DOC = Docs::ADMIN_GUIDE . '#mastodon-apps-cannot-connect';
	public const DOC_PRETTY_URLS = Docs::ADMIN_GUIDE . '#without-rules-in-the-web-server';
	public const DOC_AIO = Docs::ADMIN_GUIDE . '#mastodon-apps-on-nextcloud-aio';

	public function __construct(
		private IL10N $l10n,
		private CheckService $checkService,
	) {
	}

	#[\Override]
	public function getCategory(): string {
		return 'network';
	}

	#[\Override]
	public function getName(): string {
		return $this->l10n->t('Aloha Social: client API');
	}

	#[\Override]
	public function run(): SetupResult {
		if ($this->checkService->checkClientApiRoot()) {
			return SetupResult::success(
				$this->l10n->t('Mastodon apps can reach this instance.')
			);
		}

		if ($this->checkService->serverRoutesAtRoot()) {
			return SetupResult::warning($this->whyNotWithoutRules(), self::DOC_PRETTY_URLS);
		}

		if ($this->checkService->isAllInOne()) {
			return SetupResult::warning(
				$this->l10n->t('Mastodon apps cannot connect: /api/v1/instance is not working. On Nextcloud AIO, this only works if you have your own reverse proxy in front of AIO. The documentation explains how. The Aloha Social website and federation still work.'),
				self::DOC_AIO
			);
		}

		return SetupResult::warning(
			$this->l10n->t(
				'Mastodon apps cannot connect: /api/v1/instance is not working. The web server has to map /api, /oauth and /.well-known/host-meta onto the app. %1$s The web interface and federation still work.',
				[$this->whatHappened()]
			),
			self::DOC
		);
	}

	/** What is wrong where Nextcloud lets the app answer at the root, and no rule is missing. */
	private function whyNotWithoutRules(): string {
		$first = $this->checkService->clientApiDiagnosis()[0] ?? null;
		if (in_array($first['reason'] ?? '', ['unreachable', 'certificate'], true)) {
			return $this->whatHappened();
		}

		if ($first !== null && $this->checkService->serverAnswersAtRoot()) {
			return $this->l10n->t(
				'Mastodon apps cannot connect: %1$s/api/v1/instance answered %2$d, but not with the answer of Aloha Social. This Nextcloud needs no rules for it, so something in front of Nextcloud takes /api/ for itself. Check the web server and the proxy. The web interface and federation still work.',
				[(string)$first['base'], (int)$first['status']]
			);
		}

		return $this->l10n->t('Mastodon apps cannot connect: /api/v1/instance is not working. This Nextcloud answers them without rules in the web server, but only when its addresses work without index.php. Turn on pretty URLs. The web interface and federation still work.');
	}

	/**
	 * What the probe saw, in one sentence, since a missing rule and a rule
	 * proxying elsewhere both answer 404 at /api/v1/instance.
	 */
	private function whatHappened(): string {
		$attempts = $this->checkService->clientApiDiagnosis();
		if ($attempts === []) {
			return '';
		}

		// the first attempt, not the last: the bases are tried in order of how
		// much they mean, and the later ones are fallbacks
		$first = $attempts[0];
		$base = (string)$first['base'];

		return match ((string)$first['reason']) {
			'status' => $this->l10n->t(
				'%1$s/api/v1/instance answered %2$d. Check the proxy rules. They may be missing or incorrect.',
				[$base, (int)$first['status']]
			),
			'not-social' => $this->l10n->t(
				'%1$s/api/v1/instance gave an incorrect response, a login page or catch-all index perhaps. Check that the proxy rules point to /index.php/apps/social.',
				[$base]
			),
			'unreachable', 'certificate' => $this->l10n->t(
				'This server could not connect to %1$s. The connection was refused, the name did not resolve, or the certificate was not accepted. Check DNS, the certificate and the firewall.',
				[$base]
			),
			default => '',
		};
	}
}
