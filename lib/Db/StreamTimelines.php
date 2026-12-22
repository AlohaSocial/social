<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Db;

use DateTime;
use DateTimeZone;
use Exception;
use InvalidArgumentException;
use OCA\Social\AP;
use OCA\Social\Model\ActivityPub\ACore;
use OCA\Social\Model\ActivityPub\Actor\Person;
use OCA\Social\Model\ActivityPub\Internal\SocialAppNotification;
use OCA\Social\Model\ActivityPub\Object\Document;
use OCA\Social\Model\ActivityPub\Object\Mention;
use OCA\Social\Model\ActivityPub\Object\Question;
use OCA\Social\Model\ActivityPub\Stream;
use OCA\Social\Model\Client\Options\ProbeOptions;
use OCA\Social\Model\Details;
use OCA\Social\Model\Moderation;
use OCA\Social\Service\ConfigService;
use OCA\Social\Tools\Exceptions\DateTimeException;
use OCA\Social\Tools\Nid;
use OCP\DB\QueryBuilder\IQueryBuilder;

/**
 * Every timeline `StreamRequest` can be asked for. A timeline is answered in
 * two steps, choosing the nids of a page and then reading those posts: each
 * `getTimeline*` pairs with a `*TimelineNids`, and the private helpers are
 * the filters they share. A trait, as all of it reaches into
 * `StreamRequest`'s query builders, viewer and requests.
 */
trait StreamTimelines {
	/**
	 * @param ProbeOptions $options
	 *
	 * @return Stream[]
	 */
	public function getTimeline(ProbeOptions $options): array {
		$this->timelineReach = '0';
		$this->timelineHasMore = false;
		switch (strtolower($options->getProbe())) {
			case ProbeOptions::ACCOUNT:
				$result = $this->getTimelineAccount($options);
				break;
			case ProbeOptions::HOME:
				$result = $this->getTimelineHome($options);
				break;
			case ProbeOptions::DIRECT:
				$result = $this->getTimelineDirect($options);
				break;
			case ProbeOptions::FAVOURITES:
				$result = $this->getTimelineFavourites($options);
				break;
			case ProbeOptions::BOOKMARKS:
				$result = $this->getTimelineBookmarks($options);
				break;
			case ProbeOptions::HASHTAG:
				$result = $this->getTimelineHashtag($options);
				break;
			case ProbeOptions::NOTIFICATIONS:
				$options->setFormat(ACore::FORMAT_NOTIFICATION);
				$result = $this->getTimelineNotifications($options);
				break;
			case ProbeOptions::PUBLIC:
				$result = $this->getTimelinePublic($options);
				break;
			default:
				return [];
		}

		if ($options->isInverted()) {
			// in case we inverted the order during the request, we revert the results
			$result = array_reverse($result);
		}

		return $result;
	}

	/**
	 * How far the last `getTimeline()` read: the last id of a full page, else
	 * the last id it considered, filtered out or not. The next page in the
	 * same direction goes on from it. '0' for a timeline that keeps no record
	 * (only home, public and hashtag do) and where nothing was read.
	 */
	public function lastTimelineReach(): string {
		return $this->timelineReach;
	}

	/** Whether there may be posts past `lastTimelineReach()`. */
	public function lastTimelineHasMore(): bool {
		return $this->timelineHasMore;
	}

	/**
	 * Cuts what was chosen to the page asked for and records where its reading
	 * ended.
	 *
	 * @param string[] $nids
	 * @param string $considered the last id looked at, where that is not the last chosen
	 * @param bool $goesOn whether there is more past `$considered`
	 *
	 * @return string[]
	 */
	private function recordedPage(array $nids, ProbeOptions $options, string $considered = '', bool $goesOn = false): array {
		$page = array_slice($nids, 0, $options->getLimit());
		$full = count($page) >= $options->getLimit();
		$last = ($page === []) ? '0' : (string)end($page);
		$this->timelineReach = ($full || $considered === '') ? $last : $considered;
		$this->timelineHasMore = $full || $goesOn;

		return $page;
	}

	/**
	 * Should return:
	 *  * Own posts,
	 *  * Followed accounts,
	 *  * Public posts carrying a hashtag the viewer follows
	 *
	 * Two pages of ids merged, not one query: an OR across the two joins can
	 * use no index. The merge is exact, as both halves are ordered and cut to
	 * the same limit, so the top `limit` of the union is within the top
	 * `limit` of each half.
	 *
	 * @param ProbeOptions $options
	 *
	 * @return Stream[]
	 */
	private function getTimelineHome(ProbeOptions $options): array {
		// which posts, decided over one column, then what they say
		$this->homeServedFromRecipients = false;
		$this->homeWindowIsLast = false;
		$window = $this->homeTimelineNids($options);
		$fast = $this->homeServedFromRecipients;
		$tagged = $this->followsAnyTag();
		$rules = $options->getFeedRules();

		if (!$fast) {
			$withTags = fn (array $nids, ProbeOptions $next): array
				=> $tagged ? $this->mergeNidPages($nids, $this->followedTagNids($next), $next) : $nids;
			$window = $withTags($window, $options);
			if ($window === []) {
				return [];
			}
			// the join query carried every filter it can: this is the page
			if ($rules === null || !$rules->needPosts()) {
				return $this->streamsByNids($this->recordedPage($window, $options), $options);
			}
			$further = fn (ProbeOptions $next): array => $withTags($this->homeTimelineNids($next), $next);
		} else {
			$last = false;
			$window = $this->homeWindow($window, $options, $this->pageWindow($options), $tagged, $last);
			if ($window === []) {
				return [];
			}
			$further = function (ProbeOptions $next, int $wanted) use ($tagged, &$last): array {
				return $last ? [] : $this->homeWindow(
					$this->homeTimelineNidsFromRecipients($next, $wanted) ?? [], $next, $wanted, $tagged, $last
				);
			};
		}

		// The fast page query narrows on one column and carries none of the
		// per-viewer filters; they are asked of the rows it chose, each a
		// lookup against a few dozen ids rather than a join across everything
		// the viewer follows.
		$read = [];
		$choose = function (array $window, ProbeOptions $next) use ($fast, $rules, &$read): array {
			$nids = $fast ? $this->homeNidsOf($window, $next) : $window;
			if ($rules === null || !$rules->needPosts()) {
				return $nids;
			}

			$kept = [];
			foreach (array_chunk($nids, self::RULES_CHUNK) as $chunk) {
				foreach ($rules->apply($this->streamsByNids($chunk, $next)) as $post) {
					$nid = (string)$post->getNid();
					$read[$nid] = $post;
					$kept[] = $nid;
				}
				if (count($kept) >= $next->getLimit()) {
					break;
				}
			}

			return $kept;
		};

		$page = $this->refilledPage($choose($window, $options), $window, $options, $further, $choose);
		if ($page === []) {
			return [];
		}

		return ($read === [])
			? $this->streamsByNids($page, $options)
			: array_map(static fn (string $nid): Stream => $read[$nid], $page);
	}

	/**
	 * One window of the fast home page: the ids read off the recipient rows
	 * and, for a viewer who follows a hashtag, those the tags add.
	 *
	 * @param string[] $nids what `homeTimelineNidsFromRecipients()` just answered
	 * @param bool $last set to whether there is nothing past this window
	 *
	 * @return string[]
	 */
	private function homeWindow(array $nids, ProbeOptions $options, int $wanted, bool $tagged, bool &$last): array {
		$last = $this->homeWindowIsLast;
		if (!$tagged) {
			return $nids;
		}

		$tagOptions = (clone $options)->setLookback($wanted);
		$tags = $this->followedTagNids($tagOptions);
		$tagsGoOn = count($tags) >= $tagOptions->getLimit();
		$window = $this->joinedWindows($nids, !$last, $tags, $tagsGoOn, $options);
		$last = $last && !$tagsGoOn;

		return $window;
	}

	/**
	 * Two halves of a window as one without a gap in it: a half that goes on
	 * says nothing about the ids past its last one, so what the other holds
	 * beyond there is left to the next window.
	 *
	 * @param string[] $first
	 * @param string[] $second
	 *
	 * @return string[]
	 */
	private function joinedWindows(array $first, bool $firstGoesOn, array $second, bool $secondGoesOn, ProbeOptions $options): array {
		$direction = $options->isInverted() ? 1 : -1;
		$within = static function (array $nids, array $other, bool $otherGoesOn) use ($direction): array {
			if (!$otherGoesOn || $other === []) {
				return $nids;
			}
			$edge = end($other);

			return array_values(array_filter($nids, static fn (int|string $nid): bool => $direction * Nid::compare($nid, $edge) <= 0));
		};

		return $this->mergeNidPages(
			$within($first, $second, $secondGoesOn), $within($second, $first, $firstGoesOn), $options, PHP_INT_MAX
		);
	}

	/** How many ids the first window of a page holds: more than the page, as filters are asked of them afterwards. */
	private function pageWindow(ProbeOptions $options): int {
		return min(self::HOME_OVERREAD_MAX, $options->getLimit() * self::HOME_OVERREAD);
	}

