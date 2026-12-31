<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\AlohaDirectory;

use InvalidArgumentException;
use OCA\Social\AlohaDirectory\DirectoryApiException;
use OCA\Social\AlohaDirectory\DirectoryClient;
use OCA\Social\AlohaDirectory\DirectoryConfig;
use OCA\Social\AlohaDirectory\DirectoryKey;
use OCA\Social\AlohaDirectory\DirectoryParticipation;
use OCA\Social\AlohaDirectory\HeartbeatBuilder;
use OCA\Social\AlohaDirectory\ProfileBuilder;
use OCA\Social\Model\Instance;
use OCA\Social\Security\PrivateKeyCipher;
use OCA\Social\Security\PublicHost;
use OCA\Social\Service\ConfigService;
use OCA\Social\Service\ExternalUserService;
use OCA\Social\Service\InstanceService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IAppConfig;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

#[AllowMockObjectsWithoutExpectations]
class DirectoryParticipationTest extends TestCase {
	private AppConfigStore $store;
	private DirectoryConfig $config;
	private DirectoryClient&MockObject $client;
	private ProfileBuilder $profile;
	/** @var list<string> */
	private array $missing = [];
	private int $now = 1794586000;
	private string $contact = 'admin@example.com';
	private bool $signupsOpen = true;
	private string $cloudUrl = 'https://cloud.example.com';
	/** @var list<string> */
	private array $addresses = ['93.184.216.34'];
	private DirectoryParticipation $participation;
	private ConfigService&Stub $configService;
	/** @var \Closure(DirectoryConfig): DirectoryParticipation */
	private \Closure $with;

	protected function setUp(): void {
		$this->store = new AppConfigStore();
		$cipher = $this->createStub(PrivateKeyCipher::class);
		$cipher->method('seal')->willReturnCallback(static fn (string $value): string => 'sealed:' . $value);
		$cipher->method('open')->willReturnCallback(static fn (string $value): string => str_starts_with($value, 'sealed:') ? substr($value, 7) : '');
		$this->config = new DirectoryConfig($this->store->mock($this), $cipher);
		$this->client = $this->createMock(DirectoryClient::class);

		$this->profile = $this->createStub(ProfileBuilder::class);
		$this->profile->method('build')->willReturn(['identity' => ['name' => 'Cloud'], 'etag' => 'W/"1"']);
		$this->profile->method('missing')->willReturnCallback(fn (): array => $this->missing);
		$heartbeat = $this->createStub(HeartbeatBuilder::class);
		$heartbeat->method('build')->willReturn(['domain' => 'cloud.example.com']);
		$configService = $this->configService = $this->createStub(ConfigService::class);
		$configService->method('getCloudHost')->willReturnCallback(fn (): string => (string)parse_url($this->cloudUrl, PHP_URL_HOST));
		$configService->method('getCloudUrl')->willReturnCallback(fn (): string => $this->cloudUrl);
		$externalUsers = $this->createStub(ExternalUserService::class);
		$externalUsers->method('acceptsPublicRegistrations')->willReturnCallback(fn (): bool => $this->signupsOpen);
		$publicHost = $this->getStubBuilder(PublicHost::class)->onlyMethods(['addresses'])->getStub();
		$publicHost->method('addresses')->willReturnCallback(fn (): array => $this->addresses);
		$instanceService = $this->createStub(InstanceService::class);
		$instanceService->method('getLocal')->willReturnCallback(fn (): Instance => (new Instance())->setEmail($this->contact));
		$time = $this->createStub(ITimeFactory::class);
		$time->method('getTime')->willReturnCallback(fn (): int => $this->now);

		$this->with = fn (DirectoryConfig $config): DirectoryParticipation => new DirectoryParticipation(
			$config, $this->client, $this->profile, $heartbeat, $configService, $instanceService, $externalUsers, $publicHost, $time, new NullLogger(),
		);
		$this->participation = ($this->with)($this->config);
	}

	private function enrol(): void {
		$this->client->method('enrol')->willReturn(['challenge' => 'the-challenge']);
		$this->client->method('verify')->willReturn(['status' => 'queued']);
		$this->participation->enrol();
	}

