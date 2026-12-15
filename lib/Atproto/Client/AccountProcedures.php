<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Atproto\Client;

use InvalidArgumentException;
use OCA\Social\AppInfo\Application;
use OCA\Social\Atproto\Identity\PresenceService;
use OCA\Social\Atproto\Publisher\Publisher;
use OCA\Social\Atproto\Xrpc\XrpcException;
use OCA\Social\Service\AccountService;
use OCP\IUser;
use OCP\IUserManager;
use OCP\L10N\IFactory;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * The account methods of `com.atproto.server` a Bluesky app calls from its
 * settings, in this server's terms: the account is a Nextcloud account,
 * whose password and e-mail address Nextcloud manages.
 *
 * `deactivateAccount` and `activateAccount` switch the person's presence on
 * Bluesky off and on, as "Be on Bluesky" does (`PresenceService`).
 * `requestEmailConfirmation` and `confirmEmail` confirm the address for
 * Bluesky with an e-mailed code (`EmailedCode`, `EmailConfirmation`). A
 * change of address, a password reset and a deletion are refused, saying
 * where they are done instead: a Bluesky account here ends with its Aloha
 * Social account, and the reference PDS takes a deletion only with the
 * account password, which no app has here.
 *
 * Switching off and on needs an app password or `account:status?action=manage`,
 * confirming the address an app password or `account:email?action=manage`:
 * no transitional scope grants them.
 */
class AccountProcedures {
	public const DEACTIVATE = 'com.atproto.server.deactivateAccount';
	public const ACTIVATE = 'com.atproto.server.activateAccount';
	public const REQUEST_CONFIRMATION = 'com.atproto.server.requestEmailConfirmation';
	public const CONFIRM = 'com.atproto.server.confirmEmail';
	private const DELETION = ['com.atproto.server.requestAccountDelete', 'com.atproto.server.deleteAccount'];
	private const EMAIL_UPDATE = ['com.atproto.server.requestEmailUpdate', 'com.atproto.server.updateEmail'];
	private const PASSWORD_RESET = ['com.atproto.server.requestPasswordReset', 'com.atproto.server.resetPassword'];
	/** what a signed-in app calls */
	public const SIGNED_IN = [self::DEACTIVATE, self::ACTIVATE, self::REQUEST_CONFIRMATION, self::CONFIRM];
	/** what is refused whoever asks, so without a session */
	public const REFUSED = [...self::DELETION, ...self::EMAIL_UPDATE, ...self::PASSWORD_RESET];
	/** what an app signed in to an account switched off in an app may still call */
	public const WHILE_DEACTIVATED = [self::ACTIVATE];
	/** where the code of `requestEmailConfirmation` is kept, a user setting */
	public const TOKEN_KEY = 'atproto_email_token';