	/**
	 * The page chosen from windows of ids that are filtered after they are
	 * read, with further windows while it is short: a muted account that
	 * posted sixty times, or a feed that is mostly replies, would otherwise
	 * give an empty page, which clients read as the end of the timeline. Reads
	 * on from the last id considered, not the last kept, for at most
	 * `HOME_REFILL_ROUNDS` more windows, each wider than the one before; where
	 * those run out, `lastTimelineReach()` says how far they got.
	 *
	 * @param string[] $nids what the first window came to after the filters
	 * @param string[] $window the ids that window held
	 * @param callable(ProbeOptions, int): string[] $nextWindow so many ids past the cursor
	 *                                                          the options carry
	 * @param callable(string[], ProbeOptions): string[] $filter the ids of a window that belong
	 *                                                           on the page, in order
	 *
	 * @return string[]
	 */
	private function refilledPage(
		array $nids, array $window, ProbeOptions $options, callable $nextWindow, callable $filter,
	): array {
		$considered = '';
		$wanted = $this->pageWindow($options);
		for ($round = 0; $window !== []; $round++) {
			$considered = (string)($options->isInverted() ? max($window) : min($window));
			if (count($nids) >= $options->getLimit() || $round === self::HOME_REFILL_ROUNDS) {
				break;
			}

			$next = clone $options;
			if ($options->isInverted()) {
				$next->setMinId($considered);
			} else {
				$next->setMaxId($considered);
			}

			$wanted = min(self::REFILL_WINDOW_MAX, $wanted * self::REFILL_GROWTH);
			$window = $nextWindow($next, $wanted);
			if ($window !== []) {
				$nids = array_merge($nids, $filter($window, $next));
			}
		}

		return $this->recordedPage($nids, $options, $considered, $window !== []);
	}

	/**
	 * Applies what the reader's feed leaves out (`FeedRules`), as far as a
	 * query can: the seam every query that decides a feed's page goes through.
	 */
	private function filterFeed(SocialQueryBuilder $qb, ProbeOptions $options): void {
		$rules = $options->getFeedRules();
		if ($rules === null) {
			return;
		}

		if ($rules->hidesReplies()) {
			$qb->filterReplies();
		}
		$qb->filterAuthors($rules->getHiddenAuthors());
	}

	/**
	 * The ids of `$window` that belong on the viewer's home timeline, in its
	 * order: the filters the recipient rows cannot answer, as one projection
	 * over the window's posts read by key.
	 *
	 * @param string[] $window
	 *
	 * @return string[]
	 */
	protected function homeNidsOf(array $window, ProbeOptions $options): array {
		$page = $this->getStreamNidsSelectSql(false);
		$page->andWhere($page->expr()->in('s.nid', $page->createNamedParameter($window, IQueryBuilder::PARAM_STR_ARRAY)));
		// a post without a cached author is left out here, where it does not
		// take a place on the page
		$page->joinCacheActors('ca', 's.attributed_to_prim');
		$page->filterType(SocialAppNotification::TYPE);
		$this->filterKind($page, $options);
		$this->filterFeed($page, $options);
		$page->filterHiddenBoosts();
		$page->filterHiddenActors();
		$page->filterDuplicate();
		$page->orderBy('s.nid', $options->isInverted() ? 'asc' : 'desc');

		return $this->getNidsFromRequest($page);
	}

	/**
	 * Narrows a timeline to one kind of post when the caller asked for one:
	 * the seam every timeline query goes through, so all of them answer alike.
	 */
	private function filterKind(SocialQueryBuilder $qb, ProbeOptions $options): void {
		$this->filterMedia($qb, $options);
		$this->filterNews($qb, $options);
	}

	/**
	 * Applies `only_news` when asked, independently of the media filters: a
	 * client sending `only_media` and `only_news` gets the posts that are both.
	 */
	private function filterNews(SocialQueryBuilder $qb, ProbeOptions $options): void {
		if ($options->isOnlyNews()) {
			$qb->limitToNews();
		}
	}

	/**
	 * Applies `only_media`, `only_video`, `media_type` and `only_short` when
	 * asked; each is narrower than the one before and decides when sent
	 * together. `only_video` is this app's own; `media_type` names the kind,
	 * as a profile's Photos and Videos tabs ask (`video` is `only_video`);
	 * `only_short` is a stored column the write fills (`Stream::shortKindOf()`).
	 */
	private function filterMedia(SocialQueryBuilder $qb, ProbeOptions $options): void {
		// the narrowest: every short is a video, and every video is media
		if ($options->isOnlyShort()) {
			$qb->limitToShort();

			return;
		}

		if ($options->getMediaType() === 'visual') {
			$qb->limitToVisualMedia();

			return;
		}

		// `media_type=video` and `only_video` are the same question, so they
		// are one predicate: a profile's Videos tab and the Videos timeline
		// cannot come to disagree about whether a PeerTube `Video` is a video.
		if ($options->isOnlyVideo() || $options->getMediaType() === 'video') {
			$qb->limitToVideo();

			return;
		}

		// any other kind narrows to attachments of that type, as a profile's
		// Photos tab asks, and implies `only_media`
		if ($options->getMediaType() !== '') {
			$qb->limitToMedia();
			$qb->limitToMediaType($options->getMediaType());

			return;
		}

		if ($options->isOnlyMedia()) {
			$qb->limitToMedia();
		}
	}

	/**
	 * The page of the home timeline that the viewer's follows put there.
	 *
	 * @return string[]
	 */
	protected function homeTimelineNids(ProbeOptions $options): array {
		$fast = $this->homeTimelineNidsFromRecipients($options);
		if ($fast !== null) {
			// which half answered decides what `streamsByNids()` has left to
			// do, and it is recorded rather than returned so that this stays
			// one overridable seam returning one thing
			$this->homeServedFromRecipients = true;

			return $fast;
		}

		// a media or news narrowing: the newest posts of the kind, then the
		// join query asked about those few dozen alone
		if ($this->recipientNidsAreFilled() && $this->narrowedToAKind($options)) {
			$byKind = $this->narrowedNidsByKind(
				$options, fn (array $window, ProbeOptions $next): array => $this->homeTimelineNidsByJoin($next, $window)
			);
			if ($byKind !== null) {
				return $byKind;
			}
		}

		return $this->homeTimelineNidsByJoin($options);
	}

	/**
	 * The join page query: correct everywhere, slow at scale. The fallback for
	 * an instance whose backfill has not finished and for a viewer the fast
	 * path cannot serve (see `homeTimelineNidsFromRecipients()`).
	 *
	 * @param string[]|null $within the posts to choose among, or null for all
	 *
	 * @return string[]
	 */
	private function homeTimelineNidsByJoin(ProbeOptions $options, ?array $within = null): array {
		$page = $this->getStreamNidsSelectSql();
		$this->homeTimelineFilters($page, $options, false);
		if ($within !== null) {
			$page->andWhere($page->expr()->in('s.nid', $page->createNamedParameter($within, IQueryBuilder::PARAM_STR_ARRAY)));
		}
		$followed = $this->getNidsFromRequest($page);
		if (!$page->hasViewer()) {
			return $followed;
		}

		// The viewer's own posts are addressed to their follower collection,
		// which they do not follow. Read that one indexed range separately:
		// OR-ing it with the followed range makes the database scan `s`.
		$own = $this->getStreamNidsSelectSql();
		$own->filterType(SocialAppNotification::TYPE);
		$own->paginate($options);
		$this->filterKind($own, $options);
		$this->filterFeed($own, $options);
		$own->selectDestFollowing('sd', '');
		$own->leftJoinFollowing('f');
		$viewer = $own->getViewer();
		$own->andWhere($own->expr()->andX(
			$own->expr()->eq('s.attributed_to_prim', $own->createNamedParameter(md5($viewer->getId()))),
			$own->expr()->eq('sd.stream_id', 's.id_prim'),
			$own->expr()->eq('sd.actor_id', $own->createNamedParameter(md5($viewer->getFollowers()))),
			$own->expr()->eq('sd.type', $own->createNamedParameter('recipient')),
		));
		if ($within !== null) {
			$own->andWhere($own->expr()->in('s.nid', $own->createNamedParameter($within, IQueryBuilder::PARAM_STR_ARRAY)));
		}
		$own->filterHiddenActors(SocialCoreQueryBuilder::HIDDEN_TIMELINE);
		$own->filterHiddenBoosts();
		$this->timelineHomeLinkCacheActor($own, 'ca', 'f', false);
		$own->filterDuplicate();

		return $this->mergeNidPages($followed, $this->getNidsFromRequest($own), $options);
	}

