<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\AlohaDirectory;

use OCA\Social\AlohaDirectory\DirectoryConfig;
use OCA\Social\AlohaDirectory\DirectoryLists;
use OCA\Social\AlohaDirectory\ListVerifier;
use OCA\Social\Security\PrivateKeyCipher;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IConfig;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

class DirectoryListsTest extends TestCase {
	private AppConfigStore $store;
	private FakeCurl $curl;
	private int $now;
	private DirectoryLists $lists;
	private string $rootKeys;

	protected function setUp(): void {
		$meta = json_decode((string)file_get_contents(__DIR__ . '/fixtures/meta.json'), true);
		$this->store = new AppConfigStore();
		$this->rootKeys = (string)json_encode(['test-root' => $meta['root_public']]);
		$this->store->values[DirectoryConfig::ROOT_KEYS] = $this->rootKeys;
		$this->curl = new FakeCurl();
		foreach (['keys', 'servers', 'search'] as $list) {
			$this->curl->answer('GET', 'https://directory.aloha.social/lists/v1/' . $list . '.json', 200, (string)file_get_contents(__DIR__ . '/fixtures/' . $list . '.json'));
		}
		$this->now = (int)strtotime('2026-11-14T00:00:00Z');

		$time = $this->createStub(ITimeFactory::class);
		$time->method('getTime')->willReturnCallback(fn (): int => $this->now);
		$system = $this->createStub(IConfig::class);
		$system->method('getSystemValue')->willReturn('de_DE');
		$config = new DirectoryConfig($this->store->mock($this), $this->createStub(PrivateKeyCipher::class));
		$this->lists = new DirectoryLists($config, $this->curl, new ListVerifier(), $system, $time, new NullLogger());
	}

	public function testVerifiedListsAreKept(): void {
		$result = $this->lists->refresh();

		$this->assertTrue($result['ok'], $result['error']);
		$this->assertSame(['keys', 'servers', 'search'], $result['changed']);
		$this->assertCount(2, $this->lists->servers());
		$this->assertSame(1794586000, $this->lists->summary()['lists']['servers']['serial']);
	}

	public function testUnchangedListsAreNotCheckedAgain(): void {
		$this->lists->refresh();
		$this->now += 86400;

		$result = $this->lists->refresh();
		$this->assertTrue($result['ok'], $result['error']);
		$this->assertSame([], $result['changed']);
	}

	public function testAReplayedOlderListLeavesTheKeptOneInPlace(): void {
		$this->lists->refresh();
		$this->curl->answer('GET', 'https://directory.aloha.social/lists/v1/servers.json', 200, (string)file_get_contents(__DIR__ . '/fixtures/servers-older.json'));

		$result = $this->lists->refresh();
		$this->assertFalse($result['ok']);
		$this->assertStringContainsString('not higher', $result['error']);
		$this->assertCount(2, $this->lists->servers());
	}

	public function testNothingIsReadWithoutAUsableRootKey(): void {
		$this->store->values[DirectoryConfig::ROOT_KEYS] = '{"broken":"not a key"}';

		$result = $this->lists->refresh();
		$this->assertFalse($result['ok']);
		$this->assertSame([], $this->curl->sent);
		$this->assertFalse($this->lists->summary()['rootKeyConfigured']);
	}

	public function testTheCuratedSearchIsOnByDefaultAndAsksNobodyWithoutAUsableRootKey(): void {
		$this->store->values[DirectoryConfig::ROOT_KEYS] = '{"broken":"not a key"}';
		$this->lists->refresh();

		$this->assertSame([], $this->lists->curatedSearchProviders('cloud.example.com'));
		$this->assertSame([], $this->curl->sent);

		$this->store->values[DirectoryConfig::ROOT_KEYS] = $this->rootKeys;
		$this->now += 86400;
		$this->lists->refresh();
		$this->assertNotSame([], $this->lists->curatedSearchProviders('cloud.example.com'));
	}

