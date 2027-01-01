<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Controller;

use OCA\Social\Controller\NavigationController;
use OCA\Social\Exceptions\AccountAlreadyExistsException;
use OCA\Social\Exceptions\AccountDoesNotExistException;
use OCA\Social\Exceptions\ActorDoesNotExistException;
use OCA\Social\Exceptions\CacheDocumentDoesNotExistException;
use OCA\Social\Exceptions\SocialAppConfigException;
use OCA\Social\Model\ActivityPub\Actor\Person;
use OCA\Social\Service\AccountService;
use OCA\Social\Service\CacheDocumentService;
use OCA\Social\Service\CheckService;
use OCA\Social\Service\ConfigService;
use OCA\Social\Service\DocumentService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\Http\FileDisplayResponse;
use OCP\AppFramework\Http\RedirectResponse;
use OCP\AppFramework\Http\Template\PublicTemplateResponse;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\AppFramework\Services\IInitialState;
use OCP\Files\SimpleFS\ISimpleFile;
use OCP\IConfig;
use OCP\IGroupManager;
use OCP\IInitialStateService;
use OCP\IRequest;
use OCP\IURLGenerator;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

#[AllowMockObjectsWithoutExpectations]
class NavigationControllerTest extends TestCase {
	/** @var IRequest&MockObject */
	private $request;
	/** @var IConfig&Stub */
	private $config;
	/** @var IInitialState&Stub */
	private $initialState;
	/** @var IURLGenerator&Stub */
	private $urlGenerator;
	/** @var AccountService&MockObject */
	private $accountService;
	/** @var DocumentService&MockObject */
	private $documentService;
	/** @var ConfigService&MockObject */
	private $configService;
	/** @var CheckService&MockObject */
	private $checkService;
	/** @var array{address: string, from: string} */
	private array $proposed = ['address' => 'https://cloud.example/index.php', 'from' => 'overwrite.cli.url'];
	private $sensitiveMediaService;
	private \OCA\Social\Service\CountsService $countsService;
	private $sectionsService;
	private $streamService;
	private $filterService;
	private $feedDisplayService;
	/** @var IGroupManager&MockObject */
	private $groupManager;
	private array $states = [];
	private string|false $frontControllerEnv;

	protected function setUp(): void {
		$this->frontControllerEnv = getenv('front_controller_active');
		putenv('front_controller_active');

		$this->request = $this->createMock(IRequest::class);
		$this->config = $this->createStub(IConfig::class);
		$this->config->method('getUserValue')->willReturnCallback(static fn ($user, $app, $key, $default = '') => $key === 'timezone' ? 'Europe/Berlin' : $default);
		$this->initialState = $this->createStub(IInitialState::class);
		$this->urlGenerator = $this->createStub(IURLGenerator::class);
		$this->accountService = $this->createMock(AccountService::class);
		$this->documentService = $this->createMock(DocumentService::class);
		$this->configService = $this->createMock(ConfigService::class);
		$this->checkService = $this->createMock(CheckService::class);
		$this->checkService->method('proposedCloudAddress')->willReturnCallback(fn (): array => $this->proposed);
		$this->streamService = $this->createMock(\OCA\Social\Service\StreamService::class);
		$this->feedDisplayService = $this->createStub(\OCA\Social\Service\FeedDisplayService::class);
		$this->filterService = $this->createStub(\OCA\Social\Service\FilterService::class);
		// what it does by default: hides nothing, hands each post back exported
		$this->filterService->method('apply')->willReturnArgument(0);
		$this->sensitiveMediaService = $this->createStub(\OCA\Social\Service\SensitiveMediaService::class);
		$this->countsService = $this->createStub(\OCA\Social\Service\CountsService::class);
		$this->countsService->method('hides')->willReturn(true);
		$this->sensitiveMediaService->method('policyFor')->willReturn('default');
		$this->sensitiveMediaService->method('choiceOf')->willReturn('');
		$this->sectionsService = $this->createStub(\OCA\Social\Service\SectionsService::class);
		$this->sectionsService->method('current')->willReturn([
			'stories' => true,
			'section_photos' => true,
			'section_videos' => true,
			'group_lists' => [],
		]);
		$this->groupManager = $this->createMock(IGroupManager::class);

		$this->initialState->method('provideInitialState')
			->willReturnCallback(function (string $key, $data): void {
				$this->states['social'][$key] = $data;
			});
		$this->urlGenerator->method('getBaseUrl')->willReturn('https://cloud.example/');

		\OC::$server->register(IRequest::class, $this->request);
		\OC::$server->register(IGroupManager::class, $this->groupManager);
	}

	protected function tearDown(): void {
		if ($this->frontControllerEnv === false) {
			putenv('front_controller_active');
		} else {
			putenv('front_controller_active=' . $this->frontControllerEnv);
		}
		\OC::$server->reset();
	}

	private function controller(?string $userId = 'alice', ?\OCA\Social\Service\ModeratorService $moderators = null, ?\OCA\Social\Service\SetupNotificationService $setupNotifications = null, ?\OCA\Social\Service\StartupHintsService $startupHints = null): NavigationController {

		return new NavigationController(
			$this->request,
			$userId,
			$this->config,
			$this->initialState,
			$this->urlGenerator,
			$this->accountService,
			$this->documentService,
			$this->configService,
			$this->checkService,
			$this->sensitiveMediaService,
			$this->countsService,
			$this->sectionsService,
			$this->createStub(\OCA\Social\Service\InterestService::class),
			$this->streamService,
			new \OCA\Social\Service\ReaderFeedService(
				$this->streamService, $this->feedDisplayService, $this->filterService,
				$this->createStub(\OCA\Social\Service\FollowService::class)
			),
			$this->externalMediaQuota ?? $this->createStub(\OCA\Social\Service\ExternalMediaQuota::class),
			new NullLogger(),
			$moderators,
			$setupNotifications,
			$startupHints,
		);
	}