	/**
	 * The home page, read off the recipient rows' own sort key: the `nid` on
	 * `social_stream_dest` lets `(actor_id, type, nid)` answer the page from
	 * the index, where the join query sorts every post of everyone followed.
	 *
	 * The read is bounded by the collections, at most five hundred named
	 * (`FollowsRequest::limitToHomeCollections()`), and by a window of
	 * publication time, the last day before the cursor, widened when short
	 * (`homeRecipientNids()`). The per-viewer filters (blocks, mutes, hidden
	 * boosts, the feed's rules) are applied to the page afterwards in
	 * `homeNidsOf()`, so the page is read wider than the limit. Records in
	 * `$homeWindowIsLast` whether there is nothing past what it answers.
	 *
	 * Returns **null** where this path cannot be used (no viewer, nothing
	 * followed, backfill unfinished) and the caller uses the join query.
	 *
	 * @param int|null $wanted how many ids to read, or null for the first window of a page
	 *
	 * @return string[]|null
	 */
	protected function homeTimelineNidsFromRecipients(ProbeOptions $options, ?int $wanted = null): ?array {
		if ($this->viewer === null || !$this->recipientNidsAreFilled()) {
			return null;
		}

		// A media or news narrowing asks about the post, which the recipient
		// rows cannot answer: reading the newest rows and discarding most would
		// leave a Photos or Videos timeline empty. The narrowed timelines take
		// the join path, and are read far less often than the home timeline.
		if ($this->narrowedToAKind($options)) {
			return null;
		}

		$own = $this->viewer->getFollowers();
		$qb = $this->getQueryBuilder();
		$followed = $this->followsRequest->limitToHomeCollections($qb, 'sd.actor_id', $this->viewer->getId());
		if ($followed === '' && $own === '') {
			return null;
		}

		if ($options->getMinId() > 0) {
			$options->setInverted(true);
		}
		$ascending = $options->isInverted();
		$wanted ??= $this->pageWindow($options);

		$nids = [];
		$goesOn = false;
		if ($followed !== '') {
			$this->selectHomeRecipients($qb, $followed, $options, $wanted);

			if ($ascending) {
				// read forward from whichever lower bound is the nearer one
				$from = Nid::compare($options->getMinId(), $options->getSince()) > 0 ? $options->getMinId() : $options->getSince();
				$anchor = Nid::publishedTimeOf($from, self::NID_LIMIT);
			} elseif ($options->getMaxId() > 0) {
				$anchor = Nid::publishedTimeOf($options->getMaxId(), self::NID_LIMIT);
			} else {
				$anchor = time();
			}
			$nids = $this->homeRecipientNids(
				$qb, $wanted, $ascending, $anchor, $ascending ? $options->getMaxId() : $options->getSince(),
				$goesOn
			);
		}

		// An account's own posts reach its timeline through its own follower
		// collection, which it does not follow. A query of its own, as an `OR`
		// beside the sub-select past the cap keeps MariaDB from a semi-join;
		// one collection is one index range in order, so it needs no window.
		if ($own !== '') {
			$mine = $this->getQueryBuilder();
			$this->selectHomeRecipients(
				$mine, $mine->expr()->eq('sd.actor_id', $mine->createNamedParameter(md5($own))), $options, $wanted
			);
			$ownNids = $this->getNidsFromRequest($mine);
			$ownGoOn = count($ownNids) >= $wanted;
			$nids = $this->joinedWindows($nids, $goesOn, $ownNids, $ownGoOn, $options);
			$goesOn = $goesOn || $ownGoOn || count($nids) > $wanted;
			$nids = array_slice($nids, 0, $wanted);
		}
		$this->homeWindowIsLast = !$goesOn;

		return $nids;
	}

	/** Whether the caller asked for one kind of post; see `filterKind()`. */
	private function narrowedToAKind(ProbeOptions $options): bool {
		return $options->isOnlyMedia() || $options->isOnlyVideo() || $options->isOnlyShort()
			|| $options->getMediaType() !== '' || $options->isOnlyNews();
	}

	/**
	 * The page query over recipient rows, for the collections `$collections`
	 * names.
	 */
	private function selectHomeRecipients(
		SocialQueryBuilder $qb, string $collections, ProbeOptions $options, int $wanted,
	): void {
		$expr = $qb->expr();
		// Not `DISTINCT`: a duplicate needs a post addressed to two followed
		// collections, the hydration's `WHERE nid IN (…)` returns one row per
		// nid anyway, and `DISTINCT` costs a temporary table.
		$qb->select('sd.nid')
			->from(self::TABLE_STREAM_DEST, 'sd')
			->where($collections)
			->andWhere($expr->eq('sd.type', $qb->createNamedParameter('recipient')))
			// a row the backfill has not reached carries 0 and would sort to the
			// bottom for ever; it is excluded rather than shown last
			->andWhere($expr->gt('sd.nid', $qb->createNamedParameter('0')));

		$this->boundNidPage($qb, 'sd', $options, $wanted);
	}

	/**
	 * The cursor, the order and the size of a page of nids read off one
	 * table: what every page query chosen before its rows are read shares.
	 */
	private function boundNidPage(SocialQueryBuilder $qb, string $alias, ProbeOptions $options, int $wanted): void {
		$expr = $qb->expr();
		if ($options->getSince() > 0) {
			$qb->andWhere($expr->gt($alias . '.nid', $qb->createNamedParameter($options->getSince())));
		}
		if ($options->getMaxId() > 0) {
			$qb->andWhere($expr->lt($alias . '.nid', $qb->createNamedParameter($options->getMaxId())));
		}
		if ($options->getMinId() > 0) {
			$qb->andWhere($expr->gt($alias . '.nid', $qb->createNamedParameter($options->getMinId())));
		}

		$qb->orderBy($alias . '.nid', $options->isInverted() ? 'asc' : 'desc');
		$qb->setMaxResults($wanted);
	}

	/**
	 * The newest nid on the viewer's home timeline, or '0': what its entity
	 * tag is built from.
	 *
	 * The same collections and the same windows as the page, so a probe the
	 * client repeats every thirty seconds reads the last day of what the
	 * viewer follows rather than all of it.
	 */
	public function newestHomeNid(Person $viewer): string {
		$newest = '0';

		$qb = $this->getQueryBuilder();
		$followed = $this->followsRequest->limitToHomeCollections($qb, 'sd.actor_id', $viewer->getId());
		if ($followed !== '') {
			$qb->select('sd.nid')
				->from(self::TABLE_STREAM_DEST, 'sd')
				->where($followed)
				->andWhere($qb->expr()->eq('sd.type', $qb->createNamedParameter('recipient')))
				->orderBy('sd.nid', 'desc')
				->setMaxResults(1);
			$newest = $this->homeRecipientNids($qb, 1, false, time(), 0)[0] ?? '0';
		}

		// the account's own posts, apart for the reason the page gives
		$own = $viewer->getFollowers();
		if ($own !== '') {
			$mine = $this->newestNidFor([md5($own)]);
			if (Nid::compare($mine, $newest) > 0) {
				$newest = $mine;
			}
		}

		return $newest;
	}

	/**
	 * Which of `$nids` are on the viewer's home timeline: the question an
	 * edited post asks of each streaming subscriber. Driven from the posts,
	 * each a primary-key lookup with its recipient rows a prefix of the unique
	 * index, with the page's per-viewer filters and the followed tags in the
	 * same query. Before the recipient nids are filled the join query is asked.
	 *
	 * @param string[] $nids
	 *
	 * @return string[]
	 */
	public function homeNidsAmong(array $nids): array {
		$nids = array_values(array_unique($nids));
		if ($nids === [] || $this->viewer === null) {
			return [];
		}

		$options = (new ProbeOptions())->setLimit(count($nids));
		if (!$this->recipientNidsAreFilled()) {
			$found = $this->homeTimelineNidsByJoin($options, $nids);
		} else {
			$found = [];
			$page = $this->getStreamNidsSelectSql();
			$own = $this->viewer->getFollowers();
			$collections = $this->followsRequest->limitToHomeCollections(
				$page, 'sd.actor_id', $this->viewer->getId(), ($own === '') ? [] : [md5($own)]
			);
			if ($collections !== '') {
				$page->andWhere($page->expr()->in('s.nid', $page->createNamedParameter($nids, IQueryBuilder::PARAM_STR_ARRAY)));
				$page->selectDestFollowing('sd', '');
				$page->innerJoinStreamDest('recipient', 'id_prim', 'sd', 's');
				$page->andWhere($collections);
				$page->filterType(SocialAppNotification::TYPE);
				$page->filterHiddenBoosts();
				$page->filterHiddenActors();
				$page->filterDuplicate();
				$found = $this->getNidsFromRequest($page);
			}
		}

		if ($this->followsAnyTag()) {
			$found = array_values(array_unique(array_merge($found, $this->followedTagNids($options, $nids))));
		}

		return $found;
	}

	/**
	 * Runs a home recipient query within a window of publication time, widened
	 * until the page is full. A nid is `published_time * NID_LIMIT + random`,
	 * so the window is a range on the order column, and exact: every row
	 * outside it is further from the cursor than every row inside. The last
	 * attempt has no bound; each attempt rebinds the one parameter. A window
	 * that reaches past the present, or past the far bound the query already
	 * carries, holds all there is to read and is the last one.
	 *
	 * @param SocialQueryBuilder $qb ordered on `sd.nid` and limited to `$wanted`
	 * @param bool $ascending whether the page reads forward from its cursor
	 * @param int $anchor the publication time the window is measured from
	 * @param int|string $far the bound the query already carries at the far end
	 *                        of the reading direction, 0 for none
	 * @param bool $goesOn set to whether the limit cut the rows off, which the
	 *                     count returned does not tell: a post addressed to two
	 *                     collections is two rows and one id
	 *
	 * @return string[]
	 */
	private function homeRecipientNids(
		SocialQueryBuilder $qb, int $wanted, bool $ascending, int $anchor, int|string $far, bool &$goesOn = false,
	): array {
		$qb->andWhere(
			$ascending
				? $qb->expr()->lt('sd.nid', $qb->createNamedParameter(self::NID_MAX, IQueryBuilder::PARAM_STR, ':home_window'))
				: $qb->expr()->gt('sd.nid', $qb->createNamedParameter('0', IQueryBuilder::PARAM_STR, ':home_window'))
		);

		$widest = $ascending ? self::NID_MAX : '0';
		$windows = self::HOME_WINDOWS;
		$windows[] = 0;
		$nids = [];
		foreach ($windows as $seconds) {
			$bound = $this->homeWindowBound($anchor, $seconds, $ascending);
			$qb->setParameter('home_window', $bound);

			$nids = [];
			$cursor = $qb->executeQuery();
			while ($data = $cursor->fetch()) {
				$nids[] = (string)$data['nid'];
			}
			$cursor->closeCursor();

			$goesOn = count($nids) >= $wanted;
			$reach = Nid::compare($bound, $far);
			if ($goesOn || $bound === $widest
				|| (Nid::compare($far, '0') > 0 && ($ascending ? $reach >= 0 : $reach <= 0))) {
				break;
			}
		}

		return array_values(array_unique($nids));
	}

