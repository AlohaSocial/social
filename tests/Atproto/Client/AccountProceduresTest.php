<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Atproto\Client;

use OCA\Social\Atproto\Client\AccountProcedures;
use OCA\Social\Atproto\Client\ClientSession;
use OCA\Social\Atproto\Client\EmailConfirmation;
use OCA\Social\Atproto\Client\EmailedCode;
use OCA\Social\Atproto\Identity\PresenceService;
use OCA\Social\Atproto\Model\Identity;
use OCA\Social\Atproto\Publisher\Publisher;
use OCA\Social\Atproto\Xrpc\XrpcException;
use OCA\Social\Model\ActivityPub\Actor\Person;
use OCA\Social\Service\AccountService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IConfig;
use OCP\IL10N;
use OCP\IUser;
use OCP\IUserManager;
use OCP\L10N\IFactory;
use OCP\Mail\IEMailTemplate;
use OCP\Mail\IMailer;
use OCP\Mail\IMessage;
use OCP\Security\ISecureRandom;
use OCP\Security\RateLimiting\ILimiter;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * The account methods of `com.atproto.server` the Bluesky app offers in its
 * settings (deactivate, confirm the e-mail address, delete), answered in
 * this server's terms. Input shapes are the Bluesky lexicons'
 * (`lexicons/com/atproto/server/confirmEmail.json`: `email`, `token`;
 * `deactivateAccount.json`: `deleteAfter`).
 */
#[AllowMockObjectsWithoutExpectations]
class AccountProceduresTest extends TestCase {
	private const DID = 'did:plc:ewvi7nxzyoun6zhxrhs64oiz';

	/** @var PresenceService&MockObject */
	private PresenceService $presence;
	/** @var Publisher&MockObject */
	private Publisher $publisher;
	private AccountProcedures $account;
	private Identity $identity;
	private Person $alice;
	private string $email = 'alice@example.org';
	private bool $mailWorks = true;
	/** @var list<string> */
	private array $mailed = [];
	/** @var array<string, string> */
	private array $values = [];
	private int $now = 1760000000;

	protected function setUp(): void {
		$this->identity = new Identity(1, 'https://social.test/@alice', self::DID, 'alice.social.test', '', '', '', Identity::STATE_ACTIVE, '', 0);
		$this->alice = (new Person())->setId('https://social.test/@alice')->setUserId('alice');
		$this->presence = $this->createMock(PresenceService::class);
		$accounts = $this->createMock(AccountService::class);
		$accounts->method('getActorFromUserId')->willReturn($this->alice);
		$this->publisher = $this->createMock(Publisher::class);
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('alice');
		$user->method('getEMailAddress')->willReturnCallback(fn (): string => $this->email);
		$users = $this->createMock(IUserManager::class);
		$users->method('get')->willReturnCallback(static fn (string $uid): ?IUser => $uid === 'alice' ? $user : null);
		$template = $this->createMock(IEMailTemplate::class);
		$template->method('addBodyText')->willReturnCallback(function (string $text): void {
			$this->mailed[] = $text;
		});
		$mailer = $this->createMock(IMailer::class);
		$mailer->method('createEMailTemplate')->willReturn($template);
		$mailer->method('createMessage')->willReturn($this->createMock(IMessage::class));
		$mailer->method('send')->willReturnCallback(fn (): array => $this->mailWorks ? [] : ['alice@example.org']);
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(static fn (string $text, array $parameters = []): string => vsprintf($text, $parameters));
		$factory = $this->createMock(IFactory::class);
		$factory->method('get')->willReturn($l10n);
		$config = $this->createMock(IConfig::class);
		$config->method('setUserValue')->willReturnCallback(function (string $uid, string $app, string $key, string $value): void {
			$this->values[$key] = $value;
		});
		$config->method('getUserValue')->willReturnCallback(fn (string $uid, string $app, string $key, string $default = ''): string => $this->values[$key] ?? $default);
		$config->method('deleteUserValue')->willReturnCallback(function (string $uid, string $app, string $key): void {
			unset($this->values[$key]);
		});
		$random = $this->createMock(ISecureRandom::class);
		$random->method('generate')->willReturn('ABCDE23456');
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getTime')->willReturnCallback(fn (): int => $this->now);
		$codes = new EmailedCode($mailer, $config, $random, $this->createMock(ILimiter::class), $time, new NullLogger());
		$this->account = new AccountProcedures(
			$this->presence, $codes, new EmailConfirmation($config), $accounts, $this->publisher, $users, $factory, new NullLogger(),
		);
	}

	private function appPassword(): ClientSession {
		return new ClientSession('alice', $this->identity, 'jti', appPassword: true);
	}

	private function oauth(string ...$scopes): ClientSession {
		return new ClientSession('alice', $this->identity, 'sid', ['atproto', ...$scopes]);
	}

	private function assertRefused(int $status, string $error, callable $call, string $says = ''): void {
		try {
			$call();
			$this->fail('answered');
		} catch (XrpcException $e) {
			$this->assertSame([$status, $error], [$e->status, $e->error], $e->getMessage());
			$this->assertStringContainsString($says, $e->getMessage());
		}
	}

	public function testDeactivatingSwitchesThePresenceOffAsAnAppAndActivatingOnAgain(): void {
		$this->presence->expects($this->once())->method('switchOff')->with($this->alice, true)->willReturn($this->identity);
		$this->presence->expects($this->once())->method('switchOn')->with($this->alice)->willReturn($this->identity);
		$this->publisher->expects($this->once())->method('publishProfile')->with($this->alice);

		$this->assertSame([], $this->account->signedIn($this->appPassword(), AccountProcedures::DEACTIVATE, ['deleteAfter' => '2027-01-01T00:00:00Z']));
		$this->assertSame([], $this->account->signedIn($this->appPassword(), AccountProcedures::ACTIVATE, []));
	}