	public function testTheListsOfTheAlohaDirectoryAreReadWithThePinnedKey(): void {
		unset($this->store->values[DirectoryConfig::ROOT_KEYS]);
		$this->now = (int)strtotime('2026-12-23T12:00:00Z');
		foreach (['keys', 'servers', 'search'] as $list) {
			$this->curl->answer('GET', 'https://directory.aloha.social/lists/v1/' . $list . '.json', 200, (string)file_get_contents(__DIR__ . '/fixtures/live-' . $list . '.json'));
		}

		$result = $this->lists->refresh();
		$this->assertTrue($result['ok'], $result['error']);
		$this->assertSame(['keys', 'servers', 'search'], $result['changed']);
		$this->assertTrue($this->lists->summary()['rootKeyConfigured']);
		$this->assertSame([], $this->lists->curatedSearchProviders('cloud.example.com'), 'the Bluesky entry is not an Aloha server, so search keeps its built-in sources');
	}

	public function testListsOfAnotherDirectoryAreRefusedWithThePinnedKey(): void {
		unset($this->store->values[DirectoryConfig::ROOT_KEYS]);

		$this->assertFalse($this->lists->refresh()['ok']);
		$this->assertSame([], $this->lists->servers());
	}

	public function testAMirrorIsReadInstead(): void {
		$this->store->values[DirectoryConfig::LIST_MIRROR] = 'https://mirror.example.net/directory';
		foreach (['keys', 'servers', 'search'] as $list) {
			$this->curl->answer('GET', 'https://mirror.example.net/directory/lists/v1/' . $list . '.json', 200, (string)file_get_contents(__DIR__ . '/fixtures/' . $list . '.json'));
		}

		$this->assertTrue($this->lists->refresh()['ok']);
		$this->assertStringStartsWith('https://mirror.example.net/', $this->curl->sent[0]['url']);
	}

	public function testRefreshIsDueDailyAndHourlyAfterAFailure(): void {
		$this->assertTrue($this->lists->refreshDue());
		$this->lists->refresh();
		$this->now += 3600;
		$this->assertFalse($this->lists->refreshDue());

		$this->curl->answers = [];
		$this->now += 86400;
		$this->lists->refresh();
		$this->now += 3600;
		$this->assertTrue($this->lists->refreshDue());
	}

	public function testSearchProvidersAreThoseThatSearchAccountsSharingTheLanguageFirst(): void {
		$this->lists->refresh();

		$providers = $this->lists->curatedSearchProviders('cloud.example.com');
		$domains = array_column($providers, 'domain');
		$this->assertSame('suche.example.org', $domains[0], 'German first, the default language is de_DE');
		$sorted = $domains;
		sort($sorted);
		$this->assertSame(['search.example.net', 'suche.example.org'], $sorted);
		$this->assertNotContains('tags-only.example.net', $domains, 'it does not search accounts');
		$this->assertNotContains('cloud.example.com', $domains, 'never this server itself');
	}

	public function testTheCuratedListCanBeTurnedOff(): void {
		$this->lists->refresh();
		$this->store->values[DirectoryConfig::ALOHA_LIST] = '0';

		$this->assertSame([], $this->lists->curatedSearchProviders('cloud.example.com'));
	}

	public function testAListOlderThanNinetyDaysIsNotUsed(): void {
		$this->lists->refresh();
		$this->now = (int)strtotime('2027-03-01T00:00:00Z');

		$this->assertSame([], $this->lists->servers());
		$this->assertTrue($this->lists->summary()['lists']['servers']['tooOld']);
	}

	public function testARevokedListKeyTakesTheSerialOfWhatItSignedWithIt(): void {
		[$root, $stolen, $current] = $this->useOwnKeys('root', 'stolen', 'current');
		$this->serveKeySet($root, 1, ['stolen' => $stolen, 'current' => $current]);
		$this->serveList('servers', ['stolen' => $stolen], PHP_INT_MAX - 1, 'evil.example');
		$this->serveList('search', ['current' => $current], 10);
		$this->assertTrue($this->lists->refresh()['ok']);
		$this->assertSame('evil.example', $this->lists->servers()[0]['domain']);

		$this->serveKeySet($root, 2, ['stolen' => $stolen, 'current' => $current], revoked: ['stolen']);
		$this->serveList('servers', ['current' => $current], 11, 'good.example');
		$this->now += 86400;
		$result = $this->lists->refresh();
		$this->assertTrue($result['ok'], $result['error']);
		$this->assertSame('good.example', $this->lists->servers()[0]['domain']);
		$this->assertSame(11, $this->lists->summary()['lists']['servers']['serial']);
	}