	public function __construct(
		private PresenceService $presence,
		private EmailedCode $codes,
		private EmailConfirmation $confirmations,
		private AccountService $accounts,
		private Publisher $publisher,
		private IUserManager $userManager,
		private IFactory $l10nFactory,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * A method of `SIGNED_IN`, for the session that calls it.
	 *
	 * @throws XrpcException
	 */
	public function signedIn(ClientSession $session, string $method, #[\SensitiveParameter] array $body): array {
		return match ($method) {
			self::DEACTIVATE => $this->switchPresence($session, false),
			self::ACTIVATE => $this->switchPresence($session, true),
			self::REQUEST_CONFIRMATION => $this->requestConfirmation($session),
			self::CONFIRM => $this->confirm($session, $body),
			default => throw XrpcException::notImplemented($method),
		};
	}

	/**
	 * A method of `REFUSED`, refused with where it is done instead.
	 *
	 * @throws XrpcException always
	 */
	public function refuse(string $method): never {
		if (in_array($method, self::EMAIL_UPDATE, true)) {
			throw XrpcException::invalidRequest('The e-mail address is managed by the Nextcloud account: change it in the Nextcloud personal settings');
		}
		if (in_array($method, self::PASSWORD_RESET, true)) {
			throw XrpcException::invalidRequest('The password is managed by the Nextcloud account: reset it on the Nextcloud login page. Bluesky apps sign in with app passwords made in Aloha Social\'s Bluesky settings');
		}

		throw XrpcException::invalidRequest('A Bluesky account on this server is deleted with its Aloha Social account, in Aloha Social\'s settings. To leave Bluesky and keep the account, switch "Be on Bluesky" off in its Bluesky settings');
	}

	/**
	 * @throws XrpcException
	 */
	private function switchPresence(ClientSession $session, bool $on): array {
		self::assertAllowed($session->appPassword || $session->permissions()->mayManageAccount('status'), 'switch the account off or on');
		$actor = $this->accounts->getActorFromUserId($session->userId);
		try {
			if ($on) {
				$this->presence->switchOn($actor);
			} else {
				$this->presence->switchOff($actor, true);
			}
		} catch (InvalidArgumentException $e) {
			throw XrpcException::invalidRequest($e->getMessage());
		}
		if ($on) {
			try {
				$this->publisher->publishProfile($actor);
			} catch (Throwable $e) {
				$this->logger->info('Profile not published again on switching back on', ['exception' => $e]);
			}
		}

		return [];
	}

	/**
	 * `requestEmailConfirmation`: a code for `confirmEmail`, e-mailed.
	 *
	 * @throws XrpcException
	 */
	private function requestConfirmation(ClientSession $session): array {
		self::assertAllowed($session->appPassword || $session->permissions()->mayManageAccount('email'), 'confirm the e-mail address');
		$user = $this->user($session);
		$this->codes->limit($user, 'social-atproto-email-request', 3);
		$l10n = $this->l10nFactory->get(Application::APP_ID, $this->l10nFactory->getUserLanguage($user));
		$this->codes->send($user, self::TOKEN_KEY, $session->identity->did, 'social.AtprotoEmailConfirmation',
			$l10n->t('Your code to confirm your e-mail address for Bluesky'),
			$l10n->t('A Bluesky app you signed in to asks to confirm your e-mail address for your Bluesky account %s. Enter this code in the app. It is good for 15 minutes.', [$session->identity->handle]),
			$l10n->t('If you did not ask for this, ignore this e-mail and nothing changes.'));

		return [];
	}

	/**
	 * `confirmEmail`: the address the code was sent to, confirmed for Bluesky.
	 *
	 * @throws XrpcException
	 */
	private function confirm(ClientSession $session, #[\SensitiveParameter] array $body): array {
		self::assertAllowed($session->appPassword || $session->permissions()->mayManageAccount('email'), 'confirm the e-mail address');
		$user = $this->user($session);
		$this->codes->limit($user, 'social-atproto-email-confirm', 10);
		$email = trim((string)$user->getEMailAddress());
		if (!is_string($body['email'] ?? null) || $email === '' || strcasecmp(trim($body['email']), $email) !== 0) {
			throw new XrpcException(400, 'InvalidEmail', 'This is not the account\'s e-mail address');
		}
		if (!is_string($body['token'] ?? null) || trim($body['token']) === '') {
			throw XrpcException::invalidRequest('An e-mailed code is required: ask for one with ' . self::REQUEST_CONFIRMATION);
		}
		$this->codes->redeem($user, self::TOKEN_KEY, $session->identity->did, $body['token']);
		$this->confirmations->confirm($user->getUID(), $email);

		return [];
	}

	/**
	 * @throws XrpcException
	 */
	private function user(ClientSession $session): IUser {
		return $this->userManager->get($session->userId) ?? throw XrpcException::authenticationRequired();
	}

	/**
	 * @throws XrpcException
	 */
	private static function assertAllowed(bool $allowed, string $what): void {
		if (!$allowed) {
			throw new XrpcException(403, 'InsufficientScope', 'This app was not allowed to ' . $what);
		}
	}
}
