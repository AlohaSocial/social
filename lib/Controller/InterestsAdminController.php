<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Controller;

use OCA\Social\AppInfo\Application;
use OCA\Social\Service\InterestService;
use OCA\Social\Service\RecommendationDiscoveryHealthService;
use OCA\Social\Service\RecommendationPreferenceService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\DataResponse;
use OCP\IRequest;

/**
 * The For you card on the admin page. No `#[NoAdminRequired]`, so only
 * administrators reach it.
 */
class InterestsAdminController extends Controller {
	public function __construct(
		IRequest $request,
		private InterestService $interestService,
		private RecommendationPreferenceService $recommendationService,
		private RecommendationDiscoveryHealthService $discoveryHealth,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	/** The two emergency pauses of For you. */
	#[FrontpageRoute(verb: 'GET', url: '/admin/recommendations')]
	public function recommendationSettings(): DataResponse {
		return new DataResponse($this->recommendationService->adminSettings());
	}

	/** Saves whichever of the two emergency pauses the request names. */
	#[FrontpageRoute(verb: 'PUT', url: '/admin/recommendations')]
	public function saveRecommendationSettings(
		?bool $remoteDiscoveryPaused = null,
		?bool $learningPaused = null,
	): DataResponse {
		return new DataResponse($this->recommendationService->saveAdminSettings($remoteDiscoveryPaused, $learningPaused));
	}

	/** Recent ActivityPub and ATProto discovery coverage, visible to admins only. */
	#[FrontpageRoute(verb: 'GET', url: '/admin/recommendations/discovery')]
	public function recommendationDiscoveryHealth(int $hours = RecommendationDiscoveryHealthService::DEFAULT_WINDOW_HOURS): DataResponse {
		return new DataResponse($this->discoveryHealth->summary($hours));
	}

	/**
	 * Saves the card.
	 *
	 * @param bool $enabled whether For you is on
	 * @param bool $learningDefault whether a reader who never chose learns
	 */
	#[FrontpageRoute(verb: 'POST', url: '/admin/interests')]
	public function save(bool $enabled = true, bool $learningDefault = false): DataResponse {
		$this->recommendationService->setEnabled($enabled);

		return new DataResponse($this->interestService->saveLearningDefault($learningDefault));
	}
}
