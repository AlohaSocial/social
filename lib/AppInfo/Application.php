<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2018 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\AppInfo;

use OCA\DAV\Events\CardCreatedEvent;
use OCA\DAV\Events\CardUpdatedEvent;
use OCA\DAV\Events\SabrePluginAddEvent;
use OCA\Files\Event\LoadAdditionalScriptsEvent;
use OCA\Social\Dashboard\SocialBookmarksWidget;
use OCA\Social\Dashboard\SocialDirectWidget;
use OCA\Social\Dashboard\SocialFederationHealthWidget;
use OCA\Social\Dashboard\SocialFollowRequestsWidget;
use OCA\Social\Dashboard\SocialMentionsWidget;
use OCA\Social\Dashboard\SocialReportsWidget;
use OCA\Social\Dashboard\SocialTimelineWidget;
use OCA\Social\Dashboard\SocialTrendingWidget;
use OCA\Social\Dashboard\SocialWidget;
use OCA\Social\Events\PostDeletedEvent;
use OCA\Social\Events\PostEditedEvent;
use OCA\Social\Events\PostPublishedEvent;
use OCA\Social\External\ExternalDavGuard;
use OCA\Social\External\ExternalGroupBackend;
use OCA\Social\External\ExternalUserBackend;
use OCA\Social\External\SignupLoginProvider;
use OCA\Social\Listeners\AtprotoPostListener;
use OCA\Social\Listeners\ExternalAddressBookListener;
use OCA\Social\Listeners\ExternalDavListener;
use OCA\Social\Listeners\ExternalFirstLoginListener;
use OCA\Social\Listeners\ExternalNavigationListener;
use OCA\Social\Listeners\ExternalPageListener;
use OCA\Social\Listeners\ExternalUserStatusListener;
use OCA\Social\Listeners\FileCommentsListener;
use OCA\Social\Listeners\FilesScriptsListener;
use OCA\Social\Listeners\GroupListListener;
use OCA\Social\Listeners\PasswordUpdatedListener;
use OCA\Social\Listeners\PostReferenceListener;
use OCA\Social\Listeners\ProfileSectionListener;
use OCA\Social\Listeners\UserAccountListener;
use OCA\Social\Listeners\UserDeletedListener;
use OCA\Social\Middleware\AccessBlockMiddleware;
use OCA\Social\Middleware\ApiRateLimitMiddleware;
use OCA\Social\Middleware\ClientApiCorsMiddleware;
use OCA\Social\Middleware\ExternalScopeMiddleware;
use OCA\Social\Middleware\HideCountsMiddleware;
use OCA\Social\Middleware\RateLimitHeadersMiddleware;
use OCA\Social\Notification\Notifier;
use OCA\Social\Reference\PostReferenceProvider;
use OCA\Social\Search\UnifiedSearchProvider;
use OCA\Social\Service\IRecommendationSignalEvents;
use OCA\Social\Service\IRecommendationSignalRecorder;
use OCA\Social\Service\RecommendationSignalService;
use OCA\Social\SetupChecks\AlohaDirectoryListing;
use OCA\Social\SetupChecks\BlueskyReady;
use OCA\Social\SetupChecks\ClientApiAtRoot;
use OCA\Social\SetupChecks\CloudAddressMatches;
use OCA\Social\SetupChecks\CronRanRecently;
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
use OCA\Social\UserMigration\SocialMigrator;
use OCA\Social\WellKnown\AlohaDirectoryHandler;
use OCA\Social\WellKnown\WebfingerHandler;
use OCP\Accounts\UserUpdatedEvent;
use OCP\AppFramework\App;
use OCP\AppFramework\Bootstrap\IBootContext;
use OCP\AppFramework\Bootstrap\IBootstrap;
use OCP\AppFramework\Bootstrap\IRegistrationContext;
use OCP\AppFramework\Http\Events\BeforeTemplateRenderedEvent as PageRenderedEvent;
use OCP\Comments\Events\CommentAddedEvent;
use OCP\Comments\Events\CommentDeletedEvent;
use OCP\Comments\Events\CommentUpdatedEvent;
use OCP\Group\Events\GroupChangedEvent;
use OCP\Group\Events\GroupDeletedEvent;
use OCP\Group\Events\UserAddedEvent;
use OCP\Group\Events\UserRemovedEvent;
use OCP\IGroupManager;
use OCP\IUserManager;
use OCP\Profile\BeforeTemplateRenderedEvent;
use OCP\User\Events\PasswordUpdatedEvent;
use OCP\User\Events\UserChangedEvent;
use OCP\User\Events\UserDeletedEvent;
use OCP\User\Events\UserEnumerationFilterEvent;
use OCP\User\Events\UserFirstTimeLoggedInEvent;

