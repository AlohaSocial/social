<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\SetupChecks;

use OCA\Social\AlohaDirectory\DirectoryParticipation;
use OCA\Social\Cron\BackfillWatch;
use OCA\Social\Cron\Queue;
use OCA\Social\Db\ActorsRequest;
use OCA\Social\Db\SearchTermsRequest;
use OCA\Social\Db\StreamRequest;
use OCA\Social\Model\ActivityPub\Actor\Person;
use OCA\Social\Service\AboutService;
use OCA\Social\Service\CheckService;
use OCA\Social\Service\ConfigService;
use OCA\Social\Service\DurableCache;
use OCA\Social\Service\FederationHealthService;
use OCA\Social\Service\IndexService;
use OCA\Social\Service\VideoTranscodeService;
use OCA\Social\SetupChecks\AlohaDirectoryListing;
use OCA\Social\SetupChecks\BlueskyReady;
use OCA\Social\SetupChecks\ClientApiAtRoot;
use OCA\Social\SetupChecks\CloudAddressMatches;
use OCA\Social\SetupChecks\CronRanRecently;
use OCA\Social\SetupChecks\Docs;
use OCA\Social\SetupChecks\IndexRepairsComplete;
use OCA\Social\SetupChecks\InternationalDomainsResolve;
use OCA\Social\SetupChecks\MemcacheConfigured;
use OCA\Social\SetupChecks\OutboundQueueNotStuck;
use OCA\Social\SetupChecks\ProxyForwardsTheScheme;
use OCA\Social\SetupChecks\PublicReady;
use OCA\Social\SetupChecks\ReachableByStrictPeers;
use OCA\Social\SetupChecks\RetentionBoundsTheTables;
use OCA\Social\SetupChecks\UploadLimitsAgree;
use OCA\Social\SetupChecks\VideoConverter;
use OCA\Social\SetupChecks\WebFingerReachable;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJob;
use OCP\BackgroundJob\IJobList;
use OCP\IAppConfig;
use OCP\ICacheFactory;
use OCP\IL10N;
use OCP\ServerVersion;
use OCP\SetupCheck\SetupResult;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;

/**
 * The checks Administration → Overview shows.
 *
 * Each of them is the only thing that says a particular kind of breakage has
 * happened: an administrator who never opens Social used to find out that
 * nobody could follow anyone here when a user asked. What the tests pin is
 * that a healthy instance is quiet, that a broken one is not, and that the
 * severity matches how broken it is — a warning an administrator learns to
 * ignore is worse than no check.
 */
#[AllowMockObjectsWithoutExpectations]
class SetupChecksTest extends TestCase {
	private IL10N|Stub $l10n;

	protected function setUp(): void {
		$this->l10n = $this->createStub(IL10N::class);
		// positional, like the real one: the address check names the same
		// address twice and a stub that could not would hide it
		$this->l10n->method('t')->willReturnCallback(
			static fn (string $text, array $parameters = []): string
				=> $parameters === [] ? $text : vsprintf($text, $parameters)
		);
		$this->l10n->method('n')->willReturnCallback(
			static fn (string $singular, string $plural, int $count): string
				=> str_replace('%n', (string)$count, $count === 1 ? $singular : $plural)
		);
	}

	private function checkService(): CheckService|MockObject {
		return $this->createMock(CheckService::class);
	}

	private function actor(string $username): Person {
		$actor = new Person();
		$actor->setPreferredUsername($username);

		return $actor;
	}

	public function testWebFingerIsProbedForAnAccountThatExistsRatherThanForTheAdministrator(): void {
		// the administrator may never have opened Social, and a probe for an
		// account that does not exist answers 404 whatever the redirects do
		$actorsRequest = $this->createStub(ActorsRequest::class);
		$actorsRequest->method('getAny')->willReturn($this->actor('alice'));

		$checkService = $this->checkService();
		$checkService->expects($this->once())->method('checkWellKnown')
			->with('alice')->willReturn(true);
		$checkService->method('checkAccountDomain')->willReturn(true);

		$result = (new WebFingerReachable($this->l10n, $checkService, $actorsRequest))->run();

		$this->assertSame(SetupResult::SUCCESS, $result->getSeverity());
	}

	public function testAnInstanceMastodonAppsCanReachIsQuiet(): void {
		$checkService = $this->checkService();
		$checkService->expects($this->once())->method('checkClientApiRoot')->willReturn(true);

		$result = (new ClientApiAtRoot($this->l10n, $checkService))->run();

		$this->assertSame(SetupResult::SUCCESS, $result->getSeverity());
	}

	public function testAnInstanceNoMastodonAppCanAddIsAWarning(): void {
		// a warning, not an error: the web interface and federation both work
		// without the root rules, so this is not a broken instance
		$checkService = $this->checkService();
		$checkService->method('checkClientApiRoot')->willReturn(false);

		$result = (new ClientApiAtRoot($this->l10n, $checkService))->run();

		$this->assertSame(SetupResult::WARNING, $result->getSeverity());
		$this->assertStringContainsString('/api/v1/instance', (string)$result->getDescription());
		$this->assertSame(ClientApiAtRoot::DOC, $result->getLinkToDoc());
	}