	public function testEnrollingServesTheChallengeAndAsksForVerification(): void {
		$this->client->expects($this->once())->method('enrol')
			->with('cloud.example.com', $this->isInstanceOf(DirectoryKey::class), 'admin@example.com')
			->willReturn(['challenge' => 'the-challenge']);
		$this->client->expects($this->once())->method('verify');

		$state = $this->participation->enrol();

		$this->assertSame(DirectoryParticipation::PHASE_VERIFYING, $state['phase']);
		$this->assertSame('the-challenge', $this->config->challenge());
		$this->assertSame($state['pendingKeyId'], $this->config->key(DirectoryConfig::PENDING_KEY)?->keyId());
		$this->assertTrue($this->config->advertises());
	}

	public function testAServerAnybodyCanSignUpOnIsToBeListedByDefault(): void {
		$this->assertTrue($this->participation->takesPart());

		$this->signupsOpen = false;
		$this->assertFalse($this->participation->takesPart(), 'closed, full or by invitation only');

		$this->signupsOpen = true;
		foreach (['http://cloud.example.com', 'https://cloud.local', 'https://localhost', 'https://social.home.arpa'] as $address) {
			$this->cloudUrl = $address;
			$this->assertFalse($this->participation->takesPart(), $address);
		}
	}

	public function testTheAdministratorsChoiceOutweighsTheDefault(): void {
		$this->config->saveSettings(['advertise' => false]);
		$this->client->expects($this->never())->method('enrol');
		$this->assertFalse($this->participation->takesPart());
		$this->participation->sync();

		$this->config->saveSettings(['advertise' => true]);
		$this->signupsOpen = false;
		$this->assertTrue($this->participation->takesPart());
	}

	public function testTheBackgroundJobEnrolsOnceNothingIsMissing(): void {
		$this->client->expects($this->once())->method('enrol')->willReturn(['challenge' => 'the-challenge']);
		$this->missing = ['operator.name'];
		$this->contact = '';
		$this->participation->sync();
		$this->assertSame([DirectoryParticipation::NEEDS_PROFILE, DirectoryParticipation::NEEDS_CONTACT], $this->participation->obstacles());
		$this->assertSame(DirectoryParticipation::PHASE_NONE, $this->participation->phase());

		$this->missing = [];
		$this->contact = 'admin@example.com';
		$this->participation->sync();
		$this->assertSame(DirectoryParticipation::PHASE_VERIFYING, $this->participation->phase());
		$this->assertNull($this->config->advertiseChoice());
	}

	public function testAFailedEnrolmentIsTriedAgainLessAndLessOften(): void {
		$attempts = 0;
		$this->client->method('enrol')->willReturnCallback(function () use (&$attempts): array {
			$attempts++;
			throw new DirectoryApiException(0, 'unreachable', 'The Aloha Directory could not be reached');
		});

		$this->participation->sync();
		$this->assertSame('The Aloha Directory could not be reached', $this->participation->state()['error']);
		foreach ([1 => 3600, 2 => 7200, 3 => 14400, 4 => 28800, 5 => 57600, 6 => 86400, 7 => 86400] as $made => $wait) {
			$this->now += $wait - 1;
			$this->participation->sync();
			$this->assertSame($made, $attempts, 'too early');
			$this->now += 1;
			$this->participation->sync();
			$this->assertSame($made + 1, $attempts);
		}
	}

	public function testAnExpiredChallengeKeepsTheWaitAndTheReason(): void {
		$this->client->method('enrol')->willReturn(['challenge' => 'the-challenge']);
		$this->client->method('verificationStatus')->willReturn(['status' => 'failed', 'message' => 'The address does not answer.']);
		$this->participation->sync();
		$this->participation->sync();
		$this->assertSame(DirectoryParticipation::PHASE_PENDING, $this->participation->phase());

		$this->now += 3601;
		$this->participation->sync();
		$state = $this->participation->state();
		$this->assertSame(DirectoryParticipation::PHASE_NONE, $state['phase']);
		$this->assertSame('The address does not answer.', $state['error']);
		$this->assertSame(1, $state['enrolAttempts']);
	}