	private function systemValues(array $values): void {
		$this->config->method('getSystemValue')
			->willReturnCallback(fn (string $key, $default = '') => $values[$key] ?? $default);
	}

	private function configuredCloud(string $url = 'https://cloud.example/index.php'): void {
		$this->configService->method('getCloudUrl')->willReturn($url);
		$this->configService->method('getSocialUrl')->willReturn($url . '/apps/social/');
	}

	private function existingActor(): void {
		$this->accountService->method('createActor')->willThrowException(new AccountAlreadyExistsException('account for this user already exist', 'account-exists'));
	}

	private ?\OCA\Social\Service\ExternalMediaQuota $externalMediaQuota = null;

	/** Invitations switched on for users; `$external` makes alice a self-registered external user. */
	private function invitesOnFor(bool $external): void {
		$this->systemValues([]);
		$this->configuredCloud();
		$this->existingActor();
		$this->accountService->method('getActorFromUserId')->willReturn((new Person())->setPreferredUsername('alice'));
		$this->configService->method('getSocialAddress')->willReturn('cloud.example');
		$this->configService->method('getAppValue')->willReturnCallback(
			static fn (string $key): string => in_array($key, [ConfigService::SOCIAL_EXTERNAL_ENABLED, ConfigService::SOCIAL_EXTERNAL_USER_INVITES], true) ? '1' : ''
		);
		$this->externalMediaQuota = $this->createStub(\OCA\Social\Service\ExternalMediaQuota::class);
		$this->externalMediaQuota->method('usageOf')->willReturn($external ? ['quota' => 100, 'used' => 0] : null);
	}

	public function testTheLocalAccountQuotaUsesItsSocialHandle(): void {
		$this->systemValues([]);
		$this->configuredCloud();
		$this->existingActor();
		$this->accountService->method('getActorFromUserId')->with('alice')
			->willReturn((new Person())->setPreferredUsername('alice'));
		$this->configService->method('getSocialAddress')->willReturn('cloud.example');
		$quota = $this->createMock(\OCA\Social\Service\ExternalMediaQuota::class);
		$quota->expects($this->once())
			->method('usageForAccount')
			->with('alice')
			->willReturn(['quota' => 1024, 'used' => 12345]);
		$this->externalMediaQuota = $quota;

		$this->controller()->navigate();

		$this->assertSame(['quota' => 1024, 'used' => 12345], $this->serverData()['mediaQuota']);
	}

	public function testAUserIsOfferedTheInviteSettingsWhereInvitationsAreOn(): void {
		$this->invitesOnFor(false);

		$this->controller()->navigate();

		$this->assertTrue($this->serverData()['externalInvites']);
	}

	/** An invited registration skips approval, so an external user is never offered invitations. */
	public function testAnExternalUserIsNotOfferedTheInviteSettings(): void {
		$this->invitesOnFor(true);

		$this->controller()->navigate();

		$this->assertFalse($this->serverData()['externalInvites']);
	}

	private function serverData(): array {
		return $this->states['social']['serverData'];
	}

	// navigate()

	public function testNavigateRendersTheAppForAReturningUser(): void {
		$this->systemValues([]);
		$this->configuredCloud();
		$this->existingActor();
		$this->accountService->method('getActorFromUserId')->with('alice')
			->willReturn((new Person())->setPreferredUsername('alice'));
		$this->configService->method('getSocialAddress')->willReturn('cloud.example');
		$this->groupManager->method('isAdmin')->with('alice')->willReturn(false);
		$this->checkService->expects($this->never())->method('checkDefault');
		$this->checkService->expects($this->never())->method('checkInstallationStatus');

		$response = $this->controller()->navigate();

		$this->assertInstanceOf(TemplateResponse::class, $response);
		$this->assertSame('main', $response->getTemplateName());
		$this->assertSame([
			'public' => false,
			'timeZone' => 'Europe/Berlin',
			'firstrun' => false,
			'introductionDismissed' => false,
			'needsAccount' => false,
			'setup' => false,
			'isAdmin' => false,
			'canVerify' => false,
			'cliUrl' => 'https://cloud.example/index.php',
			// what to do with sensitive media, and what this reader chose —
			// in the page because the timeline needs both before it draws
			'nsfwPolicy' => 'default',
			'nsfwChoice' => '',
			// whether the like, boost and follower numbers are hidden, which
			// the page needs before it draws a post
			'hideCounts' => true,
			// after how many minutes of use the break reminder comes
			'breakReminderMinutes' => 30,
			// whether the one-key shortcuts are on, before the first key
			'keyboardShortcuts' => true,
			// which sections this instance offers, so the sidebar is drawn
			// right the first time rather than losing entries a moment later
			'sections' => [
				'stories' => true,
				'section_photos' => true,
				'section_videos' => true,
				'group_lists' => [],
			],
			// whether For you is on for this reader; what it holds is
			// InterestService::pageState()'s, tested there
			'interests' => [],
			// the media quota of a self-registered external user; alice is not one
			'externalMedia' => null,
			// no quota state when a test service does not provide account usage
			'mediaQuota' => null,
			// and whether people may invite others to register; not here
			'externalInvites' => false,
			'bluesky' => ['enabled' => false, 'host' => 'cloud.example'],
			// the host addresses end in, for the setup screen's preview
			'socialAddress' => 'cloud.example',
			'cloudAddress' => 'https://cloud.example/index.php',
			// the account's own name and address, which the page says and
			// tells the reader's own things apart by
			'viewer' => ['username' => 'alice', 'address' => 'alice@cloud.example'],
		], $this->serverData());
	}