	/** AIO included: no rules are needed there either. */
	public function testANextcloudThatAnswersAppsItselfAsksForNoRules(): void {
		$reason = 'status';
		$checkService = $this->checkService();
		$checkService->method('checkClientApiRoot')->willReturn(false);
		$checkService->method('serverRoutesAtRoot')->willReturn(true);
		$checkService->method('isAllInOne')->willReturn(true);
		$checkService->method('clientApiDiagnosis')->willReturnCallback(static function () use (&$reason): array {
			return [['base' => 'https://cloud.example', 'status' => 404, 'reason' => $reason]];
		});
		$check = new ClientApiAtRoot($this->l10n, $checkService);

		$result = $check->run();
		$this->assertSame(SetupResult::WARNING, $result->getSeverity());
		$this->assertStringContainsString('pretty URLs', (string)$result->getDescription());
		$this->assertSame(ClientApiAtRoot::DOC_PRETTY_URLS, $result->getLinkToDoc());

		foreach (['unreachable', 'certificate'] as $reason) {
			$this->assertStringContainsString('could not connect to https://cloud.example', (string)$check->run()->getDescription());
		}
	}

	/** Pretty URLs are on already, so turning them on is no advice. */
	public function testSomethingInFrontOfANextcloudThatNeedsNoRulesIsNamed(): void {
		$checkService = $this->checkService();
		$checkService->method('checkClientApiRoot')->willReturn(false);
		$checkService->method('serverRoutesAtRoot')->willReturn(true);
		$checkService->method('serverAnswersAtRoot')->willReturn(true);
		$checkService->method('clientApiDiagnosis')->willReturn([['base' => 'https://cloud.example', 'status' => 404, 'reason' => 'status']]);

		$description = (string)(new ClientApiAtRoot($this->l10n, $checkService))->run()->getDescription();

		$this->assertStringContainsString('https://cloud.example/api/v1/instance answered 404', $description);
		$this->assertStringContainsString('in front of Nextcloud', $description);
		$this->assertStringNotContainsString('pretty URLs', $description);
	}

	public function testNextcloudAioIsSentToItsOwnRules(): void {
		$checkService = $this->checkService();
		$checkService->method('checkClientApiRoot')->willReturn(false);
		$checkService->method('isAllInOne')->willReturn(true);

		$result = (new ClientApiAtRoot($this->l10n, $checkService))->run();

		$this->assertSame(SetupResult::WARNING, $result->getSeverity());
		$this->assertSame(ClientApiAtRoot::DOC_AIO, $result->getLinkToDoc());
	}

	/**
	 * Invisible from inside: the app answers, the routes work, and the
	 * addresses in the answers are wrong. It took a web server's access log to
	 * find, which is the argument for a check saying it.
	 */
	public function testAProxyThatDropsTheSchemeIsAWarning(): void {
		$checkService = $this->checkService();
		$checkService->method('clientApiSchemeIsWrong')->willReturn(true);

		$result = (new ProxyForwardsTheScheme($this->l10n, $checkService))->run();

		$this->assertSame(SetupResult::WARNING, $result->getSeverity());
		$this->assertStringContainsString('X-Forwarded-Proto', (string)$result->getDescription());
	}

	public function testNothingIsSaidWhileTheSchemeSurvivesTheProxy(): void {
		$checkService = $this->checkService();
		$checkService->method('clientApiSchemeIsWrong')->willReturn(false);

		$this->assertSame(
			SetupResult::SUCCESS,
			(new ProxyForwardsTheScheme($this->l10n, $checkService))->run()->getSeverity()
		);
	}

	public function testAnInstanceNobodyCanBeFoundOnIsAnError(): void {
		$actorsRequest = $this->createStub(ActorsRequest::class);
		$actorsRequest->method('getAny')->willReturn($this->actor('alice'));

		$checkService = $this->checkService();
		$checkService->method('checkWellKnown')->willReturn(false);

		$result = (new WebFingerReachable($this->l10n, $checkService, $actorsRequest))->run();

		$this->assertSame(SetupResult::ERROR, $result->getSeverity());
		$this->assertStringContainsString('@alice', (string)$result->getDescription());
		$this->assertSame(WebFingerReachable::DOC, $result->getLinkToDoc());
	}

	/** Nextcloud answers, but other servers ask the domain the accounts are named after. */
	public function testAnAccountDomainThatDoesNotAnswerIsAWarningThatNamesIt(): void {
		$actorsRequest = $this->createStub(ActorsRequest::class);
		$actorsRequest->method('getAny')->willReturn($this->actor('alice'));

		$checkService = $this->checkService();
		$checkService->method('checkWellKnown')->willReturn(true);
		$checkService->method('checkAccountDomain')->willReturn(false);
		$checkService->method('separateAccountDomain')->willReturn('example.org');

		$result = (new WebFingerReachable($this->l10n, $checkService, $actorsRequest))->run();

		$this->assertSame(SetupResult::WARNING, $result->getSeverity());
		$this->assertStringContainsString('@alice@example.org', (string)$result->getDescription());
		$this->assertSame(WebFingerReachable::DOC_DOMAIN, $result->getLinkToDoc());
	}