	/**
	 * The nid `$seconds` of publication time away from `$anchor`: below it
	 * for a page read backwards, above it for one read forwards. No window —
	 * `$seconds` of 0, or one reaching before 1970 or past the present — is
	 * the widest bound the column allows.
	 */
	private function homeWindowBound(int $anchor, int $seconds, bool $ascending): string {
		if ($seconds === 0 || $anchor <= 0 || ($ascending ? $anchor + $seconds >= time() : $anchor - $seconds < 0)) {
			return $ascending ? self::NID_MAX : '0';
		}

		$time = $ascending ? $anchor + $seconds : $anchor - $seconds;

		return Nid::fromPublishedTime($time, 0, self::NID_LIMIT);
	}

	/**
	 * Pages a timeline on the recipient row's nid rather than the post's, for
	 * a query whose recipient join `sd` fixes the collection and the type (see
	 * `SocialLimitsQueryBuilder::paginate()`). Until the backfill flag is set a
	 * row may carry 0, so the page stays on the post's nid.
	 */
	private function paginateOnRecipient(SocialQueryBuilder $qb, ProbeOptions $options): void {
		if (!$this->recipientNidsAreFilled()) {
			$qb->paginate($options);

			return;
		}

		$qb->paginate($options, 'sd');
		$qb->andWhere($qb->expr()->gt('sd.nid', $qb->createNamedParameter('0')));
	}

	/**
	 * Whether the recipient rows carry their post's sort key yet: a flag the
	 * migration writes when its backfill finishes, as asking the table for a
	 * zero nid is a full scan of the largest table.
	 */
	private function recipientNidsAreFilled(): bool {
		$this->recipientNidsFilled ??= $this->configService->getAppValueBool(
			ConfigService::SOCIAL_DEST_NID_FILLED
		);

		return $this->recipientNidsFilled;
	}

	/**
	 * The page of the home timeline that the viewer's followed hashtags put
	 * there: public posts carrying one of them, not unlisted ones, as on
	 * Mastodon. The follows half's other filters hold too, and a silenced
	 * account is left out as on the hashtag timeline.
	 *
	 * @param string[]|null $within the posts to choose among, or null for all
	 *
	 * @return string[]
	 */
	protected function followedTagNids(ProbeOptions $options, ?array $within = null): array {
		$page = $this->getStreamNidsSelectSql();

		$page->filterType(SocialAppNotification::TYPE);
		$page->paginate($options);
		if ($within !== null) {
			$page->andWhere($page->expr()->in('s.nid', $page->createNamedParameter($within, IQueryBuilder::PARAM_STR_ARRAY)));
		}
		$this->filterKind($page, $options);
		$this->filterFeed($page, $options);
		$page->limitToFollowedTags('ft_st', 'ft');
		$page->selectDestFollowing('ft_sd', '');
		$page->innerJoinStreamDest('recipient', 'id_prim', 'ft_sd', 's');
		// addressed *to* the public collection: an unlisted post carries the
		// tag and is readable, and is still kept off every tag timeline, as
		// its author asked
		$page->limitToDest(ACore::CONTEXT_PUBLIC, 'recipient', 'to', 'ft_sd');
		$page->filterHiddenActors();
		$page->filterDuplicate();
		$this->filterSilencedActors($page);

		return $this->getNidsFromRequest($page);
	}

	/**
	 * Whether the second half is worth asking for: one count answered from
	 * the `(actor_id_prim, hashtag)` index, the whole cost for accounts that
	 * follow no tag.
	 */
	private function followsAnyTag(): bool {
		return $this->viewer !== null
			&& $this->followedTagsRequest->countByActor($this->viewer->getId()) > 0;
	}

	/**
	 * One page out of two, in the order the page is asked for, with nothing
	 * twice: a post by somebody the viewer follows that also carries a tag
	 * they follow is in both halves and is one post.
	 *
	 * @param string[] $first
	 * @param string[] $second
	 * @param int|null $limit where to cut, when not at the page's own limit
	 *
	 * @return string[]
	 */
	private function mergeNidPages(array $first, array $second, ProbeOptions $options, ?int $limit = null): array {
		if ($second === []) {
			return $first;
		}

		$nids = array_values(array_unique(array_merge($first, $second)));
		if ($options->isInverted()) {
			usort($nids, static fn (string $a, string $b): int => \OCA\Social\Tools\Nid::compare($a, $b));
		} else {
			usort($nids, static fn (string $a, string $b): int => \OCA\Social\Tools\Nid::compare($b, $a));
		}

		return array_slice($nids, 0, $limit ?? $options->getLimit());
	}

	/**
	 * The rows of a page that has already been decided, in its order.
	 *
	 * @param string[] $nids
	 *
	 * @return Stream[]
	 */
	protected function streamsByNids(array $nids, ProbeOptions $options): array {
		$qb = $this->getStreamSelectSql($options->getFormat(), false, true);
		$qb->andWhere(
			$qb->expr()->in('s.nid', $qb->createNamedParameter($nids, IQueryBuilder::PARAM_STR_ARRAY))
		);
		$qb->orderBy('s.nid', $options->isInverted() ? 'asc' : 'desc');

		// the author, for the row; the follows table stays out of this query
		// because the page has already decided what belongs in it
		$qb->linkToCacheActors('ca', 's.attributed_to_prim');
		$qb->leftJoinStreamAction('sa');
		$qb->leftJoinObjectStatus();

		return $this->getStreamsFromRequest($qb);
	}

	/**
	 * Everything that decides whether a post belongs in the viewer's home
	 * timeline. Applied to the query that picks the page; the query that reads
	 * the rows afterwards needs none of it, because the page already said which.
	 */
	/**
	 * @param SocialQueryBuilder $qb the query being built
	 * @param ProbeOptions $options what was asked for
	 * @param bool $select whether the joined author's columns are wanted; the
	 *                     page-selection query projects nids and does not want
	 *                     several kilobytes of actor per row inside its
	 *                     `SELECT DISTINCT`
	 */
	private function homeTimelineFilters(
		SocialQueryBuilder $qb, ProbeOptions $options, bool $select = true,
	): void {
		$qb->filterType(SocialAppNotification::TYPE);
		$qb->paginate($options);
		$this->filterKind($qb, $options);
		$this->filterFeed($qb, $options);
		$qb->limitToViewer('sd', 'f', false);
		// "show me this account, not what they pass on"
		$qb->filterHiddenBoosts();
		// a filter, not a join: it constrains on the follow's type
		$this->timelineHomeLinkCacheActor($qb, 'ca', 'f', $select);
		$qb->filterDuplicate();
	}

	/**
	 * Should return:
	 *  * Private message.
	 *  - group messages. (not yet)
	 *
	 * @param ProbeOptions $options
	 *
	 * @return Stream[]
	 */
	private function getTimelineDirect(ProbeOptions $options): array {
		// two queries, as every other timeline: which posts, decided over one
		// indexed column, then what they say
		$nids = $this->directTimelineNids($options);
		if ($nids === []) {
			return [];
		}

		return $this->streamsByNids($nids, $options);
	}

	/**
	 * The direct timeline's page, each message reduced to its id, nid, the
	 * post it answers and its author, newest first as `getTimeline()` answers;
	 * for counting without reading the posts.
	 *
	 * @return list<array{id: string, nid: string, inReplyTo: string, attributedTo: string}>
	 */
	public function getDirectTimelineLinks(ProbeOptions $options): array {
		$nids = $this->directTimelineNids($options);
		if ($nids === []) {
			return [];
		}

		$qb = $this->getQueryBuilder();
		$qb->select('s.id', 's.nid', 's.in_reply_to', 's.attributed_to')
			->from(self::TABLE_STREAM, 's')
			->where($qb->expr()->in('s.nid', $qb->createNamedParameter($nids, IQueryBuilder::PARAM_STR_ARRAY)))
			->orderBy('s.nid', 'desc')
			->setMaxResults(count($nids));

		$links = [];
		$cursor = $qb->executeQuery();
		while ($row = $cursor->fetch()) {
			$links[] = [
				'id' => (string)$row['id'],
				'nid' => (string)$row['nid'],
				'inReplyTo' => (string)($row['in_reply_to'] ?? ''),
				'attributedTo' => (string)($row['attributed_to'] ?? ''),
			];
		}
		$cursor->closeCursor();

		return $links;
	}

	/**
	 * The page of direct messages addressed to the viewer.
	 *
	 * The recipient join fixes the viewer and the type `dm`, which the unique
	 * index on the recipient rows makes at most one row per post, so the page
	 * needs no `DISTINCT`.
	 *
	 * @return string[]
	 */
	protected function directTimelineNids(ProbeOptions $options): array {
		$page = $this->getStreamNidsSelectSql(false);
		$page->filterType(SocialAppNotification::TYPE);
		$this->paginateOnRecipient($page, $options);
		$this->filterKind($page, $options);

		// the author is joined for the filters below, not for its columns
		$page->linkToCacheActors('ca', 's.attributed_to_prim', true, false);
		$page->selectDestFollowing('sd', '');
		$page->limitToDest($page->getViewer()->getId(), 'dm', '', 'sd');
		$page->filterHiddenActors();

		return $this->getNidsFromRequest($page);
	}

