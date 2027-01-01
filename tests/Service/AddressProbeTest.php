<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Service;

use Exception;
use OCA\Social\Service\AddressProbe;
use OCA\Social\Service\CurlService;
use OCP\IConfig;
use OCP\Security\ICrypto;
use OCP\Security\ITrustedDomainHelper;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;

#[AllowMockObjectsWithoutExpectations]
class AddressProbeTest extends TestCase {
	/** @var array<string, array{int, string}|Exception> what answers below an address; PROOF stands for this server */
	private array $answers = [];
	/** @var list<array{url: string, options: array<string, mixed>}> */
	private array $asked = [];
	private const PROOF = '{proof}';

	private function probe(): AddressProbe {
		$crypto = $this->createMock(ICrypto::class);
		$crypto->method('calculateHMAC')->willReturnCallback(static fn (string $message): string => hash_hmac('sha256', $message, 'secret', true));
		$trusted = $this->createMock(ITrustedDomainHelper::class);
		$trusted->method('isTrustedDomain')->willReturnCallback(static fn (string $domain): bool => in_array($domain, ['cloud.example', '127.0.0.1:8492'], true));
		$curl = $this->createMock(CurlService::class);
		$probe = new AddressProbe($curl, $crypto, $trusted, $this->createMock(IConfig::class));
		$curl->method('doRequest')->willReturnCallback(function (string $method, string $url, array $options, &$type = null, &$status = null) use ($probe): string {
			$this->asked[] = ['url' => $url, 'options' => $options];
			foreach ($this->answers as $base => $answer) {
				if (str_starts_with($url, $base)) {
					if ($answer instanceof Exception) {
						throw $answer;
					}
					$status = $answer[0];
					preg_match('/[0-9a-f]{32}/', $url, $token);

					return str_replace(self::PROOF, $probe->proof($token[0]), $answer[1]);
				}
			}
			$status = 404;

			return 'Not Found';
		});

		return $probe;
	}

	public function testOnlyThisServerPasses(): void {
		$this->answers = ['https://cloud.example/apps' => [200, self::PROOF]];
		$this->assertSame(['result' => 'ok', 'status' => 200], $this->probe()->cloud('https://cloud.example'));

		// another Nextcloud with the app answers too, but cannot know the secret
		$this->answers = ['https://cloud.example/apps' => [200, '{"result":{"setup":true,"proof":"' . str_repeat('ab', 32) . '"}}']];
		$this->assertSame('other', $this->probe()->cloud('https://cloud.example')['result']);

		$this->answers = [];
		$this->assertSame(['result' => 'status', 'status' => 404], $this->probe()->cloud('https://cloud.example'));
	}

	public function testMissingPrettyUrlsAreToldApartFromAWrongAddress(): void {
		$this->answers = ['https://cloud.example/index.php/' => [200, self::PROOF]];

		$this->assertSame('pretty_urls', $this->probe()->cloud('https://cloud.example')['result']);
		$this->assertSame('ok', $this->probe()->cloud('https://cloud.example/index.php')['result']);
	}

	public function testWhatCannotBeReachedSaysWhy(): void {
		$this->answers = ['https://127.0.0.1' => new Exception('host does not resolve to a public address')];
		$this->assertSame('local', $this->probe()->cloud('https://127.0.0.1')['result']);

		$this->answers = ['http://127.0.0.1:8492' => new Exception('cURL error 60: SSL certificate problem')];
		$this->assertSame('certificate', $this->probe()->cloud('http://127.0.0.1:8492')['result']);

		$this->answers = ['http://127.0.0.1:8492' => new Exception('too many redirects: x')];
		$this->assertSame('redirect', $this->probe()->cloud('http://127.0.0.1:8492')['result']);
	}

	/** The form must not explore the local network for whoever fills it in. */
	public function testOnlyATrustedDomainMayBeALocalAddress(): void {
		$probe = $this->probe();
		$probe->cloud('https://cloud.example');
		$probe->webFinger('https://intranet.example', 'intranet.example');

		$this->assertTrue($this->asked[0]['options']['allow_local_address']);
		$last = array_pop($this->asked);
		$this->assertFalse($last['options']['allow_local_address']);
		$this->assertStringContainsString('/.well-known/webfinger?resource=acct:aloha-probe-', $last['url']);
	}

	public function testTheLocalBackendIsTheFirstPortThatIsThisServer(): void {
		$this->answers = [
			'http://127.0.0.1/' => [301, ''],
			'http://127.0.0.1:8080/cloud/index.php/' => [200, 'another web server'],
			'http://127.0.0.1:8081/cloud/index.php/' => [200, self::PROOF],
		];
		$this->assertSame('http://127.0.0.1:8081', $this->probe()->localBackend([80, 8080, 8081], 'cloud.example', '/cloud'));
		$this->assertSame('cloud.example', $this->asked[0]['options']['headers']['Host']);
		$this->assertSame('', $this->probe()->localBackend([80, 8080], 'cloud.example', '/cloud'));
	}

	public function testAProofIsGivenForATokenOnly(): void {
		$token = str_repeat('0f', 16);
		$proof = $this->probe()->proof($token);

		$this->assertSame(64, strlen($proof));
		$this->assertSame($proof, $this->probe()->proofForAccount('aloha-probe-' . $token . '@example.org'));
		$this->assertSame('', $this->probe()->proof('frank'));
		$this->assertSame('', $this->probe()->proofForAccount('frank@example.org'));
	}
}
