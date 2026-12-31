<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Controller;

use OCA\Social\AppInfo\Application;
use OCA\Social\Atproto\Moderation\Blocklist;
use OCA\Social\Atproto\Moderation\BlocklistManager;
use OCA\Social\Atproto\Service\AtprotoConfig;
use OCA\Social\Atproto\Service\AtprotoFiguresService;
use OCA\Social\Atproto\Service\AtprotoStatusService;
use OCA\Social\Atproto\Service\BlueskyAccounts;
use OCA\Social\Atproto\Service\RelayClient;
use OCA\Social\Atproto\Service\ServiceRunner;
use OCA\Social\Service\ConfigService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\PasswordConfirmationRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\IConfig;
use OCP\IL10N;
use OCP\IRequest;
use Throwable;

/**
 * The Bluesky card of the admin page: the settings, the status, and the
 * crawl request. Administrators only, with the CSRF token, like the Server
 * card.
 */
class AtprotoAdminController extends Controller {
	public function __construct(
		IRequest $request,
		private AtprotoConfig $config,
		private ConfigService $configService,
		private AtprotoStatusService $status,
		private RelayClient $relays,
		private Blocklist $blocklist,
		private BlocklistManager $blocklistManager,
		private AtprotoFiguresService $figures,
		private IL10N $l10n,
		private ServiceRunner $services,
		private BlueskyAccounts $accounts,
		private IConfig $systemConfig,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	/**
	 * `GET /admin/bluesky`: the settings, the numbers and the checks, run
	 * fresh.
	 */
	#[FrontpageRoute(verb: 'GET', url: '/admin/bluesky')]
	public function current(): DataResponse {
		$this->status->checks(true);

		return new DataResponse($this->status->current());
	}

	/**
	 * `POST /admin/bluesky`: saves the settings. Switching Bluesky on
	 * needs every requirement met; switching it off is always allowed.
	 */
	#[FrontpageRoute(verb: 'POST', url: '/admin/bluesky', postfix: 'save')]
	public function save(
		?bool $enabled = null,
		?array $relays = null,
		?string $plc_directory = null,
		?string $appview = null,
		?string $jetstream = null,
		?string $chat = null,
		?int $sync_ceiling = null,
		?array $trusted_clients = null,
	): DataResponse {
		try {
			if ($relays !== null) {
				$this->config->setRelays(array_values(array_filter(array_map(
					static fn (mixed $relay): string => is_string($relay) ? trim($relay) : '',
					$relays,
				), static fn (string $relay): bool => $relay !== '')));
				foreach ($this->config->relays() as $relay) {
					if (preg_match('#^https?://[^/\s]+$#', $relay) !== 1) {
						throw new \InvalidArgumentException('A relay is an origin, like https://bsky.network');
					}
				}
			}
			foreach ([
				ConfigService::ATPROTO_PLC_DIRECTORY => $plc_directory,
				ConfigService::ATPROTO_APPVIEW => $appview,
			] as $key => $value) {
				if ($value === null) {
					continue;
				}
				$value = rtrim(trim($value), '/');
				if (preg_match('#^https?://[^/\s]+(:\d+)?$#', $value) !== 1) {
					throw new \InvalidArgumentException('An origin is expected, like https://plc.directory');
				}
				$this->configService->setAppValue($key, $value);
			}
			if ($jetstream !== null) {
				$jetstream = trim($jetstream);
				if ($jetstream !== '' && preg_match('#^wss?://[^/\s]+#', $jetstream) !== 1) {
					throw new \InvalidArgumentException('A Jetstream endpoint is a WebSocket URL');
				}
				$this->configService->setAppValue(ConfigService::ATPROTO_JETSTREAM, $jetstream);
			}
			if ($chat !== null) {
				$chat = rtrim(trim($chat), '/');
				if ($chat !== '' && preg_match('#^https://[^/\s]+$#', $chat) !== 1) {
					throw new \InvalidArgumentException('The chat service is an https origin, like https://api.bsky.chat');
				}
				$this->configService->setAppValue(ConfigService::ATPROTO_CHAT, $chat);
			}
			if ($trusted_clients !== null) {
				$clients = array_values(array_filter(array_map(
					static fn (mixed $client): string => is_string($client) ? trim($client) : '',
					$trusted_clients,
				), static fn (string $client): bool => $client !== ''));
				foreach ($clients as $client) {
					if (!str_starts_with($client, 'https://') || filter_var($client, FILTER_VALIDATE_URL) === false) {
						throw new \InvalidArgumentException('A Bluesky app is named by its client ID, an https address');
					}
				}
				$this->config->setTrustedClients($clients);
			}
			if ($sync_ceiling !== null) {
				$this->configService->setAppValue(ConfigService::ATPROTO_SYNC_CEILING, (string)max(1, min(10000, $sync_ceiling)));
			}
			if ($enabled !== null) {
				if ($enabled && !$this->config->isEnabled()) {
					// the checks read the switch; it is set first and taken
					// back when the instance is not a PDS yet
					$this->config->setEnabled(true);
					if (!$this->status->ready(true)) {
						$this->config->setEnabled(false);

						return new DataResponse($this->status->current() + ['error' => $this->l10n->t('Bluesky cannot be switched on yet. Fix the errors in the list first.')], Http::STATUS_UNPROCESSABLE_ENTITY);
					}
				}
				$this->config->setEnabled($enabled);
			}
		} catch (\InvalidArgumentException $e) {
			return new DataResponse(['error' => $e->getMessage()], Http::STATUS_UNPROCESSABLE_ENTITY);
		}

		return new DataResponse($this->status->current());
	}

	/**
	 * `GET /admin/bluesky/figures`: how Bluesky is doing here, counted from
	 * this server's own tables and cached for a minute.
	 */
	#[FrontpageRoute(verb: 'GET', url: '/admin/bluesky/figures')]
	public function figures(): DataResponse {
		return new DataResponse($this->figures->figures());
	}

	/**
	 * `POST /admin/bluesky/crawl`: tells the relays now.
	 */
	#[FrontpageRoute(verb: 'POST', url: '/admin/bluesky/crawl')]
	public function crawl(): DataResponse {
		try {
			return new DataResponse(['results' => $this->relays->requestCrawl()]);
		} catch (Throwable $e) {
			return new DataResponse(['error' => $e->getMessage()], Http::STATUS_BAD_GATEWAY);
		}
	}

	/**
	 * `POST /admin/bluesky/service`: lets Nextcloud run the Bluesky service,
	 * or stops the one it runs.
	 */
	#[PasswordConfirmationRequired]
	#[FrontpageRoute(verb: 'POST', url: '/admin/bluesky/service')]
	public function service(bool $run): DataResponse {
		try {
			$done = $run ? $this->services->switchOn() : $this->services->switchOff();
		} catch (\InvalidArgumentException $e) {
			return new DataResponse(['error' => $e->getMessage()], Http::STATUS_UNPROCESSABLE_ENTITY);
		}
		if (!$done) {
			return new DataResponse(['error' => $run
				? $this->l10n->t('The service was started but has not reported yet. Press Re-check in a minute. If it is still not running, look at the Nextcloud log.')
				: $this->l10n->t('The service is still running. If it was set up as a system service, stop it there. Otherwise press Re-check in a minute.')], Http::STATUS_BAD_GATEWAY);
		}
		$this->status->checks(true);

		return new DataResponse($this->status->current());
	}

	/**
	 * `POST /admin/bluesky/trusted-domain`: adds `*.<host>` to
	 * `trusted_domains`, and nothing else: the value is never the request's.
	 */
	#[PasswordConfirmationRequired]
	#[FrontpageRoute(verb: 'POST', url: '/admin/bluesky/trusted-domain')]
	public function trustDomain(): DataResponse {
		if ($this->systemConfig->getSystemValue('config_is_read_only', false)) {
			return new DataResponse(['error' => $this->l10n->t('The configuration of this Nextcloud is read-only. Add the entry in config.php.')], Http::STATUS_UNPROCESSABLE_ENTITY);
		}
		$domains = $this->systemConfig->getSystemValue('trusted_domains', []);
		$domains = is_array($domains) ? $domains : [];
		$wanted = '*.' . $this->config->handleHost();
		if (!in_array($wanted, $domains, true)) {
			$domains[] = $wanted;
			$this->systemConfig->setSystemValue('trusted_domains', $domains);
		}
		$this->status->checks(true);

		return new DataResponse($this->status->current());
	}

	/**
	 * `GET /admin/bluesky/accounts`: a page of the accounts here, and
	 * whether each is on Bluesky.
	 */
	#[FrontpageRoute(verb: 'GET', url: '/admin/bluesky/accounts')]
	public function accounts(string $after = ''): DataResponse {
		return new DataResponse($this->accounts->page($after));
	}

	/**
	 * `POST /admin/bluesky/accounts`: puts one account on Bluesky, or
	 * without `user` the next few after `after`.
	 */
	#[FrontpageRoute(verb: 'POST', url: '/admin/bluesky/accounts')]
	public function putAccounts(string $user = '', string $after = ''): DataResponse {
		try {
			return new DataResponse($user !== '' ? $this->accounts->put($user) : $this->accounts->putPage($after));
		} catch (\InvalidArgumentException $e) {
			return new DataResponse(['error' => $e->getMessage()], Http::STATUS_UNPROCESSABLE_ENTITY);
		} catch (Throwable $e) {
			return new DataResponse(['error' => $e->getMessage()], Http::STATUS_BAD_GATEWAY);
		}
	}

	/**
	 * `POST /admin/bluesky/accounts/announce`: tells the relays about an
	 * account again.
	 */
	#[FrontpageRoute(verb: 'POST', url: '/admin/bluesky/accounts/announce')]
	public function announceAccount(string $user): DataResponse {
		try {
			$this->accounts->announce($user);
		} catch (\InvalidArgumentException $e) {
			return new DataResponse(['error' => $e->getMessage()], Http::STATUS_UNPROCESSABLE_ENTITY);
		}

		return new DataResponse([]);
	}

	/**
	 * `GET /admin/bluesky/blocks`: the block list.
	 */
	#[FrontpageRoute(verb: 'GET', url: '/admin/bluesky/blocks')]
	public function blocks(): DataResponse {
		return new DataResponse(['blocks' => $this->blocklist->list()]);
	}

	/**
	 * `POST /admin/bluesky/blocks`: blocks a DID or a PDS host and purges
	 * the accounts of it that are followed here.
	 */
	#[FrontpageRoute(verb: 'POST', url: '/admin/bluesky/blocks')]
	public function block(string $target, string $reason = ''): DataResponse {
		try {
			$purged = $this->blocklistManager->block($target, $reason);
		} catch (\InvalidArgumentException $e) {
			return new DataResponse(['error' => $e->getMessage()], Http::STATUS_UNPROCESSABLE_ENTITY);
		}

		return new DataResponse(['blocks' => $this->blocklist->list(), 'purged' => $purged]);
	}

	/**
	 * `DELETE /admin/bluesky/blocks`: takes a target off the list.
	 */
	#[FrontpageRoute(verb: 'DELETE', url: '/admin/bluesky/blocks')]
	public function unblock(string $target): DataResponse {
		try {
			$this->blocklistManager->unblock($target);
		} catch (\InvalidArgumentException $e) {
			return new DataResponse(['error' => $e->getMessage()], Http::STATUS_UNPROCESSABLE_ENTITY);
		}

		return new DataResponse(['blocks' => $this->blocklist->list()]);
	}
}
