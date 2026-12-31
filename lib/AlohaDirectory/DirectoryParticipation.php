<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\AlohaDirectory;

use InvalidArgumentException;
use OCA\Social\Exceptions\SocialAppConfigException;
use OCA\Social\Security\PublicHost;
use OCA\Social\Service\ConfigService;
use OCA\Social\Service\ExternalUserService;
use OCA\Social\Service\InstanceService;
use OCP\AppFramework\Utility\ITimeFactory;
use Psr\Log\LoggerInterface;

/**
 * This server's place in the Aloha Directory: enrolment, the domain proof,
 * the profile, the hourly heartbeat, the status and the conversation with the
 * curators, and withdrawing.
 *
 * The phases:
 *
 * - `none`: not enrolled.
 * - `pending`: the directory issued a challenge, which the well-known handler
 *   serves; verification has not been asked for, or failed and may be retried
 *   while the challenge is valid (an hour).
 * - `verifying`: the directory checks the challenge in the background; `sync()`
 *   and the administration page ask for the outcome.
 * - `enrolled`: the domain is proven and requests are signed with the key.
 *   The directory decides about the listing; its state is in `status`.
 * - `withdrawing`: no longer advertising; waiting for verification or a
 *   confirmed withdrawal before forgetting the signing key.
 *
 * A server on which anybody can sign up takes part unless the administrator
 * switched it off: `sync()` enrols it as soon as nothing is missing.
 */
class DirectoryParticipation {
	public const PHASE_NONE = 'none';
	public const PHASE_PENDING = 'pending';
	public const PHASE_VERIFYING = 'verifying';
	public const PHASE_ENROLLED = 'enrolled';
	public const PHASE_WITHDRAWING = 'withdrawing';

	private const HEARTBEAT_SECONDS = 3600;
	/** Heartbeats closer together are refused by the directory. */
	private const HEARTBEAT_MIN_SECONDS = 300;
	private const STATUS_SECONDS = 6 * 3600;
	private const CHALLENGE_SECONDS = 3600;
	/** The wait before the background job enrols again; it doubles with every attempt, up to a day. */
	private const ENROL_AGAIN_SECONDS = 3600;
	private const ENROL_AGAIN_MAX_SECONDS = 86400;

	/** What keeps this server from enrolling, as `obstacles()` names it. */
	public const NEEDS_SIGNUPS = 'signups';
	public const NEEDS_PROFILE = 'profile';
	public const NEEDS_CONTACT = 'contact';

