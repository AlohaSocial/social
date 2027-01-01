<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2018 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Exceptions;

use Exception;

class UnauthorizedFediverseException extends Exception {
	private string $host = '';

	/** The server this one does not talk to, or '' where that is not known. */
	public function getHost(): string {
		return $this->host;
	}

	public function setHost(string $host): self {
		$this->host = $host;

		return $this;
	}
}