	/**
	 * The setup screen lets somebody pick a username of their own. The page
	 * built their address from the user id instead, so the introduction
	 * showed an address that was not theirs, and the app looked for their
	 * account under a name it was never filed by.
	 */
	public function testThePageIsToldTheAccountsOwnNameNotTheUserId(): void {
		$this->systemValues([]);
		$this->configuredCloud();
		$this->accountService->method('getActorFromUserId')->with('alice')
			->willReturn((new Person())->setPreferredUsername('aloha_al'));
		$this->configService->method('getSocialAddress')->willReturn('social.example');

		$this->controller()->navigate();

		$this->assertSame(
			['username' => 'aloha_al', 'address' => 'aloha_al@social.example'],
			$this->serverData()['viewer']
		);
	}

	/** The requests the home timeline would open with and find empty are named in the page. */
	public function testThePageSaysWhichStartupRequestsWouldComeBackEmpty(): void {
		$this->systemValues([]);
		$this->configuredCloud();
		$actor = (new Person())->setPreferredUsername('alice');
		$this->accountService->method('getActorFromUserId')->with('alice')->willReturn($actor);
		$this->configService->method('getSocialAddress')->willReturn('cloud.example');
		$hints = ['has_announcements' => false, 'has_stories' => false, 'has_memories' => true, 'has_teams' => false];
		$startup = $this->createMock(\OCA\Social\Service\StartupHintsService::class);
		$startup->expects($this->once())->method('forViewer')->with($actor, 'alice')->willReturn($hints);

		$this->controller(startupHints: $startup)->navigate();

		$this->assertSame($hints, $this->serverData()['startup']);
	}

	public function testAReaderWithoutAnAccountIsGivenNoStartupHints(): void {
		$this->systemValues([]);
		$this->configuredCloud();
		$this->accountService->method('getActorFromUserId')->willThrowException(new \OCA\Social\Exceptions\ActorDoesNotExistException());
		$startup = $this->createMock(\OCA\Social\Service\StartupHintsService::class);
		$startup->expects($this->never())->method('forViewer');

		$this->controller(startupHints: $startup)->navigate();

		$this->assertArrayNotHasKey('startup', $this->serverData());
	}

	public function testAReaderWhoTurnedTheShortcutsOffIsToldSo(): void {
		$this->systemValues([]);
		$this->configuredCloud();
		$this->accountService->method('getActorFromUserId')->with('alice')
			->willReturn((new Person())->setPreferredUsername('alice'));
		$this->configService->method('getSocialAddress')->willReturn('cloud.example');
		$this->configService->method('getUserValue')->willReturnCallback(
			fn (string $key, string $userId = ''): string => $key === ConfigService::USER_KEYBOARD_SHORTCUTS && $userId === 'alice' ? '0' : ''
		);

		$this->controller()->navigate();

		$this->assertFalse($this->serverData()['keyboardShortcuts']);
	}

	public function testAModeratorIsToldTheyMayVerifyAccounts(): void {
		$this->systemValues([]);
		$this->configuredCloud();
		$this->existingActor();
		$moderators = $this->createMock(\OCA\Social\Service\ModeratorService::class);
		$moderators->method('isModerator')->with('alice')->willReturn(true);

		$this->controller('alice', $moderators)->navigate();

		$this->assertTrue($this->serverData()['canVerify']);
	}

	public function testNavigateServesThePublicTimelineToAnAnonymousVisitor(): void {
		\OC::$server->register(IInitialStateService::class, $this->createStub(IInitialStateService::class));
		$this->accountService->expects($this->never())->method('getActorFromUserId');
		$this->accountService->expects($this->never())->method('generateHandleFromUserId');
		$this->configService->expects($this->never())->method('getCloudUrl');
		$this->configService->method('getAppValue')->willReturnCallback(
			static fn (string $key): string => $key === ConfigService::CLOUD_URL ? 'https://cloud.example' : ''
		);
		$this->streamService->expects($this->never())->method('getTimeline');

		$response = $this->controller(null)->navigate();

		$this->assertInstanceOf(PublicTemplateResponse::class, $response);
		$this->assertSame('main', $response->getTemplateName());
		// the same name in the header as on a public profile
		$this->assertSame('Aloha Social', $response->getHeaderTitle());
		$this->assertTrue($this->serverData()['public']);
		$this->assertFalse($this->serverData()['needsAccount']);
		$this->assertFalse($this->serverData()['isAdmin']);
		$this->assertSame('https://cloud.example', $this->serverData()['cloudAddress']);
	}

	/**
	 * The admin check of the signed-in page names `$this->userId` with no
	 * null guard of its own: what keeps a visitor's null away from the group
	 * manager is the public page returning first. An anonymous visitor is
	 * never put to it, on either of the routes that serve the page.
	 */
	public function testAnAnonymousVisitorIsNeverPutToTheAdminCheck(): void {
		\OC::$server->register(IInitialStateService::class, $this->createStub(IInitialStateService::class));
		$this->groupManager->expects($this->never())->method('isAdmin');

		$this->controller(null)->navigate();
		$this->assertFalse($this->serverData()['isAdmin']);

		$this->controller(null)->timeline('timeline');
		$this->assertFalse($this->serverData()['isAdmin']);
	}

