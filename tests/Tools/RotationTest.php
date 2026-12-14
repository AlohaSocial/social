<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Social\Tests\Tools;

use OCA\Social\Tools\Rotation;
use PHPUnit\Framework\TestCase;

class RotationTest extends TestCase {
	public function testWithoutAPlaceTheIdsComeSorted(): void {
		$this->assertSame(['alice', 'bob', 'carol'], Rotation::after(['carol', 'alice', 'bob'], ''));
	}

	public function testTheIdsBeginAfterThePlaceAndWrapRound(): void {
		$this->assertSame(['carol', 'dave', 'alice', 'bob'], Rotation::after(['dave', 'bob', 'carol', 'alice'], 'bob'));
	}

	public function testAPlaceNoLongerInTheListStillMarksWhereToGoOn(): void {
		$this->assertSame(['carol', 'alice'], Rotation::after(['alice', 'carol'], 'bob'));
	}

	public function testAPlaceAfterTheLastIdStartsFromTheFirst(): void {
		$this->assertSame(['alice', 'bob'], Rotation::after(['bob', 'alice'], 'zed'));
	}

	public function testUserIdsThatLookLikeNumbersStayStrings(): void {
		$this->assertSame(['20', '3', '100'], Rotation::after(['100', '3', '20'], '100'));
	}

	public function testAGeneratorIsAccepted(): void {
		$ids = (static function (): \Generator {
			yield 'bob';
			yield 'alice';
		})();

		$this->assertSame(['bob', 'alice'], Rotation::after($ids, 'alice'));
	}

	public function testAnEmptyListStaysEmpty(): void {
		$this->assertSame([], Rotation::after([], 'alice'));
	}
}