	public function testTheDirectoryIsNotToldAboutAnInternalServerUnlessAsked(): void {
		$this->addresses = ['10.0.0.5'];
		$this->client->expects($this->once())->method('enrol')->willReturn(['challenge' => 'the-challenge']);

		$this->participation->sync();
		$this->assertSame(DirectoryParticipation::PHASE_NONE, $this->participation->phase());
		$this->assertStringContainsString('no public address for cloud.example.com', $this->participation->state()['error']);

		$this->participation->setListed(true);
		$this->assertSame(DirectoryParticipation::PHASE_VERIFYING, $this->participation->phase());
	}

	public function testSwitchingTheListingOnWaitsForWhatIsMissing(): void {
		$this->missing = ['operator.name'];
		$this->client->expects($this->never())->method('enrol');

		$this->participation->setListed(true);

		$this->assertTrue($this->config->advertises());
		$this->assertSame(DirectoryParticipation::PHASE_NONE, $this->participation->phase());
	}

	public function testSwitchingTheListingOffLeavesTheDirectoryForGood(): void {
		$this->enrol();
		$this->client->method('verificationStatus')->willReturn(['status' => 'verified']);
		$this->participation->checkVerification();
		$this->client->expects($this->once())->method('withdraw')->willReturn([]);

		$this->participation->setListed(false);
		$this->participation->sync();

		$this->assertFalse($this->participation->takesPart());
		$this->assertSame(DirectoryParticipation::PHASE_NONE, $this->participation->phase());
	}

	public function testSwitchingTheListingOffWhileTheDirectoryAnswersEndsTheEnrolment(): void {
		$off = function (): void {
			$this->participation->setListed(false);
		};
		foreach (['enrol', 'verify', 'verificationStatus'] as $during) {
			$this->setUp();
			$this->client->method('enrol')->willReturnCallback(static function () use ($during, $off): array {
				$during !== 'enrol' || $off();

				return ['challenge' => 'the-challenge'];
			});
			$this->client->method('verify')->willReturnCallback(static function () use ($during, $off): array {
				$during !== 'verify' || $off();

				return ['status' => 'queued'];
			});
			$this->client->method('verificationStatus')->willReturnCallback(static function () use ($off): array {
				$off();

				return ['status' => 'verified'];
			});
			$this->client->expects($this->never())->method('putProfile');
			$this->client->expects($this->exactly($during === 'enrol' ? 0 : 1))->method('withdraw');

			$this->participation->sync();
			$this->participation->sync();

			$this->assertFalse($this->config->advertiseChoice(), $during);
			$this->assertSame(DirectoryParticipation::PHASE_NONE, $this->participation->phase(), $during);
			$this->assertNull($this->config->key(DirectoryConfig::PENDING_KEY), $during);
			$this->assertNull($this->config->key(), $during);
			$this->assertSame('', $this->config->challenge(), $during);
		}
	}

	public function testSwitchingTheListingOffWithOccRetriesWithdrawalOfAVerifiedEnrolment(): void {
		$this->enrol();
		$key = $this->config->key(DirectoryConfig::PENDING_KEY)?->keyId();
		$this->store->values[DirectoryConfig::ADVERTISE] = '0';
		$this->client->expects($this->once())->method('verificationStatus')->willReturn(['status' => 'verified']);
		$calls = 0;
		$this->client->expects($this->exactly(2))->method('withdraw')
			->with('cloud.example.com', $this->callback(fn (DirectoryKey $candidate): bool => $candidate->keyId() === $key))
			->willReturnCallback(static function () use (&$calls): array {
				return $calls++ > 0 ? [] : throw new DirectoryApiException(0, 'unreachable', 'down');
			});
		$this->client->expects($this->never())->method('putProfile');

		$this->participation->sync();
		$this->assertFalse($this->participation->takesPart());
		$this->assertSame(DirectoryParticipation::PHASE_WITHDRAWING, $this->participation->phase());
		$this->assertSame($key, $this->config->key(DirectoryConfig::PENDING_KEY)?->keyId());
		$this->assertSame('', $this->config->challenge());

		$this->cloudUrl = 'https://renamed.example.com';
		$this->now += 299;
		$this->participation->sync();
		$this->assertSame(1, $calls);
		$this->now++;
		$this->participation->sync();
		$this->assertSame(DirectoryParticipation::PHASE_NONE, $this->participation->phase());
		$this->assertNull($this->config->key());
		$this->assertNull($this->config->key(DirectoryConfig::PENDING_KEY));
	}