	/**
	 * A page of the direct messages other accounts addressed to this one,
	 * newest first and paged on `maxId` as `getTimeline()` is, for the
	 * account's export: archived ones included, and none hidden by a mute or
	 * a block, since the export is a copy of what is kept here.
	 *
	 * @return Stream[]
	 */
	public function getDirectMessagesReceived(string $actorId, ProbeOptions $options): array {
		$page = $this->getStreamNidsSelectSql(false, true);
		$page->paginate($options);
		$page->selectDestFollowing('sd', '');
		$page->limitToDest($actorId, 'dm', '', 'sd');
		$page->andWhere($page->expr()->neq('s.attributed_to_prim', $page->createNamedParameter($page->prim($actorId))));

		$nids = $this->getNidsFromRequest($page);

		return ($nids === []) ? [] : $this->streamsByNids($nids, $options);
	}

	/**
	 * Should returns:
	 *  - public message from actorId.
	 *  - followers-only if logged and follower.
	 *
	 * @param ProbeOptions $options
	 *
	 * @return Stream[]
	 */
	private function getTimelineAccount(ProbeOptions $options): array {
		if ($options->getAccountId() === '') {
			return [];
		}

		$nids = $this->accountTimelineNids($options);
		if ($nids === []) {
			return [];
		}

		return $this->streamsByNids($nids, $options);
	}

	/**
	 * The page of one account's posts the viewer may read: everything for the
	 * account itself; for anybody else, what `getStreamById()` would hand them
	 * (public, unlisted, followers-only once the follow is accepted, and what
	 * was addressed to them).
	 *
	 * A post has a recipient row per recipient, so a page with a reader is
	 * `DISTINCT`; the anonymous one matches only the public row. With
	 * `withBoosts` the account's boosts are on the page by when they were
	 * made, under the same rule. `excludeReplies` and `tagged` narrow the
	 * page as in Mastodon.
	 *
	 * @return string[]
	 */
	protected function accountTimelineNids(ProbeOptions $options): array {
		$actorId = $options->getAccountId();
		$accountIsViewer = ($this->viewer !== null && $this->viewer->getId() === $actorId);
		$page = $this->getStreamNidsSelectSql($this->viewer !== null);

		$page->limitToStatusTypes('', $options->isWithBoosts());
		$page->paginate($options);
		$this->filterKind($page, $options);
		$page->limitToAttributedTo($actorId, true);
		if ($options->isExcludeReplies()) {
			$page->filterRepliesToOthers();
		}
		if ($options->getTagged() !== '') {
			$page->linkToStreamTags('st', 's.id_prim');
			$page->andWhere($page->expr()->eq(
				'st.hashtag', $page->createNamedParameter(FollowedTagsRequest::normalise($options->getTagged()))
			));
		}

		if ($accountIsViewer) {
			$page->selectDestFollowing('sd', '');
			$page->innerJoinStreamDest('recipient', 'id_prim', 'sd', 's');
			$page->limitToDest('', 'recipient', '', 'sd');
			$page->filterHiddenActors(SocialCoreQueryBuilder::HIDDEN_DIRECT);
		} else {
			$page->limitToViewer('sd', 'f', true, true, SocialCoreQueryBuilder::HIDDEN_DIRECT);
		}

		$page->linkToCacheActors('ca', 's.attributed_to_prim', true, false);

		return $this->getNidsFromRequest($page);
	}

	/**
	 * @param ProbeOptions $options
	 *
	 * @return Stream[]
	 */
	private function getTimelineFavourites(ProbeOptions $options): array {
		return $this->getTimelineMarked($options, 'liked');
	}

	/**
	 * The viewer's own marks, liked or bookmarked, newest first. Two queries,
	 * as for the home timeline: deciding the page over one indexed column
	 * first spares the wide read of every marked post.
	 *
	 * A mark does not make a post readable: the page is limited to what the
	 * viewer may read now (hence `DISTINCT`). Ordered and cut on the mark's id
	 * (`liked_nid`, `bookmarked_nid`), as Mastodon orders favourites, so
	 * `max_id`/`min_id` name a mark; `social_sa_aln`/`social_sa_abn` serve the
	 * filter and the order as one descending range.
	 *
	 * @param string $mark the action column that has to be set
	 *
	 * @return Stream[]
	 */
	private function getTimelineMarked(ProbeOptions $options, string $mark): array {
		if (!in_array($mark, ['liked', 'bookmarked'], true)) {
			throw new InvalidArgumentException('unknown mark: ' . $mark);
		}

		$page = $this->getStreamNidsSelectSql();
		$viewer = $page->createNamedParameter($page->prim($page->getViewer()->getId()));
		$page->limitToStatusTypes();
		// the sort column has to be selected for a DISTINCT page to be
		// ordered on it; one mark row per post, so it does not widen the page
		$page->addSelect('sa.' . $mark . '_nid');
		$page->paginate($options, 'sa', $mark . '_nid');
		$this->filterKind($page, $options);
		$page->innerJoin(
			's', CoreRequestBuilder::TABLE_STREAM_ACTIONS, 'sa',
			$page->expr()->andX(
				$page->expr()->eq('sa.stream_id_prim', 's.id_prim'),
				$page->expr()->eq('sa.actor_id_prim', $viewer),
				$page->expr()->eq('sa.' . $mark, $page->createNamedParameter(1))
			)
		);
		$page->limitToViewer('sd', 'f', true, true, SocialCoreQueryBuilder::HIDDEN_DIRECT);
		// the rows are read with their author, so a post without a cached
		// author is left out here, where it does not take a place on the page
		$page->joinCacheActors('ca', 's.attributed_to_prim');

		$nids = $this->getNidsFromRequest($page);
		if ($nids === []) {
			return [];
		}

		$qb = $this->getStreamSelectSql($options->getFormat(), false, true);
		$qb->andWhere(
			$qb->expr()->in('s.nid', $qb->createNamedParameter($nids, IQueryBuilder::PARAM_STR_ARRAY))
		);
		$qb->linkToCacheActors('ca', 's.attributed_to_prim');
		$qb->leftJoinStreamAction('sa');

		// in the order the page query chose them, which the hydrating read
		// does not keep
		$order = array_flip($nids);
		$streams = $this->getStreamsFromRequest($qb);
		usort($streams, static fn (Stream $a, Stream $b): int => $order[$a->getNid()] <=> $order[$b->getNid()]);

		return $streams;
	}

	/**
	 * @param ProbeOptions $options
	 *
	 * @return Stream[]
	 */
	private function getTimelineBookmarks(ProbeOptions $options): array {
		return $this->getTimelineMarked($options, 'bookmarked');
	}

	/**
	 * @param ProbeOptions $options
	 *
	 * @return Stream[]
	 */
	private function getTimelineHashtag(ProbeOptions $options): array {
		$nids = $this->hashtagNidsByWindow($options)
			?? $this->recordedPage($this->hashtagTimelineNids($options), $options);
		if ($nids === []) {
			return [];
		}

		return $this->streamsByNids($nids, $options);
	}

	/**
	 * The hashtag page in two steps: the tag's newest posts off the tag's
	 * index (`hashtagWindowNids()`), then the visibility filters applied to
	 * those ids (`hashtagTimelineNids()` with `$among`), reading further
	 * windows when filtering empties one. As one join, MySQL could start from
	 * every recipient row of the instance instead of the tag.
	 *
	 * Returns **null** for the join query when the windows run out before the
	 * page is full while more of the tag's posts remain, as
	 * `narrowedNidsByKind()` does.
	 *
	 * @return string[]|null
	 */
	private function hashtagNidsByWindow(ProbeOptions $options): ?array {
		if ($options->getMinId() > 0) {
			$options->setInverted(true);
		}
		$wanted = $this->pageWindow($options);
		$window = $this->hashtagWindowNids($options, $wanted);
		$exhausted = count($window) < $wanted;
		$filter = fn (array $window, ProbeOptions $next): array => $this->hashtagTimelineNids($next, $window);

		$nids = $this->refilledPage(
			($window === []) ? [] : $filter($window, $options), $window, $options,
			function (ProbeOptions $next) use (&$exhausted, $wanted): array {
				// a window shorter than asked for held the rest of the tag:
				// there is nothing below it to read
				if ($exhausted) {
					return [];
				}
				$window = $this->hashtagWindowNids($next, $wanted);
				$exhausted = count($window) < $wanted;

				return $window;
			},
			$filter
		);

		return (count($nids) < $options->getLimit() && !$exhausted) ? null : $nids;
	}

	/**
	 * The newest posts carrying the tag, before any visibility filter: the
	 * tag's rows and the posts they name, nothing else joined, so the only
	 * way in is the tag's index (`social_st_ht`).
	 *
	 * @return string[]
	 */
	protected function hashtagWindowNids(ProbeOptions $options, int $wanted): array {
		$qb = $this->getStreamNidsSelectSql(false, true);
		$this->hideArchived($qb, false, true);
		$qb->limitToStatusTypes();
		$this->filterKind($qb, $options);
		$qb->linkToStreamTags('st', 's.id_prim');
		$qb->andWhere($qb->expr()->eq(
			'st.hashtag', $qb->createNamedParameter(FollowedTagsRequest::normalise($options->getArgument()))
		));
		$this->boundNidPage($qb, 's', $options, $wanted);

		return $this->getNidsFromRequest($qb);
	}