	public function testAccountDeletionFarewellIsAvailableAsAPublicPage(): void {
		\OC::$server->register(IInitialStateService::class, $this->createStub(IInitialStateService::class));
		$response = $this->controller(null)->accountDeleted();

		$this->assertInstanceOf(PublicTemplateResponse::class, $response);
		$this->assertSame('account_deleted', $response->getTemplateName());
	}

	public function testReloadingThePublicTimelineRouteIsAvailableToAnAnonymousVisitor(): void {
		\OC::$server->register(IInitialStateService::class, $this->createStub(IInitialStateService::class));

		$response = $this->controller(null)->timeline('timeline');

		$this->assertInstanceOf(PublicTemplateResponse::class, $response);
		$this->assertTrue($this->serverData()['public']);
	}

	/** @return iterable<string, array{string}> */
	public static function signedInTimelines(): iterable {
		yield 'notifications' => ['notifications'];
		yield 'direct messages' => ['direct'];
		yield 'favourites' => ['favourites'];
		yield 'bookmarks' => ['bookmarks'];
		yield 'a list' => ['list/12'];
		yield 'For you' => ['interests'];
	}

	/**
	 * A timeline that is the reader's own has nothing in it for a visitor,
	 * who is sent to Nextcloud's login with the address to come back to.
	 */
	#[DataProvider('signedInTimelines')]
	public function testAVisitorAskingForTheirOwnTimelineIsSentToTheLogin(string $path): void {
		$this->request->method('getRequestUri')->willReturn('/index.php/apps/social/timeline/' . $path);
		$this->urlGenerator->method('linkToRoute')
			->willReturnCallback(static fn (string $route, array $parameters = []): string => '/' . $route . '?' . http_build_query($parameters));
		$this->streamService->expects($this->never())->method('getTimeline');

		$response = $this->controller(null)->timeline($path);

		$this->assertInstanceOf(RedirectResponse::class, $response);
		$this->assertSame(
			'/core.login.showLoginForm?' . http_build_query(['redirect_url' => '/index.php/apps/social/timeline/' . $path]),
			$response->getRedirectURL()
		);
		$this->assertSame([], $this->states, 'no page state is handed out');
	}

	#[DataProvider('signedInTimelines')]
	public function testASignedInReaderGetsTheirOwnTimeline(string $path): void {
		$this->systemValues([]);
		$this->configuredCloud();
		$this->existingActor();

		$response = $this->controller()->timeline($path);

		$this->assertInstanceOf(TemplateResponse::class, $response);
		$this->assertNotInstanceOf(PublicTemplateResponse::class, $response);
		$this->assertSame('main', $response->getTemplateName());
	}

	/** @return iterable<string, array{string}> */
	public static function publicTimelines(): iterable {
		yield 'this instance' => ['timeline'];
		yield 'everywhere' => ['federated'];
		yield 'a hashtag' => ['tags/cats'];
		yield 'photos' => ['photos'];
		yield 'home, which the page itself turns into this instance\'s' => ['home'];
	}

	#[DataProvider('publicTimelines')]
	public function testAVisitorStillReadsThePublicTimelines(string $path): void {
		\OC::$server->register(IInitialStateService::class, $this->createStub(IInitialStateService::class));

		$response = $this->controller(null)->timeline($path);

		$this->assertInstanceOf(PublicTemplateResponse::class, $response);
		$this->assertTrue($this->serverData()['public']);
	}

	public function testThePersonalPagesAreThePageOfASignedInReader(): void {
		$this->systemValues([]);
		$this->configuredCloud();
		$this->existingActor();

		$response = $this->controller()->personal();

		$this->assertNotInstanceOf(PublicTemplateResponse::class, $response);
		$this->assertSame('main', $response->getTemplateName());
		$this->assertFalse($this->serverData()['public']);
	}

	public function testNavigateAsksBeforeCreatingAnAccount(): void {
		$this->systemValues([]);
		$this->configuredCloud();
		$this->accountService->method('getActorFromUserId')->with('alice')
			->willThrowException(new ActorDoesNotExistException());
		// the handle is derived from the user id rather than being the user id:
		// not every Nextcloud user id is a usable Fediverse handle -- and it is
		// a suggestion now, not a decision
		$this->accountService->method('generateHandleFromUserId')->with('alice')->willReturn('alice');
		$this->accountService->method('linkedHandle')->with('alice')->willReturn('alice@mastodon.social');
		$this->configService->method('getSocialAddress')->willReturn('social.example');
		// an RSA key pair and a WebFinger identity used to appear on the first
		// click of the app icon, with nobody asked (alohasocial/social#1130)
		$this->accountService->expects($this->never())->method('createActor');

		$this->controller()->navigate();

		$data = $this->serverData();
		$this->assertTrue($data['needsAccount']);
		$this->assertFalse($data['firstrun'], 'nothing ran for the first time: nothing exists yet');
		$this->assertSame('alice', $data['suggestedHandle']);
		$this->assertSame('social.example', $data['socialAddress'], 'the preview of the address ends in the host it will have');
		$this->assertSame('alice@mastodon.social', $data['linkedHandle']);
		$this->assertArrayNotHasKey('viewer', $data, 'there is no account to name yet');
	}

	public function testNavigateAddsChecksForAdmins(): void {
		$this->systemValues([]);
		$this->configuredCloud();
		$this->existingActor();
		$this->groupManager->method('isAdmin')->with('alice')->willReturn(true);
		$this->checkService->method('checkDefault')->willReturn(['wellknown' => true]);

		$this->controller()->navigate();

		$this->assertTrue($this->serverData()['isAdmin']);
		$this->assertSame(['wellknown' => true], $this->serverData()['checks']);
	}

