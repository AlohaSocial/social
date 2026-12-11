<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\AuditLog;

use OCP\Log\Audit\CriticalActionPerformedEvent;

/**
 * Admin audit log operations of this app.
 */
enum Operation: string {
	case AccountSilenced = 'social.account.silenced';
	case AccountSuspended = 'social.account.suspended';
	case AccountForcedSensitive = 'social.account.forced_sensitive';
	case AccountForcedSensitiveLifted = 'social.account.forced_sensitive_lifted';
	case AccountModerated = 'social.account.moderated';
	case AccountLifted = 'social.account.lifted';
	case PostTakenDown = 'social.post.taken_down';
	case InstanceBlocked = 'social.instance.blocked';
	case InstanceUnblocked = 'social.instance.unblocked';
	case InstanceAllowed = 'social.instance.allowed';
	case InstanceDisallowed = 'social.instance.disallowed';

	/**
	 * Builds the audit event; the operation is attached on servers whose event supports it (Nextcloud 36+).
	 * Null parameters are logged as empty strings, as admin_audit drops entries with null parameters.
	 *
	 * @param array<string, string|int|null> $parameters named scalar parameters
	 */
	public function event(string $message, array $parameters = []): CriticalActionPerformedEvent {
		$parameters = array_map(static fn (string|int|null $value): string|int => $value ?? '', $parameters);
		$arguments = [$message, $parameters, false];
		if (method_exists(CriticalActionPerformedEvent::class, 'getOperation')) {
			$arguments[] = $this->value;
		}
		return new CriticalActionPerformedEvent(...$arguments);
	}
}