	public function testAListSignedOnlyByARevokedKeyIsDroppedWhenServedAgain(): void {
		[$root, $stolen, $current] = $this->useOwnKeys('root', 'stolen', 'current');
		$this->serveKeySet($root, 1, ['stolen' => $stolen, 'current' => $current]);
		$this->serveList('servers', ['stolen' => $stolen], PHP_INT_MAX - 1, 'evil.example');
		$this->serveList('search', ['current' => $current], 10);
		$this->lists->refresh();

		$this->serveKeySet($root, 2, ['current' => $current]);
		$this->now += 86400;
		$result = $this->lists->refresh();
		$this->assertFalse($result['ok']);
		$this->assertStringContainsString('no valid signature', $result['error']);
		$this->assertSame(0, $this->lists->summary()['lists']['servers']['serial'], 'dropped with its serial');
	}

	public function testRevokingTheOnlyListKeyDropsTheListsUntilANewKeyIsThere(): void {
		[$root, $stolen, $new] = $this->useOwnKeys('root', 'stolen', 'new');
		$this->serveKeySet($root, 1, ['stolen' => $stolen]);
		$this->serveList('servers', ['stolen' => $stolen], PHP_INT_MAX - 1, 'evil.example');
		$this->serveList('search', ['stolen' => $stolen], 10);
		$this->assertTrue($this->lists->refresh()['ok']);
		$this->assertSame('evil.example', $this->lists->servers()[0]['domain']);

		$this->serveKeySet($root, 2, ['stolen' => $stolen], revoked: ['stolen']);
		$this->now += 86400;
		$result = $this->lists->refresh();
		$this->assertFalse($result['ok']);
		$this->assertSame(['keys'], $result['changed']);
		$this->assertStringContainsString('no active list key', $result['error']);
		$this->assertSame([], $this->lists->servers());
		$summary = $this->lists->summary()['lists'];
		$this->assertSame(2, $summary['keys']['serial']);
		$this->assertSame(0, $summary['servers']['serial'], 'dropped with its serial');
		$this->assertSame(0, $summary['search']['serial'], 'dropped with its serial');

		$this->serveKeySet($root, 1, ['stolen' => $stolen]);
		$this->now += 3600;
		$this->assertStringContainsString('not higher', $this->lists->refresh()['error'], 'the revocation cannot be undone with the older key set');
		$this->assertSame([], $this->lists->servers());

		$this->serveKeySet($root, 3, ['stolen' => $stolen, 'new' => $new], revoked: ['stolen']);
		$this->serveList('servers', ['new' => $new], 11, 'good.example');
		$this->serveList('search', ['new' => $new], 11);
		$this->now += 3600;
		$this->assertTrue($this->lists->refreshDue());
		$result = $this->lists->refresh();
		$this->assertTrue($result['ok'], $result['error']);
		$this->assertSame('good.example', $this->lists->servers()[0]['domain']);
	}

	public function testAListSignedByTheOldAndTheNewKeyKeepsItsSerialThroughTheRotation(): void {
		[$root, $old, $new] = $this->useOwnKeys('root', 'old', 'new');
		$this->serveKeySet($root, 1, ['old' => $old, 'new' => $new]);
		$this->serveList('servers', ['old' => $old, 'new' => $new], 100, 'kept.example');
		$this->serveList('search', ['new' => $new], 10);
		$this->lists->refresh();

		$this->serveKeySet($root, 2, ['old' => $old, 'new' => $new], revoked: ['old']);
		$this->now += 86400;
		$result = $this->lists->refresh();
		$this->assertTrue($result['ok'], $result['error']);
		$this->assertSame(['keys'], $result['changed']);
		$this->assertSame('kept.example', $this->lists->servers()[0]['domain']);

		$this->serveList('servers', ['new' => $new], 50, 'replayed.example');
		$this->now += 86400;
		$this->assertStringContainsString('not higher', $this->lists->refresh()['error']);
	}

