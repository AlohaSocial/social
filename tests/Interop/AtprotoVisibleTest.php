<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Interop;

use OCA\Social\Atproto\Identity\IdentityService;
use OCA\Social\Atproto\Publisher\Publisher;
use OCA\Social\Atproto\Repository\RepositoryService;
use OCA\Social\Tests\Interop\Bluesky\DevNetwork;
use OCP\Server;
use PHPUnit\Framework\TestCase;

/**
 * Phase 1 of the Bluesky work, demonstrated against the official software:
 * a local account is a Bluesky account the development network can resolve,
 * its public post is indexed by the AppView, a Bluesky user follows it and
 * likes the post, an edit and a delete are followed through, and the relay
 * (when the job runs one) has verified the repository's commits.
 *
 * Nothing is stubbed: the PLC directory, the PDS the Bluesky user is on and
 * the AppView are the reference implementation; the firehose the AppView
 * reads is this app's daemon behind the job's web server.
 */
class AtprotoVisibleTest extends TestCase {
	private DevNetwork $network;
	private LocalAccount $alice;

	protected function setUp(): void {
		$network = DevNetwork::fromEnvironment();
		if ($network === null) {
			$this->markTestSkipped('no Bluesky development network (ATPROTO_NETWORK_FILE)');
		}
		$this->network = $network;
		$this->alice = LocalAccount::create('atp');
	}

	/**
	 * Sensitive media reaches the AppView with the self-label its author
	 * chose, and with `porn`, the one Bluesky apps hide, when none was.
	 */
	public function testSensitiveMediaCarriesTheLabelItsAuthorChose(): void {
		$identity = Server::get(IdentityService::class)->forActor($this->alice->actor);
		$this->assertNotNull($identity);
		$image = imagecreatetruecolor(32, 24);
		imagefill($image, 0, 0, (int)imagecolorallocate($image, 20, 120, 200));
		$path = (string)tempnam(sys_get_temp_dir(), 'atp') . '.png';
		imagepng($image, $path);
		$chosen = 'Life drawing ' . bin2hex(random_bytes(4));
		$unnamed = 'Behind a warning ' . bin2hex(random_bytes(4));
		$this->alice->postFile($path, 'image/png', $chosen, ['spoiler_text' => 'nudity', 'sensitive' => true, 'bluesky_label' => 'nudity']);
		$this->alice->postFile($path, 'image/png', $unnamed, ['spoiler_text' => 'spoilers', 'sensitive' => true]);
		@unlink($path);
		Server::get(Publisher::class)->reconcile();

		foreach ([$chosen => 'nudity', $unnamed => 'porn'] as $words => $label) {
			$labels = $this->network->await(function () use ($identity, $words): ?array {
				foreach ($this->network->authorFeed($identity->did) as $item) {
					if (str_contains((string)($item['post']['record']['text'] ?? ''), $words)) {
						return array_column($item['post']['record']['labels']['values'] ?? [], 'val');
					}
				}

				return null;
			});
			$this->assertNotNull($labels, 'the AppView indexed the post');
			$this->assertEqualsCanonicalizing(['!warn', $label], $labels);
		}
	}

