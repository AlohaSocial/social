<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2018 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Providers;

use Exception;
use OCA\Social\AppInfo\Application;
use OCA\Social\Exceptions\NoUserException;
use OCA\Social\Service\AccountService;
use OCP\Contacts\ContactsMenu\IActionFactory;
use OCP\Contacts\ContactsMenu\IEntry;
use OCP\Contacts\ContactsMenu\IProvider;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserManager;

class ContactsMenuProvider implements IProvider {
	public function __construct(
		private IActionFactory $actionFactory,
		private IURLGenerator $urlGenerator,
		private IUserManager $userManager,
		private IL10N $l10n,
		private AccountService $accountService,
	) {
	}

	/**
	 * @param IEntry $entry
	 */
	#[\Override]
	public function process(IEntry $entry): void {
		try {
			if ($entry->getProperty('isLocalSystemBook') !== true) {
				$this->addContactProfiles($entry);

				return;
			}
			$user = $this->getUserFromEntry($entry);
			$actor = $this->accountService->getActorFromUserId($user->getUID());

			$action = $this->l10n->t('Follow %s on Aloha Social', [$user->getDisplayName()]);
			$icon = $this->urlGenerator->getAbsoluteURL(
				$this->urlGenerator->imagePath('social', 'social-dark.svg')
			);
			$link = $this->urlGenerator->linkToRouteAbsolute(
				'social.ActivityPub.actorAlias', ['username' => $actor->getPreferredUsername()]
			);

			$action = $this->actionFactory->newLinkAction($icon, $action, $link, Application::APP_ID);
			$entry->addAction($action);
		} catch (Exception $e) {
			return;
		}
	}

	/**
	 * Nextcloud's Contacts Menu passes the properties of the visible vCard
	 * to providers. Plain strings are the usual form; typed values are also
	 * accepted. No address book is searched and no account is resolved here.
	 */
	private function addContactProfiles(IEntry $entry): void {
		$profiles = $entry->getProperty('X-SOCIALPROFILE');
		if (!is_array($profiles)) {
			return;
		}

		$seen = [];
		foreach ($profiles as $profile) {
			if (is_array($profile)) {
				$type = $profile['type'] ?? '';
				if (!is_string($type) || !in_array(strtolower($type), ['', 'mastodon', 'fediverse', 'activitypub', 'other'], true)) {
					continue;
				}
				$profile = $profile['value'] ?? null;
			}
			if (!is_string($profile)) {
				continue;
			}
			$reference = self::fediverseReference($profile);
			if ($reference === null || isset($seen[$reference])) {
				continue;
			}
			$seen[$reference] = true;
			$icon = $this->urlGenerator->getAbsoluteURL($this->urlGenerator->imagePath('social', 'social-dark.svg'));
			$link = $this->urlGenerator->linkToRouteAbsolute('social.OStatus.subscribe', ['uri' => $reference]);
			$name = str_starts_with($reference, 'acct:') ? '@' . substr($reference, 5) : $reference;
			$label = $this->l10n->t('Open %s on Aloha Social', [$name]);
			$entry->addAction($this->actionFactory->newLinkAction($icon, $label, $link, Application::APP_ID));

			if (count($seen) >= 8) {
				break;
			}
		}
	}

	/**
	 * An explicit federated handle or common ActivityPub profile URL, not an
	 * e-mail field or an arbitrary social-network link.
	 */
	private static function fediverseReference(string $value): ?string {
		$value = trim($value);
		if (strlen($value) > 512) {
			return null;
		}
		if (str_starts_with($value, 'x-apple:')) {
			$value = substr($value, 8);
		}
		if (stripos($value, 'acct:') === 0) {
			$value = substr($value, 5);
		}
		// The profile's web host need not be its WebFinger handle domain
		// (for example Mastodon's WEB_DOMAIN can differ from LOCAL_DOMAIN).
		// Preserve the stored actor/profile URL rather than inventing a handle.
		if (preg_match('~^https://([a-zA-Z0-9-]+(?:\.[a-zA-Z0-9-]+)+)/(@|users/)([a-zA-Z0-9_.-]+)/?$~iD', $value, $parts) === 1) {
			$domain = strtolower($parts[1]);
			if (!self::validDomain($domain) || in_array($parts[3], ['.', '..'], true)) {
				return null;
			}

			return 'https://' . $domain . '/' . $parts[2] . $parts[3] . (str_ends_with($value, '/') ? '/' : '');
		}
		if (preg_match('/^@?([a-zA-Z0-9_.-]+)@([a-zA-Z0-9-]+(?:\.[a-zA-Z0-9-]+)+)$/D', $value, $parts) !== 1) {
			return null;
		}
		$domain = strtolower($parts[2]);
		if (!self::validDomain($domain)) {
			return null;
		}

		return 'acct:' . $parts[1] . '@' . $domain;
	}

	private static function validDomain(string $domain): bool {
		return filter_var($domain, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) !== false
			&& filter_var($domain, FILTER_VALIDATE_IP) === false;
	}

	/**
	 * @param IEntry $entry
	 *
	 * @return IUser
	 * @throws NoUserException
	 */
	private function getUserFromEntry(IEntry $entry): IUser {
		$userId = $entry->getProperty('UID');
		if ($userId === null) {
			throw new NoUserException();
		}

		if ($entry->getProperty('isLocalSystemBook') !== true) {
			throw new NoUserException();
		}

		$user = $this->userManager->get($userId);
		if (!$user instanceof IUser) {
			throw new NoUserException();
		}

		return $user;
	}
}