	public function testOptingOutBeforeTheFirstPollKeepsTheKeyUntilVerificationFinishes(): void {
		$this->enrol();
		$this->client->expects($this->exactly(2))->method('verificationStatus')
			->willReturnOnConsecutiveCalls(['status' => 'queued'], ['status' => 'failed']);
		$this->client->expects($this->never())->method('withdraw');
		$this->client->expects($this->never())->method('putProfile');

		$this->participation->setListed(false);
		$this->participation->sync();
		$this->assertSame(DirectoryParticipation::PHASE_WITHDRAWING, $this->participation->phase());
		$this->assertNotNull($this->config->key(DirectoryConfig::PENDING_KEY));

		$this->participation->sync();
		$this->assertSame(DirectoryParticipation::PHASE_NONE, $this->participation->phase());
		$this->assertNull($this->config->key(DirectoryConfig::PENDING_KEY));
	}

	public function testOptingOutDuringDnsPreflightDoesNotTransmitContactInformation(): void {
		$this->configService->method('forgetAppValues')->willReturnCallback(function (): void {
			if (isset($this->store->values[DirectoryConfig::STATE])) {
				$this->store->values[DirectoryConfig::ADVERTISE] = '0';
			}
		});
		$this->client->expects($this->never())->method('enrol');

		$this->participation->sync();
		$this->assertFalse($this->config->advertiseChoice());
		$this->assertSame(DirectoryParticipation::PHASE_NONE, $this->participation->phase());
	}

	public function testExplicitEnrollmentMayEnableAListingThatWasOff(): void {
		$this->config->saveSettings(['advertise' => false]);
		$this->enrol();
		$this->assertTrue($this->config->advertises());
		$this->assertSame(DirectoryParticipation::PHASE_VERIFYING, $this->participation->phase());
	}

	/** What the process read before the directory answered is not written back. */
	public function testAFailureAfterTheListingWasSwitchedOffKeepsItOff(): void {
		$stale = null;
		$fresh = false;
		$appConfig = $this->createStub(IAppConfig::class);
		$appConfig->method('getValueString')->willReturnCallback(function (string $app, string $key, string $default = '') use (&$stale): string {
			$stale ??= $this->store->values;

			return $stale[$key] ?? $default;
		});
		$appConfig->method('setValueString')->willReturnCallback(function (string $app, string $key, string $value) use (&$stale): bool {
			$stale ??= $this->store->values;
			$stale[$key] = $this->store->values[$key] = $value;

			return true;
		});
		$this->configService->method('forgetAppValues')->willReturnCallback(static function () use (&$stale): void {
			$stale = null;
		});
		$cipher = $this->createStub(PrivateKeyCipher::class);
		$cipher->method('seal')->willReturnArgument(0);
		$cipher->method('open')->willReturnArgument(0);
		$this->client->method('enrol')->willReturn(['challenge' => 'the-challenge']);
		$this->client->method('verify')->willReturnCallback(function (): array {
			// another process
			$this->store->values = [
				DirectoryConfig::ADVERTISE => '0',
				DirectoryConfig::STATE => '{"phase":"none"}',
			];
			throw new DirectoryApiException(0, 'unreachable', 'down');
		});

		($this->with)(new DirectoryConfig($appConfig, $cipher))->sync();

		$state = json_decode($this->store->values[DirectoryConfig::STATE], true);
		$this->assertSame(DirectoryParticipation::PHASE_NONE, $state['phase']);
		$this->assertSame('down', $state['error']);
	}

	public function testASuccessfulRetryClearsTheReasonOfTheFailure(): void {
		$this->client->method('enrol')->willReturn(['challenge' => 'the-challenge']);
		$calls = 0;
		$this->client->method('verify')->willReturnCallback(static function () use (&$calls): array {
			return $calls++ > 0 ? ['status' => 'queued'] : throw new DirectoryApiException(0, 'unreachable', 'down');
		});
		$this->participation->sync();
		$this->assertSame('down', $this->participation->state()['error']);

		$this->assertSame('', $this->participation->requestVerification()['error']);
	}

