<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Controller;

use OCA\Social\AppInfo\Application;
use OCA\Social\Exceptions\SettingRefusedException;
use OCA\Social\Service\AdminTools;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\PasswordConfirmationRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\IRequest;

/**
 * The Tools card. Administrators only, with the CSRF token and the password
 * confirmed, as it can delete what others wrote.
 */
class AdminToolsController extends Controller {
	public function __construct(
		IRequest $request,
		private AdminTools $tools,
		private ?string $userId,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	/** `GET /admin/tools`: every tool, and how its last run in the background went. */
	#[FrontpageRoute(verb: 'GET', url: '/admin/tools')]
	public function tools(): DataResponse {
		return new DataResponse(['tools' => $this->tools->all()]);
	}

	/**
	 * `POST /admin/tools/{tool}`: runs one, or queues it.
	 *
	 * @param array<string, mixed> $values what its fields hold
	 * @param string $confirm this server's address, for a tool that deletes everything
	 */
	#[PasswordConfirmationRequired]
	#[FrontpageRoute(verb: 'POST', url: '/admin/tools/{tool}', requirements: ['tool' => '[a-z-]+'])]
	public function run(string $tool, array $values = [], string $confirm = ''): DataResponse {
		// a browser that gives up waiting must not stop a deletion half way
		ignore_user_abort(true);
		try {
			$run = $this->tools->start($tool, $values, $confirm, (string)$this->userId);
		} catch (SettingRefusedException $e) {
			return new DataResponse($e->toArray(), Http::STATUS_UNPROCESSABLE_ENTITY);
		}

		return new DataResponse(['run' => $run], $run['state'] === AdminTools::WAITING ? Http::STATUS_ACCEPTED : Http::STATUS_OK);
	}
}