	public function __construct(
		private DirectoryConfig $config,
		private DirectoryClient $client,
		private ProfileBuilder $profileBuilder,
		private HeartbeatBuilder $heartbeatBuilder,
		private ConfigService $configService,
		private InstanceService $instanceService,
		private ExternalUserService $externalUserService,
		private PublicHost $publicHost,
		private ITimeFactory $time,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * @return array<string, mixed>
	 */
	public function state(): array {
		$state = $this->config->json(DirectoryConfig::STATE);
		$state['phase'] = is_string($state['phase'] ?? null) ? $state['phase'] : self::PHASE_NONE;

		return $state;
	}

	public function phase(): string {
		return (string)$this->state()['phase'];
	}

	public function domain(): string {
		return $this->configService->getCloudHost();
	}

	/**
	 * The address the directory writes to about this server's listing: the
	 * contact address of "About this server", empty while there is none.
	 */
	public function contactEmail(): string {
		return trim($this->instanceService->getLocal()->getEmail());
	}

	/**
	 * Whether this server is to be listed: what the administrator chose or,
	 * without a choice, whether anybody can sign up for an account on a server
	 * that has a public https address.
	 */
	public function takesPart(): bool {
		return $this->config->advertiseChoice()
			?? ($this->phase() !== self::PHASE_NONE && $this->phase() !== self::PHASE_WITHDRAWING
				|| ($this->externalUserService->acceptsPublicRegistrations() && $this->hasPublicName()));
	}

	/**
	 * What is missing before this server can enrol, as `NEEDS_*`.
	 *
	 * @return list<string>
	 */
	public function obstacles(): array {
		return array_keys(array_filter([
			self::NEEDS_SIGNUPS => !$this->externalUserService->acceptsPublicRegistrations(),
			self::NEEDS_PROFILE => $this->profileBuilder->missing() !== [],
			self::NEEDS_CONTACT => $this->contactEmail() === '',
		]));
	}

	/**
	 * Switches the listing on or off. On, the server enrols now, or as soon as
	 * nothing is missing; off, it leaves the directory.
	 *
	 * @throws DirectoryApiException
	 */
	public function setListed(bool $listed): array {
		if (!$listed) {
			return $this->withdraw();
		}
		$this->config->saveSettings(['advertise' => true]);
		if ($this->phase() !== self::PHASE_NONE || $this->obstacles() !== []) {
			return $this->state();
		}

		return $this->enrol(false);
	}

	/**
	 * Enrols a server that takes part and has nothing missing. A failure is
	 * kept in the state and tried again later, less often each time. Where the
	 * listing is only the default, the directory is not told about a server
	 * that this server's own DNS has no public address for.
	 */
	public function enrolWhenReady(): void {
		$state = $this->state();
		$now = $this->time->getTime();
		if ($state['phase'] !== self::PHASE_NONE || $now < (int)($state['enrolAgainAt'] ?? 0)
			|| !$this->takesPart() || $this->obstacles() !== []) {
			return;
		}

		$attempts = (int)($state['enrolAttempts'] ?? 0) + 1;
		$this->update([
			'enrolAttempts' => $attempts,
			'enrolAgainAt' => $now + min(self::ENROL_AGAIN_MAX_SECONDS, self::ENROL_AGAIN_SECONDS << min($attempts - 1, 5)),
		]);
		if ($this->config->advertiseChoice() === null && !$this->publicHost->isReachable($this->domain())) {
			$this->update(['error' => 'This server\'s DNS gives no public address for ' . $this->domain() . '. Ask now if other servers can reach it.']);

			return;
		}
		try {
			$this->enrol(false);
		} catch (DirectoryApiException|InvalidArgumentException $e) {
			$this->update(['error' => $e->getMessage()]);
			$this->logger->notice('could not enrol in the Aloha Directory', ['exception' => $e]);
		}
	}

	private function hasPublicName(): bool {
		try {
			return str_starts_with($this->configService->getCloudUrl(), 'https://')
				&& !PublicHost::isReservedName($this->domain());
		} catch (SocialAppConfigException) {
			return false;
		}
	}

	/**
	 * Enrols this server and asks the directory to verify the domain.
	 *
	 * @throws InvalidArgumentException when the profile is not complete, there is no contact address, or the server is enrolled
	 * @throws DirectoryApiException
	 */
	public function enrol(bool $explicit = true): array {
		$this->configService->forgetAppValues();
		if (in_array($this->phase(), [self::PHASE_ENROLLED, self::PHASE_VERIFYING, self::PHASE_WITHDRAWING], true)) {
			throw new InvalidArgumentException('This server is enrolled already');
		}
		$missing = $this->profileBuilder->missing();
		if ($missing !== []) {
			throw new InvalidArgumentException('The profile is not complete: ' . implode(', ', $missing));
		}
		// the curators' decisions and the warning when the key is replaced go there
		$contact = $this->contactEmail();
		if ($contact === '') {
			throw new InvalidArgumentException('Set a contact address under "About this server" first: the directory writes to it about this server\'s listing');
		}

		$domain = $this->domain();
		$key = DirectoryKey::generate();
		if ($explicit) {
			$this->config->saveSettings(['advertise' => true]);
		}
		$this->configService->forgetAppValues();
		if (!$this->takesPart()) {
			return $this->state();
		}
		$answer = $this->client->enrol($domain, $key, $contact);
		$challenge = is_string($answer['challenge'] ?? null) ? $answer['challenge'] : '';
		if ($challenge === '') {
			throw new DirectoryApiException(502, 'bad_answer', 'The directory answered the enrolment without a challenge');
		}
		$this->configService->forgetAppValues();
		if ($this->config->advertiseChoice() === false) {
			// switched off while the directory answered; it drops an enrolment nobody verifies
			return $this->state();
		}

		$this->config->setKey($key, DirectoryConfig::PENDING_KEY);
		$this->config->setChallenge($challenge);
		$this->update([
			'phase' => self::PHASE_PENDING,
			'domain' => $domain,
			'pendingKeyId' => $key->keyId(),
			'challengeExpiresAt' => $this->time->getTime() + self::CHALLENGE_SECONDS,
			'verification' => null,
			'verificationRequested' => false,
			'error' => '',
		]);

		return $this->requestVerification();
	}

	/**
	 * Asks the directory to check the challenge again, after a failure.
	 *
	 * @throws InvalidArgumentException
	 * @throws DirectoryApiException
	 */
	public function requestVerification(): array {
		$this->configService->forgetAppValues();
		if ($this->config->advertiseChoice() === false) {
			return $this->beginWithdrawal();
		}
		$key = $this->config->key(DirectoryConfig::PENDING_KEY);
		if ($this->phase() !== self::PHASE_PENDING || $key === null) {
			throw new InvalidArgumentException('There is no enrolment waiting for its domain proof');
		}
		if ($this->challengeExpired()) {
			$this->expire();
			throw new InvalidArgumentException('The challenge has expired; enrol again');
		}

		$this->update(['verificationRequested' => true]);
		$this->configService->forgetAppValues();
		if ($this->config->advertiseChoice() === false) {
			return $this->beginWithdrawal();
		}
		$this->client->verify($this->enrolmentDomain(), $key);
		if ($this->abandoned($key)) {
			return $this->state();
		}

		return $this->update(['phase' => self::PHASE_VERIFYING, 'verification' => ['status' => 'queued', 'checkedAt' => $this->time->getTime()], 'error' => '']);
	}

	/**
	 * Asks for the outcome of the verification. Once verified, the pending key
	 * becomes the key, and the profile and a first heartbeat are sent. Without
	 * an outcome while the challenge is valid, the enrolment is given up, and
	 * the background job enrols again later.
	 */
	public function checkVerification(): array {
		$this->configService->forgetAppValues();
		if ($this->phase() === self::PHASE_WITHDRAWING || $this->config->advertiseChoice() === false) {
			$this->beginWithdrawal();

			return $this->retryWithdrawal();
		}
		$key = $this->config->key(DirectoryConfig::PENDING_KEY);
		if ($this->phase() !== self::PHASE_VERIFYING || $key === null) {
			return $this->state();
		}

		try {
			$answer = $this->client->verificationStatus($this->enrolmentDomain(), $key);
		} catch (DirectoryApiException $e) {
			if ($this->abandoned($key)) {
				return $this->state();
			}
			$state = $this->update(['error' => $e->getMessage()]);

			return $this->challengeExpired() ? $this->expire() : $state;
		}
		if ($this->abandoned($key)) {
			if ($this->phase() === self::PHASE_WITHDRAWING) {
				return $this->finishWithdrawalVerification($answer);
			}

			return $this->state();
		}

		$status = is_string($answer['status'] ?? null) ? $answer['status'] : 'queued';
		$verification = [
			'status' => $status,
			'error' => is_string($answer['error'] ?? null) ? $answer['error'] : '',
			'message' => is_string($answer['message'] ?? null) ? $answer['message'] : '',
			'checkedAt' => $this->time->getTime(),
		];
		if ($status === 'failed') {
			return $this->update(['phase' => self::PHASE_PENDING, 'verification' => $verification, 'error' => '']);
		}
		if ($status !== 'verified') {
			$state = $this->update(['verification' => $verification, 'error' => '']);

			return $this->challengeExpired() ? $this->expire() : $state;
		}

		$this->config->setKey($key);
		$this->config->setKey(null, DirectoryConfig::PENDING_KEY);
		$this->config->setChallenge('');
		$this->update([
			'phase' => self::PHASE_ENROLLED,
			'keyId' => $key->keyId(),
			'pendingKeyId' => null,
			'enrolledAt' => $this->time->getTime(),
			'verification' => $verification,
			'enrolAttempts' => 0,
			'enrolAgainAt' => 0,
			'error' => '',
		]);
		$this->pushProfile();
		$this->sendHeartbeat();
		$this->refreshStatus();

		return $this->state();
	}

	/**
	 * Sends the profile; when it is unchanged since the last accepted one, only
	 * when $force says so.
	 */
	public function pushProfile(bool $force = true): array {
		$key = $this->enrolledKey();
		if ($key === null) {
			return $this->state();
		}
		$profile = $this->profileBuilder->build();
		$sent = is_array($this->state()['profile'] ?? null) ? $this->state()['profile'] : [];
		if (!$force && ($sent['etag'] ?? '') === $profile['etag'] && ($sent['error'] ?? '') === '') {
			return $this->state();
		}

		try {
			$answer = $this->signed($key, fn (DirectoryKey $key): array => $this->client->putProfile($this->domain(), $key, $profile));
		} catch (DirectoryApiException $e) {
			return $this->update(['profile' => [
				'etag' => $sent['etag'] ?? '',
				'sentAt' => $sent['sentAt'] ?? 0,
				'pendingReview' => $sent['pendingReview'] ?? false,
				'error' => $e->getMessage(),
				'details' => $e->getDetails(),
			]]);
		}

		return $this->update(['profile' => [
			'etag' => $profile['etag'],
			'sentAt' => $this->time->getTime(),
			'pendingReview' => (bool)($answer['pending_review'] ?? false),
			'error' => '',
			'details' => [],
		]]);
	}

	/** Sends the heartbeat now, and the profile again when the directory asks for it. */
	public function sendHeartbeat(): array {
		$key = $this->enrolledKey();
		if ($key === null || !$this->takesPart()) {
			return $this->state();
		}

		$etag = (string)($this->profileBuilder->build()['etag'] ?? '');
		$previous = is_array($this->state()['heartbeat'] ?? null) ? $this->state()['heartbeat'] : [];
		try {
			$heartbeat = $this->heartbeatBuilder->build($this->domain(), $etag);
			$answer = $this->signed($key, fn (DirectoryKey $key): array => $this->client->putHeartbeat($this->domain(), $key, $heartbeat));
		} catch (DirectoryApiException $e) {
			$failures = (int)($previous['failures'] ?? 0) + 1;

			return $this->update(['heartbeat' => [
				'at' => (int)($previous['at'] ?? 0),
				'attemptAt' => $this->time->getTime(),
				'failures' => $failures,
				'error' => $e->getMessage(),
			]]);
		}

		$this->update([
			'listing' => is_string($answer['state'] ?? null) ? $answer['state'] : null,
			'heartbeat' => ['at' => $this->time->getTime(), 'attemptAt' => $this->time->getTime(), 'failures' => 0, 'error' => ''],
		]);
		if (($answer['profile_requested'] ?? false) === true) {
			$this->pushProfile();
		}

		return $this->state();
	}

	/** Reads the listing state, the checks, the curators' questions and shared complaints. */
	public function refreshStatus(): array {
		$key = $this->enrolledKey();
		if ($key === null) {
			return $this->state();
		}

		try {
			$status = $this->signed($key, fn (DirectoryKey $key): array => $this->client->status($this->domain(), $key));
		} catch (DirectoryApiException $e) {
			return $this->update(['error' => $e->getMessage()]);
		}

		return $this->update([
			'status' => $status,
			'statusAt' => $this->time->getTime(),
			'listing' => is_string($status['state'] ?? null) ? $status['state'] : null,
			'error' => '',
		]);
	}

	/**
	 * @throws InvalidArgumentException
	 * @throws DirectoryApiException
	 */
	public function comment(string $body): array {
		$text = $this->text($body);
		$this->signed($this->requireKey(), fn (DirectoryKey $key): array => $this->client->comment($this->domain(), $key, $text));

		return $this->refreshStatus();
	}

	/**
	 * @throws InvalidArgumentException
	 * @throws DirectoryApiException
	 */
	public function respondToComplaint(int $complaintId, string $body): array {
		$text = $this->text($body);
		$this->signed($this->requireKey(), fn (DirectoryKey $key): array => $this->client->respondToComplaint($this->domain(), $key, $complaintId, $text));

		return $this->refreshStatus();
	}

	/**
	 * Leaves the directory, or abandons an enrolment that is not verified yet.
	 *
	 * @throws DirectoryApiException
	 */
	public function withdraw(): array {
		$this->config->saveSettings(['advertise' => false]);
		$state = $this->beginWithdrawal();
		if (($state['withdrawalVerified'] ?? false) === true) {
			return $this->retryWithdrawal(true);
		}

		return $state;
	}

	/** Stop serving the proof, but keep the signing key until the directory confirms the outcome. */
	private function beginWithdrawal(): array {
		$this->configService->forgetAppValues();
		$state = $this->state();
		if ($state['phase'] === self::PHASE_WITHDRAWING) {
			return $state;
		}
		$this->config->setChallenge('');
		$verified = $state['phase'] === self::PHASE_ENROLLED || $this->config->key() !== null;
		if ($this->config->key() === null && $this->config->key(DirectoryConfig::PENDING_KEY) === null) {
			$this->reset();

			return $this->state();
		}
		if (!$verified && $state['phase'] === self::PHASE_PENDING && ($state['verificationRequested'] ?? null) === false) {
			$this->reset();

			return $this->state();
		}

		return $this->update([
			'phase' => self::PHASE_WITHDRAWING,
			'domain' => $this->enrolmentDomain(),
			'withdrawalVerified' => $verified,
			'withdrawalAttempts' => 0,
			'withdrawalAgainAt' => 0,
			'error' => '',
		]);
	}

	private function enrolmentDomain(): string {
		return (string)($this->state()['domain'] ?? $this->domain());
	}

	/** @param array<string, mixed> $answer */
	private function finishWithdrawalVerification(array $answer): array {
		$status = $answer['status'] ?? '';
		if ($status === 'failed') {
			$this->reset();

			return $this->state();
		}
		if ($status === 'verified') {
			$this->update(['withdrawalVerified' => true, 'withdrawalAgainAt' => 0]);

			return $this->retryWithdrawal();
		}

		return $this->state();
	}

	/** Retry even when off: a lost answer cannot tell us whether the server is listed. */
	private function retryWithdrawal(bool $force = false): array {
		$state = $this->state();
		if ($state['phase'] !== self::PHASE_WITHDRAWING
			|| (!$force && $this->time->getTime() < (int)($state['withdrawalAgainAt'] ?? 0))) {
			return $state;
		}
		$key = $this->config->key() ?? $this->config->key(DirectoryConfig::PENDING_KEY);
		if ($key === null) {
			return $state;
		}
		$verified = ($state['withdrawalVerified'] ?? false) === true;
		$domain = $this->enrolmentDomain();
		try {
			if (!$verified) {
				return $this->finishWithdrawalVerification($this->client->verificationStatus($domain, $key));
			}
			try {
				$this->client->withdraw($domain, $key);
			} catch (DirectoryApiException $e) {
				$next = $this->config->key(DirectoryConfig::NEXT_KEY);
				if ($e->getErrorCode() !== 'unknown_key' || $next === null) {
					throw $e;
				}
				// A rotation may have succeeded without a response for the caller.
				$this->client->withdraw($domain, $next);
			}
		} catch (DirectoryApiException $e) {
			if (($verified && self::nothingToWithdraw($e))
				|| (!$verified && ($e->getErrorCode() === 'challenge_expired'
					|| ($this->challengeExpired() && self::nothingToWithdraw($e))))) {
				$this->reset();

				return $this->state();
			}
			$attempts = (int)($state['withdrawalAttempts'] ?? 0) + 1;
			$state = $this->update([
				'withdrawalAttempts' => $attempts,
				'withdrawalAgainAt' => $this->time->getTime() + min(self::HEARTBEAT_SECONDS, self::HEARTBEAT_MIN_SECONDS << min($attempts - 1, 4)),
				'error' => $e->getMessage(),
			]);
			if ($force) {
				throw $e;
			}

			return $state;
		}
		$this->reset();

		return $this->state();
	}

	/**
	 * Replaces the directory key, signed with the current one.
	 *
	 * The new key waits in `directory_next_key` until the outcome is known.
	 * When the answer is lost, `/status` signed with the new key tells whether
	 * the directory took it; if it cannot tell yet, a later request refused
	 * with `unknown_key` asks again. A rotation left unfinished is settled the
	 * same way before the next one starts.
	 *
	 * @throws InvalidArgumentException
	 * @throws DirectoryApiException
	 */
	public function rotateKey(): array {
		$current = $this->requireKey();
		$current = $this->adoptNextKey() ?? $current;
		$this->config->setKey(null, DirectoryConfig::NEXT_KEY);
		$next = DirectoryKey::generate();
		$this->config->setKey($next, DirectoryConfig::NEXT_KEY);

		try {
			$this->client->rotateKey($this->domain(), $current, $next);
		} catch (DirectoryApiException $e) {
			// unreachable, a timeout or a server error: the directory may have taken the new key
			if ($e->getStatus() !== 0 && $e->getStatus() < 500) {
				$this->config->setKey(null, DirectoryConfig::NEXT_KEY);
				throw $e;
			}
			try {
				$adopted = $this->adoptNextKey();
			} catch (DirectoryApiException) {
				$adopted = null;
			}
			if ($adopted === null) {
				throw $e;
			}

			return $this->state();
		}
		$this->config->setKey($next);
		$this->config->setKey(null, DirectoryConfig::NEXT_KEY);

		return $this->update(['keyId' => $next->keyId()]);
	}

	/**
	 * What the background job does every few minutes: enrols a server that is
	 * to be listed and has nothing missing, asks how a verification
	 * went, sends the heartbeat when it is due (sooner after a failure, with
	 * backoff), sends the profile when it changed, and reads the status.
	 */
	public function sync(): void {
		$this->configService->forgetAppValues();
		$phase = $this->phase();
		if ($phase !== self::PHASE_NONE && $this->config->advertiseChoice() === false) {
			$phase = $this->beginWithdrawal()['phase'];
		}
		if ($phase === self::PHASE_WITHDRAWING) {
			$this->retryWithdrawal();

			return;
		}
		if ($phase === self::PHASE_NONE) {
			$this->enrolWhenReady();

			return;
		}
		if ($phase === self::PHASE_VERIFYING) {
			$this->checkVerification();

			return;
		}
		if ($phase === self::PHASE_PENDING && $this->challengeExpired()) {
			$this->expire();

			return;
		}
		if ($phase !== self::PHASE_ENROLLED || !$this->takesPart()) {
			return;
		}

		$this->pushProfile(false);
		if ($this->heartbeatDue()) {
			$this->sendHeartbeat();
		}
		if ($this->time->getTime() - (int)($this->state()['statusAt'] ?? 0) >= self::STATUS_SECONDS) {
			$this->refreshStatus();
		}
	}

	/**
	 * Runs a request signed with `$key`. When the directory does not know that
	 * key but accepts the one of an unfinished rotation, that one becomes the
	 * key and the request is repeated with it.
	 *
	 * @param callable(DirectoryKey): array<string, mixed> $request
	 *
	 * @return array<string, mixed>
	 * @throws DirectoryApiException
	 */
	private function signed(DirectoryKey $key, callable $request): array {
		try {
			return $request($key);
		} catch (DirectoryApiException $e) {
			if ($e->getErrorCode() !== 'unknown_key') {
				throw $e;
			}
			try {
				$adopted = $this->adoptNextKey();
			} catch (DirectoryApiException) {
				$adopted = null;
			}
			if ($adopted === null) {
				throw $e;
			}

			return $request($adopted);
		}
	}

	/**
	 * Makes the key of an unfinished rotation the key when the directory
	 * accepts it for `/status`.
	 *
	 * @return ?DirectoryKey the adopted key; null without a rotation, or when the directory does not know its key
	 * @throws DirectoryApiException when the directory cannot tell
	 */
	private function adoptNextKey(): ?DirectoryKey {
		$next = $this->config->key(DirectoryConfig::NEXT_KEY);
		if ($next === null) {
			return null;
		}
		try {
			$this->client->status($this->domain(), $next);
		} catch (DirectoryApiException $e) {
			if ($e->getErrorCode() === 'unknown_key') {
				return null;
			}
			throw $e;
		}
		$this->config->setKey($next);
		$this->config->setKey(null, DirectoryConfig::NEXT_KEY);
		$this->update(['keyId' => $next->keyId()]);

		return $next;
	}

	/**
	 * Whether the directory refused a withdrawal because it does not know this
	 * server or its key, or the server takes no part any more (delisted,
	 * rejected, withdrawn). Any other refusal, such as a signature outside the
	 * directory's clock window, leaves the server listed.
	 */
	private static function nothingToWithdraw(DirectoryApiException $e): bool {
		return $e->getStatus() === 404
			|| ($e->getStatus() === 401 && $e->getErrorCode() === 'unknown_key')
			|| ($e->getStatus() === 409 && $e->getErrorCode() === 'not_active');
	}

	private function heartbeatDue(): bool {
		$heartbeat = is_array($this->state()['heartbeat'] ?? null) ? $this->state()['heartbeat'] : [];
		$now = $this->time->getTime();
		$failures = (int)($heartbeat['failures'] ?? 0);
		if ($failures > 0) {
			// 5, 10, 20, 40 minutes, then hourly again
			$wait = min(self::HEARTBEAT_SECONDS, self::HEARTBEAT_MIN_SECONDS << min($failures - 1, 4));

			return $now - (int)($heartbeat['attemptAt'] ?? 0) >= $wait;
		}

		// a little early rather than late: the job runs every five minutes
		return $now - (int)($heartbeat['at'] ?? 0) >= self::HEARTBEAT_SECONDS - self::HEARTBEAT_MIN_SECONDS;
	}

	private function enrolledKey(): ?DirectoryKey {
		$this->configService->forgetAppValues();

		return $this->phase() === self::PHASE_ENROLLED && $this->config->advertiseChoice() !== false
			? $this->config->key() : null;
	}

	private function requireKey(): DirectoryKey {
		$key = $this->enrolledKey();
		if ($key === null) {
			throw new InvalidArgumentException('This server is not enrolled in the Aloha Directory');
		}

		return $key;
	}

	private function text(string $body): string {
		$body = trim($body);
		if ($body === '' || mb_strlen($body) > 5000) {
			throw new InvalidArgumentException('Write between 1 and 5000 characters');
		}

		return $body;
	}

	private function challengeExpired(): bool {
		return (int)($this->state()['challengeExpiresAt'] ?? 0) < $this->time->getTime();
	}

	/**
	 * Whether the listing was switched off, here or with occ, or the enrolment
	 * with this key ended, while the directory answered.
	 */
	private function abandoned(DirectoryKey $key): bool {
		$this->configService->forgetAppValues();
		if ($this->config->advertiseChoice() === false) {
			$this->beginWithdrawal();

			return true;
		}

		return $this->phase() === self::PHASE_WITHDRAWING
			|| $this->config->key(DirectoryConfig::PENDING_KEY)?->keyId() !== $key->keyId();
	}

	/**
	 * Forgets an enrolment whose challenge ran out, but not how often it was tried or why it failed.
	 *
	 * @return array<string, mixed>
	 */
	private function expire(): array {
		$state = $this->state();
		$this->reset();

		return $this->update([
			'enrolAttempts' => (int)($state['enrolAttempts'] ?? 0),
			'enrolAgainAt' => (int)($state['enrolAgainAt'] ?? 0),
			'error' => (string)(($state['error'] ?? '') ?: ($state['verification']['message'] ?? '')),
		]);
	}

	private function reset(): void {
		$this->config->setKey(null);
		$this->config->setKey(null, DirectoryConfig::PENDING_KEY);
		$this->config->setKey(null, DirectoryConfig::NEXT_KEY);
		$this->config->setChallenge('');
		$this->config->setJson(DirectoryConfig::STATE, ['phase' => self::PHASE_NONE]);
	}

	/**
	 * Changes the state as it is stored now, which another request may have
	 * done while the directory answered this one.
	 *
	 * @param array<string, mixed> $changes
	 *
	 * @return array<string, mixed>
	 */
	private function update(array $changes): array {
		$this->configService->forgetAppValues();
		$state = array_merge($this->state(), $changes);
		$this->config->setJson(DirectoryConfig::STATE, $state);
		if (($changes['error'] ?? '') !== '') {
			$this->logger->info('the Aloha Directory refused a request', ['error' => $changes['error']]);
		}

		return $state;
	}
}