	/**
	 * The page of posts carrying a hashtag that the viewer may read, `DISTINCT`
	 * over the nid, as the tag and recipient joins can each match a post twice.
	 *
	 * @param string[]|null $among the window to choose from, by key; null for the whole tag
	 *
	 * @return string[]
	 */
	protected function hashtagTimelineNids(ProbeOptions $options, ?array $among = null): array {
		// the archived filter in the form that admits a row the backfill has not
		// reached: with a bare `archived = 0` MySQL walks `social_stream` in nid
		// order instead of starting from the tag's index. `QueryPlanTest` pins it.
		$page = $this->getStreamNidsSelectSql(true, true);
		$this->hideArchived($page, false, true);
		$page->limitToStatusTypes();
		$page->paginate($options);
		$this->filterKind($page, $options);
		$this->filterFeed($page, $options);
		if ($among !== null) {
			$page->andWhere($page->expr()->in('s.nid', $page->createNamedParameter($among, IQueryBuilder::PARAM_STR_ARRAY)));
		}

		$page->linkToCacheActors('ca', 's.attributed_to_prim', true, false);
		$page->linkToStreamTags('st', 's.id_prim');
		// the stored form, compared as it stands, so `social_st_ht` answers it
		$page->andWhere($page->expr()->eq(
			'st.hashtag', $page->createNamedParameter(FollowedTagsRequest::normalise($options->getArgument()))
		));

		// `to`: an unlisted post names the public collection only in `cc`, and
		// its author chose to keep it off the tag timelines (Mastodon's rule)
		$page->limitToViewer('sd', 'f', true, false, SocialCoreQueryBuilder::HIDDEN_TIMELINE, 'to');
		$page->andWhere($page->expr()->eq('s.attributed_to_prim', 'ca.id_prim'));
		// a hashtag timeline is part of the public square a silenced account loses
		$this->filterSilencedActors($page);

		return $this->getNidsFromRequest($page);
	}

	/**
	 * @param ProbeOptions $options
	 *
	 * @return Stream[]
	 */
	private function getTimelineNotifications(ProbeOptions $options): array {
		$wanted = Stream::subTypesOfNotificationTypes($options->getTypes());
		if ($options->getTypes() !== [] && $wanted === []) {
			// every requested type is one we have no notification for, so
			// nothing can match and there is no point in asking the database
			return [];
		}

		// two queries, as for the home and public timelines: as one, the wide
		// stream, actor and document columns (`source`, `details`) go through the
		// `SELECT DISTINCT` the recipient join forces, on a read every client polls.
		// the recipient join fixes the viewer and the type, so it is one row
		$page = $this->getStreamNidsSelectSql(false);
		$actor = $page->getViewer();

		$this->notificationFilters($page, $options, $wanted, $actor->getId(), false);

		$nids = $this->getNidsFromRequest($page);
		if ($nids === []) {
			return [];
		}

		$qb = $this->getStreamSelectSql($options->getFormat(), false, true);
		$qb->andWhere(
			$qb->expr()->in('s.nid', $qb->createNamedParameter($nids, IQueryBuilder::PARAM_STR_ARRAY))
		);
		$qb->orderBy('s.nid', $options->isInverted() ? 'asc' : 'desc');
		$qb->linkToCacheActors('ca', 's.attributed_to_prim');
		$qb->leftJoinStreamAction();
		$qb->leftJoinObjectStatus();

		return $this->getStreamsFromRequest($qb);
	}

	/**
	 * The page `getTimelineNotifications()` chooses for the same options,
	 * reduced to what the notification policy asks of each row: the sender,
	 * when that account was made, and whether it is a private mention. Newest
	 * first. For the count of held senders, read on every push and poll; the
	 * sender is the joined cached actor, as `parseStreamSelectSql()` reads it.
	 *
	 * @return list<array{nid: string, subType: string, sender: string, creation: int, privateMention: bool}>
	 */
	public function getNotificationSenders(ProbeOptions $options): array {
		$wanted = Stream::subTypesOfNotificationTypes($options->getTypes());
		if ($options->getTypes() !== [] && $wanted === []) {
			return [];
		}

		$page = $this->getStreamNidsSelectSql(false);
		$this->notificationFilters($page, $options, $wanted, $page->getViewer()->getId(), false);

		$nids = $this->getNidsFromRequest($page);
		if ($nids === []) {
			return [];
		}

		$qb = $this->getQueryBuilder();
		$qb->select('s.nid', 's.subtype')
			->from(self::TABLE_STREAM, 's');
		$qb->setDefaultSelectAlias('s');
		$qb->selectAlias('ca.id', 'ca_id')
			->selectAlias('ca.type', 'ca_type')
			->selectAlias('ca.creation', 'ca_creation');
		$qb->andWhere(
			$qb->expr()->in('s.nid', $qb->createNamedParameter($nids, IQueryBuilder::PARAM_STR_ARRAY))
		);
		$qb->linkToCacheActors('ca', 's.attributed_to_prim', true, false);
		$qb->leftJoinObjectVisibility(Mention::TYPE);
		$qb->orderBy('s.nid', 'desc');

		$rows = [];
		$cursor = $qb->executeQuery();
		while ($data = $cursor->fetch()) {
			$sender = new Person();
			$sender->setType((string)($data['ca_type'] ?? ''));
			$creation = 0;
			try {
				// as `Person::importFromDatabase()` reads the column
				$creation = (new DateTime((string)($data['ca_creation'] ?? '') ?: 'yesterday', new DateTimeZone('UTC')))
					->getTimestamp();
			} catch (Exception) {
			}

			$rows[] = [
				'nid' => (string)$data['nid'],
				'subType' => (string)($data['subtype'] ?? ''),
				'sender' => AP::instance()->isActor($sender) ? (string)($data['ca_id'] ?? '') : '',
				'creation' => $creation,
				'privateMention' => ($data['os_visibility'] ?? '') === Stream::TYPE_DIRECT,
			];
		}
		$cursor->closeCursor();

		return $rows;
	}

	/**
	 * What makes a row one of this viewer's notifications, kept apart from the
	 * hydration so the two cannot disagree about which notifications exist.
	 *
	 * @param string[] $wanted the notification subtypes asked for
	 * @param bool $select whether the joined author's columns are wanted
	 */
	private function notificationFilters(
		SocialQueryBuilder $qb,
		ProbeOptions $options,
		array $wanted,
		string $actorId,
		bool $select = true,
	): void {
		$qb->limitToType(SocialAppNotification::TYPE);
		$qb->limitToSubTypes($wanted);
		$qb->limitToSubTypes(Stream::subTypesOfNotificationTypes($options->getExcludeTypes()), true);
		// the notifications one account caused -- Mastodon's `account_id`,
		// resolved to the actor's id by the route
		if ($options->getAccountId() !== '') {
			$qb->limitToAttributedTo($options->getAccountId(), true);
		}
		$this->paginateOnRecipient($qb, $options);

		$qb->selectDestFollowing('sd', '');
		$qb->limitToDest($actorId, 'notif', '', 'sd');
		$qb->linkToCacheActors('ca', 's.attributed_to_prim', true, $select);

		$qb->filterHiddenActors(SocialCoreQueryBuilder::HIDDEN_NOTIFICATIONS);
		$this->filterMutedConversations($qb, $actorId);
	}

	/**
	 * Drops the notifications a muted thread would produce; its posts stay on
	 * every timeline, as with Mastodon's conversation mute. The threads' posts
	 * are resolved beforehand, as walking `in_reply_to` has no portable SQL,
	 * and the `NOT IN` is skipped for an account that muted nothing.
	 */
	private function filterMutedConversations(SocialQueryBuilder $qb, string $actorId): void {
		$roots = $this->conversationsRequest->getMutedRoots($actorId);
		if ($roots === []) {
			return;
		}

		$prims = [];
		foreach ($roots as $root) {
			foreach ($this->conversationsRequest->getThread($root) as $post) {
				$prims[$post['idPrim']] = true;
			}
		}

		if ($prims === []) {
			return;
		}

		$qb->andWhere(
			$qb->expr()->orX(
				$qb->expr()->isNull('s.object_id_prim'),
				$qb->expr()->notIn(
					's.object_id_prim',
					$qb->createNamedParameter(array_keys($prims), IQueryBuilder::PARAM_STR_ARRAY)
				)
			)
		);
	}

	/**
	 * Should return:
	 *  * Public/Unlisted/Followers-only post where current $actor is tagged,
	 *  - Events: (not yet)
	 *    - people liking or re-posting your posts (not yet)
	 *    - someone wants to follow you (not yet)
	 *    - someone is following you (not yet)
	 *
	 * @param int $since
	 * @param int $limit
	 *
	 * @return Stream[]
	 * @throws DateTimeException
	 * @deprecated
	 */
	/**
	 * How many notifications the viewer has not seen yet, counted rather than
	 * fetched, and capped: past the cap the badge says "lots".
	 */
	/**
	 * The newest post or notification stored anywhere, as a nid, or 0: one
	 * read of the primary key's last entry. Every timeline row carries the
	 * nid of its post, so a timeline cannot gain a row above a cursor unless
	 * this moves past it first.
	 */
	public function newestNid(): string {
		$qb = $this->getQueryBuilder();
		$qb->select('nid')
			->from(self::TABLE_STREAM)
			->orderBy('nid', 'desc')
			->setMaxResults(1);

		$cursor = $qb->executeQuery();
		$data = $cursor->fetch();
		$cursor->closeCursor();

		return ($data === false) ? '0' : (string)$data['nid'];
	}