	public function testALocalAccountIsVisibleOnBlueskyAndFollowedFromThere(): void {
		// the identity: made on first need, registered with the directory the
		// job runs, and resolvable from the Bluesky side both ways
		$identity = Server::get(IdentityService::class)->forActor($this->alice->actor);
		$this->assertNotNull($identity, 'the account got a Bluesky identity');
		$this->assertStringEndsWith('.nextcloud.test', $identity->handle);
		$document = $this->network->await(fn () => $this->network->didDocument($identity->did));
		$this->assertNotNull($document, 'the directory knows the DID');
		$this->assertSame(['at://' . $identity->handle], $document['alsoKnownAs']);
		$this->assertSame('https://nextcloud.test', $document['service'][0]['serviceEndpoint']);
		// the AppView learns the handle off this app's firehose and verifies
		// it against this app's handle host, so it is asked until it knows
		$resolved = $this->network->await(fn () => $this->network->resolveHandle($identity->handle) === $identity->did ? $identity->did : null);
		$this->assertSame($identity->did, $resolved, 'the AppView resolves the handle through this app');

		// a public post goes to Bluesky as it is made; the AppView indexes it
		// off this app's firehose
		$words = 'Visible on Bluesky ' . bin2hex(random_bytes(4));
		$status = $this->alice->postStatus($words . ' https://nextcloud.com #interop');
		Server::get(Publisher::class)->reconcile();
		$feedItem = $this->network->await(function () use ($identity, $words): ?array {
			foreach ($this->network->authorFeed($identity->did) as $item) {
				if (str_contains((string)($item['post']['record']['text'] ?? ''), $words)) {
					return $item['post'];
				}
			}

			return null;
		});
		$this->assertNotNull($feedItem, 'the AppView indexed the post from the firehose');
		$this->assertSame($identity->handle, $feedItem['author']['handle']);
		$facets = $feedItem['record']['facets'] ?? [];
		$this->assertNotEmpty($facets, 'the link and the hashtag are facets');

		$profile = $this->network->await(fn () => $this->network->profile($identity->handle));
		$this->assertNotNull($profile, 'the profile is found by handle');
		$this->assertSame($identity->did, $profile['did']);

		// a Bluesky user follows and likes
		$bobDid = $this->network->createUser('bob' . bin2hex(random_bytes(2)));
		$this->network->follow($identity->did);
		$followers = $this->network->await(fn () => in_array($bobDid, $this->network->followers($identity->did), true) ? true : null);
		$this->assertTrue($followers, 'the AppView lists the Bluesky follower');
		$this->network->like((string)$feedItem['uri'], (string)$feedItem['cid']);
		$liked = $this->network->await(function () use ($identity, $feedItem): ?int {
			foreach ($this->network->authorFeed($identity->did) as $item) {
				if (($item['post']['uri'] ?? '') === $feedItem['uri'] && (int)($item['post']['likeCount'] ?? 0) > 0) {
					return (int)$item['post']['likeCount'];
				}
			}

			return null;
		});
		$this->assertSame(1, $liked, 'the like counted on the AppView');

		// a pin here is the profile's pinned post there
		$this->alice->post('/api/v1/statuses/' . rawurlencode((string)$status['id']) . '/pin');
		Server::get(Publisher::class)->publishProfile($this->alice->actor);
		$pinned = $this->network->await(fn () => ($this->network->profile($identity->did)['pinnedPost']['uri'] ?? '') === $feedItem['uri'] ? true : null);
		$this->assertNotNull($pinned, 'the AppView shows the post pinned');

		// the relay, when the job runs one, has verified the commits
		$relayStatus = $this->network->await(fn () => $this->network->relayRepoStatus($identity->did), 30);
		if ($this->network->relay !== '') {
			$this->assertNotNull($relayStatus, 'the relay has the repository');
			$this->assertTrue($relayStatus['active']);
			$this->assertSame(Server::get(RepositoryService::class)->getHead($identity->did)?->rev, $relayStatus['rev'], 'the relay is at the same revision');
		}

		// an edit updates the record in place; the AppView shows the new text
		// under the same URI
		$edited = $words . ' (edited)';
		$this->alice->editStatus((string)$status['id'], $edited);
		Server::get(Publisher::class)->reconcile();
		$editedItem = $this->network->await(function () use ($identity, $edited): ?array {
			foreach ($this->network->authorFeed($identity->did) as $item) {
				if (($item['post']['record']['text'] ?? '') === $edited || str_starts_with((string)($item['post']['record']['text'] ?? ''), $edited)) {
					return $item['post'];
				}
			}

			return null;
		});
		$this->assertNotNull($editedItem, 'the edit reached the AppView');
		$this->assertSame($feedItem['uri'], $editedItem['uri'], 'an edit keeps the record URI');

		// a delete takes it off
		$this->alice->deleteStatus((string)$status['id']);
		Server::get(Publisher::class)->reconcile();
		$gone = $this->network->await(function () use ($identity, $editedItem): ?bool {
			foreach ($this->network->authorFeed($identity->did) as $item) {
				if (($item['post']['uri'] ?? '') === $editedItem['uri']) {
					return null;
				}
			}

			return true;
		});
		$this->assertTrue($gone, 'the deleted post left the AppView');
	}

