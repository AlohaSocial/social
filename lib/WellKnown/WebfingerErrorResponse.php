<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2027 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\WellKnown;

use OCP\AppFramework\Http;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\Response;
use OCP\Http\WellKnown\IResponse;

/** An invalid request is not a successful JRD document (RFC 7033 §4.2). */
final class WebfingerErrorResponse implements IResponse {
	#[\Override]
	public function toHttpResponse(): Response {
		$response = new JSONResponse([
			'error' => 'invalid_resource',
			'message' => 'WebFinger requires a valid resource parameter, for example ?resource=acct:username@example.org.',
		], Http::STATUS_BAD_REQUEST);
		$response->addHeader('Content-Type', 'application/json; charset=utf-8');
		$response->addHeader('Access-Control-Allow-Origin', '*');
		$response->addHeader('Cache-Control', 'no-store');

		return $response;
	}
}
