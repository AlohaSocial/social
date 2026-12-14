<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Db;

use OCA\Social\AP;
use OCA\Social\Db\ActionsRequest;
use OCA\Social\Db\CacheActorsRequest;
use OCA\Social\Db\DiscoveryRequest;
use OCA\Social\Db\FollowsRequest;
use OCA\Social\Db\SocialQueryBuilder;
use OCA\Social\Model\ActivityPub\Object\Document;
use OCA\Social\Model\ActivityPub\Object\Like;
use OCA\Social\Model\Client\Options\ProbeOptions;
use OCA\Social\Tests\Model\TActivityPubMocks;
use OCA\Social\Tools\IExtendedQueryBuilder;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IURLGenerator;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * The account lists — `favourited_by`, `reblogged_by`, `followers`,
 * `following`, the directory and the suggestions — read each account with
 * its cached icon joined in. Without the icon a local account that has a
 * picture was sent with `avatar_default: true`, which the web interface draws
 * as a pattern instead of the picture, and a remote one with the placeholder.
 */
#[AllowMockObjectsWithoutExpectations]
class AccountListIconJoinTest extends TestCase {
	use TActivityPubMocks;

	private const POST = 'https://cloud.example/@bob/1';

	protected function setUp(): void {
		$this->installActivityPub();
	}

	protected function tearDown(): void {
		AP::set(null);
		\OC::$server->reset();
	}

	/** A select builder that answers every chained call with itself. */
	private function builder(): SocialQueryBuilder&MockObject {
		$qb = $this->createMock(SocialQueryBuilder::class);
		foreach (['select', 'selectAlias', 'from', 'where', 'andWhere', 'leftJoin', 'orderBy', 'addOrderBy'] as $method) {
			$qb->method($method)->willReturnCallback(static fn (): SocialQueryBuilder => $qb);
		}
		$qb->method('getType')->willReturn(IExtendedQueryBuilder::SELECT);
		$qb->method('getDefaultSelectAlias')->willReturn('ca');
		$qb->method('expr')->willReturn(new FakeExpressions());
		$qb->method('prim')->willReturnCallback(static fn (string $id): string => md5($id));
		$qb->method('createNamedParameter')->willReturnCallback(static fn (mixed $value): string => is_array($value) ? ':list' : (string)$value);

		return $qb;
	}

	public function testFavouritedAndRebloggedByJoinTheIcon(): void {
		$qb = $this->builder();
		$qb->expects($this->once())->method('leftJoinCacheDocuments')->with('icon_id', 'ca', 'ca_cd_', 'cacd');

		$request = $this->getMockBuilder(ActionsRequest::class)
			->disableOriginalConstructor()
			->onlyMethods(['getActionsSelectSql', 'limitToPrim', 'getActionsFromRequest'])
			->getMock();
		$request->method('getActionsSelectSql')->willReturn($qb);
		$request->method('getActionsFromRequest')->willReturn([]);

		$request->getActionsOnObject(self::POST, Like::TYPE, 20);
	}

	public function testTheFollowListsReadThroughFollowsJoinTheIcon(): void {
		$qb = $this->builder();
		$qb->expects($this->once())->method('leftJoinCacheDocuments')->with('icon_id', 'ca', 'ca_cd_', 'cacd');

		$request = $this->getMockBuilder(FollowsRequest::class)
			->disableOriginalConstructor()
			->onlyMethods(['getFollowsSelectSql', 'getQueryBuilder', 'limitToPrim', 'leftJoinDetails', 'getFollowsFromRequest'])
			->getMock();
		$request->method('getFollowsSelectSql')->willReturn($qb);
		$request->method('getQueryBuilder')->willReturn($qb);
		$request->method('getFollowsFromRequest')->willReturn([]);

		$request->getFollowersByActorId('https://cloud.example/@alice', 20);
	}

	/** @return array<string, array{string}> */
	public static function directions(): array {
		return [
			'followers' => [ProbeOptions::FOLLOWERS],
			'following' => [ProbeOptions::FOLLOWING],
		];
	}

	#[DataProvider('directions')]
	public function testTheFollowersAndFollowingOfAnAccountJoinTheIcon(string $direction): void {
		$qb = $this->builder();
		$qb->expects($this->once())->method('leftJoinCacheDocuments')->with('icon_id');

		$request = $this->getMockBuilder(CacheActorsRequest::class)
			->disableOriginalConstructor()
			->onlyMethods(['getCacheActorsSelectSql', 'getCacheActorsFromRequest'])
			->getMock();
		$request->method('getCacheActorsSelectSql')->willReturn($qb);
		$request->expects($this->once())->method('getCacheActorsFromRequest')->with($qb)->willReturn([]);

		$options = $this->createStub(ProbeOptions::class);
		$options->method('getProbe')->willReturn($direction);
		$options->method('getAccountId')->willReturn('https://cloud.example/@alice');
		$options->method('getFormat')->willReturn(0);

		$this->assertSame([], $request->probeActors($options));
	}

	public function testTheDirectoryAndSuggestionsJoinTheIcon(): void {
		$qb = $this->builder();
		$qb->expects($this->once())->method('leftJoinCacheDocuments')->with('icon_id');

		$request = $this->getMockBuilder(DiscoveryRequest::class)
			->disableOriginalConstructor()
			->onlyMethods(['getDiscoveryActorsSelectSql', 'getCacheActorsFromRequest'])
			->getMock();
		$request->method('getDiscoveryActorsSelectSql')->willReturn($qb);
		$request->expects($this->once())->method('getCacheActorsFromRequest')->with($qb)->willReturn([]);

		$this->assertSame([], $request->actorsByPrims([md5('https://cloud.example/@alice')]));
	}

	/** What the joined icon makes of a local account in the list: its own picture, not a placeholder. */
	public function testALocalAccountReadWithItsIconHasNoPlaceholder(): void {
		$urlGenerator = $this->createStub(IURLGenerator::class);
		$urlGenerator->method('linkToRouteAbsolute')->willReturnCallback(
			static fn (string $route, array $parameters = []): string => 'https://cloud.example/' . $route . '?' . http_build_query($parameters)
		);
		\OC::$server->register(IURLGenerator::class, $urlGenerator);

		$qb = new SocialQueryBuilder($this->createStub(IQueryBuilder::class), $urlGenerator);
		$actor = $qb->parseLeftJoinCacheActors([
			'ca_id' => 'https://cloud.example/users/alice',
			'ca_type' => 'Person',
			'ca_preferred_username' => 'alice',
			'ca_local' => '1',
			'ca_cd_id' => 'https://cloud.example/users/alice#avatar',
			'ca_cd_type' => 'Image',
			'ca_cd_url' => 'https://cloud.example/avatar/alice?v=3',
			'ca_cd_local_copy' => Document::COPY_LOCAL_AVATAR,
		], 'ca_');

		$account = $actor->exportAsLocal();

		$this->assertFalse($account['avatar_default']);
		$this->assertSame('https://cloud.example/social.Avatar.avatar?username=alice&size=128&v=3', $account['avatar']);
	}
}
