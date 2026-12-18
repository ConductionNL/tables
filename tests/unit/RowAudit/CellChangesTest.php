<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace unit\RowAudit;

use OCA\Tables\RowAudit\CellChanges;
use PHPUnit\Framework\TestCase;

final class CellChangesTest extends TestCase {
	public function testACreatedRowListsEveryCellAsNew(): void {
		$changes = CellChanges::between(null, [
			['columnId' => 2, 'value' => 'b'],
			['columnId' => 1, 'value' => 'a'],
		]);

		$this->assertSame([
			['columnId' => 1, 'old' => null, 'new' => 'a'],
			['columnId' => 2, 'old' => null, 'new' => 'b'],
		], $changes);
	}

	public function testAnUpdateListsOnlyTheChangedCells(): void {
		$changes = CellChanges::between(
			[['columnId' => 1, 'value' => 'a'], ['columnId' => 2, 'value' => 5]],
			[['columnId' => 1, 'value' => 'a'], ['columnId' => 2, 'value' => 6], ['columnId' => 3, 'value' => true]],
		);

		$this->assertSame([
			['columnId' => 2, 'old' => 5, 'new' => 6],
			['columnId' => 3, 'old' => null, 'new' => true],
		], $changes);
	}

	public function testAClearedCellIsAChange(): void {
		$changes = CellChanges::between([['columnId' => 4, 'value' => 'x']], []);

		$this->assertSame([['columnId' => 4, 'old' => 'x', 'new' => null]], $changes);
	}

	public function testTheSameValueOfAnotherTypeIsAChange(): void {
		$changes = CellChanges::between([['columnId' => 1, 'value' => '1']], [['columnId' => 1, 'value' => 1]]);

		$this->assertSame([['columnId' => 1, 'old' => '1', 'new' => 1]], $changes);
	}

	public function testNoChangesGiveAnEmptyList(): void {
		$cells = [['columnId' => 1, 'value' => 'a']];

		$this->assertSame([], CellChanges::between($cells, $cells));
	}
}