	/** An OAuth app needs `account:status?action=manage`; the transitional scopes do not grant it. */
	public function testAnOAuthAppSwitchesTheAccountOnlyWithAStatusGrant(): void {
		$this->presence->expects($this->once())->method('switchOff')->willReturn($this->identity);

		$this->assertRefused(403, 'InsufficientScope', fn () => $this->account->signedIn($this->oauth('transition:generic', 'transition:email'), AccountProcedures::DEACTIVATE, []));
		$this->account->signedIn($this->oauth('account:status?action=manage'), AccountProcedures::DEACTIVATE, []);
	}

	public function testTheConfirmationCodeIsMailedAndKeptOnlyHashed(): void {
		$this->assertSame([], $this->account->signedIn($this->appPassword(), AccountProcedures::REQUEST_CONFIRMATION, []));

		$this->assertContains('ABCDE-23456', $this->mailed);
		$stored = $this->values[AccountProcedures::TOKEN_KEY];
		$this->assertStringNotContainsString('ABCDE', $stored, 'the code is kept as a hash');
		$this->assertSame($this->now + 900, json_decode($stored, true)['expires']);
	}

	/** Without an address or a working mailer, the app is told so. */
	public function testACodeThatCannotBeMailedIsAClearError(): void {
		$this->email = '';
		$this->assertRefused(400, 'InvalidRequest', fn () => $this->account->signedIn($this->appPassword(), AccountProcedures::REQUEST_CONFIRMATION, []), 'no e-mail address');

		$this->email = 'alice@example.org';
		$this->mailWorks = false;
		$this->assertRefused(500, 'InternalServerError', fn () => $this->account->signedIn($this->appPassword(), AccountProcedures::REQUEST_CONFIRMATION, []), 'could not be e-mailed');
		$this->assertSame([], $this->values, 'no code left that nobody received');
	}

	public function testTheAddressIsConfirmedForBlueskyWithTheMailedCode(): void {
		$this->account->signedIn($this->appPassword(), AccountProcedures::REQUEST_CONFIRMATION, []);

		$this->assertRefused(400, 'InvalidEmail', fn () => $this->account->signedIn($this->appPassword(), AccountProcedures::CONFIRM, ['email' => 'mallory@example.org', 'token' => 'ABCDE-23456']));
		$this->assertSame([], $this->account->signedIn($this->oauth('account:email?action=manage'), AccountProcedures::CONFIRM, ['email' => 'Alice@Example.org', 'token' => 'ABCDE-23456']));

		$this->assertSame('alice@example.org', $this->values[EmailConfirmation::KEY]);
		$this->assertRefused(403, 'InsufficientScope', fn () => $this->account->signedIn($this->oauth('transition:generic', 'transition:email'), AccountProcedures::REQUEST_CONFIRMATION, []));
	}

	/** The code is good once, for the account it was mailed for, for fifteen minutes. */
	public function testAConfirmationCodeIsGoodOnceAndNotForever(): void {
		$this->account->signedIn($this->appPassword(), AccountProcedures::REQUEST_CONFIRMATION, []);

		$this->assertRefused(400, 'InvalidRequest', fn () => $this->account->signedIn($this->appPassword(), AccountProcedures::CONFIRM, ['email' => 'alice@example.org']), 'code is required');
		$this->assertRefused(400, 'InvalidToken', fn () => $this->account->signedIn($this->appPassword(), AccountProcedures::CONFIRM, ['email' => 'alice@example.org', 'token' => 'ZZZZZ-ZZZZZ']));
		$this->assertSame([], $this->account->signedIn($this->appPassword(), AccountProcedures::CONFIRM, ['email' => 'alice@example.org', 'token' => 'abcde-23456']));
		$this->assertRefused(400, 'InvalidToken', fn () => $this->account->signedIn($this->appPassword(), AccountProcedures::CONFIRM, ['email' => 'alice@example.org', 'token' => 'ABCDE-23456']), 'invalid');

		unset($this->values[EmailConfirmation::KEY]);
		$this->account->signedIn($this->appPassword(), AccountProcedures::REQUEST_CONFIRMATION, []);
		$this->now += 901;
		$this->assertRefused(400, 'ExpiredToken', fn () => $this->account->signedIn($this->appPassword(), AccountProcedures::CONFIRM, ['email' => 'alice@example.org', 'token' => 'ABCDE-23456']));
		$this->assertArrayNotHasKey(EmailConfirmation::KEY, $this->values);
	}

	/**
	 * The address and the password are Nextcloud's, and a Bluesky account
	 * here ends with its Aloha Social account: an app is told where each is
	 * done, and nothing is mailed or changed.
	 */
	public function testAnAddressChangeAPasswordResetAndADeletionSayWhereTheyAreDone(): void {
		foreach (['com.atproto.server.requestEmailUpdate', 'com.atproto.server.updateEmail', 'com.atproto.server.requestPasswordReset', 'com.atproto.server.resetPassword'] as $method) {
			$this->assertContains($method, AccountProcedures::REFUSED);
			$this->assertRefused(400, 'InvalidRequest', fn () => $this->account->refuse($method), 'managed by the Nextcloud account');
		}
		foreach (['com.atproto.server.requestAccountDelete', 'com.atproto.server.deleteAccount'] as $method) {
			$this->assertContains($method, AccountProcedures::REFUSED);
			$this->assertRefused(400, 'InvalidRequest', fn () => $this->account->refuse($method), 'deleted with its Aloha Social account');
		}
		$this->assertSame([], $this->mailed);
		$this->assertSame([], $this->values);
	}
}
