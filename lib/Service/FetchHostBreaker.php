<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Service;

/**
 * The circuit breaker on the remote servers this instance fetches from: posts
 * and their parents (`StreamQueueService`), attachments
 * (`RemoteMediaPrefetcher`) and hashtag timelines (`FediversePostSource`).
 *
 * The same table and rules as `HostBreaker`, under keys of its own, so a
 * fetch that fails, often of an address another server named, holds back
 * further fetches from that server and never a delivery to it.
 */
class FetchHostBreaker extends HostBreaker {
	protected const PREFIX = 'fetch:';
}