	public function testAVerificationWithoutAnOutcomeIsGivenUpWithTheChallenge(): void {
		$answers = [
			'still queued' => static fn (): array => ['status' => 'queued'],
			'refused' => static fn (): array => throw new DirectoryApiException(410, 'challenge_expired', 'The challenge has expired; enrol again.'),
		];
		foreach ($answers as $name => $answer) {
			$this->setUp();
			$this->client->expects($this->exactly(2))->method('enrol')->willReturn(['challenge' => 'the-challenge']);
			$this->client->method('verificationStatus')->willReturnCallback($answer);
			$this->participation->sync();
			$this->now += 3600;
			$this->participation->sync();
			$this->assertSame(DirectoryParticipation::PHASE_VERIFYING, $this->participation->phase(), $name);

			$this->now += 1;
			$this->participation->sync();
			$state = $this->participation->state();
			$this->assertSame(DirectoryParticipation::PHASE_NONE, $state['phase'], $name);
			$this->assertSame(1, $state['enrolAttempts'], $name);
			$this->assertSame($name === 'refused' ? 'The challenge has expired; enrol again.' : '', $state['error'], $name);

			$this->participation->sync();
			$this->assertSame(DirectoryParticipation::PHASE_VERIFYING, $this->participation->phase(), $name);
		}
	}

	public function testAnIncompleteProfileCannotEnrol(): void {
		$this->missing = ['operator.name'];
		$this->client->expects($this->never())->method('enrol');

		$this->expectException(InvalidArgumentException::class);
		$this->participation->enrol();
	}

	public function testAServerWithoutAContactAddressCannotEnrol(): void {
		$this->contact = ' ';
		$this->client->expects($this->never())->method('enrol');

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('contact address');
		$this->participation->enrol();
	}

	public function testAFailedVerificationCanBeRetried(): void {
		$this->enrol();
		$this->client->method('verificationStatus')->willReturn(['status' => 'failed', 'error' => 'challenge_mismatch', 'message' => 'wrong challenge']);

		$state = $this->participation->checkVerification();
		$this->assertSame(DirectoryParticipation::PHASE_PENDING, $state['phase']);
		$this->assertSame('challenge_mismatch', $state['verification']['error']);

		$this->assertSame(DirectoryParticipation::PHASE_VERIFYING, $this->participation->requestVerification()['phase']);
	}

	public function testAnExpiredChallengeMustEnrolAgain(): void {
		$this->enrol();
		$this->client->method('verificationStatus')->willReturn(['status' => 'failed']);
		$this->participation->checkVerification();
		$this->now += 3601;

		try {
			$this->participation->requestVerification();
			$this->fail('an expired challenge cannot be verified');
		} catch (InvalidArgumentException) {
			$this->assertSame(DirectoryParticipation::PHASE_NONE, $this->participation->phase());
			$this->assertSame('', $this->config->challenge());
		}
	}

	public function testOnceVerifiedTheKeyIsInUseAndProfileAndHeartbeatAreSent(): void {
		$this->enrol();
		$pending = $this->config->key(DirectoryConfig::PENDING_KEY)?->keyId();
		$this->client->method('verificationStatus')->willReturn(['status' => 'verified', 'state' => 'applied']);
		$this->client->expects($this->once())->method('putProfile')->willReturn(['accepted' => true, 'pending_review' => false]);
		$this->client->expects($this->once())->method('putHeartbeat')->willReturn(['accepted' => true, 'state' => 'applied', 'profile_requested' => false]);
		$this->client->expects($this->once())->method('status')->willReturn(['state' => 'applied', 'checks' => []]);

		$state = $this->participation->checkVerification();

		$this->assertSame(DirectoryParticipation::PHASE_ENROLLED, $state['phase']);
		$this->assertSame($pending, $this->config->key()?->keyId());
		$this->assertNull($this->config->key(DirectoryConfig::PENDING_KEY));
		$this->assertSame('', $this->config->challenge(), 'the domain proof is not served any longer');
		$this->assertSame('applied', $state['listing']);
	}