	public function testLongPostsAndEditsReachTheAppViewAsACompleteThread(): void {
		$identity = Server::get(IdentityService::class)->forActor($this->alice->actor);
		$this->assertNotNull($identity);

		$initial = 'Long initial ' . implode(' ', array_map(static fn (int $n): string => sprintf('word%03d', $n), range(1, 100)));
		$status = $this->alice->postStatus($initial);
		Server::get(Publisher::class)->reconcile();
		$root = $this->network->await(function () use ($identity, $initial): ?array {
			foreach ($this->network->authorFeed($identity->did) as $item) {
				$post = $item['post'] ?? [];
				if (str_starts_with((string)($post['record']['text'] ?? ''), 'Long initial ')) {
					return $post;
				}
			}
			return null;
		});
		$this->assertNotNull($root, 'the long post root reached the AppView');
		$uri = (string)$root['uri'];
		$socialUrl = (string)($status['url'] ?? '');
		$this->assertNotSame('', $socialUrl, 'the Social post has a canonical page URL');
		$initialWords = preg_split('/\s+/u', $initial) ?: [];
		$initialThread = $this->network->await(function () use ($uri, $initialWords): ?array {
			$thread = $this->network->postThread($uri);
			$parts = self::threadParts($thread ?? []);
			$visible = implode(' ', array_column($parts, 'text'));
			foreach ($initialWords as $word) {
				if (!str_contains($visible, $word)) {
					return null;
				}
			}
			return $parts;
		});
		$this->assertNotNull($initialThread, 'every word is visible across the indexed continuation thread');
		$this->assertGreaterThan(1, count($initialThread), 'the AppView has indexed continuation records');
		$this->assertStringNotContainsString($socialUrl, $initialThread[0]['text'], 'the root preview does not append the Social link before the full text');
		$this->assertStringContainsString($socialUrl, $initialThread[array_key_last($initialThread)]['text'], 'the Social link follows the full text at the end of the thread');

		$short = 'Shortened edit ' . bin2hex(random_bytes(4));
		$this->alice->editStatus((string)$status['id'], $short);
		Server::get(Publisher::class)->reconcile();
		$shortThread = $this->network->await(function () use ($uri, $short): ?array {
			$thread = $this->network->postThread($uri);
			$parts = self::threadParts($thread ?? []);
			if (($parts[0]['text'] ?? '') !== $short || count($parts) !== 1) {
				return null;
			}
			return $parts;
		});
		$this->assertNotNull($shortThread, 'the AppView shows the shortened edit and no obsolete continuation');

		$expanded = 'Expanded edit ' . implode(' ', array_map(static fn (int $n): string => sprintf('fresh%03d', $n), range(1, 100)));
		$this->alice->editStatus((string)$status['id'], $expanded);
		Server::get(Publisher::class)->reconcile();
		$expandedWords = preg_split('/\s+/u', $expanded) ?: [];
		$expandedThread = $this->network->await(function () use ($uri, $expandedWords): ?array {
			$parts = self::threadParts($this->network->postThread($uri) ?? []);
			$visible = implode(' ', array_column($parts, 'text'));
			foreach ($expandedWords as $word) {
				if (!str_contains($visible, $word)) {
					return null;
				}
			}
			return $parts;
		});
		$this->assertNotNull($expandedThread, 'all newly edited words are visible across the thread');
		$this->assertGreaterThan(1, count($expandedThread));
		$this->assertStringContainsString($socialUrl, $expandedThread[array_key_last($expandedThread)]['text'], 'the edited thread still ends with the Social link');
		$this->assertSame($uri, $this->network->postView($uri)['uri'] ?? null, 'editing keeps the root post URI');
	}

	/** @return list<array{text: string}> */
	private static function threadParts(array $thread): array {
		$post = $thread['post'] ?? [];
		$record = $post['record'] ?? [];
		$parts = is_string($record['text'] ?? null) ? [['text' => $record['text']]] : [];
		$replies = is_array($thread['replies'] ?? null) ? $thread['replies'] : [];
		foreach ($replies as $reply) {
			if (is_array($reply)) {
				$parts = [...$parts, ...self::threadParts($reply)];
			}
		}
		return $parts;
	}
}
