<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Model\ActivityPub;

use OCA\Social\Model\ActivityPub\Object\Note;
use OCA\Social\Model\ActivityPub\Stream;
use OCA\Social\Model\Client\Place;
use PHPUnit\Framework\TestCase;

/**
 * Where a post was taken, on the wire: Pixelfed's `location`, read and sent.
 */
class StreamLocationTest extends TestCase {
	private function local(?Place $place): Note {
		$note = new Note();
		$note->setId('https://cloud.example/apps/social/@alice/1');
		$note->setLocal(true);
		$note->setVisibility(Stream::TYPE_PUBLIC);
		$note->setAttributedTo('https://cloud.example/apps/social/@alice');
		$note->setPlace($place);

		return $note;
	}

	public function testOurPostSaysWhereItWasTaken(): void {
		$wire = $this->local((new Place())->setId(4)->setName('Berlin')->setCountry('DE')->setCoordinates('52.52', '13.405'))
			->exportAsActivityPub();

		$this->assertSame(['type' => 'Place', 'name' => 'Berlin', 'latitude' => 52.52, 'longitude' => 13.405], $wire['location'] ?? null);
	}

	public function testOurPostWithoutAPlaceSaysNothing(): void {
		$this->assertArrayNotHasKey('location', $this->local(null)->exportAsActivityPub());
	}

	/** Somebody else's post is not ours to say anything about. */
	public function testARemotePostIsNotGivenALocation(): void {
		$note = $this->local((new Place())->setId(4)->setName('Berlin'));
		$note->setLocal(false);

		$this->assertArrayNotHasKey('location', $note->exportAsActivityPub());
	}

	/**
	 * The place an incoming post names is held for `NoteInterface` to keep;
	 * a post read back with a place already does not lose it to its source.
	 */
	public function testAnIncomingLocationIsHeldUntilThePostIsKept(): void {
		$note = new Stream();
		$note->import([
			'id' => 'https://pixelfed.example/p/carol/1',
			'type' => 'Note',
			'location' => ['type' => 'Place', 'name' => 'Ordino', 'country' => 'Andorra'],
		]);

		$this->assertSame('Ordino, Andorra', $note->getPlace()?->getName());
		$this->assertSame(0, $note->getPlaceId());

		$kept = new Stream();
		$kept->setPlaceId(7);
		$kept->import(['id' => 'https://pixelfed.example/p/carol/1', 'type' => 'Note', 'location' => ['type' => 'Place', 'name' => 'Ordino']]);
		$this->assertSame(7, $kept->getPlaceId());
	}
}