	/**
	 * The newest thing this account has been sent, as a nid, or 0: the entity
	 * tag of a timeline clients poll every thirty seconds. One index-only
	 * probe, the first row of a descending range per collection.
	 *
	 * @param string[] $collections the prims to look in
	 */
	public function newestNidFor(array $collections, string $type = 'recipient'): string {
		if ($collections === []) {
			return '0';
		}

		$qb = $this->getQueryBuilder();
		$expr = $qb->expr();
		$qb->select('nid')
			->from(self::TABLE_STREAM_DEST)
			->where($expr->in(
				'actor_id',
				$qb->createNamedParameter($collections, IQueryBuilder::PARAM_STR_ARRAY)
			))
			->andWhere($expr->eq('type', $qb->createNamedParameter($type)))
			->orderBy('nid', 'desc')
			->setMaxResults(1);

		$cursor = $qb->executeQuery();
		$data = $cursor->fetch();
		$cursor->closeCursor();

		return ($data === false) ? '0' : (string)$data['nid'];
	}

	public function countNotificationsSince(Person $actor, int|string $sinceNid, int $cap = 99): int {
		// the rows that make up the badge, as the Activities page chooses
		// them, projected to one column and cut at the cap
		$page = $this->getStreamNidsSelectSql();
		$page->setViewer($actor);
		$page->limitToType(SocialAppNotification::TYPE);
		$page->selectDestFollowing('sd', '');
		$page->limitToDest($actor->getId(), 'notif', '', 'sd');
		$page->filterHiddenActors(SocialCoreQueryBuilder::HIDDEN_NOTIFICATIONS);
		// a muted thread's notifications are not listed, so they are not unread
		$this->filterMutedConversations($page, $actor->getId());

		if (\OCA\Social\Tools\Nid::compare($sinceNid, '0') > 0) {
			// on the recipient row's nid where it can be trusted, which makes
			// the marker a range over `social_sd_atn`; see paginateOnRecipient()
			$nid = $this->recipientNidsAreFilled() ? 'sd.nid' : 's.nid';
			$page->andWhere($page->expr()->gt($nid, $page->createNamedParameter($sinceNid)));
		}

		$page->setMaxResults($cap + 1);

		// and counted by the database: nothing but the number comes back
		$qb = $this->getQueryBuilder();
		$qb->select($qb->func()->count('*', 'unread'))
			->from($qb->createFunction('(' . $page->getSQL() . ')'), 'unread_page');
		$qb->setParameters($page->getParameters(), $page->getParameterTypes());

		$cursor = $qb->executeQuery();
		$data = $cursor->fetch();
		$cursor->closeCursor();

		return ($data === false) ? 0 : (int)$data['unread'];
	}

	/**
	 * Should return:
	 *  * All local public/federated posts
	 *
	 * @param ProbeOptions $options
	 *
	 * @return Stream[]
	 */
	/**
	 * A silenced account keeps its followers and loses the public square.
	 *
	 * The list is small — a moderator acts rarely — so it is read and passed
	 * as a literal set rather than joined against.
	 */
	private function filterSilencedActors(SocialQueryBuilder $qb): void {
		$silenced = $this->moderationRequest->getActorIdsAt(Moderation::SILENCE);
		if ($silenced !== []) {
			$prims = array_map(fn (string $id): string => $qb->prim($id), $silenced);
			$qb->andWhere(
				$qb->expr()->notIn(
					's.attributed_to_prim',
					$qb->createNamedParameter($prims, IQueryBuilder::PARAM_STR_ARRAY)
				)
			);
		}

		$this->filterSilencedInstances($qb);
	}

	/**
	 * Keeps a silenced instance out of the timeline this query is building:
	 * its accounts stay readable by their followers but leave the public and
	 * global timelines. Matched on `author_host`, the instance by `NOT IN` and
	 * its subdomains by suffix; a row `Cron\StreamAuthorHosts` has not reached
	 * yet is matched by its id as a prefix (`https://evil.test/`,
	 * `%.evil.test/`).
	 */
	private function filterSilencedInstances(SocialQueryBuilder $qb): void {
		$hosts = DomainBlocksRequestBuilder::hostsToMatch(
			array_map(static fn (string $host): string => rtrim(trim($host), '.'), $this->fediverseService->getSilencedAddresses())
		);
		if ($hosts === []) {
			return;
		}

		$expr = $qb->expr();
		$byHost = [$expr->notIn('s.author_host', $qb->createNamedParameter($hosts, IQueryBuilder::PARAM_STR_ARRAY))];
		$byId = [];
		foreach ($hosts as $host) {
			$byHost[] = $expr->notLike('s.author_host', $qb->createNamedParameter('%.' . $this->escapeLike($host)));
			$byId[] = $expr->notLike('s.attributed_to', $qb->createNamedParameter('%://' . $this->escapeLike($host) . '/%'));
			$byId[] = $expr->notLike('s.attributed_to', $qb->createNamedParameter('%.' . $this->escapeLike($host) . '/%'));
		}

		if ($this->authorHostsAreFilled()) {
			$qb->andWhere($expr->andX(...$byHost));

			return;
		}

		$qb->andWhere($expr->orX(
			$expr->andX($expr->isNotNull('s.author_host'), ...$byHost),
			$expr->andX($expr->isNull('s.author_host'), ...$byId)
		));
	}

	/** `%`, `_` and the escape itself are literals in a hostname. */
	private function escapeLike(string $value): string {
		return str_replace(['\\', '%', '_'], ['\\\\', '\%', '\_'], $value);
	}

	/**
	 * Should return:
	 *  * All public posts, newest first
	 *
	 * Two phases, as the home timeline: which posts, decided over the
	 * recipient rows alone, then what they say — see
	 * `publicTimelineNidsFromRecipients()` for why. The join query is kept
	 * for what that page cannot answer.
	 *
	 * @return Stream[]
	 */
	private function getTimelinePublic(ProbeOptions $options): array {
		if ($this->narrowedToAKind($options)) {
			$page = ($options->originLimit() === null)
				? $this->narrowedNidsByKind(
					$options, fn (array $window, ProbeOptions $next): array => $this->publicNidsOf($window, $next, true)
				)
				: null;
			if ($page === null) {
				return $this->publicTimelineJoined($options);
			}

			return ($page === []) ? [] : $this->publicStreams($page, $options);
		}

		$window = $this->publicTimelineNidsFromRecipients($options);
		if ($window === null) {
			return $this->publicTimelineJoined($options);
		}
		if ($window === []) {
			return [];
		}

		// one collection and one type is one row a post, so a window shorter
		// than asked for held the rest of the timeline
		$last = count($window) < $this->pageWindow($options);
		$page = $this->refilledPage(
			$this->publicNidsOf($window, $options), $window, $options,
			function (ProbeOptions $next, int $wanted) use (&$last): array {
				if ($last) {
					return [];
				}
				$window = $this->publicTimelineNidsFromRecipients($next, $wanted) ?? [];
				$last = count($window) < $wanted;

				return $window;
			},
			fn (array $window, ProbeOptions $next): array => $this->publicNidsOf($window, $next)
		);

		return ($page === []) ? [] : $this->publicStreams($page, $options);
	}

	/**
	 * A page of a Photos, Videos, Shorts or News timeline, chosen off the
	 * post's `(kind, nid)` index (`kindWindowNids()`) and filtered to the
	 * timeline by `$filter`, reading on as the home timeline does when
	 * filtering empties a window.
	 *
	 * Returns **null** for the join query when the index cannot be trusted
	 * yet, or the windows ran out while posts of the kind remain further
	 * down, which an empty page would wrongly call finished.
	 *
	 * @param callable(string[], ProbeOptions): string[] $filter the ids of a
	 *                                                           window that belong on the timeline, in order
	 *
	 * @return string[]|null
	 */
	private function narrowedNidsByKind(ProbeOptions $options, callable $filter): ?array {
		$window = $this->kindWindowNids($options);
		if ($window === null) {
			return null;
		}

		$wanted = $this->pageWindow($options);
		$exhausted = count($window) < $wanted;
		$nids = $this->refilledPage(
			($window === []) ? [] : $filter($window, $options), $window, $options,
			function (ProbeOptions $next) use (&$exhausted, $wanted): array {
				$window = $this->kindWindowNids($next) ?? [];
				$exhausted = count($window) < $wanted;

				return $window;
			},
			$filter
		);

		return (count($nids) < $options->getLimit() && !$exhausted) ? null : $nids;
	}

