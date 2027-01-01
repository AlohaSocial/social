<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Controller;

use OCA\Social\AppInfo\Application;
use OCA\Social\Exceptions\SettingRefusedException;
use OCA\Social\Service\AdvancedSettings;
use OCA\Social\Service\StarterPackSettings;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\DataResponse;
use OCP\IRequest;

/**
 * The Advanced settings and Starter packs cards. Administrators only, with
 * the CSRF token, like the Server card.
 */
class AdvancedSettingsController extends Controller {
	public function __construct(
		IRequest $request,
		private AdvancedSettings $settings,
		private StarterPackSettings $starterPacks,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	/** `GET /admin/advanced`: every advanced setting, with its default and its range. */
	#[FrontpageRoute(verb: 'GET', url: '/admin/advanced')]
	public function current(): DataResponse {
		return new DataResponse(['settings' => $this->settings->current()]);
	}

	/**
	 * `POST /admin/advanced`: changes the settings sent, all of them or none.
	 *
	 * @param array<string, mixed> $settings by key; null puts one back to its default
	 */
	#[FrontpageRoute(verb: 'POST', url: '/admin/advanced', postfix: 'save')]
	public function save(array $settings = []): DataResponse {
		try {
			return new DataResponse(['settings' => $this->settings->save($settings)]);
		} catch (SettingRefusedException $e) {
			return new DataResponse($e->toArray(), Http::STATUS_UNPROCESSABLE_ENTITY);
		}
	}

	/** `GET /admin/starter-packs`: which starter packs this server offers, and where it reads them from. */
	#[FrontpageRoute(verb: 'GET', url: '/admin/starter-packs')]
	public function starterPacks(): DataResponse {
		return new DataResponse($this->starterPacks->current());
	}

	/**
	 * `POST /admin/starter-packs`: changes all of that, or none of it.
	 *
	 * @param bool $offered whether anybody is suggested at all
	 * @param list<array{slug?: string, name: string, description?: string, language?: string, handles: list<string>}> $packs the packs of this server's own
	 * @param list<string>|null $sources accounts and collections to read packs from; null for the shipped ones
	 */
	#[FrontpageRoute(verb: 'POST', url: '/admin/starter-packs', postfix: 'save')]
	public function saveStarterPacks(bool $offered = true, array $packs = [], ?array $sources = null): DataResponse {
		try {
			return new DataResponse($this->starterPacks->save($offered, $packs, $sources));
		} catch (SettingRefusedException $e) {
			return new DataResponse($e->toArray(), Http::STATUS_UNPROCESSABLE_ENTITY);
		}
	}
}