	public function testAnAppNobodyHasOpenedYetIsNotProbedAtAll(): void {
		$actorsRequest = $this->createStub(ActorsRequest::class);
		$actorsRequest->method('getAny')->willReturn(null);

		$checkService = $this->checkService();
		$checkService->expects($this->never())->method('checkWellKnown');

		$result = (new WebFingerReachable($this->l10n, $checkService, $actorsRequest))->run();

		$this->assertSame(SetupResult::INFO, $result->getSeverity());
	}

	/** A database that will not answer is not a failing WebFinger. */
	public function testALookupFailureIsNotReportedAsAnUnreachableInstance(): void {
		$actorsRequest = $this->createStub(ActorsRequest::class);
		$actorsRequest->method('getAny')->willThrowException(new \RuntimeException('no database'));

		$result = (new WebFingerReachable($this->l10n, $this->checkService(), $actorsRequest))->run();

		$this->assertSame(SetupResult::INFO, $result->getSeverity());
	}

	public function testAnAddressThatStillMatchesTheServerIsQuiet(): void {
		$checkService = $this->checkService();
		$checkService->method('cloudAddresses')->willReturn([
			'configured' => 'https://cloud.example', 'expected' => 'https://cloud.example',
		]);
		$checkService->method('checkCloudAddress')->willReturn(true);
		$checkService->method('checkSocialUrl')->willReturn(true);

		$result = (new CloudAddressMatches($this->l10n, $checkService))->run();

		$this->assertSame(SetupResult::SUCCESS, $result->getSeverity());
	}

	/**
	 * The cloud address is right and the ids are not: `social_url` came from
	 * the first request's host. Nothing compared the two.
	 */
	public function testIdsMintedFromAnotherAddressAreAnErrorThatNamesBoth(): void {
		$checkService = $this->checkService();
		$checkService->method('cloudAddresses')->willReturn([
			'configured' => 'https://cloud.example/index.php', 'expected' => 'https://cloud.example/index.php',
		]);
		$checkService->method('configuredSocialUrl')->willReturn('http://internal:8080/index.php/apps/social/');
		$checkService->method('checkCloudAddress')->willReturn(true);
		$checkService->method('checkSocialUrl')->willReturn(false);

		$result = (new CloudAddressMatches($this->l10n, $checkService))->run();
		$description = (string)$result->getDescription();

		$this->assertSame(SetupResult::ERROR, $result->getSeverity());
		$this->assertStringContainsString('http://internal:8080/index.php/apps/social/', $description);
		$this->assertStringContainsString('occ config:app:delete social social_url', $description);
		$this->assertStringContainsString('occ social:reset --uri=https://cloud.example/index.php', $description);
	}

	/**
	 * The one failure that cannot be corrected, only decided about: the stored
	 * address is inside every id already federated.
	 */
	public function testARenamedServerIsAnErrorThatNamesBothAddressesAndTheWayOut(): void {
		$checkService = $this->checkService();
		$checkService->method('cloudAddresses')->willReturn([
			'configured' => 'https://old.example', 'expected' => 'https://new.example',
		]);
		$checkService->method('checkCloudAddress')->willReturn(false);

		$result = (new CloudAddressMatches($this->l10n, $checkService))->run();
		$description = (string)$result->getDescription();

		$this->assertSame(SetupResult::ERROR, $result->getSeverity());
		$this->assertStringContainsString('https://old.example', $description);
		$this->assertStringContainsString('https://new.example', $description);
		$this->assertStringContainsString('occ social:reset --uri=https://new.example', $description);
	}

	public function testAnAppThatHasNeverBeenOpenedIsNotADisagreement(): void {
		$checkService = $this->checkService();
		$checkService->method('cloudAddresses')->willReturn(['configured' => '', 'expected' => 'https://cloud.example']);

		$result = (new CloudAddressMatches($this->l10n, $checkService))->run();

		$this->assertSame(SetupResult::INFO, $result->getSeverity());
	}

	public function testAServerThatDeclaresNoUrlIsAWarningRatherThanAMismatch(): void {
		$checkService = $this->checkService();
		$checkService->method('cloudAddresses')->willReturn(['configured' => 'https://cloud.example', 'expected' => '']);

		$result = (new CloudAddressMatches($this->l10n, $checkService))->run();

		$this->assertSame(SetupResult::WARNING, $result->getSeverity());
		$this->assertStringContainsString('overwrite.cli.url', (string)$result->getDescription());
	}