	public function testNavigateOmitsIndexPhpWhenFrontControllerIsActive(): void {
		$this->systemValues(['htaccess.IgnoreFrontController' => true]);
		$this->configuredCloud();
		$this->existingActor();

		$this->controller()->navigate();

		$this->assertSame('https://cloud.example', $this->serverData()['cliUrl']);
	}

	/**
	 * The address every id is built from is proposed to an administrator and
	 * stored only once they confirm it: copied on the first open, an http or
	 * localhost `overwrite.cli.url` became permanent without anybody looking.
	 */
	public function testTheDerivedAddressIsProposedNotStored(): void {
		$this->systemValues(['overwrite.cli.url' => 'https://cloud.example/']);
		$this->configService->method('getCloudUrl')->willThrowException(new SocialAppConfigException());
		$this->groupManager->method('isAdmin')->willReturn(true);
		$this->configService->expects($this->never())->method('setCloudUrl');

		$this->controller()->navigate();

		$this->assertTrue($this->serverData()['setup']);
		$this->assertSame('https://cloud.example/index.php', $this->serverData()['proposedCloudAddress']);
		$this->assertSame('overwrite.cli.url', $this->serverData()['proposedFrom']);
		$this->assertSame(['index_php'], $this->serverData()['proposedProblems']);
	}

	public function testWithoutOverwriteCliUrlTheAddressOfTheRequestIsProposed(): void {
		$this->systemValues(['htaccess.IgnoreFrontController' => true]);
		$this->proposed = ['address' => 'https://cloud.example', 'from' => 'request'];
		$this->configService->method('getCloudUrl')->willThrowException(new SocialAppConfigException());
		$this->groupManager->method('isAdmin')->willReturn(true);

		$this->controller()->navigate();

		$this->assertSame('https://cloud.example', $this->serverData()['proposedCloudAddress']);
		$this->assertSame('request', $this->serverData()['proposedFrom']);
		$this->assertSame([], $this->serverData()['proposedProblems']);
	}

	public function testTheSetupPageRendersBeforeAnyAddressExists(): void {
		$this->systemValues([]);
		$this->configService->method('getCloudUrl')->willThrowException(new SocialAppConfigException());
		$this->configService->method('getSocialAddress')->willThrowException(new SocialAppConfigException());
		$this->groupManager->method('isAdmin')->willReturn(true);

		$this->assertInstanceOf(TemplateResponse::class, $this->controller()->navigate());
		$this->assertSame('', $this->serverData()['socialAddress']);
	}

	public function testNavigateShowsTheSetupPageToAdminsWhenNothingIsConfigured(): void {
		$this->systemValues([]);
		$this->configService->method('getCloudUrl')->willThrowException(new SocialAppConfigException());
		$this->groupManager->method('isAdmin')->willReturn(true);
		$this->accountService->expects($this->never())->method('createActor');
		$this->checkService->expects($this->never())->method('checkDefault');

		$response = $this->controller()->navigate();

		$this->assertInstanceOf(TemplateResponse::class, $response);
		$this->assertTrue($this->serverData()['setup']);
		$this->assertTrue($this->serverData()['isAdmin']);
		$this->assertArrayNotHasKey('cloudAddress', $this->serverData());
	}

	/**
	 * The setup form and the page after it read `checks.success`; without the
	 * key the form threw while rendering and the administrator got a blank page.
	 */
	public function testTheSetupPageCarriesChecksWithoutProbingAnything(): void {
		$this->systemValues([]);
		$this->configService->method('getCloudUrl')->willThrowException(new SocialAppConfigException());
		$this->groupManager->method('isAdmin')->willReturn(true);
		$this->checkService->expects($this->never())->method('checkDefault');
		$this->checkService->method('cloudAddresses')->willReturn(['configured' => '', 'expected' => '']);

		$this->controller()->navigate();

		$this->assertSame([
			'success' => true,
			'checks' => [],
			'addresses' => ['configured' => '', 'expected' => ''],
			'clientApi' => [],
		], $this->serverData()['checks']);
	}

	public function testTheAddressCannotBeSetThroughTheQueryString(): void {
		$this->systemValues([]);
		$this->configService->method('getCloudUrl')->willThrowException(new SocialAppConfigException());
		$this->groupManager->method('isAdmin')->willReturn(true);
		$this->request->method('getParam')->willReturn('https://evil.example');
		$this->configService->expects($this->never())->method('setCloudUrl');

		$this->controller()->navigate();

		$this->assertTrue($this->serverData()['setup']);
	}

	public function testNavigateContinuesForNonAdminsWhenSetupIsMissing(): void {
		$this->systemValues([]);
		$this->configService->method('getCloudUrl')->willThrowException(new SocialAppConfigException());
		$this->configService->method('getSocialUrl')->willReturn('x');
		$this->groupManager->method('isAdmin')->willReturn(false);
		$this->configService->expects($this->never())->method('setCloudUrl');
		$this->existingActor();

		$response = $this->controller()->navigate();

		$this->assertInstanceOf(TemplateResponse::class, $response);
		$this->assertTrue($this->serverData()['setup']);
		$this->assertArrayNotHasKey('proposedCloudAddress', $this->serverData());
	}

	/** The person is told to ask an administrator; the administrators are told too. */
	public function testANonAdminOnAnUnconfiguredInstanceNotifiesTheAdministrators(): void {
		$this->systemValues([]);
		$this->configService->method('getCloudUrl')->willThrowException(new SocialAppConfigException());
		$this->groupManager->method('isAdmin')->willReturn(false);
		$notifications = $this->createMock(\OCA\Social\Service\SetupNotificationService::class);
		$notifications->expects($this->once())->method('notifyAdminsOnce');

		$this->controller('alice', null, $notifications)->navigate();
	}

