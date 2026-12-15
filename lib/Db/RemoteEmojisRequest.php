<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Db;

use OCA\Social\Model\RemoteEmoji;
use OCP\DB\QueryBuilder\IQueryBuilder;

/**
 * Other servers' custom emoji (`social_emoji_remote`), each read with the
 * state of the cached copy of its picture.
 */
class RemoteEmojisRequest extends CoreRequestBuilder {
	/**
	 * The emoji of these domains with these shortcodes, with their copies, in
	 * one query on the unique index. A shortcode of one domain read with the
	 * domains of another is returned too; the caller picks by key.
	 *
	 * @param list<string> $domains lower-cased
	 * @param list<string> $shortcodes lower-cased
	 *
	 * @return array<string, RemoteEmoji> by `RemoteEmoji::getKey()`
	 */
	public function getByDomainsAndShortcodes(array $domains, array $shortcodes): array {
		if ($domains === [] || $shortcodes === []) {
			return [];
		}

		$qb = $this->selectWithCopy();
		$qb->where($qb->expr()->in('er.domain', $qb->createNamedParameter($domains, IQueryBuilder::PARAM_STR_ARRAY)))
			->andWhere($qb->expr()->in('er.shortcode', $qb->createNamedParameter($shortcodes, IQueryBuilder::PARAM_STR_ARRAY)));

		return $this->readAll($qb);
	}

	/**
	 * Every emoji of one domain.
	 *
	 * @return array<string, RemoteEmoji> by `RemoteEmoji::getKey()`
	 */
	public function getByDomain(string $domain): array {
		$qb = $this->selectWithCopy();
		$qb->where($qb->expr()->eq('er.domain', $qb->createNamedParameter(strtolower($domain))));

		return $this->readAll($qb);
	}

	/**
	 * Stores an emoji not known yet.
	 *
	 * @return bool false when the domain already has one by that shortcode
	 */
	public function insert(RemoteEmoji $emoji, int $now): bool {
		$qb = $this->dbConnection->getQueryBuilder();
		$qb->insert(self::TABLE_EMOJI_REMOTE)
			->setValue('domain', $qb->createNamedParameter($emoji->getDomain()))
			->setValue('shortcode', $qb->createNamedParameter($emoji->getShortcode()))
			->setValue('uri', $qb->createNamedParameter($emoji->getUri()))
			->setValue('image_url', $qb->createNamedParameter($emoji->getImageUrl()))
			->setValue('doc_id_prim', $qb->createNamedParameter(md5($emoji->getDocumentId())))
			->setValue('disabled', $qb->createNamedParameter(false, IQueryBuilder::PARAM_BOOL))
			->setValue('created_at', $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT))
			->setValue('updated_at', $qb->createNamedParameter($emoji->getUpdated(), IQueryBuilder::PARAM_INT));

		return $this->insertUnlessDuplicate($qb);
	}

	/** Points an emoji at another picture, as its origin now describes it. */
	public function replaceImage(RemoteEmoji $emoji): void {
		$qb = $this->dbConnection->getQueryBuilder();
		$qb->update(self::TABLE_EMOJI_REMOTE)
			->set('uri', $qb->createNamedParameter($emoji->getUri()))
			->set('image_url', $qb->createNamedParameter($emoji->getImageUrl()))
			->set('doc_id_prim', $qb->createNamedParameter(md5($emoji->getDocumentId())))
			->set('updated_at', $qb->createNamedParameter($emoji->getUpdated(), IQueryBuilder::PARAM_INT));
		$this->limitToKey($qb, $emoji->getDomain(), $emoji->getShortcode());

		$qb->executeStatement();
	}

	/** @return bool whether there was such an emoji */
	public function setDisabled(string $domain, string $shortcode, bool $disabled): bool {
		$qb = $this->dbConnection->getQueryBuilder();
		$qb->update(self::TABLE_EMOJI_REMOTE)
			->set('disabled', $qb->createNamedParameter($disabled, IQueryBuilder::PARAM_BOOL));
		$this->limitToKey($qb, $domain, $shortcode);

		return $qb->executeStatement() > 0;
	}

	public function deleteByDomain(string $domain): void {
		$qb = $this->dbConnection->getQueryBuilder();
		$qb->delete(self::TABLE_EMOJI_REMOTE)
			->where($qb->expr()->eq('domain', $qb->createNamedParameter(strtolower($domain))));

		$qb->executeStatement();
	}

	private function selectWithCopy(): IQueryBuilder {
		$qb = $this->dbConnection->getQueryBuilder();
		$qb->select(
			'er.id', 'er.domain', 'er.shortcode', 'er.uri', 'er.image_url', 'er.disabled', 'er.updated_at',
			'cd.local_copy', 'cd.media_type', 'cd.error'
		)
			->from(self::TABLE_EMOJI_REMOTE, 'er')
			->leftJoin('er', self::TABLE_CACHE_DOCUMENTS, 'cd', $qb->expr()->eq('cd.id_prim', 'er.doc_id_prim'));

		return $qb;
	}

	/** @return array<string, RemoteEmoji> */
	private function readAll(IQueryBuilder $qb): array {
		$emojis = [];
		$cursor = $qb->executeQuery();
		while ($row = $cursor->fetch()) {
			$emoji = RemoteEmoji::fromRow($row);
			$emojis[$emoji->getKey()] = $emoji;
		}
		$cursor->closeCursor();

		return $emojis;
	}

	private function limitToKey(IQueryBuilder $qb, string $domain, string $shortcode): void {
		$qb->where($qb->expr()->eq('domain', $qb->createNamedParameter(strtolower($domain))))
			->andWhere($qb->expr()->eq('shortcode', $qb->createNamedParameter(strtolower($shortcode))));
	}
}