	private function cron(int $lastRun, int $now = 1_757_548_800, int $registered = 0, string $mode = 'cron'): CronRanRecently {
		$job = $this->createStub(IJob::class);
		$job->method('getId')->willReturn('42');
		$job->method('getLastRun')->willReturn($lastRun);
		$jobList = $this->createMock(IJobList::class);
		$jobList->method('getJobs')->with(Queue::class, 1, 0)->willReturn($lastRun < 0 ? [] : [$job]);
		$jobList->method('getDetailsById')->willReturnMap([['42', ['last_checked' => (string)$registered]]]);

		$timeFactory = $this->createStub(ITimeFactory::class);
		$timeFactory->method('getTime')->willReturn($now);

		$appConfig = $this->createStub(IAppConfig::class);
		$appConfig->method('getValueString')->willReturnMap([['core', 'backgroundjobs_mode', 'ajax', false, $mode]]);

		return new CronRanRecently($this->l10n, $jobList, $timeFactory, $appConfig);
	}

	/** A busy hour looks fine with AJAX; the night after it does not. */
	#[TestWith(['ajax', 'AJAX'])]
	#[TestWith(['webcron', 'Webcron'])]
	public function testJobsRunFromWebRequestsAreAWarningEvenWhenOneJustRan(string $mode, string $name): void {
		$check = $this->cron(1_757_548_800 - 600, mode: $mode);

		$this->assertSame(SetupResult::WARNING, $check->run()->getSeverity());
		$this->assertStringContainsString('with ' . $name . ',', (string)$check->run()->getDescription());
		$this->assertSame(SetupResult::SUCCESS, $check->delivery()->getSeverity(), 'moving here only asks whether jobs run');
	}

	public function testAMissingDeliveryJobIsSaidBeforeTheCronMode(): void {
		$this->assertSame(SetupResult::ERROR, $this->cron(-1, mode: 'ajax')->run()->getSeverity());
	}

	public function testADeliveryJobThatRanThisHourIsQuiet(): void {
		$result = $this->cron(1_757_548_800 - 600)->run();

		$this->assertSame(SetupResult::SUCCESS, $result->getSeverity());
		$this->assertStringContainsString('10 minutes ago', (string)$result->getDescription());
	}

	public function testADeliveryJobThatHasNotRunForHoursIsAWarning(): void {
		$result = $this->cron(1_757_548_800 - 7200)->run();

		$this->assertSame(SetupResult::WARNING, $result->getSeverity());
		$this->assertStringContainsString('120 minutes ago', (string)$result->getDescription());
	}

	/** Installing or updating the app registers the job with no last run. */
	public function testADeliveryJobRegisteredThisHourIsGivenTimeToRun(): void {
		$result = $this->cron(0, registered: 1_757_548_800 - 3600)->run();

		$this->assertSame(SetupResult::SUCCESS, $result->getSeverity());
	}

	public function testADeliveryJobThatHasNeverRunIsAWarningAboutCron(): void {
		$result = $this->cron(0, registered: 1_757_548_800 - 3601)->run();

		$this->assertSame(SetupResult::WARNING, $result->getSeverity());
		$this->assertStringContainsString('never run', (string)$result->getDescription());
	}

	/** Nothing this instance sends would ever leave, which is not a warning. */
	public function testADeliveryJobThatIsNotRegisteredAtAllIsAnError(): void {
		$result = $this->cron(-1)->run();

		$this->assertSame(SetupResult::ERROR, $result->getSeverity());
	}

	private function memcache(bool $available, bool $shared = true): MemcacheConfigured {
		$cacheFactory = $this->createStub(ICacheFactory::class);
		$cacheFactory->method('isAvailable')->willReturn($available);
		$durableCache = $this->createStub(DurableCache::class);
		$durableCache->method('isSharedMemcache')->willReturn($available && $shared);

		return new MemcacheConfigured($this->l10n, $cacheFactory, $durableCache);
	}

	public function testAnInstanceWithASharedMemcacheIsQuiet(): void {
		$this->assertSame(SetupResult::SUCCESS, $this->memcache(true)->run()->getSeverity());
	}

	/** Without a memcache the database does the work: slower, but nothing is off. */
	public function testNoMemcacheIsAWarningThatSaysWhatToConfigure(): void {
		$result = $this->memcache(false)->run();
		$description = (string)$result->getDescription();

		$this->assertSame(SetupResult::WARNING, $result->getSeverity());
		$this->assertStringContainsString('memcache.local', $description);
		$this->assertStringContainsString('uses the database instead', $description);
		// the breaker is in the database whether or not there is a memcache,
		// so the warning must not say it is off
		$this->assertStringNotContainsString('delivery breaker', $description);
	}

	/** APCu alone is per web server: fine for one, a budget per server for several. */
	public function testALocalMemcacheIsFineForOneWebServer(): void {
		$result = $this->memcache(true, false)->run();
		$description = (string)$result->getDescription();

		$this->assertSame(SetupResult::INFO, $result->getSeverity());
		$this->assertStringContainsString('single web server', $description);
		$this->assertStringContainsString('fine for a single web server', $description);
		$this->assertStringContainsString('memcache.distributed', $description);
	}