	public function testAnAdminOnAnUnconfiguredInstanceNotifiesNobody(): void {
		$this->systemValues([]);
		$this->configService->method('getCloudUrl')->willThrowException(new SocialAppConfigException());
		$this->groupManager->method('isAdmin')->willReturn(true);
		$notifications = $this->createMock(\OCA\Social\Service\SetupNotificationService::class);
		$notifications->expects($this->never())->method('notifyAdminsOnce');

		$this->controller('alice', null, $notifications)->navigate();
	}

	public function testNavigateInitialisesTheSocialUrlWhenMissing(): void {
		$this->systemValues([]);
		$this->configService->method('getCloudUrl')->willReturn('https://cloud.example');
		$this->configService->method('getSocialUrl')->willThrowException(new SocialAppConfigException());
		$this->configService->expects($this->once())->method('setSocialUrl');
		$this->existingActor();

		$this->controller()->navigate();
	}

	public function testNavigateSurvivesActorCreationConfigErrors(): void {
		$this->systemValues([]);
		$this->configuredCloud();
		$this->accountService->method('createActor')->willThrowException(new SocialAppConfigException());

		$this->assertInstanceOf(TemplateResponse::class, $this->controller()->navigate());
		$this->assertFalse($this->serverData()['firstrun']);
	}

	public function testTimelineAndAccountRenderTheSamePage(): void {
		$this->systemValues([]);
		$this->configuredCloud();
		$this->existingActor();

		$this->assertSame('main', $this->controller()->timeline('home')->getTemplateName());
		$this->assertSame('main', $this->controller()->account('alice')->getTemplateName());
	}

	/**
	 * The client-side router owns these paths; the server has to answer them
	 * too, or reloading or bookmarking one is a 404. `/search` was missing,
	 * so a reload of a search — or a search somebody sent — was one.
	 *
	 * @return iterable<string, array{string}>
	 */
	public static function clientSidePaths(): iterable {
		yield 'follow requests' => ['/follow_requests', 'personal'];
		yield 'blocked' => ['/blocked', 'personal'];
		yield 'discover' => ['/discover', 'navigate'];
		yield 'migration' => ['/migration', 'personal'];
		yield 'moving in' => ['/switch', 'personal'];
		yield 'statistics' => ['/statistics', 'personal'];
		yield 'settings' => ['/settings', 'personal'];
		yield 'about' => ['/about', 'navigate'];
		yield 'shorts' => ['/shorts', 'navigate'];
		yield 'the earlier address of shorts' => ['/reels', 'navigate'];
		yield 'search' => ['/search', 'navigate'];
		yield 'search with a term' => ['/search/{term}', 'navigate'];
	}

	#[DataProvider('clientSidePaths')]
	public function testTheServerAnswersEveryPathTheClientSideRouterOwns(string $path, string $method): void {
		$routes = $this->routesOf($method);

		$this->assertContains($path, array_keys($routes), $path . ' is not a route of ' . $method . '()');
		$this->assertSame('GET', $routes[$path]->getVerb());
	}

	/**
	 * Settings, statistics, moving an account, follow requests and blocks are
	 * the reader's own: their route is no public page, so Nextcloud sends a
	 * visitor to its login before the page is built. The app's other pages
	 * stay public, for a visitor reading this instance's public posts.
	 */
	public function testThePersonalPagesAreNoPublicPagesAndTheOthersAre(): void {
		$personal = new \ReflectionMethod(NavigationController::class, 'personal');
		$this->assertSame([], $personal->getAttributes(PublicPage::class), 'personal() is a public page');
		$this->assertSame(
			['/blocked', '/follow_requests', '/migration', '/settings', '/statistics', '/switch'],
			self::sorted(array_keys($this->routesOf('personal')))
		);

		foreach (['navigate', 'timeline'] as $method) {
			$this->assertNotSame([], (new \ReflectionMethod(NavigationController::class, $method))->getAttributes(PublicPage::class), $method);
		}
	}

	/** @param string[] $values */
	private static function sorted(array $values): array {
		sort($values);

		return $values;
	}

	public function testEveryRouteOfNavigateHasANameOfItsOwn(): void {
		// a route is keyed by controller, method and postfix: two without one
		// would leave only the last registered
		foreach (['navigate', 'personal'] as $method) {
			$postfixes = array_map(
				static fn (FrontpageRoute $route): string => (string)$route->getPostfix(),
				array_values($this->routesOf($method))
			);

			$this->assertSame(count($postfixes), count(array_unique($postfixes)), $method);
		}
	}

	/** @return array<string, FrontpageRoute> the routes of a method, by url */
	private function routesOf(string $method): array {
		$routes = [];
		foreach ((new \ReflectionMethod(NavigationController::class, $method))->getAttributes(FrontpageRoute::class) as $attribute) {
			$route = $attribute->newInstance();
			$routes[$route->getUrl()] = $route;
		}

		return $routes;
	}

	// documents

	private function cachedFile(string $method, string $mime, ?bool $public): ISimpleFile {
		$file = $this->createMock(ISimpleFile::class);
		$file->method('getName')->willReturn('doc');
		$this->documentService->expects($this->once())->method($method)
			->willReturnCallback(function (string $id, string &$mimeType, bool $isPublic = false) use ($file, $mime, $public): ISimpleFile {
				$this->assertSame('doc-1', $id);
				if ($public !== null) {
					$this->assertSame($public, $isPublic);
				}
				$mimeType = $mime;

				return $file;
			});

		return $file;
	}

