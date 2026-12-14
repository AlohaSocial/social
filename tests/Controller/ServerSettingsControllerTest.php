<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Controller;

use OCA\Social\Controller\ServerSettingsController;
use OCA\Social\Exceptions\InvalidResourceException;
use OCA\Social\Exceptions\SettingRefusedException;
use OCA\Social\Model\Client\NotificationPolicy;
use OCA\Social\Model\Relay;
use OCA\Social\Service\NotificationPolicyService;
use OCA\Social\Service\QueueRetryService;
use OCA\Social\Service\RelayService;
use OCA\Social\Service\ServerSettingsService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\AuthorizedAdminSetting;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\IRequest;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * The endpoint behind the Server card.
 *
 * Administrators only, and by omission rather than by a check: the controller
 * carries none of the attributes that relax the default, so the server
 * dispatches it for an administrator with a session and a CSRF token and for
 * nobody else — in particular not for a group the Social section was
 * delegated to, which passes `ModerationController` and not this.
 */
#[AllowMockObjectsWithoutExpectations]
class ServerSettingsControllerTest extends TestCase {
	private ServerSettingsService|MockObject $serverSettingsService;
	private RelayService|MockObject $relayService;
	private NotificationPolicyService|MockObject $notificationPolicyService;
	private QueueRetryService|MockObject $queueRetryService;
	private ServerSettingsController $controller;
	/** @var array<string, mixed> the parameters the request carries */
	private array $params = [];

	protected function setUp(): void {
		$this->serverSettingsService = $this->createMock(ServerSettingsService::class);
		$this->relayService = $this->createMock(RelayService::class);
		$this->notificationPolicyService = $this->createMock(NotificationPolicyService::class);
		$this->queueRetryService = $this->createMock(QueueRetryService::class);
		$request = $this->createStub(IRequest::class);
		$request->method('getParams')->willReturnCallback(fn (): array => $this->params);
		$this->controller = new ServerSettingsController(
			$request, $this->serverSettingsService, $this->relayService, $this->notificationPolicyService,
			$this->queueRetryService
		);
	}

	public function testTheNewAccountPolicyIsAnsweredAsItsFiveKeys(): void {
		$policy = new NotificationPolicy();
		foreach (NotificationPolicy::CALM as $key => $decision) {
			$policy->set($key, $decision);
		}
		$this->notificationPolicyService->method('defaults')->willReturn($policy);

		$response = $this->controller->notificationPolicy();

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame(NotificationPolicy::CALM, $response->getData());
	}

	public function testTheNewAccountPolicyIsSavedFromTheRequest(): void {
		$this->params = [NotificationPolicy::NOT_FOLLOWING => NotificationPolicy::ACCEPT];
		$this->notificationPolicyService->expects($this->once())->method('saveDefaults')
			->with($this->params)
			->willReturn(new NotificationPolicy());

		$this->assertSame(Http::STATUS_OK, $this->controller->notificationPolicyUpdate()->getStatus());
	}

	public function testARefusedNewAccountPolicyIsA422ThatSaysWhy(): void {
		$this->params = [NotificationPolicy::NOT_FOLLOWING => NotificationPolicy::DROP];
		$this->notificationPolicyService->method('saveDefaults')
			->willThrowException(new InvalidResourceException('for_not_following must be accept or filter'));

		$response = $this->controller->notificationPolicyUpdate();

		$this->assertSame(Http::STATUS_UNPROCESSABLE_ENTITY, $response->getStatus());
		$this->assertSame(['error' => 'for_not_following must be accept or filter'], $response->getData());
	}

	public function testWhatTheCardSentReachesTheServiceUnchanged(): void {
		$this->serverSettingsService->expects($this->once())->method('save')
			->with(20, 4096, 0, 85, true, 720, true, '360,720', 0, 'hide_all', 0, true, true, false, true, 45)
			->willReturn(['max_size' => 20]);

		$response = $this->controller->save(20, 4096, 0, 85, true, 720, true, '360,720', 0, 'hide_all', 0, true, true, false, true, 45);

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame(['max_size' => 20], $response->getData());
	}

	public function testTheAboutCardReachesTheServiceUnchanged(): void {
		$this->serverSettingsService->expects($this->once())->method('saveAbout')
			->with('a friendly place', 'admin@instance.example', 'admin')
			->willReturn(['contact_email' => 'admin@instance.example']);

		$response = $this->controller->saveAbout('a friendly place', 'admin@instance.example', 'admin');

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame(['contact_email' => 'admin@instance.example'], $response->getData());
	}

	public function testARefusedAboutFieldIsAnUnprocessableEntity(): void {
		$this->serverSettingsService->method('saveAbout')
			->willThrowException(new SettingRefusedException('contact_email is not an email address', 'setting-not-email', null, ['field' => 'contact_email']));

		$response = $this->controller->saveAbout(contactEmail: 'nobody');

		$this->assertSame(Http::STATUS_UNPROCESSABLE_ENTITY, $response->getStatus());
		$this->assertSame('contact_email', $response->getData()['field']);
	}