	/**
	 * The newest posts of the kind a narrowing asks for, before any other
	 * filter: one `(kind, nid)` index range per kind, merged — `only_media`
	 * is image, video, audio, gifv and mixed.
	 *
	 * Returns **null** where the index cannot be trusted yet — a media
	 * narrowing before every row carries its `media_kind` — and for a
	 * narrowing to both media and news, which no one index holds.
	 *
	 * @return string[]|null
	 */
	private function kindWindowNids(ProbeOptions $options): ?array {
		$media = $options->isOnlyMedia() || $options->isOnlyVideo() || $options->isOnlyShort() || $options->getMediaType() !== '';
		if ($media && $options->isOnlyNews()) {
			return null;
		}

		if ($options->isOnlyShort()) {
			$kinds = ['short_kind' => [Stream::SHORT_KIND_SHORT]];
		} elseif ($options->getMediaType() === 'visual') {
			$kinds = ['media_kind' => ['image', 'video', 'gifv', Stream::MEDIA_KIND_MIXED]];
		} elseif ($options->isOnlyVideo() || $options->getMediaType() === 'video') {
			$kinds = ['media_kind' => ['video', Stream::MEDIA_KIND_MIXED]];
		} elseif ($options->getMediaType() !== '') {
			$kinds = ['media_kind' => [$options->getMediaType(), Stream::MEDIA_KIND_MIXED]];
		} elseif ($options->isOnlyMedia()) {
			$kinds = ['media_kind' => [...Stream::MEDIA_KINDS, Stream::MEDIA_KIND_MIXED]];
		} else {
			$kinds = ['news_kind' => [Stream::NEWS_KIND_LINK, Stream::NEWS_KIND_ARTICLE]];
		}
		if (isset($kinds['media_kind']) && !$this->mediaKindIsFilled()) {
			return null;
		}

		if ($options->getMinId() > 0) {
			$options->setInverted(true);
		}
		$wanted = $this->pageWindow($options);

		$nids = [];
		foreach ($kinds as $column => $values) {
			foreach ($values as $value) {
				$qb = $this->getQueryBuilder();
				$qb->select('s.nid')
					->from(self::TABLE_STREAM, 's')
					->where($qb->expr()->eq('s.' . $column, $qb->createNamedParameter($value)));
				$this->boundNidPage($qb, 's', $options, $wanted);
				$nids = $this->mergeNidPages($nids, $this->getNidsFromRequest($qb), $options, $wanted);
			}
		}

		return $nids;
	}

	/**
	 * The ids of `$window` that belong on the public timeline, in its order:
	 * the filters the page query left out, as one projection over a few dozen
	 * rows read by key, before the wide read of the twenty that are shown.
	 *
	 * @param string[] $window
	 * @param bool $byKind whether the window came off a kind index, so that
	 *                     whether each post is public is still to be asked
	 *
	 * @return string[]
	 */
	private function publicNidsOf(array $window, ProbeOptions $options, bool $byKind = false): array {
		$page = $this->getStreamNidsSelectSql(false);
		$page->andWhere($page->expr()->in('s.nid', $page->createNamedParameter($window, IQueryBuilder::PARAM_STR_ARRAY)));
		$page->limitToStatusTypes();
		$this->filterFeed($page, $options);
		if ($byKind) {
			// the recipient row, by its unique key: addressed *to* the public
			// collection, as the page off the recipient rows is
			$this->filterKind($page, $options);
			$page->selectDestFollowing('sd', '');
			$page->innerJoinStreamDest('recipient', 'id_prim', 'sd', 's');
			$page->limitToDest(ACore::CONTEXT_PUBLIC, 'recipient', 'to', 'sd');
		}
		// a post without a cached author is left out here, where it does not
		// take a place on the page
		$page->joinCacheActors('ca', 's.attributed_to_prim');
		$page->filterHiddenActors();
		$this->filterSilencedActors($page);
		$page->orderBy('s.nid', $options->isInverted() ? 'asc' : 'desc');

		return $this->getNidsFromRequest($page);
	}

	/**
	 * Which of `$nids` the public and hashtag timelines would show this
	 * viewer: addressed to the public collection, by an author with a cached
	 * account, not hidden by the viewer's blocks and mutes and not silenced.
	 * The filters of `publicNidsOf()`, for posts that reach a stream by
	 * another road than the page, such as an edit.
	 *
	 * @param string[] $nids
	 *
	 * @return string[]
	 */
	public function publicNidsAmong(array $nids): array {
		$nids = array_values(array_unique($nids));
		if ($nids === []) {
			return [];
		}

		return $this->publicNidsOf($nids, (new ProbeOptions())->setLimit(count($nids)), true);
	}

	/**
	 * The rows of a public page that has been decided, in its order, with
	 * their author: a status carries no boosted object, so the object join
	 * `streamsByNids()` makes for the home page is not made.
	 *
	 * @param string[] $nids
	 *
	 * @return Stream[]
	 */
	private function publicStreams(array $nids, ProbeOptions $options): array {
		$qb = $this->getStreamSelectSql($options->getFormat(), false, true);
		$qb->andWhere(
			$qb->expr()->in('s.nid', $qb->createNamedParameter($nids, IQueryBuilder::PARAM_STR_ARRAY))
		);
		$qb->orderBy('s.nid', $options->isInverted() ? 'asc' : 'desc');
		$qb->linkToCacheActors('ca', 's.attributed_to_prim');
		$qb->leftJoinStreamAction();

		return $this->getStreamsFromRequest($qb);
	}

	/**
	 * The ids of a page of the public timeline, off the recipient rows alone:
	 * the public collection, type `recipient`, subtype `to`, newest first, one
	 * range of `social_sd_atn` with no join or `OR` for the planner to get
	 * wrong (as a join, MySQL may read `social_stream` in full and sort). The
	 * subtype is sifted per entry. The join's filters are applied in
	 * `publicNidsOf()`, reading wider and on, as the home timeline does.
	 *
	 * Returns **null** for the join query where the backfill has not
	 * finished, and for `local=` / `remote=`, which the recipient rows cannot
	 * answer. Media and news narrowings use `narrowedNidsByKind()`.
	 *
	 * @param int|null $wanted how many ids to read, or null for the first window of a page
	 *
	 * @return string[]|null
	 */
	private function publicTimelineNidsFromRecipients(ProbeOptions $options, ?int $wanted = null): ?array {
		if (!$this->recipientNidsAreFilled() || $options->originLimit() !== null) {
			return null;
		}

		if ($options->getMinId() > 0) {
			$options->setInverted(true);
		}
		$wanted ??= $this->pageWindow($options);

		$qb = $this->getQueryBuilder();
		$this->selectHomeRecipients(
			$qb, $qb->expr()->eq('sd.actor_id', $qb->createNamedParameter(md5(ACore::CONTEXT_PUBLIC))), $options, $wanted
		);
		// addressed *to* the public collection: an unlisted post names it in
		// `cc` and is kept off this timeline, as its author asked
		$qb->andWhere($qb->expr()->eq('sd.subtype', $qb->createNamedParameter('to')));

		return $this->getNidsFromRequest($qb);
	}

	/**
	 * The public timeline by the joined page query: what answers a narrowed
	 * request, and an instance whose backfill has not finished.
	 *
	 * The feed's rules are asked of the joined page's ids afterwards, as on
	 * the page off the recipient rows: another filter on the post would make
	 * reading `social_stream` first look cheaper to MySQL than walking the
	 * public collection. A narrowing to a kind starts from the post anyway, so
	 * there the query carries them.
	 *
	 * @return Stream[]
	 */
	private function publicTimelineJoined(ProbeOptions $options): array {
		if ($options->getFeedRules() === null || $this->narrowedToAKind($options)) {
			$nids = $this->recordedPage($this->publicNidsJoined($options, true), $options);

			return ($nids === []) ? [] : $this->publicStreams($nids, $options);
		}

		if ($options->getMinId() > 0) {
			$options->setInverted(true);
		}
		$last = false;
		$read = function (ProbeOptions $next, int $wanted) use (&$last): array {
			if ($last) {
				return [];
			}
			$next = (clone $next)->setLookback($wanted);
			$window = $this->publicNidsJoined($next, false);
			$last = count($window) < $next->getLimit();

			return $window;
		};
		$filter = fn (array $window, ProbeOptions $next): array => $this->publicNidsOf($window, $next);
		$window = $read($options, $this->pageWindow($options));
		$page = $this->refilledPage(
			($window === []) ? [] : $filter($window, $options), $window, $options, $read, $filter
		);

		return ($page === []) ? [] : $this->publicStreams($page, $options);
	}

	/**
	 * A page of public ids by the joined query.
	 *
	 * @param bool $withRules whether the query applies the feed's rules
	 *
	 * @return string[]
	 */
	private function publicNidsJoined(ProbeOptions $options, bool $withRules): array {
		// the recipient join fixes the actor (the public collection) and the
		// type, which the unique index makes at most one row
		$page = $this->getStreamNidsSelectSql(false);
		$this->paginateOnRecipient($page, $options);
		$this->filterKind($page, $options);
		if ($withRules) {
			$this->filterFeed($page, $options);
		}

		// `local=true` is this instance's own posts, `remote=true` every other
		// instance's: Mastodon's two ways of narrowing the same timeline
		$origin = $options->originLimit();
		if ($origin !== null) {
			$page->limitToLocal($origin);
		}
		$page->limitToStatusTypes();
		$page->selectDestFollowing('sd', '');
		$page->innerJoinStreamDest('recipient', 'id_prim', 'sd', 's');
		$page->limitToDest(ACore::CONTEXT_PUBLIC, 'recipient', 'to', 'sd');
		// the rows are read with their author, so a post without a cached
		// author is left out here, where it does not take a place on the page
		$page->joinCacheActors('ca', 's.attributed_to_prim');
		$page->filterHiddenActors();
		$this->filterSilencedActors($page);

		return $this->getNidsFromRequest($page);
	}
}
