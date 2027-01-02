<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Migration;

use OCA\Tables\Migration\RemoveOrphanedRowTags;
use PHPUnit\Framework\TestCase;

class RemoveOrphanedRowTagsTest extends TestCase {
	public function testOrphansAreTheMappedRowsThatNoLongerExist(): void {
		$this->assertSame([2, 5], RemoveOrphanedRowTags::orphans([1, 2, 3, 5], [1, 3, 9]));
	}

	public function testNothingIsOrphanedWhenEveryRowExists(): void {
		$this->assertSame([], RemoveOrphanedRowTags::orphans([4, 6], [6, 4]));
	}

	public function testEveryMappedRowIsOrphanedWhenNoRowExists(): void {
		$this->assertSame([7, 8], RemoveOrphanedRowTags::orphans([7, 8], []));
	}
}