	/**
	 * The field that was refused is the one thing that tells the
	 * administrator what to change, so it reaches the card rather than being
	 * flattened into "no".
	 */
	public function testARefusalNamesTheFieldAndIsAnUnprocessableEntity(): void {
		$this->serverSettingsService->method('save')
			->willThrowException(new SettingRefusedException(
				'max_size must be between 1 and 10240 MB', 'setting-out-of-range', null, ['field' => 'max_size', 'min' => 1, 'max' => 10240]
			));

		$response = $this->controller->save(maxSize: 0);

		$this->assertSame(Http::STATUS_UNPROCESSABLE_ENTITY, $response->getStatus());
		$this->assertSame(
			['error' => 'max_size must be between 1 and 10240 MB', 'code' => 'setting-out-of-range', 'field' => 'max_size', 'min' => 1, 'max' => 10240],
			$response->getData()
		);
	}

	/**
	 * A delegate moderates and does not administer. Were this route carrying
	 * `AuthorizedAdminSetting` like the rest of the panel, the group an
	 * administrator handed the Social section to could turn secure mode on
	 * for the whole instance.
	 */
	public function testTheRouteIsNotOneADelegateCanReach(): void {
		foreach (['save', 'saveAbout'] as $name) {
			$method = new \ReflectionMethod(ServerSettingsController::class, $name);
			foreach ([AuthorizedAdminSetting::class, NoAdminRequired::class, PublicPage::class] as $attribute) {
				$this->assertSame(
					[], $method->getAttributes($attribute),
					$attribute . ' would let somebody who is not an administrator write these'
				);
			}
		}
	}

	/** The defaults are the app's own, so an older card cannot blank a field. */
	public function testTheDefaultsAreWhatTheAppShipsWith(): void {
		$this->serverSettingsService->expects($this->once())->method('save')
			->with(10, 2048, 0, 85, false, 1080, false, '360,720,1080', 0, 'default', 300, false, false, false, false, 30)
			->willReturn([]);

		$this->controller->save();
	}

	// --- relays -----------------------------------------------------------

	public function testTheRelayListIsWhatTheServiceHolds(): void {
		$relay = new Relay();
		$relay->setId(3)->setActorId('https://relay.example/actor')->setStatus(Relay::STATUS_ACCEPTED);
		$this->relayService->method('all')->willReturn([$relay]);

		$response = $this->controller->relays();

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame([$relay], $response->getData());
	}

	public function testSubscribingAnswersWithTheRowAsItNowStands(): void {
		$relay = new Relay();
		$relay->setId(3)->setActorId('https://relay.example/actor')->setStatus(Relay::STATUS_PENDING);
		$this->relayService->expects($this->once())->method('subscribe')
			->with('https://relay.example/actor')->willReturn($relay);

		$response = $this->controller->relaySubscribe('https://relay.example/actor');

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame(Relay::STATUS_PENDING, $response->getData()->getStatus());
	}

	/** The message says what is wrong with the address, which is the whole of the help. */
	public function testAnAddressTheServiceRefusesIsAnUnprocessableEntity(): void {
		$this->relayService->method('subscribe')->willThrowException(
			new InvalidResourceException('that actor publishes no inbox, so there is nowhere to subscribe')
		);

		$response = $this->controller->relaySubscribe('https://relay.example/actor');

		$this->assertSame(Http::STATUS_UNPROCESSABLE_ENTITY, $response->getStatus());
		$this->assertSame(
			'that actor publishes no inbox, so there is nowhere to subscribe',
			$response->getData()['error']
		);
	}

	public function testUnsubscribingFromAnUnknownRelayIsNotFound(): void {
		$this->relayService->method('unsubscribe')->willReturn(false);

		$this->assertSame(Http::STATUS_NOT_FOUND, $this->controller->relayUnsubscribe(9)->getStatus());
	}

	public function testUnsubscribingAnswersPlainlyWhenItWorked(): void {
		$this->relayService->expects($this->once())->method('unsubscribe')->with(3)->willReturn(true);

		$this->assertSame(Http::STATUS_OK, $this->controller->relayUnsubscribe(3)->getStatus());
	}

	/** The Retry button does what `occ social:queue:retry --instance` does, through the same service. */
	public function testRetryingAnInstanceQueuesItsDeliveriesAgain(): void {
		$this->queueRetryService->expects($this->once())->method('retryInstance')
			->with('gone.example')
			->willReturn(['queued' => 12, 'limited' => false]);

		$response = $this->controller->federationRetry(' Gone.example ');

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame(['instance' => 'gone.example', 'queued' => 12, 'limited' => false], $response->getData());
	}

	public function testRetryingSomethingThatIsNoHostIsRefused(): void {
		$this->queueRetryService->expects($this->never())->method('retryInstance');

		$this->assertSame(Http::STATUS_UNPROCESSABLE_ENTITY, $this->controller->federationRetry('')->getStatus());
		$this->assertSame(Http::STATUS_UNPROCESSABLE_ENTITY, $this->controller->federationRetry('a b')->getStatus());
	}

	/** Each press walks the queue table, so a moderator's click-happy afternoon is bounded. */
	public function testRetryingIsRateLimited(): void {
		$attributes = (new \ReflectionMethod(ServerSettingsController::class, 'federationRetry'))
			->getAttributes(UserRateLimit::class);

		$this->assertCount(1, $attributes);
	}
}