	private function queue(int $abandoned, int $stale): OutboundQueueNotStuck {
		$health = $this->createStub(FederationHealthService::class);
		$health->method('stuck')->willReturn(['abandoned' => $abandoned, 'stale' => $stale]);

		return new OutboundQueueNotStuck($this->l10n, $health);
	}

	public function testAQueueThatIsMovingIsQuiet(): void {
		$this->assertSame(SetupResult::SUCCESS, $this->queue(0, 0)->run()->getSeverity());
	}

	public function testBothKindsOfStuckDeliveryAreNamedSeparately(): void {
		$result = $this->queue(3, 1)->run();
		$description = (string)$result->getDescription();

		$this->assertSame(SetupResult::WARNING, $result->getSeverity());
		$this->assertStringContainsString('1 delivery has been waiting for more than a day', $description);
		$this->assertStringContainsString('3 deliveries failed after all retries', $description);
		$this->assertStringContainsString('Open "Deliveries" in the Aloha Social settings', $description);
	}

	public function testOnlyWhatIsActuallyStuckIsMentioned(): void {
		$description = (string)$this->queue(2, 0)->run()->getDescription();

		$this->assertStringNotContainsString('waiting for more than a day', $description);
		$this->assertStringContainsString('2 deliveries failed after all retries', $description);
	}

	// Social: table growth

	private function growth(int $retentionDays, int $posts, int $terms): RetentionBoundsTheTables {
		$config = $this->createStub(ConfigService::class);
		$config->method('getAppValueInt')->willReturnCallback(
			static fn (string $key): int => ($key === ConfigService::SOCIAL_RETENTION_DAYS) ? $retentionDays : 0
		);
		$streams = $this->createStub(StreamRequest::class);
		$streams->method('countPostsUpTo')->willReturnCallback(
			static fn (int $cap): int => min($posts, $cap)
		);
		$searchTerms = $this->createStub(SearchTermsRequest::class);
		$searchTerms->method('approximateCount')->willReturn($terms);

		return new RetentionBoundsTheTables($this->l10n, $config, $streams, $searchTerms);
	}

	public function testRetentionThatIsOnIsQuietWhateverTheSize(): void {
		$result = $this->growth(180, RetentionBoundsTheTables::POSTS + 1, RetentionBoundsTheTables::TERMS + 1)->run();

		$this->assertSame(SetupResult::SUCCESS, $result->getSeverity());
	}

	public function testASmallInstanceWithoutRetentionIsQuiet(): void {
		$this->assertSame(SetupResult::SUCCESS, $this->growth(0, 5000, 100000)->run()->getSeverity());
	}

	/**
	 * Nothing bounds the posts, their recipient rows or their words by
	 * default; the default stays, and an instance that has grown past the
	 * size where that starts to cost is told how to bound them.
	 */
	public function testALargeInstanceWithoutRetentionIsWarnedAndToldWhere(): void {
		$result = $this->growth(0, RetentionBoundsTheTables::POSTS + 10, 1000)->run();
		$description = (string)$result->getDescription();

		$this->assertSame(SetupResult::WARNING, $result->getSeverity());
		$this->assertStringContainsString('retention_days', $description);
		$this->assertSame(RetentionBoundsTheTables::DOC, $result->getLinkToDoc());
	}

	public function testAWordIndexPastItsSizeIsWarnedAboutToo(): void {
		$result = $this->growth(0, 1000, RetentionBoundsTheTables::TERMS + 1)->run();

		$this->assertSame(SetupResult::WARNING, $result->getSeverity());
	}

	// Social: index repairs

	/** @param string $pending the flag of a backfill that is not finished */
	private function repairs(int $timelines, int $search, string $pending = ''): IndexRepairsComplete {
		$config = $this->createStub(ConfigService::class);
		$config->method('getAppValue')->willReturnCallback(static fn (string $key): string => ($key === $pending) ? '' : '1');
		$config->method('getAppValueInt')->willReturnCallback(
			static fn (string $key): int => match ($key) {
				IndexService::SKIPPED_KEY => $timelines,
				SearchTermsRequest::SKIPPED => $search,
				default => 0,
			}
		);

		return new IndexRepairsComplete($this->l10n, $config);
	}

	public function testRepairsThatSkippedNothingAreQuiet(): void {
		$this->assertSame(SetupResult::SUCCESS, $this->repairs(0, 0)->run()->getSeverity());
	}

	public function testABackfillStillUnderWayIsMentioned(): void {
		foreach (BackfillWatch::FLAGS as $flag) {
			$result = $this->repairs(0, 0, $flag)->run();

			$this->assertSame(SetupResult::INFO, $result->getSeverity());
			$this->assertStringContainsString('in the background', (string)$result->getDescription());
		}
		$this->assertSame(SetupResult::WARNING, $this->repairs(1, 0, SearchTermsRequest::READY)->run()->getSeverity());
	}