	public function testTheHeartbeatIsHourlyAndBacksOffAfterAFailure(): void {
		$this->enrolled();
		$calls = 0;
		$this->client->method('putHeartbeat')->willReturnCallback(function () use (&$calls): array {
			$calls++;
			if ($calls === 2) {
				throw new DirectoryApiException(0, 'unreachable', 'down');
			}

			return ['accepted' => true, 'state' => 'listed'];
		});
		$this->client->method('status')->willReturn(['state' => 'listed']);
		$this->client->method('putProfile')->willReturn(['accepted' => true]);

		$this->participation->sync();
		$this->assertSame(1, $calls);
		$this->now += 600;
		$this->participation->sync();
		$this->assertSame(1, $calls, 'not due yet');

		$this->now += 3600;
		$this->participation->sync();
		$this->assertSame(2, $calls, 'due, and it fails');
		$this->now += 120;
		$this->participation->sync();
		$this->assertSame(2, $calls, 'backing off');
		$this->now += 300;
		$this->participation->sync();
		$this->assertSame(3, $calls, 'tried again after five minutes');
	}

	public function testAProfileRequestedByTheDirectoryIsSentAgain(): void {
		$this->enrolled();
		$this->client->method('putHeartbeat')->willReturn(['accepted' => true, 'state' => 'listed', 'profile_requested' => true]);
		$this->client->expects($this->once())->method('putProfile')->willReturn(['accepted' => true]);

		$this->participation->sendHeartbeat();
	}

	public function testWithdrawingForgetsTheKeyEvenWhenTheDirectoryNoLongerKnowsIt(): void {
		$this->enrolled();
		$this->client->method('withdraw')->willThrowException(new DirectoryApiException(401, 'unknown_key', 'Unknown key id.'));

		$state = $this->participation->withdraw();

		$this->assertSame(DirectoryParticipation::PHASE_NONE, $state['phase']);
		$this->assertNull($this->config->key());
		$this->assertFalse($this->config->advertises());
	}

	public function testWithdrawingForgetsTheKeyWhenTheServerTakesNoPartAnyMore(): void {
		$this->enrolled();
		$this->client->method('withdraw')->willThrowException(new DirectoryApiException(409, 'not_active', 'The server is not enrolled.'));

		$this->assertSame(DirectoryParticipation::PHASE_NONE, $this->participation->withdraw()['phase']);
	}

	public function testARefusedSignatureDoesNotWithdraw(): void {
		$this->enrolled();
		$key = $this->config->key()?->keyId();
		$this->client->method('withdraw')->willThrowException(new DirectoryApiException(401, 'signature_expired', 'The signature is too old or from the future.'));

		try {
			$this->participation->withdraw();
			$this->fail('the directory still lists the server, so the admin must see the refusal');
		} catch (DirectoryApiException $e) {
			$this->assertSame('signature_expired', $e->getErrorCode());
			$this->assertSame(DirectoryParticipation::PHASE_WITHDRAWING, $this->participation->phase());
			$this->assertSame($key, $this->config->key()?->keyId(), 'the key is kept to withdraw later');
			$this->assertFalse($this->config->advertises());
		}
	}

	public function testATemporaryFailureDoesNotWithdraw(): void {
		$this->enrolled();
		$this->client->method('withdraw')->willThrowException(new DirectoryApiException(503, 'http_503', 'busy'));

		try {
			$this->participation->withdraw();
			$this->fail('a busy directory must be reported');
		} catch (DirectoryApiException) {
			$this->assertSame(DirectoryParticipation::PHASE_WITHDRAWING, $this->participation->phase());
		}
	}

	public function testRotatingTheKeyKeepsTheNewOne(): void {
		$this->enrolled();
		$old = $this->config->key()?->keyId();
		$this->client->expects($this->once())->method('rotateKey');

		$state = $this->participation->rotateKey();

		$this->assertNotSame($old, $state['keyId']);
		$this->assertSame($state['keyId'], $this->config->key()?->keyId());
	}

