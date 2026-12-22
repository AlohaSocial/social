<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Integration\Api;

use OCA\Social\Db\StreamRequest;
use OCA\Social\Model\ActivityPub\Actor\Person;
use OCA\Social\Model\ActivityPub\Object\Note;
use OCA\Social\Model\ActivityPub\Stream;
use OCA\Social\Model\Details;
use OCA\Social\Service\ProcessMemos;
use OCA\Social\Service\StreamService;
use OCP\Server;

/**
 * What the posts of a thread refer to — the post above, the post answered,
 * the post quoted, whether one follows the other — is read for the whole
 * thread at once, and says exactly what reading it post by post says: what
 * the reader may not see stays hidden.
 */
class ThreadReferencesTest extends ReaderTestCase {
	private function streams(): StreamService {
		$streams = Server::get(StreamService::class);
		$streams->setViewer($this->viewer());

		return $streams;
	}

	private function nidOf(Note $note): string {
		return (string)Server::get(StreamRequest::class)->getStreamById($note->getId())->getNid();
	}

	private function answer(Person $author, Note $to, ?Note $quote = null, bool $followersOnly = false, array $details = []): Note {
		return $this->post($author, 'an answer', static function (Note $note) use ($author, $to, $quote, $followersOnly, $details): void {
			$note->setInReplyTo($to->getId());
			if ($quote !== null) {
				$note->setQuote($quote->getId())->setQuoteState(Note::QUOTE_ACCEPTED);
			}
			if ($followersOnly) {
				$note->setTo($author->getFollowers())->setCcArray([]);
			}
			foreach ($details as $key => $value) {
				$note->setDetailArray($key, $value);
			}
		});
	}

	private function followersOnly(Person $author): Note {
		return $this->post($author, 'for my followers', static function (Note $note) use ($author): void {
			$note->setTo($author->getFollowers())->setCcArray([]);
		});
	}

	public function testABatchSaysWhatSingleLookupsSayAndKeepsHiddenPostsHidden(): void {
		$friend = $this->remoteActor('friend');
		$stranger = $this->remoteActor('stranger');
		$this->follow($friend);
		$root = $this->post($stranger, 'the first post');
		$policy = static fn (Person $author): array => [
			Details::POLICIES => [Note::INTERACTION_REPLY => Note::QUOTE_POLICY_NOBODY],
			Details::POLICY_GRANTEES => [Note::INTERACTION_REPLY => [$author->getFollowers()]],
		];
		$shown = $this->answer($friend, $root, $this->followersOnly($friend), details: $policy($friend));
		$hidden = $this->answer($stranger, $root, $this->followersOnly($stranger), details: $policy($stranger));
		$missing = $this->answer($stranger, $root);
		$quotesAnAnswer = $this->answer($friend, $shown, $missing);

		$context = $this->streams()->getContextByNid($this->nidOf($root));
		$batched = $this->export($context['descendants']);
		ProcessMemos::reset();
		$this->assertSame($this->export($context['descendants']), $batched);

		$this->assertCount(4, $batched);
		$this->assertStringContainsString('for my followers', $batched[$shown->getId()]['quote']['quoted_status']['content']);
		$this->assertNull($batched[$hidden->getId()]['quote']['quoted_status'], 'a quote does not open a followers-only post');
		$this->assertSame($this->nidOf($root), $batched[$hidden->getId()]['in_reply_to_id']);
		$this->assertSame((string)$stranger->getNid(), $batched[$hidden->getId()]['in_reply_to_account_id']);
		$quoted = $batched[$quotesAnAnswer->getId()]['quote']['quoted_status'];
		$this->assertSame($this->nidOf($root), $quoted['in_reply_to_id'], 'a quoted post names its parent as well');
		$this->assertTrue($batched[$shown->getId()]['interaction_policy']['reply']);
		$this->assertFalse($batched[$hidden->getId()]['interaction_policy']['reply']);
	}

	public function testTheChainAboveEndsAtTheFirstPostTheReaderMayNotSee(): void {
		$author = $this->remoteActor('author');
		$chain = [$this->post($author, 'the first post')];
		for ($i = 1; $i < 16; $i++) {
			$chain[] = $this->answer($author, end($chain), followersOnly: $i === 3);
		}
		$opened = array_pop($chain);

		$ancestors = $this->streams()->getContextByNid($this->nidOf($opened))['ancestors'];

		$this->assertSame(
			array_map(static fn (Note $note): string => $note->getId(), array_slice($chain, 4)),
			array_map(static fn (Stream $post): string => $post->getId(), $ancestors)
		);
	}

	public function testTheChainAboveIsReadAsFarAsMastodonReadsIt(): void {
		$author = $this->remoteActor('author');
		$chain = [$this->post($author, 'the first post')];
		for ($i = 1; $i < 46; $i++) {
			$chain[] = $this->answer($author, end($chain));
		}
		$opened = array_pop($chain);

		$ancestors = $this->streams()->getContextByNid($this->nidOf($opened))['ancestors'];

		$this->assertSame(
			array_map(static fn (Note $note): string => $note->getId(), array_slice($chain, -40)),
			array_map(static fn (Stream $post): string => $post->getId(), $ancestors)
		);
	}

	/**
	 * @param Stream[] $posts
	 *
	 * @return array<string, array<string, mixed>> by ActivityPub id
	 */
	private function export(array $posts): array {
		$exported = [];
		foreach ($posts as $post) {
			$exported[$post->getId()] = json_decode((string)json_encode($post->exportAsLocal()), true);
		}

		return $exported;
	}
}