	/**
	 * A skipped post is one no timeline or search finds, and until now the
	 * only trace of it was a warning in the log.
	 */
	public function testEachRepairThatSkippedPostsIsCountedSeparately(): void {
		$result = $this->repairs(2, 1)->run();
		$description = (string)$result->getDescription();

		$this->assertSame(SetupResult::WARNING, $result->getSeverity());
		$this->assertStringContainsString('2 posts could not be added to timelines and hashtags', $description);
		$this->assertStringContainsString('1 post could not be added to the content search', $description);
		$this->assertStringContainsString('skipping stream', $description);
		$this->assertSame(IndexRepairsComplete::DOC, $result->getLinkToDoc());
	}

	public function testOnlyTheRepairThatSkippedSomethingIsMentioned(): void {
		$description = (string)$this->repairs(0, 3)->run()->getDescription();

		$this->assertStringNotContainsString('timelines and hashtags', $description);
		$this->assertStringContainsString('3 posts could not be added to the content search', $description);
	}

	/**
	 * @param list<string> $missing what AboutService::missingBasics() names
	 */
	private function publicReady(bool $signUp, bool $federating, array $missing): SetupResult {
		$about = $this->createStub(AboutService::class);
		$about->method('isOpenForSignUp')->willReturn($signUp);
		$about->method('isFederating')->willReturn($federating);
		$about->method('missingBasics')->willReturn($missing);

		return (new PublicReady($this->l10n, $about))->run();
	}

	public function testAServerOpenForSignUpWithoutItsBasicsIsAWarningNamingThem(): void {
		$result = $this->publicReady(true, false, [AboutService::MISSING_CONTACT, AboutService::MISSING_LEGAL_NOTICE]);

		$this->assertSame(SetupResult::WARNING, $result->getSeverity());
		$this->assertSame(
			'People without a Nextcloud account can sign up here. They need to know who runs this server and what the rules are.'
			. ' No contact address or account is set. No legal notice link is set.'
			. ' Set the contact and the rules under Administration → Aloha Social → About this server.'
			. ' Set the privacy policy and legal notice links under Administration → Theming.',
			(string)$result->getDescription()
		);
		$this->assertSame(PublicReady::DOC, $result->getLinkToDoc());
	}

	public function testAFederatingServerWithoutItsBasicsIsInformation(): void {
		$result = $this->publicReady(false, true, [AboutService::MISSING_RULES, AboutService::MISSING_PRIVACY]);

		$this->assertSame(SetupResult::INFO, $result->getSeverity());
		$this->assertStringStartsWith('This server connects to other servers. People there need to know who runs it and what the rules are. No server rules are written. No privacy policy link is set.', (string)$result->getDescription());
	}

	/** only the place that holds what is missing is named */
	public function testOnlyTheThemingLinksMissingPointsOnlyToTheming(): void {
		$description = (string)$this->publicReady(true, false, [AboutService::MISSING_PRIVACY])->getDescription();

		$this->assertStringNotContainsString('About this server', $description);
		$this->assertStringEndsWith('Set the privacy policy and legal notice links under Administration → Theming.', $description);
	}

	public function testAServerWithItsBasicsOrFacingNobodyIsQuiet(): void {
		$this->assertSame(SetupResult::SUCCESS, $this->publicReady(true, true, [])->getSeverity());
		$this->assertSame(
			SetupResult::SUCCESS,
			$this->publicReady(false, false, [AboutService::MISSING_CONTACT])->getSeverity(),
			'a server that neither takes sign-ups nor federates has nobody to tell'
		);
	}

	/** @param list<int> $version as `OC_Version` has it, with the build number */
	#[\PHPUnit\Framework\Attributes\DataProvider('serverVersions')]
	public function testAServerThatCannotResolveInternationalNamesIsNamed(array $version, ?string $fixed): void {
		$serverVersion = $this->createStub(ServerVersion::class);
		$serverVersion->method('getVersion')->willReturn($version);

		$result = (new InternationalDomainsResolve($this->l10n, $serverVersion))->run();

		if ($fixed === null) {
			$this->assertSame(SetupResult::SUCCESS, $result->getSeverity());

			return;
		}
		$this->assertSame(SetupResult::INFO, $result->getSeverity());
		$this->assertStringContainsString('Nextcloud ' . $fixed . ' or later', (string)$result->getDescription());
		$this->assertSame(InternationalDomainsResolve::DOC, $result->getLinkToDoc());
	}

	/** @return array<string, array{list<int>, ?string}> */
	public static function serverVersions(): array {
		return [
			'34 before the fix' => [[34, 0, 7, 1], '34.0.8'],
			'34 with it' => [[34, 0, 8, 1], null],
			'35 before the fix' => [[35, 0, 4, 3], '35.0.5'],
			'35 with it' => [[35, 0, 5, 0], null],
			'a two-digit patch release' => [[35, 0, 10, 1], null],
			'36' => [[36, 0, 0, 1], null],
		];
	}