	/**
	 * The viewer-scoped variant: the id alone says nothing about who may read
	 * the document, so these take the asking actor as well.
	 */
	private function cachedFileAsViewer(string $method, string $mime, ?Person $viewer): ISimpleFile {
		$file = $this->createMock(ISimpleFile::class);
		$file->method('getName')->willReturn('doc');
		$this->documentService->expects($this->once())->method($method)
			->willReturnCallback(function (string $id, ?Person $asked, string &$mimeType) use ($file, $mime, $viewer): ISimpleFile {
				$this->assertSame('doc-1', $id);
				$this->assertSame($viewer, $asked);
				$mimeType = $mime;

				return $file;
			});

		return $file;
	}

	/** `Response::cacheFor()` reads the clock out of the container. */
	private function publicClock(): void {
		\OC::$server->register(
			\OCP\AppFramework\Utility\ITimeFactory::class,
			$this->createStub(\OCP\AppFramework\Utility\ITimeFactory::class)
		);
	}

	private function assertServes(FileDisplayResponse|DataResponse $response, string $mime): void {
		$this->assertInstanceOf(FileDisplayResponse::class, $response);
		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame($mime, $response->getHeaders()['Content-Type']);
	}

	public function testDocumentGetServesTheCachedDocumentToItsViewer(): void {
		$viewer = $this->createStub(Person::class);
		$this->accountService->method('getActorFromUserId')->with('alice')->willReturn($viewer);
		$this->cachedFileAsViewer('getFromCacheAsViewer', 'image/jpeg', $viewer);

		$this->assertServes($this->controller()->documentGet('doc-1'), 'image/jpeg');
	}

	public function testDocumentGetAsksAsNobodyWhenThereIsNoSession(): void {
		$this->cachedFileAsViewer('getFromCacheAsViewer', 'image/jpeg', null);

		$this->assertServes($this->controller(null)->documentGet('doc-1'), 'image/jpeg');
	}

	public function testDocumentGetAsksAsNobodyWhenTheSessionHasNoSocialAccount(): void {
		$this->accountService->method('getActorFromUserId')
			->willThrowException(new AccountDoesNotExistException());
		$this->cachedFileAsViewer('getFromCacheAsViewer', 'image/jpeg', null);

		$this->assertServes($this->controller()->documentGet('doc-1'), 'image/jpeg');
	}

	public function testDocumentGetPublicOnlyServesPublicDocuments(): void {
		$this->publicClock();
		$this->cachedFile('getFromCache', 'image/png', true);

		$this->assertServes($this->controller(null)->documentGetPublic('doc-1'), 'image/png');
	}

	/** @return iterable<string, array{string}> */
	public static function fileMimes(): iterable {
		foreach (CacheDocumentService::DOCUMENT_MIME_TYPES as $mime) {
			yield $mime => [$mime];
		}
	}

	/**
	 * A text, Markdown, CSV, PDF, zip or office file is somebody else's
	 * bytes on this server's origin: a download, sandboxed should a browser
	 * open it anyway, never a page.
	 */
	#[DataProvider('fileMimes')]
	public function testAPublicFileIsASandboxedDownload(string $mime): void {
		$this->publicClock();
		$this->cachedFile('getFromCache', $mime, true);

		$headers = $this->controller(null)->documentGetPublic('doc-1')->getHeaders();

		$this->assertSame('attachment', $headers['Content-Disposition']);
		$this->assertSame("sandbox; default-src 'none'", $headers['Content-Security-Policy']);
		$this->assertSame('nosniff', $headers['X-Content-Type-Options']);
	}

	public function testAFileShownToItsViewerIsASandboxedDownloadToo(): void {
		$this->cachedFileAsViewer('getFromCacheAsViewer', 'text/markdown', null);

		$headers = $this->controller(null)->documentGet('doc-1')->getHeaders();

		$this->assertSame('attachment', $headers['Content-Disposition']);
		$this->assertStringStartsWith('sandbox', $headers['Content-Security-Policy']);
	}

	public function testAPublicPictureStaysInline(): void {
		$this->publicClock();
		$this->cachedFile('getFromCache', 'image/png', true);

		$headers = $this->controller(null)->documentGetPublic('doc-1')->getHeaders();

		$this->assertStringStartsWith('inline', $headers['Content-Disposition']);
		$this->assertStringNotContainsString('sandbox', $headers['Content-Security-Policy']);
		$this->assertSame('nosniff', $headers['X-Content-Type-Options']);
	}

	/**
	 * These two routes serve every avatar and every attachment on a public
	 * page and said nothing about caching, so a browser asked this server for
	 * the same forty pictures on every page load.
	 */
	public function testAPublicPictureMayBeKeptForADay(): void {
		$this->publicClock();
		$this->cachedFile('getFromCache', 'image/png', true);

		$headers = $this->controller(null)->documentGetPublic('doc-1')->getHeaders();

		$this->assertSame('public, max-age=86400, must-revalidate', $headers['Cache-Control']);
	}

	/**
	 * Not immutable: a remote avatar is the bytes at somebody else's URL and a
	 * peer may replace them, so an immutable year would mean a profile picture
	 * that changed today still being drawn next spring.
	 */
	public function testAPublicPictureIsNotCalledImmutable(): void {
		$this->publicClock();
		$this->cachedFile('getResizedFromCache', 'image/gif', true);

		$headers = $this->controller(null)->resizedGetPublic('doc-1')->getHeaders();

		$this->assertStringNotContainsString('immutable', $headers['Cache-Control']);
	}

