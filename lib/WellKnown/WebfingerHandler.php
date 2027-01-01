<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2018 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\WellKnown;

use OCA\Social\AppInfo\Application;
use OCA\Social\Controller\OAuthController;
use OCA\Social\Db\CacheActorsRequest;
use OCA\Social\Exceptions\ActorDoesNotExistException;
use OCA\Social\Exceptions\CacheActorDoesNotExistException;
use OCA\Social\Exceptions\SocialAppConfigException;
use OCA\Social\Exceptions\UnauthorizedFediverseException;
use OCA\Social\Service\AddressProbe;
use OCA\Social\Service\CacheActorService;
use OCA\Social\Service\ConfigService;
use OCA\Social\Service\FediverseService;
use OCA\Social\Service\InstanceActorService;
use OCP\AppFramework\Http;
use OCP\Http\WellKnown\IHandler;
use OCP\Http\WellKnown\IRequestContext;
use OCP\Http\WellKnown\IResponse;
use OCP\IRequest;

class WebfingerHandler implements IHandler {
	public function __construct(
		private CacheActorsRequest $cacheActorsRequest,
		private CacheActorService $cacheActorService,
		private FediverseService $fediverseService,
		private ConfigService $configService,
		private InstanceActorService $instanceActorService,
		private AddressProbe $addressProbe,
	) {
	}

	/**
	 * @see https://docs.joinmastodon.org/spec/webfinger/
	 *
	 * @param string $service
	 * @param IRequestContext $context
	 * @param IResponse|null $previousResponse
	 *
	 * @return IResponse|null
	 */
	#[\Override]
	public function handle(
		string $service,
		IRequestContext $context,
		?IResponse $previousResponse,
	): ?IResponse {
		try {
			$this->fediverseService->jailed();
		} catch (UnauthorizedFediverseException $e) {
			return $previousResponse;
		}

		$response = null;
		switch (strtolower($service)) {
			case 'webfinger':
				$response = $this->handleWebfinger($context, $previousResponse);
				break;

			case 'nodeinfo':
				$response = $this->handleNodeInfo();
				break;

			case 'host-meta':
				$response = $this->handleHostMeta();
				break;
		}

		if ($response !== null) {
			return $response;
		}

		return $previousResponse;
	}

	/**
	 * handle request on /.well-known/webfinger
	 *
	 * @param IRequestContext $context
	 *
	 * @return IResponse|null
	 */
	public function handleWebfinger(IRequestContext $context, ?IResponse $previousResponse): ?IResponse {
		$request = $context->getHttpRequest();
		$subject = $this->getSubjectFromRequest($request);
		if ($subject === null) {
			// RFC 7033 §4.2 requires HTTP 400 for an absent or malformed resource.
			// Return an actionable error, not an empty, apparently broken JRD.
			return new WebfingerErrorResponse();
		}

		$subjectAcct = $subject;
		if (strncasecmp($subject, 'acct:', 5) === 0) {
			$subject = substr($subject, 5);
		}
		$subject = $this->normalizeAcctHost($subject);

		// the setup asks whether a domain leads here before there is an account
		$proof = $this->addressProbe->proofForAccount($subject);
		if ($proof !== '') {
			return (new JrdResponse('acct:' . $subject))->addAlias('urn:aloha-probe:' . $proof)->addHeader('Cache-Control', 'no-store');
		}

		if ($subject === Application::APP_SUBJECT) {
			if ($previousResponse !== null && method_exists($previousResponse, 'addLink')) {
				$previousResponse->addLink(
					Application::APP_REL,
					'application/json',
					$this->configService->getSocialUrl(),
					[],
					[
						'app' => Application::APP_ID,
						'name' => Application::APP_NAME,
						'version' => $this->configService->getAppValue('installed_version'),
					]
				);
			}

			return $previousResponse;
		}

		$rels = $this->getRelsFromRequest($request);
		$instanceActor = $this->instanceActorResponse($subject);
		if ($instanceActor !== null) {
			return $this->webfingerHeaders($instanceActor)->onlyLinks($rels);
		}

		$lookup = $this->localAliasAccount($subject) ?? $subject;
		$actor = null;
		try {
			$actor = $this->cacheActorService->getFromLocalAccount($lookup);
		} catch (ActorDoesNotExistException|SocialAppConfigException $e) {
			return null;
		} catch (CacheActorDoesNotExistException $e) {
		}

		if ($actor === null) {
			try {
				$actor = $this->cacheActorsRequest->getFromId($subject);
			} catch (CacheActorDoesNotExistException $e) {
			}
		}

		if ($actor === null || !$actor->isLocal()) {
			return $this->webfingerHeaders(new JrdResponse('', Http::STATUS_NOT_FOUND))->onlyLinks($rels);
		}

		// ActivityPub profile. The links name the actor exactly as its own
		// document does, from the stored id rather than the request's host,
		// which may be another trusted domain.
		$href = $actor->getId();
		if ($href === '') {
			return $this->webfingerHeaders(new JrdResponse('', Http::STATUS_NOT_FOUND))->onlyLinks($rels);
		}

		// The subject is the account's own handle, never the query echoed
		// back (`acct:@maya@host` would confuse consumers splitting on `@`).
		try {
			$address = $this->configService->getSocialAddress();
			if ($address !== '' && $actor->getPreferredUsername() !== '') {
				$subjectAcct = 'acct:' . $actor->getPreferredUsername() . '@' . $address;
			}
		} catch (SocialAppConfigException $e) {
		}

		$response = new JrdResponse($subjectAcct);
		$response->addAlias($href);
		$response->addLink('self', 'application/activity+json', $href);

		// `rel=profile-page` is the Social profile, which a peer opens when
		// somebody clicks the handle; the Nextcloud user page stays an alias.
		$socialProfileUrl = $this->configService->getSocialUrl() . '@' . $actor->getPreferredUsername();
		$socialUsersUrl = $this->configService->getSocialUrl() . 'users/' . $actor->getPreferredUsername();
		$nextcloudProfileUrl = $this->configService->getCloudUrl() . '/u/' . $actor->getPreferredUsername();
		$response->addAlias($socialUsersUrl);
		$response->addAlias($nextcloudProfileUrl);
		$response->addLink('http://webfinger.net/rel/profile-page', 'text/html', $socialProfileUrl);

		// Ostatus subscribe url
		$subscribe = $this->configService->getSocialUrl() . 'ostatus/follow/?uri={uri}';
		$response->addLink(
			'http://ostatus.org/schema/1.0/subscribe',
			'',
			'',
			null,
			null,
			['template' => $subscribe]
		);
		$this->addFollowIntent($response);

		return $this->webfingerHeaders($response)->onlyLinks($rels);
	}