	/**
	 * A check nobody can act on is a check nobody reads twice, so each one
	 * links to the section of the guide that says what to do — and a section
	 * renamed without the constant is a link to nowhere, which nothing but
	 * this would catch.
	 */
	public function testEveryFailureSendsTheAdministratorSomewhereTheGuideExplainsIt(): void {
		$anchors = $this->anchorsOfTheGuide();

		foreach ([
			WebFingerReachable::DOC,
			ClientApiAtRoot::DOC_AIO,
			ClientApiAtRoot::DOC_PRETTY_URLS,
			CloudAddressMatches::DOC,
			CronRanRecently::DOC,
			OutboundQueueNotStuck::DOC,
			InternationalDomainsResolve::DOC,
			MemcacheConfigured::DOC,
			VideoConverter::DOC,
			AlohaDirectoryListing::DOC,
			BlueskyReady::DOC,
			IndexRepairsComplete::DOC,
			RetentionBoundsTheTables::DOC,
			PublicReady::DOC,
		] as $link) {
			$this->assertStringStartsWith(Docs::ADMIN_GUIDE . '#', $link);
			$anchor = substr($link, strlen(Docs::ADMIN_GUIDE) + 1);
			$this->assertContains($anchor, $anchors, $anchor . ' has no section in docs/Admin.md');
		}
	}

	private function directoryCheck(bool $takesPart, string $phase = DirectoryParticipation::PHASE_NONE, array $obstacles = []): SetupResult {
		$participation = $this->createStub(DirectoryParticipation::class);
		$participation->method('takesPart')->willReturn($takesPart);
		$participation->method('phase')->willReturn($phase);
		$participation->method('obstacles')->willReturn($obstacles);

		return (new AlohaDirectoryListing($this->l10n, $participation))->run();
	}

	public function testAServerToBeListedSaysWhatTheDirectoryStillNeeds(): void {
		$result = $this->directoryCheck(true, obstacles: [DirectoryParticipation::NEEDS_PROFILE, DirectoryParticipation::NEEDS_CONTACT]);

		$this->assertSame(SetupResult::INFO, $result->getSeverity());
		$this->assertStringContainsString('a complete profile, a contact address', $result->getDescription());
	}

	public function testDirectoryWithdrawalRemainsVisibleUntilConfirmed(): void {
		$result = $this->directoryCheck(false, DirectoryParticipation::PHASE_WITHDRAWING);
		$this->assertSame(SetupResult::INFO, $result->getSeverity());
		$this->assertStringContainsString('Withdrawal is pending', $result->getDescription());
	}

	public function testTheDirectoryCheckIsQuietOtherwise(): void {
		foreach ([
			$this->directoryCheck(false, obstacles: [DirectoryParticipation::NEEDS_PROFILE]),
			$this->directoryCheck(true),
			$this->directoryCheck(true, DirectoryParticipation::PHASE_ENROLLED),
		] as $result) {
			$this->assertSame(SetupResult::SUCCESS, $result->getSeverity());
		}
	}

	/**
	 * Every heading of docs/Admin.md, as the fragment GitHub makes of it.
	 *
	 * @return string[]
	 */
	private function anchorsOfTheGuide(): array {
		$guide = (string)file_get_contents(__DIR__ . '/../../docs/Admin.md');
		preg_match_all('/^#+ (.+)$/m', $guide, $matches);

		return array_map(
			static fn (string $heading): string => trim(preg_replace(
				'/[^a-z0-9 -]/', '', strtolower(strip_tags($heading))
			) ?? '', ' -') === ''
				? ''
				: str_replace(' ', '-', trim((string)preg_replace(
					'/[^a-z0-9 -]/', '', strtolower($heading)
				))),
			$matches[1]
		);
	}

	// Social: video conversion

	private function videoCheck(bool $ffmpeg, bool $switchedOn, bool $ffprobe = true): VideoConverter {
		$config = $this->createStub(ConfigService::class);
		$config->method('getAppValueBool')->willReturn($switchedOn);
		$transcode = $this->createStub(VideoTranscodeService::class);
		$transcode->method('isAvailable')->willReturn($ffmpeg);
		$transcode->method('canProbe')->willReturn($ffprobe);

		return new VideoConverter($this->l10n, $config, $transcode);
	}

	/**
	 * Without ffmpeg nothing says so: the upload works, the video plays in
	 * Safari here, and it never arrives anywhere that matters.
	 */
	public function testNoFfmpegIsAWarningThatSaysWhatWillNotPlay(): void {
		$result = $this->videoCheck(false, true)->run();

		$this->assertSame(SetupResult::WARNING, $result->getSeverity());
		$this->assertStringContainsString('iPhone (.mov) and HEVC videos may not play', $result->getDescription());
		$this->assertStringContainsString('Chrome, in Firefox or on other servers', $result->getDescription());
		$this->assertSame(VideoConverter::DOC, $result->getLinkToDoc());
	}

	/** Switched off with ffmpeg present is a decision, and said as one. */
	public function testConversionSwitchedOffIsInformationNotAWarning(): void {
		$result = $this->videoCheck(true, false)->run();

		$this->assertSame(SetupResult::INFO, $result->getSeverity());
		$this->assertStringContainsString('switched off', $result->getDescription());
	}

