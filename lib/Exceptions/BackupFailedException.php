<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Exceptions;

use Exception;

/**
 * A backup that could not be written, with a message already in the person's
 * language, as `GET /api/v1/social/backup` shows it in `last_error`.
 */
class BackupFailedException extends Exception {
}