	/** RFC 7033 §4.2: WebFinger answers are cross-origin readable, `application/jrd+json`, and cacheable for a short while. */
	private function webfingerHeaders(JrdResponse $response): JrdResponse {
		return $response
			->addHeader('Content-Type', 'application/jrd+json; charset=utf-8')
			->addHeader('Access-Control-Allow-Origin', '*')
			->addHeader('Cache-Control', 'public, max-age=300');
	}

	/**
	 * The account a profile alias names — the Nextcloud `<cloud>/u/<username>`
	 * page or any of the Social profile aliases an actor advertises — or null
	 * when the resource is not one. Both spellings of the cloud URL, with and
	 * without `index.php`, are accepted.
	 */
	private function localAliasAccount(string $subject): ?string {
		try {
			$cloudUrl = rtrim($this->configService->getCloudUrl(), '/');
			$cloudNoPhp = rtrim($this->configService->getCloudUrl(true), '/');
			$socialUrl = rtrim($this->configService->getSocialUrl(), '/') . '/';
			$socialNoPhp = preg_replace('~/index\.php(?=/|$)~', '', $socialUrl) ?? $socialUrl;
			$prefixes = array_unique([
				$cloudUrl . '/u/',
				$cloudNoPhp . '/u/',
				$socialUrl . 'users/',
				$socialNoPhp . 'users/',
				$socialUrl . '@',
				$socialNoPhp . '@',
			]);
		} catch (SocialAppConfigException $e) {
			return null;
		}

		foreach ($prefixes as $prefix) {
			if (strncasecmp($subject, $prefix, strlen($prefix)) !== 0) {
				continue;
			}
			$username = rawurldecode(substr($subject, strlen($prefix)));
			$username = rtrim($username, '/');
			if (preg_match('/^[a-zA-Z0-9_]+([a-zA-Z0-9_.-]*[a-zA-Z0-9_])?$/', $username) === 1) {
				return $username;
			}
		}

		return null;
	}

	/**
	 * The domain part of `user@host` in the one form local lookups compare,
	 * so an internationalised domain typed with umlauts finds the account.
	 */
	private function normalizeAcctHost(string $handle): string {
		$at = strrpos($handle, '@');
		if ($at === false || $at === 0 || $at === strlen($handle) - 1) {
			return $handle;
		}

		return substr($handle, 0, $at + 1) . FediverseService::normalizeHost(substr($handle, $at + 1));
	}