	public function testConversionThatWorksIsQuiet(): void {
		$this->assertSame(SetupResult::SUCCESS, $this->videoCheck(true, true)->run()->getSeverity());
	}

	/** Without ffprobe an MP4's codec is unknown, which the success says. */
	public function testConversionWithoutFfprobeSaysMp4sAreLeftAlone(): void {
		$result = $this->videoCheck(true, true, false)->run();

		$this->assertSame(SetupResult::SUCCESS, $result->getSeverity());
		$this->assertStringContainsString('ffprobe was not found', $result->getDescription());
	}

	// Social: upload size

	private function uploadCheck(int $megabytes): UploadLimitsAgree {
		$config = $this->createStub(ConfigService::class);
		$config->method('getAppValueInt')->willReturn($megabytes);

		return new UploadLimitsAgree($this->l10n, $config);
	}

	/**
	 * The app's own ceiling is in `/api/v1/instance` and in the composer's
	 * refusal; PHP's is enforced before a byte reaches this app's code. When
	 * the app's is the larger one, an upload between them is refused with
	 * nothing in the log and nothing useful said to the person.
	 */
	public function testAnUploadCeilingPhpWillNotHonourIsAWarning(): void {
		$php = $this->bytes((string)ini_get('upload_max_filesize'));
		$this->assertGreaterThan(0, $php, 'this test needs PHP to have a limit at all');

		$result = $this->uploadCheck((int)ceil($php / 1024 / 1024) + 64)->run();

		$this->assertSame(SetupResult::WARNING, $result->getSeverity());
		$this->assertStringContainsString('fail without a clear error', $result->getDescription());
	}

	public function testAgreeingLimitsAreQuiet(): void {
		$result = $this->uploadCheck(1)->run();

		$this->assertSame(SetupResult::SUCCESS, $result->getSeverity());
	}

	private function bytes(string $value): int {
		$number = (int)$value;

		return match (strtolower(substr(trim($value), -1))) {
			'g' => $number * 1024 * 1024 * 1024,
			'm' => $number * 1024 * 1024,
			'k' => $number * 1024,
			default => $number,
		};
	}

	// Social: reachable by other servers

	/**
	 * @param list<string> $addresses what this server's own DNS answers
	 */
	private function reachCheck(string $socialUrl, array $addresses = []): ReachableByStrictPeers {
		$config = $this->createStub(ConfigService::class);
		$config->method('getAppValue')->willReturn($socialUrl);

		$check = $this->getMockBuilder(ReachableByStrictPeers::class)
			->setConstructorArgs([$this->l10n, $config])
			->onlyMethods(['lookUp'])
			->getMock();
		$check->method('lookUp')->willReturn($addresses);

		return $check;
	}

	/**
	 * Federation does not fail all at once: a plain-HTTP instance federates
	 * with a permissive peer and is refused at the first gate by Pixelfed,
	 * which is the network a photo server most wants to reach.
	 */
	public function testPlainHttpIsAWarningThatNamesWhoRefusesIt(): void {
		$result = $this->reachCheck('http://cloud.example.org/apps/social/', ['192.168.1.10'])->run();

		$this->assertSame(SetupResult::WARNING, $result->getSeverity());
		$this->assertStringContainsString('does not use HTTPS', $result->getDescription());
		$this->assertStringContainsString('Pixelfed', $result->getDescription());
		$this->assertStringNotContainsString('no public IP address', $result->getDescription());
	}

	public function testAPrivateAddressIsAWarningToo(): void {
		$result = $this->reachCheck('https://192.168.1.10/apps/social/')->run();

		$this->assertSame(SetupResult::WARNING, $result->getSeverity());
		$this->assertStringContainsString('no public IP address', $result->getDescription());
	}

	public function testANameThatDoesNotResolveIsAWarning(): void {
		$result = $this->reachCheck('https://cloud.example.org/apps/social/', [])->run();

		$this->assertSame(SetupResult::WARNING, $result->getSeverity());
		$this->assertStringContainsString('no public IP address', $result->getDescription());
	}

	/**
	 * A home router answers with the local address of a server that public DNS
	 * knows by a public one, so this answer does not show a problem.
	 */
	public function testAPrivateAnswerFromTheLocalDnsIsNotAWarning(): void {
		$result = $this->reachCheck('https://cloud.example.org/apps/social/', ['192.168.1.10', 'fd00::10'])->run();

		$this->assertSame(SetupResult::INFO, $result->getSeverity());
		$this->assertStringContainsString('public DNS service', $result->getDescription());
	}

	public function testOnePublicAddressIsEnough(): void {
		$result = $this->reachCheck('https://cloud.example.org/apps/social/', ['192.168.1.10', '9.9.9.9'])->run();

		$this->assertSame(SetupResult::SUCCESS, $result->getSeverity());
	}

	public function testAnInstanceThatHasNotBeenSetUpIsNotToldItIsBroken(): void {
		$this->assertSame(SetupResult::INFO, $this->reachCheck('')->run()->getSeverity());
	}
}