require_once __DIR__ . '/../../vendor/autoload.php';

class Application extends App implements IBootstrap {
	public const APP_ID = 'social';
	/** what NodeInfo announces this app as, and what a peer is recognised as this app by */
	public const SOFTWARE_NAME = 'aloha-social';
	/** The identifier published before Aloha Social acquired its own name. */
	public const LEGACY_SOFTWARE_NAME = 'nextcloud-social';

	/** Recognise peers that have not yet upgraded their published NodeInfo name. */
	public static function isSocialSoftwareName(string $name): bool {
		return in_array($name, [self::SOFTWARE_NAME, self::LEGACY_SOFTWARE_NAME], true);
	}
	public const APP_NAME = 'Social';
	/** The product name as people read it. A brand, so it is never translated. */
	public const APP_NAME_DISPLAY = 'Aloha Social';
	public const APP_SUBJECT = 'http://nextcloud.com/';
	public const APP_REL = 'https://apps.nextcloud.com/apps/social';

	public function __construct(array $params = []) {
		parent::__construct(self::APP_ID, $params);
	}

	#[\Override]
	public function register(IRegistrationContext $context): void {
		$context->registerServiceAlias(IRecommendationSignalEvents::class, RecommendationSignalService::class);
		$context->registerServiceAlias(IRecommendationSignalRecorder::class, RecommendationSignalService::class);
		// Before anything else: an address at `no_access` is refused for any route.
		$context->registerMiddleware(AccessBlockMiddleware::class);
		// after the access check, so a refused address is never counted
		$context->registerMiddleware(RateLimitHeadersMiddleware::class);
		// and the budget itself, for the routes that carry no limit of their own
		$context->registerMiddleware(ApiRateLimitMiddleware::class);
		// the like, boost and follower numbers out of what a reader who hides them is sent
		$context->registerMiddleware(HideCountsMiddleware::class);
		// the client API readable by browser clients of another origin
		$context->registerMiddleware(ClientApiCorsMiddleware::class);
		// Global: keeps self-registered external users out of other apps' controllers.
		$context->registerMiddleware(ExternalScopeMiddleware::class, true);
		$context->registerSearchProvider(UnifiedSearchProvider::class);
		$context->registerReferenceProvider(PostReferenceProvider::class);
		$context->registerWellKnownHandler(WebfingerHandler::class);
		$context->registerWellKnownHandler(AlohaDirectoryHandler::class);
		$context->registerEventListener(BeforeTemplateRenderedEvent::class, ProfileSectionListener::class);
		$context->registerEventListener(UserUpdatedEvent::class, UserAccountListener::class);
		$context->registerEventListener(UserChangedEvent::class, UserAccountListener::class);
		$context->registerEventListener(UserDeletedEvent::class, UserDeletedListener::class);
		// a changed or reset password signs every OAuth app out of the account
		$context->registerEventListener(PasswordUpdatedEvent::class, PasswordUpdatedListener::class);
		// a public post goes to Bluesky as it is made, edited or deleted
		$context->registerEventListener(PostPublishedEvent::class, AtprotoPostListener::class);
		$context->registerEventListener(PostEditedEvent::class, AtprotoPostListener::class);
		$context->registerEventListener(PostDeletedEvent::class, AtprotoPostListener::class);
		// The Files app's class, not OCP's; only built when Files dispatches it.
		$context->registerEventListener(LoadAdditionalScriptsEvent::class, FilesScriptsListener::class);
		// the group lists follow the groups the moment they change
		$context->registerEventListener(UserAddedEvent::class, GroupListListener::class);
		$context->registerEventListener(UserRemovedEvent::class, GroupListListener::class);
		$context->registerEventListener(GroupDeletedEvent::class, GroupListListener::class);
		$context->registerEventListener(GroupChangedEvent::class, GroupListListener::class);
		// Replies to a post made from Files become comments on the file, and back.
		$context->registerEventListener(PostPublishedEvent::class, FileCommentsListener::class);
		$context->registerEventListener(PostEditedEvent::class, FileCommentsListener::class);
		$context->registerEventListener(PostDeletedEvent::class, FileCommentsListener::class);
		// a link preview of an edited or deleted post is not served from the cache
		$context->registerEventListener(PostEditedEvent::class, PostReferenceListener::class);
		$context->registerEventListener(PostDeletedEvent::class, PostReferenceListener::class);
		$context->registerEventListener(CommentAddedEvent::class, FileCommentsListener::class);
		$context->registerEventListener(CommentUpdatedEvent::class, FileCommentsListener::class);
		$context->registerEventListener(CommentDeletedEvent::class, FileCommentsListener::class);
		// Self-registered external users are kept out of the system address book,
		// user lists, other apps' first-login setup, page chrome, navigation and WebDAV.
		$context->registerEventListener(CardCreatedEvent::class, ExternalAddressBookListener::class);
		$context->registerEventListener(CardUpdatedEvent::class, ExternalAddressBookListener::class);
		$context->registerEventListener(UserEnumerationFilterEvent::class, ExternalUserStatusListener::class);
		$context->registerEventListener(UserFirstTimeLoggedInEvent::class, ExternalFirstLoginListener::class, ExternalFirstLoginListener::PRIORITY);
		$context->registerEventListener(PageRenderedEvent::class, ExternalPageListener::class);
		$context->registerEventListener(ExternalNavigationListener::EVENT, ExternalNavigationListener::class);
		$context->registerEventListener(SabrePluginAddEvent::class, ExternalDavListener::class);
		$context->registerAlternativeLoginProvider(SignupLoginProvider::class);
		$context->registerDashboardWidget(SocialWidget::class);
		$context->registerDashboardWidget(SocialTimelineWidget::class);
		$context->registerDashboardWidget(SocialMentionsWidget::class);
		$context->registerDashboardWidget(SocialDirectWidget::class);
		$context->registerDashboardWidget(SocialBookmarksWidget::class);
		$context->registerDashboardWidget(SocialFollowRequestsWidget::class);
		$context->registerDashboardWidget(SocialTrendingWidget::class);
		$context->registerDashboardWidget(SocialReportsWidget::class);
		$context->registerDashboardWidget(SocialFederationHealthWidget::class);
		$context->registerNotifierService(Notifier::class);
		$context->registerUserMigrator(SocialMigrator::class);
		// Administration → Overview: what silently breaks federation or disables
		// a protection.
		$context->registerSetupCheck(WebFingerReachable::class);
		$context->registerSetupCheck(CloudAddressMatches::class);
		$context->registerSetupCheck(ReachableByStrictPeers::class);
		$context->registerSetupCheck(UploadLimitsAgree::class);
		$context->registerSetupCheck(VideoConverter::class);
		$context->registerSetupCheck(CronRanRecently::class);
		$context->registerSetupCheck(AlohaDirectoryListing::class);
		$context->registerSetupCheck(BlueskyReady::class);
		$context->registerSetupCheck(OutboundQueueNotStuck::class);
		$context->registerSetupCheck(ClientApiAtRoot::class);
		$context->registerSetupCheck(ProxyForwardsTheScheme::class);
		$context->registerSetupCheck(InternationalDomainsResolve::class);
		$context->registerSetupCheck(MemcacheConfigured::class);
		$context->registerSetupCheck(IndexRepairsComplete::class);
		$context->registerSetupCheck(RetentionBoundsTheTables::class);
		$context->registerSetupCheck(PublicReady::class);
	}

	/**
	 * Registers the backends of self-registered external users. As an
	 * `extended_authentication` app this loads before login on every entry
	 * point, so external users use the normal login form; `remote.php` loads it
	 * before WebDAV, which turns them away.
	 */
	#[\Override]
	public function boot(IBootContext $context): void {
		$context->injectFn(static function (
			IUserManager $userManager,
			IGroupManager $groupManager,
			ExternalUserBackend $userBackend,
			ExternalGroupBackend $groupBackend,
			ExternalDavGuard $davGuard,
		): void {
			$userManager->registerBackend($userBackend);
			$groupManager->addBackend($groupBackend);

			if ($davGuard->refuses()) {
				$davGuard->refuse();
			}
		});
	}
}