	public function testAListKeyIsNotTrustedPastItsNotAfterThoughTheKeySetIsUnchanged(): void {
		[$root, $expiring] = $this->useOwnKeys('root', 'expiring');
		$this->serveKeySet($root, 1, ['expiring' => $expiring], notAfter: ['expiring' => gmdate('Y-m-d\TH:i:s\Z', $this->now + 86400)]);
		$this->serveList('servers', ['expiring' => $expiring], 10);
		$this->serveList('search', ['expiring' => $expiring], 10);
		$this->assertTrue($this->lists->refresh()['ok']);
		$this->assertCount(1, $this->lists->servers());

		$this->now += 2 * 86400;
		$this->assertSame([], $this->lists->servers());
		$result = $this->lists->refresh();
		$this->assertFalse($result['ok']);
		$this->assertStringContainsString('no active list key', $result['error']);
	}

	public function testOtherRootKeysVerifyTheKeptKeySetAgain(): void {
		$this->lists->refresh();
		$this->now += 3600;
		$this->assertFalse($this->lists->refreshDue());

		$this->useOwnKeys('other-root');
		$this->assertSame([], $this->lists->servers(), 'the kept key set is not signed by the configured root key');
		$this->assertTrue($this->lists->refreshDue());
		$result = $this->lists->refresh();
		$this->assertFalse($result['ok']);
		$this->assertStringContainsString('no valid signature', $result['error']);
		$this->assertSame(0, $this->lists->summary()['lists']['keys']['serial']);
	}

	/**
	 * Generates Ed25519 key pairs and configures the first as the only root key.
	 *
	 * @return list<string> the secret keys
	 */
	private function useOwnKeys(string ...$kids): array {
		$secrets = [];
		foreach ($kids as $kid) {
			$secrets[] = sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair());
		}
		$this->store->values[DirectoryConfig::ROOT_KEYS] = (string)json_encode([
			$kids[0] => self::base64Url(sodium_crypto_sign_publickey_from_secretkey($secrets[0])),
		]);

		return $secrets;
	}

	/**
	 * @param array<string, string> $listKeys kid => secret key
	 * @param list<string> $revoked
	 * @param array<string, string> $notAfter
	 */
	private function serveKeySet(string $root, int $serial, array $listKeys, array $revoked = [], array $notAfter = []): void {
		$keys = [];
		foreach ($listKeys as $kid => $secret) {
			$keys[] = ['alg' => 'Ed25519', 'kid' => $kid, 'public_key' => self::base64Url(sodium_crypto_sign_publickey_from_secretkey($secret)),
				'status' => in_array($kid, $revoked, true) ? 'revoked' : 'active'] + (isset($notAfter[$kid]) ? ['not_after' => $notAfter[$kid]] : []);
		}
		$rootKid = (string)array_key_first(json_decode($this->store->values[DirectoryConfig::ROOT_KEYS], true));
		$this->serve('keys', $this->envelope(['list' => 'keys', 'serial' => $serial, 'keys' => $keys], [$rootKid => $root]));
	}

	/**
	 * @param array<string, string> $signers kid => secret key
	 */
	private function serveList(string $list, array $signers, int $serial, string $domain = 'one.example'): void {
		$this->serve($list, $this->envelope(['list' => $list, 'serial' => $serial, 'entries' => [['domain' => $domain]]], $signers));
	}

	/**
	 * @param array<string, mixed> $payload
	 * @param array<string, string> $signers kid => secret key
	 */
	private function envelope(array $payload, array $signers): string {
		$bytes = (string)json_encode(['version' => 1, 'issued_at' => gmdate('Y-m-d\TH:i:s\Z', $this->now), 'expires_at' => gmdate('Y-m-d\TH:i:s\Z', $this->now + 30 * 86400)] + $payload);
		$signatures = [];
		foreach ($signers as $kid => $secret) {
			$signatures[] = ['kid' => $kid, 'alg' => 'Ed25519', 'sig' => self::base64Url(sodium_crypto_sign_detached($bytes, $secret))];
		}

		return (string)json_encode(['payload' => self::base64Url($bytes), 'signatures' => $signatures]);
	}

	private function serve(string $list, string $json): void {
		$this->curl->answer('GET', 'https://directory.aloha.social/lists/v1/' . $list . '.json', 200, $json);
	}

	private static function base64Url(string $bytes): string {
		return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
	}
}