	/**
	 * The `rel` values the caller asked for (RFC 7033 §4.3), from the query
	 * string, repeated parameters included.
	 *
	 * @return string[]
	 */
	private function getRelsFromRequest(IRequest $request): array {
		$rels = [];
		$params = $request->getParams();
		if (array_key_exists('rel', $params)) {
			foreach ((array)$params['rel'] as $rel) {
				if (is_string($rel) && $rel !== '') {
					$rels[] = $rel;
				}
			}
		}
		$query = (string)parse_url($request->getRequestUri(), PHP_URL_QUERY);
		if ($query !== '' && preg_match_all('/(?:^|&)rel=([^&]*)/', $query, $matches) > 0) {
			foreach ($matches[1] as $rel) {
				$decoded = urldecode($rel);
				if ($decoded !== '') {
					$rels[] = $decoded;
				}
			}
		}

		return array_values(array_unique($rels));
	}

	/** FEP-3b86 advertises the existing confirmation flow to other services. */
	private function addFollowIntent(JrdResponse $response): void {
		$response->addLink('https://w3id.org/fep/3b86/Follow', '', '', null, null, [
			'template' => $this->configService->getSocialUrl() . 'ostatus/follow/?uri={object}',
		]);
	}

	/**
	 * The instance's own `Application` actor, answered for
	 * `acct:<host>@<host>`, Mastodon's instance actor handle, which peers look
	 * up for a `keyId` from here. Answered before any local account, so a
	 * user named like the host cannot take it.
	 *
	 * Where the accounts live on another domain than Nextcloud, a peer first
	 * asks for `acct:<account domain>@<cloud host>`, the actor's name at the
	 * host of its id, and is sent on to the handle by the subject.
	 *
	 * @return JrdResponse|null null when the subject is somebody else's
	 */
	private function instanceActorResponse(string $subject): ?JrdResponse {
		try {
			$address = $this->configService->getSocialAddress();
			$cloudHost = $this->configService->getCloudHost();
			$id = $this->instanceActorService->getId();
		} catch (SocialAppConfigException $e) {
			return null;
		}

		$handles = [strtolower($address . '@' . $address), strtolower($address . '@' . $cloudHost)];
		if ($address === '' || !in_array(strtolower($subject), $handles, true)) {
			return null;
		}

		$response = new JrdResponse('acct:' . $address . '@' . $address);
		$response->addAlias($id);
		$response->addLink('self', 'application/activity+json', $id);
		$this->addFollowIntent($response);

		return $response;
	}

	/**
	 * handle request on /.well-known/nodeinfo
	 * returns Json
	 *
	 * @return IResponse|null
	 */
	private function handleNodeInfo(): ?IResponse {
		// read by browser clients of any origin, as the documents it links to
		$response = new JrdResponse();
		$response->addHeader('Access-Control-Allow-Origin', '*');

		// Every schema served, oldest first: proper consumers take the highest
		// they understand, naive ones the first, which is 2.0.
		foreach (OAuthController::NODEINFO_SCHEMAS as $schema) {
			$response->addLink(
				'http://nodeinfo.diaspora.software/ns/schema/' . $schema,
				null,
				$this->configService->getSocialUrl() . '.well-known/nodeinfo/' . $schema
			);
		}

		return $response;
	}

	/**
	 * handle request on /.well-known/host-meta
	 * returns xml/xrd
	 *
	 * @return IResponse|null
	 */
	private function handleHostMeta(): ?IResponse {
		$response = new XrdResponse();
		try {
			$url = $this->configService->getCloudUrl(true) . '/.well-known/webfinger?resource={uri}';
		} catch (SocialAppConfigException $e) {
			return null;
		}

		$response->addLink('lrdd', $url);

		return $response;
	}

	private function getSubjectFromRequest(IRequest $request): ?string {
		$subject = $request->getParam('resource') ?? '';
		if ($subject === '') {
			// On some setups (including tests), the data is not available from IRequest.
			parse_str((string)parse_url($request->getRequestUri(), PHP_URL_QUERY), $query);
			$subject = $query['resource'] ?? '';
		}

		// PHP can parse a query such as resource[]=... as an array. Reject it
		// before strict string operations or any cache/database access.
		if (!is_string($subject) || $subject === '' || preg_match('/[\x00-\x20\x7f]/', $subject) === 1) {
			return null;
		}

		// Preserve existing loose handle and profile URL support. An explicit
		// acct URI, however, must contain a username and host. Tolerate a leading
		// @ for clients which already send acct:@username@host.
		if (strncasecmp($subject, 'acct:', 5) === 0) {
			$account = ltrim(substr($subject, 5), '@');
			$parts = explode('@', $account);
			if (count($parts) !== 2 || $parts[0] === '' || $parts[1] === '') {
				return null;
			}
		}

		return $subject;
	}
}