	public function testResizedGetServesTheResizedCopyToItsViewer(): void {
		$viewer = $this->createStub(Person::class);
		$this->accountService->method('getActorFromUserId')->with('alice')->willReturn($viewer);
		$this->cachedFileAsViewer('getResizedFromCacheAsViewer', 'image/webp', $viewer);

		$this->assertServes($this->controller()->resizedGet('doc-1'), 'image/webp');
	}

	public function testResizedGetPublicOnlyServesPublicDocuments(): void {
		$this->publicClock();
		$this->cachedFile('getResizedFromCache', 'image/gif', true);

		$this->assertServes($this->controller(null)->resizedGetPublic('doc-1'), 'image/gif');
	}

	/** @return iterable<string, array{string, string}> */
	public static function documentEndpoints(): iterable {
		yield 'documentGet' => ['documentGet', 'getFromCacheAsViewer'];
		yield 'documentGetPublic' => ['documentGetPublic', 'getFromCache'];
		yield 'resizedGet' => ['resizedGet', 'getResizedFromCacheAsViewer'];
		yield 'resizedGetPublic' => ['resizedGetPublic', 'getResizedFromCache'];
	}

	#[DataProvider('documentEndpoints')]
	public function testMissingDocumentsAnswerNotFound(string $action, string $method): void {
		$this->documentService->method($method)->willThrowException(new CacheDocumentDoesNotExistException('missing'));

		$response = $this->controller()->$action('doc-404');

		$this->assertInstanceOf(DataResponse::class, $response);
		// a stale link to a document is the caller's, not this server's
		$this->assertSame(Http::STATUS_NOT_FOUND, $response->getStatus());
		$this->assertSame(-1, $response->getData()['status']);
		$this->assertSame('request failed', $response->getData()['error']);
		$this->assertArrayNotHasKey('exception', $response->getData(), 'internals must not leak');
	}
	// --- the first screenful ------------------------------------------------

	/**
	 * Without this the first screen is a staircase: fetch 290 KB of
	 * JavaScript, mount, and only *then* ask the server for the posts — a
	 * second round trip and a full Nextcloud boot before anything a person
	 * came to read is on screen.
	 */
	public function testTheHomePageIsHandedItsFirstScreenful(): void {
		$this->systemValues([]);
		$this->configuredCloud();
		$this->existingActor();
		$posts = [$this->createMock(\OCA\Social\Model\ActivityPub\Stream::class)];
		$this->streamService->method('getTimeline')->willReturn($posts);

		$this->controller()->navigate();

		$this->assertSame($posts, $this->states['social']['firstPage'] ?? null);
	}

	/**
	 * The one screenful handed to the page used to be the only place in the app
	 * where a word the reader had muted came back — and the first thing they
	 * saw. The API route filters the page it answers with; so does this.
	 */
	public function testTheSeededScreenfulIsFilteredTheWayTheApiFiltersIt(): void {
		$this->systemValues([]);
		$this->configuredCloud();
		$this->existingActor();
		$kept = ['id' => '2'];
		$this->streamService->method('getTimeline')->willReturn([
			$this->createMock(\OCA\Social\Model\ActivityPub\Stream::class),
			$this->createMock(\OCA\Social\Model\ActivityPub\Stream::class),
		]);

		$filterService = $this->createMock(\OCA\Social\Service\FilterService::class);
		$filterService->expects($this->once())
			->method('apply')
			->with($this->anything(), \OCA\Social\Model\Client\Filter::CONTEXT_HOME, $this->anything())
			->willReturn([$kept]);
		$this->filterService = $filterService;

		$this->controller()->navigate();

		$this->assertSame([$kept], $this->states['social']['firstPage'] ?? null);
	}

	/** What the API leaves out of home, the first page leaves out too: the lists' members included. */
	public function testTheSeededScreenfulIsReadWithTheReadersFeedRules(): void {
		$this->systemValues([]);
		$this->configuredCloud();
		$this->existingActor();
		$rules = new \OCA\Social\Model\Client\Options\FeedRules(true, ['https://remote.example/users/news']);
		$this->feedDisplayService->method('rulesFor')->willReturnCallback(
			static fn (string $probe) => $probe === \OCA\Social\Model\Client\Options\ProbeOptions::HOME ? $rules : null
		);
		$asked = null;
		$this->streamService->method('getTimeline')->willReturnCallback(static function (\OCA\Social\Model\Client\Options\ProbeOptions $options) use (&$asked): array {
			$asked = $options->getFeedRules();

			return [];
		});

		$this->controller()->navigate();

		$this->assertSame($rules, $asked);
	}

	/**
	 * Seeding a profile or a hashtag page would be seeding whatever happened
	 * to be in the URL.
	 */
	public function testOnlyTheHomeTimelineIsSeeded(): void {
		$this->systemValues([]);
		$this->configuredCloud();
		$this->existingActor();
		$this->streamService->expects($this->never())->method('getTimeline');

		$this->controller()->navigate('profile/alice');

		$this->assertNull($this->states['social']['firstPage'] ?? null);
	}

	/** A page the server could not build asks, which is what it did before. */
	public function testAFailureToBuildItLeavesThePageToAsk(): void {
		$this->systemValues([]);
		$this->configuredCloud();
		$this->existingActor();
		$this->streamService->method('getTimeline')
			->willThrowException(new \Exception('no'));

		$this->controller()->navigate();

		$this->assertNull($this->states['social']['firstPage'] ?? null);
	}
}
