<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Model\ActivityPub;

use OCA\Social\Model\ActivityPub\ACore;
use OCA\Social\Model\ActivityPub\Activity\Create;
use OCA\Social\Model\ActivityPub\Object\Note;
use OCA\Social\Model\ActivityPub\Stream;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class StreamReplyRuleTest extends TestCase {
	private const ALICE = 'https://cloud.example.org/apps/social/@alice';
	private const CAROL = 'https://remote.example/users/carol';

	private function post(string $rule): Note {
		$note = new Note();
		$note->setId(self::ALICE . '/1');
		$note->setLocal(true);
		$note->setVisibility(Stream::TYPE_PUBLIC);
		$note->setAttributedTo(self::ALICE);
		$note->setTo(ACore::CONTEXT_PUBLIC);
		$note->addCc(self::ALICE . '/followers');
		$note->addCc(self::CAROL);
		$note->setReplyRule($rule);

		return $note;
	}

	public static function rules(): iterable {
		yield 'followers' => [Stream::REPLY_RULE_FOLLOWERS, [self::ALICE . '/followers', self::ALICE]];
		yield 'the accounts followed' => [Stream::REPLY_RULE_FOLLOWING, [self::ALICE . '/following', self::ALICE]];
		yield 'the accounts mentioned' => [Stream::REPLY_RULE_MENTIONED, [self::CAROL, self::ALICE]];
		yield 'nobody' => [Stream::REPLY_RULE_NOBODY, [self::ALICE]];
	}

	/** @param string[] $approved */
	#[DataProvider('rules')]
	public function testTheRuleIsSaidAsCanReplyWithTheAuthorAlways(string $rule, array $approved): void {
		$post = $this->post($rule);

		$this->assertSame(['automaticApproval' => $approved], $post->exportAsActivityPub()['interactionPolicy']['canReply'] ?? null);
		$this->assertSame($rule, $post->exportAsLocal()['reply_policy']);
	}

	public function testEverybodyIsWhatSayingNothingMeans(): void {
		$post = $this->post('');

		$this->assertSame(Stream::REPLY_RULE_EVERYONE, $post->getReplyRule());
		// stated all the same: GoToSocial reads a clause a server leaves out as
		// one it does not enforce
		$this->assertSame(
			['automaticApproval' => [ACore::CONTEXT_PUBLIC, $post->getAttributedTo()]],
			$post->exportAsActivityPub()['interactionPolicy']['canReply']
		);
		$this->assertSame(Stream::REPLY_RULE_EVERYONE, $post->exportAsLocal()['reply_policy']);
	}

	/**
	 * Pixelfed reads `commentsEnabled`, not `interactionPolicy`: without it a
	 * Pixelfed reader gets a comment box for a reply this instance drops.
	 * The term is defined in the document's own context, so a signature
	 * covers it, both on the post and on the `Create` that carries it.
	 */
	public static function restrictedRules(): iterable {
		foreach (self::rules() as $name => [$rule]) {
			yield $name => [$rule];
		}
	}

	#[DataProvider('restrictedRules')]
	public function testARestrictedRuleTurnsPixelfedsCommentsOff(string $rule): void {
		$post = $this->post($rule);

		$wire = $post->exportAsActivityPub();
		$this->assertFalse($wire['commentsEnabled'] ?? null);
		$this->assertSame('pixelfed:commentsEnabled', end($wire['@context'])['commentsEnabled'] ?? null);

		$create = new Create();
		$create->setId(self::ALICE . '/1/activity');
		$create->setObject($this->post($rule));
		$wire = json_decode((string)json_encode($create), true);
		$this->assertFalse($wire['object']['commentsEnabled'] ?? null);
		$this->assertSame('http://pixelfed.org/ns#', end($wire['@context'])['pixelfed'] ?? null);
	}

	public function testAPostOpenToEverybodySaysNothingToPixelfed(): void {
		$wire = $this->post('')->exportAsActivityPub();

		$this->assertArrayNotHasKey('commentsEnabled', $wire);
		$this->assertArrayNotHasKey('commentsEnabled', end($wire['@context']));
	}

	/**
	 * Pixelfed's `capabilities.reply` without the public collection is
	 * comments off too: the string `"[]"` today, `null` from older versions.
	 */
	public static function pixelfedCommentsOff(): iterable {
		yield 'commentsEnabled false' => [['commentsEnabled' => false]];
		yield 'capabilities.reply "[]"' => [['capabilities' => ['reply' => '[]']]];
		yield 'capabilities.reply null' => [['capabilities' => ['reply' => null]]];
	}

	/** @param array<string, mixed> $fields */
	#[DataProvider('pixelfedCommentsOff')]
	public function testPixelfedsCommentsOffKeepsEvenAMentionedAccountOut(array $fields): void {
		$post = new Stream();
		$post->import($fields + [
			'id' => 'https://pixelfed.example/p/carol/1',
			'type' => 'Note',
			'attributedTo' => self::CAROL,
			'to' => [ACore::CONTEXT_PUBLIC],
			'cc' => [self::ALICE],
		]);

		$this->assertFalse($post->allowsInteraction(Stream::INTERACTION_REPLY, self::ALICE));
		$this->assertTrue($post->allowsInteraction(Stream::INTERACTION_REPLY, self::CAROL));
		$this->assertTrue($post->allowsInteraction(Stream::INTERACTION_LIKE, self::ALICE));
	}

	public function testPixelfedsCommentsOnLetsEverybodyReply(): void {
		$post = new Stream();
		$post->import([
			'id' => 'https://pixelfed.example/p/carol/2',
			'type' => 'Note',
			'attributedTo' => self::CAROL,
			'commentsEnabled' => true,
			'capabilities' => ['reply' => ACore::CONTEXT_PUBLIC],
		]);

		$this->assertSame('', $post->getInteractionPolicy(Stream::INTERACTION_REPLY));
		$this->assertTrue($post->allowsInteraction(Stream::INTERACTION_REPLY, self::ALICE));
	}

	public function testSomebodyElsesPostHasNoRuleOfOurs(): void {
		$post = $this->post(Stream::REPLY_RULE_NOBODY);
		$post->setLocal(false);

		$this->assertNull($post->exportAsLocal()['reply_policy']);
	}
}
