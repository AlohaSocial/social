<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Atproto\Reader;

use InvalidArgumentException;
use OCA\Social\Atproto\AppView\AppViewClient;
use OCA\Social\Atproto\Identity\IdentityService;
use OCA\Social\Atproto\Protocol\Syntax;
use OCA\Social\Exceptions\AtprotoException;
use OCA\Social\Model\ActivityPub\Actor\Person;
use OCA\Social\Service\DurableCache;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Bluesky's trending topics (each a custom feed or a search) and the accounts
 * it suggests to the person, for Discover. Trends are shared and cached a few
 * minutes; an AppView without trends yields nothing. Suggestion failures are
 * reported to the client so it can retry a page without losing the previous one.
 */
class BlueskyDiscovery {
	/** how long the trending topics are kept */
	private const TRENDS_KEPT = 600;
	private const TRENDS_LIMIT = 10;
	private const SUGGESTIONS_LIMIT = 20;

	/** The `DurableCache` namespace and key of the trending topics. */
	private const CACHE_NAMESPACE = 'social-atproto-discovery';
	private const TRENDS_KEY = 'trends';

	public function __construct(
		private AppViewClient $appView,
		private IdentityService $identities,
		private DurableCache $durableCache,
		private LoggerInterface $logger,
		private ?BlueskyBlockedBy $blockedBy = null,
	) {
	}

	/**
	 * The topics trending on Bluesky: each with what it is called and either
	 * the `at://` URI of the custom feed it opens or the text to search for.
	 *
	 * @return list<array{topic: string, label: string, feed: string, search: string}>
	 */
	public function trends(): array {
		$kept = $this->durableCache->get(self::CACHE_NAMESPACE, self::TRENDS_KEY);
		if (is_array($kept)) {
			return $kept;
		}
		try {
			$answer = $this->appView->query('app.bsky.unspecced.getTrendingTopics', ['limit' => self::TRENDS_LIMIT]);
		} catch (Throwable $e) {
			// an AppView without trends is asked again only when they are due
			$this->logger->info('Bluesky trends not read', ['exception' => $e]);
			$this->durableCache->set(self::CACHE_NAMESPACE, self::TRENDS_KEY, [], self::TRENDS_KEPT);

			return [];
		}
		$trends = [];
		foreach (is_array($answer['topics'] ?? null) ? $answer['topics'] : [] as $topic) {
			$trend = is_array($topic) ? $this->trend($topic) : null;
			if ($trend !== null) {
				$trends[] = $trend;
			}
		}
		$this->durableCache->set(self::CACHE_NAMESPACE, self::TRENDS_KEY, $trends, self::TRENDS_KEPT);

		return $trends;
	}

	/**
	 * The accounts Bluesky suggests to the person, as a client shows an
	 * account: `acct` is the handle, which is how one is followed here.
	 *
	 * @return array{accounts: list<array{id: string, acct: string, username: string, display_name: string, avatar: string, note: string, url: string}>, cursor: string}
	 */
	public function suggestions(Person $viewer, int $limit = self::SUGGESTIONS_LIMIT, string $cursor = ''): array {
		if (strlen($cursor) > 2048) {
			throw new InvalidArgumentException('Invalid suggestions cursor');
		}
		$params = ['limit' => max(1, min(self::SUGGESTIONS_LIMIT, $limit))] + ($cursor !== '' ? ['cursor' => $cursor] : []);
		$identity = $this->identities->activeForActor($viewer);
		$answer = $identity !== null
			? $this->appView->queryAs($identity->did, $this->identities->signingKey($identity), 'app.bsky.actor.getSuggestions', $params)
			: $this->appView->query('app.bsky.actor.getSuggestions', $params);
		if (!is_array($answer['actors'] ?? null)) {
			throw new AtprotoException('Invalid suggestions response');
		}
		if ($identity !== null) {
			$this->blockedBy?->learn($viewer, $answer);
		}
		$accounts = [];
		$seenDids = [];
		$seenHandles = [];
		foreach (array_slice($answer['actors'], 0, self::SUGGESTIONS_LIMIT) as $actor) {
			$handle = is_array($actor) && is_string($actor['handle'] ?? null) ? strtolower($actor['handle']) : '';
			$did = is_array($actor) && is_string($actor['did'] ?? null) ? $actor['did'] : '';
			if (!Syntax::isResolvableHandle($handle) || !Syntax::isDid($did) || isset($seenDids[$did]) || isset($seenHandles[$handle]) || is_string($actor['viewer']['following'] ?? null)) {
				continue;
			}
			$seenDids[$did] = true;
			$seenHandles[$handle] = true;
			$accounts[] = [
				'id' => $did,
				'acct' => $handle,
				'username' => $handle,
				'display_name' => is_string($actor['displayName'] ?? null) ? $actor['displayName'] : '',
				'avatar' => is_string($actor['avatar'] ?? null) ? $actor['avatar'] : '',
				'note' => htmlspecialchars(is_string($actor['description'] ?? null) ? $actor['description'] : '', ENT_QUOTES | ENT_HTML5),
				'url' => 'https://bsky.app/profile/' . $handle,
			];
		}
		$next = is_string($answer['cursor'] ?? null) ? $answer['cursor'] : '';

		return ['accounts' => $accounts, 'cursor' => $next !== $cursor && strlen($next) <= 2048 ? $next : ''];
	}

	/**
	 * One trending topic: its link is a path on bsky.app, a feed's or a
	 * search's; anything else is not one this app can open.
	 *
	 * @return array{topic: string, label: string, feed: string, search: string}|null
	 */
	private function trend(array $topic): ?array {
		$name = trim((string)($topic['topic'] ?? ''));
		$label = trim((string)($topic['displayName'] ?? '')) ?: $name;
		$link = (string)($topic['link'] ?? '');
		if ($name === '') {
			return null;
		}
		if (preg_match('#^/profile/([^/?\#]+)/feed/([^/?\#]+)$#', $link, $m) === 1) {
			$did = $this->didOf(rawurldecode($m[1]));

			return $did === '' ? null : ['topic' => $name, 'label' => $label, 'feed' => 'at://' . $did . '/app.bsky.feed.generator/' . rawurldecode($m[2]), 'search' => ''];
		}
		$query = [];
		parse_str((string)parse_url($link, PHP_URL_QUERY), $query);
		$search = is_string($query['q'] ?? null) ? trim($query['q']) : '';

		return ['topic' => $name, 'label' => $label, 'feed' => '', 'search' => $search !== '' ? $search : $name];
	}

	private function didOf(string $actor): string {
		if (Syntax::isDid($actor)) {
			return $actor;
		}
		try {
			$did = (string)($this->appView->query('com.atproto.identity.resolveHandle', ['handle' => $actor])['did'] ?? '');
		} catch (Throwable) {
			return '';
		}

		return Syntax::isDid($did) ? $did : '';
	}
}
