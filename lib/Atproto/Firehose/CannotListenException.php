<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Atproto\Firehose;

use RuntimeException;

/** The address a daemon should listen on cannot be had, mostly because it is in use. */
class CannotListenException extends RuntimeException {
}