	public function testARotationWhoseAnswerIsLostIsAdoptedWhenTheDirectoryTookIt(): void {
		$this->enrolled();
		$old = $this->config->key()?->keyId();
		$this->client->method('rotateKey')->willThrowException(new DirectoryApiException(0, 'unreachable', 'timed out'));
		$this->client->expects($this->once())->method('status')
			->with('cloud.example.com', $this->callback(fn (DirectoryKey $key): bool => $key->keyId() !== $old))
			->willReturn(['state' => 'listed']);

		$state = $this->participation->rotateKey();

		$this->assertNotSame($old, $state['keyId']);
		$this->assertSame($state['keyId'], $this->config->key()?->keyId());
		$this->assertNull($this->config->key(DirectoryConfig::NEXT_KEY));
	}

	public function testALostRotationTheDirectoryDidNotTakeKeepsTheOldKey(): void {
		$this->enrolled();
		$old = $this->config->key()?->keyId();
		$this->client->method('rotateKey')->willThrowException(new DirectoryApiException(504, 'http_504', 'gateway timeout'));
		$this->client->method('status')->willThrowException(new DirectoryApiException(401, 'unknown_key', 'Unknown key id.'));

		try {
			$this->participation->rotateKey();
			$this->fail('the failed rotation must be reported');
		} catch (DirectoryApiException $e) {
			$this->assertSame(504, $e->getStatus());
		}
		$this->assertSame($old, $this->config->key()?->keyId());
		$this->assertSame($old, $this->participation->state()['keyId']);
	}

	public function testARequestRefusedForAnUnknownKeyAdoptsTheKeyOfALostRotation(): void {
		$this->enrolled();
		$old = $this->config->key()?->keyId();
		$this->client->method('rotateKey')->willThrowException(new DirectoryApiException(0, 'unreachable', 'timed out'));
		$taken = false;
		$this->client->method('status')->willReturnCallback(function () use (&$taken): array {
			if (!$taken) {
				throw new DirectoryApiException(0, 'unreachable', 'still down');
			}

			return ['state' => 'listed'];
		});
		try {
			$this->participation->rotateKey();
		} catch (DirectoryApiException) {
		}
		$next = $this->config->key(DirectoryConfig::NEXT_KEY)?->keyId();
		$this->assertNotNull($next, 'the outcome is not known, so the new key waits');
		$this->assertSame($old, $this->config->key()?->keyId());

		$taken = true;
		$signedWith = [];
		$this->client->method('putHeartbeat')->willReturnCallback(function (string $domain, DirectoryKey $key) use ($old, &$signedWith): array {
			$signedWith[] = $key->keyId();
			if ($key->keyId() === $old) {
				throw new DirectoryApiException(401, 'unknown_key', 'Unknown key id.');
			}

			return ['accepted' => true, 'state' => 'listed'];
		});
		$state = $this->participation->sendHeartbeat();

		$this->assertSame([$old, $next], $signedWith);
		$this->assertSame($next, $this->config->key()?->keyId());
		$this->assertSame($next, $state['keyId']);
		$this->assertSame(0, $state['heartbeat']['failures']);
		$this->assertNull($this->config->key(DirectoryConfig::NEXT_KEY));
	}

	public function testARefusedRotationForgetsTheNewKey(): void {
		$this->enrolled();
		$old = $this->config->key()?->keyId();
		$this->client->method('rotateKey')->willThrowException(new DirectoryApiException(422, 'invalid_proof', 'bad proof'));
		$this->client->expects($this->never())->method('status');

		try {
			$this->participation->rotateKey();
			$this->fail('the refusal must be reported');
		} catch (DirectoryApiException) {
		}
		$this->assertSame($old, $this->config->key()?->keyId());
		$this->assertNull($this->config->key(DirectoryConfig::NEXT_KEY));
	}

	public function testAnswersNeedText(): void {
		$this->enrolled();

		$this->expectException(InvalidArgumentException::class);
		$this->participation->comment('   ');
	}

	private function enrolled(): void {
		$key = DirectoryKey::generate();
		$this->config->setKey($key);
		$this->config->saveSettings(['advertise' => true]);
		$this->config->setJson(DirectoryConfig::STATE, ['phase' => DirectoryParticipation::PHASE_ENROLLED, 'keyId' => $key->keyId()]);
	}
}
