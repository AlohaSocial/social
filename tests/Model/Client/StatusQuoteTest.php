<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Model\Client;

use OCA\Social\Model\Client\Status;
use PHPUnit\Framework\TestCase;

/**
 * The quote on `POST /api/v1/statuses`: `quoted_status_id`, what a Mastodon
 * 4.5 client sends (docs.joinmastodon.org/methods/statuses/#create, "4.5.0
 * (mastodon API version 7) - added quoted_status_id"), and `quote_id`, what
 * this app's own clients send.
 */
class StatusQuoteTest extends TestCase {
	public function testTheQuotedStatusIdIsRead(): void {
		$status = (new Status())->import(['status' => 'look', 'quote_id' => '11']);

		$this->assertSame('11', $status->getQuotedId());
	}

	/**
	 * Kept as a string rather than an int: clients send the numeric status id,
	 * but the web UI and anything speaking ActivityPub name a post by its URI,
	 * and `(int)'https://…'` is 0 — a quote of the post with id zero.
	 */
	public function testAQuotedStatusMayBeNamedByItsUri(): void {
		$status = (new Status())->import([
			'status' => 'look',
			'quote_id' => 'https://mastodon.social/users/bob/statuses/111',
		]);

		$this->assertSame('https://mastodon.social/users/bob/statuses/111', $status->getQuotedId());
	}

	public function testAStatusThatQuotesNothingHasNoQuotedId(): void {
		$this->assertSame('', (new Status())->import(['status' => 'hello'])->getQuotedId());
	}

	/** An id sent as a JSON number is still an id. */
	public function testANumericQuoteIdIsAccepted(): void {
		$this->assertSame('11', (new Status())->import(['status' => 'look', 'quote_id' => 11])->getQuotedId());
	}

	public function testTheQuotedStatusIdMastodonClientsSendIsRead(): void {
		$status = (new Status())->import(['status' => 'look', 'quoted_status_id' => '11']);

		$this->assertSame('11', $status->getQuotedId());
	}

	public function testANumericQuotedStatusIdIsAccepted(): void {
		$this->assertSame('11', (new Status())->import(['status' => 'look', 'quoted_status_id' => 11])->getQuotedId());
	}

	/** Mastodon's name wins when a client sends both. */
	public function testQuotedStatusIdWinsOverQuoteId(): void {
		$status = (new Status())->import(['status' => 'look', 'quoted_status_id' => '11', 'quote_id' => '12']);

		$this->assertSame('11', $status->getQuotedId());
	}

	public function testAQuotedStatusIdThatIsNotAScalarQuotesNothing(): void {
		$this->assertSame('', (new Status())->import(['status' => 'look', 'quoted_status_id' => ['11']])->getQuotedId());
	}
}
