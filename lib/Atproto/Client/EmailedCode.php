<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Atproto\Client;

use OCA\Social\AppInfo\Application;
use OCA\Social\Atproto\Xrpc\XrpcException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IConfig;
use OCP\IUser;
use OCP\Mail\IMailer;
use OCP\Security\ISecureRandom;
use OCP\Security\RateLimiting\ILimiter;
use OCP\Security\RateLimiting\IRateLimitExceededException;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * A code e-mailed to the account's Nextcloud address that a Bluesky app or
 * tool sends back to prove the person asked, as the reference PDS's e-mail
 * tokens: ten base32 characters in two groups, kept hashed in a user setting,
 * bound to the DID it was made for, and good once for fifteen minutes. A new
 * code under the same setting replaces the last.
 */
class EmailedCode {
	/** how long a code is good for, in seconds: the reference PDS's fifteen minutes */
	public const LIFETIME = 900;
	/** the characters of a code, base32 as the reference PDS's */
	private const ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

	public function __construct(
		private IMailer $mailer,
		private IConfig $config,
		private ISecureRandom $random,
		private ILimiter $limiter,
		private ITimeFactory $time,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * @throws XrpcException 429 past `$perHour` calls of `$action` by the person
	 */
	public function limit(IUser $user, string $action, int $perHour): void {
		try {
			$this->limiter->registerUserRequest($action, $perHour, 3600, $user);
		} catch (IRateLimitExceededException) {
			throw new XrpcException(429, 'RateLimitExceeded', 'Too many attempts; try again later');
		}
	}

	/**
	 * Makes a code for `$did`, kept under `$key`, and e-mails it between
	 * `$intro` and `$outro`.
	 *
	 * @throws XrpcException when the account has no address, or the code could not be e-mailed; no code is kept then
	 */
	public function send(IUser $user, string $key, string $did, string $templateId, string $subject, string $intro, string $outro): void {
		$email = trim((string)$user->getEMailAddress());
		if ($email === '') {
			throw XrpcException::invalidRequest('The account has no e-mail address to send the code to: add one in the Nextcloud personal settings');
		}
		$raw = $this->random->generate(10, self::ALPHABET);
		$token = substr($raw, 0, 5) . '-' . substr($raw, 5);
		$this->config->setUserValue($user->getUID(), Application::APP_ID, $key, (string)json_encode([
			'hash' => self::hash($token),
			'did' => $did,
			'expires' => $this->time->getTime() + self::LIFETIME,
		]));
		if (!$this->mail($email, $templateId, $subject, $intro, $token, $outro)) {
			$this->config->deleteUserValue($user->getUID(), Application::APP_ID, $key);

			throw new XrpcException(500, 'InternalServerError', 'The code could not be e-mailed: this server cannot send e-mail now');
		}
	}

	/**
	 * Spends the code kept under `$key`: it must be the one e-mailed for
	 * `$did`, and is gone once tried, good or expired.
	 *
	 * @throws XrpcException 400 `InvalidToken` or `ExpiredToken`
	 */
	public function redeem(IUser $user, string $key, string $did, #[\SensitiveParameter] string $token): void {
		$stored = json_decode($this->config->getUserValue($user->getUID(), Application::APP_ID, $key, ''), true);
		if (!is_array($stored) || ($stored['did'] ?? '') !== $did || !hash_equals((string)($stored['hash'] ?? ''), self::hash($token))) {
			throw new XrpcException(400, 'InvalidToken', 'Token is invalid');
		}
		$this->config->deleteUserValue($user->getUID(), Application::APP_ID, $key);
		if ((int)($stored['expires'] ?? 0) < $this->time->getTime()) {
			throw new XrpcException(400, 'ExpiredToken', 'Token is expired');
		}
	}

	private static function hash(#[\SensitiveParameter] string $token): string {
		return hash('sha256', strtoupper(trim($token)));
	}

	private function mail(string $email, string $templateId, string $subject, string $intro, #[\SensitiveParameter] string $token, string $outro): bool {
		$template = $this->mailer->createEMailTemplate($templateId, ['token' => $token]);
		$template->setSubject($subject);
		$template->addHeader();
		$template->addHeading($subject);
		$template->addBodyText($intro);
		$template->addBodyText($token);
		$template->addBodyText($outro);
		$template->addFooter();
		try {
			$message = $this->mailer->createMessage();
			$message->setTo([$email]);
			$message->useTemplate($template);

			return $this->mailer->send($message) === [];
		} catch (Throwable $e) {
			$this->logger->warning('Bluesky e-mail code not sent', ['exception' => $e, 'template' => $templateId]);

			return false;
		}
	}
}
