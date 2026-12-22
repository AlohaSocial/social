<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Atproto\Client;

use OCA\Social\Atproto\Xrpc\XrpcException;
use OCA\Social\Db\AtprotoRepoRequest;
use OCA\Social\Service\ConfigService;

/**
 * How many records, and how many bytes of them, one account may keep of what
 * an app writes and this server stores and publishes as it came: without a
 * cap any app could fill the repository, and every relay that copies it. The
 * collections Social has no role for (`WriteService::isOpaque()`) and the
 * known ones kept as written (`WriteService::KEPT_AS_WRITTEN`: lists, starter
 * packs, gates and the like) are counted apart, each against limits of its own.
 */
class OpaqueRecordQuota {
	public function __construct(
		private ConfigService $config,
		private AtprotoRepoRequest $repositories,
	) {
	}

	/**
	 * Refuses a write that would take the account past either limit on
	 * collections Social has no role for. A write that frees room, or stays
	 * within it, passes.
	 *
	 * @param int $records the records the write adds, less those it removes
	 * @param int $bytes the bytes it adds, less those it removes
	 * @throws XrpcException
	 */
	public function assertRoom(string $did, int $records, int $bytes): void {
		$this->assertWithin(
			ConfigService::ATPROTO_OPAQUE_RECORDS, ConfigService::ATPROTO_OPAQUE_MB, $records, $bytes,
			fn (): array => $this->repositories->usageOutside($did, WriteService::roleCollections()),
			'records in collections this server does not use'
		);
	}

	/**
	 * The same for the collections kept as an app wrote them, counted
	 * together.
	 *
	 * @throws XrpcException
	 */
	public function assertRoomForKept(string $did, int $records, int $bytes): void {
		$this->assertWithin(
			ConfigService::ATPROTO_KEPT_RECORDS, ConfigService::ATPROTO_KEPT_MB, $records, $bytes,
			fn (): array => $this->repositories->usageWithin($did, WriteService::KEPT_AS_WRITTEN),
			'lists, starter packs, feed generators, gates and profile links'
		);
	}

	/**
	 * @param callable(): array{records: int, bytes: int} $usage asked only when the write adds to a limited figure
	 * @throws XrpcException
	 */
	private function assertWithin(
		string $recordsKey, string $mbKey, int $records, int $bytes, callable $usage, string $what,
	): void {
		$maxRecords = max(0, $this->config->getAppValueInt($recordsKey));
		$maxMb = max(0, $this->config->getAppValueInt($mbKey));
		$maxBytes = $maxMb * 1024 * 1024;
		if (($records <= 0 || $maxRecords === 0) && ($bytes <= 0 || $maxBytes === 0)) {
			return;
		}

		$used = $usage();
		if (($records > 0 && $maxRecords > 0 && $maxRecords < $used['records'] + $records)
			|| ($bytes > 0 && $maxBytes > 0 && $maxBytes < $used['bytes'] + $bytes)) {
			throw XrpcException::invalidRequest(sprintf(
				'This account has reached the limit for %s: %s records and %s MB. Delete some of them first.',
				$what,
				$maxRecords === 0 ? 'unlimited' : number_format($maxRecords),
				$maxMb === 0 ? 'unlimited' : number_format($maxMb),
			));
		}
	}
}
