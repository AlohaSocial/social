<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\SetupChecks;

use OCP\SetupCheck\ISetupCheck;

/**
 * Every setup check of the app, for the registration, `occ social:doctor`,
 * `occ social:check:install` and the administration page.
 */
final class Checks {
	/** @var list<class-string<ISetupCheck>> */
	public const ALL = [
		WebFingerReachable::class,
		CloudAddressMatches::class,
		ReachableByStrictPeers::class,
		UploadLimitsAgree::class,
		VideoConverter::class,
		CronRanRecently::class,
		AlohaDirectoryListing::class,
		BlueskyReady::class,
		OutboundQueueNotStuck::class,
		ClientApiAtRoot::class,
		ProxyForwardsTheScheme::class,
		InternationalDomainsResolve::class,
		MemcacheConfigured::class,
		IndexRepairsComplete::class,
		RetentionBoundsTheTables::class,
		PublicReady::class,
		AccountKeysSafe::class,
	];

	/** The ones that ask the network, which `--offline` leaves out. */
	public const NETWORK = [
		WebFingerReachable::class,
		ReachableByStrictPeers::class,
		BlueskyReady::class,
		ClientApiAtRoot::class,
	];

	/** The ones about PHP's settings, which the command line has its own set of. */
	public const WEB = [
		UploadLimitsAgree::class,
		MemcacheConfigured::class,
	];
}
