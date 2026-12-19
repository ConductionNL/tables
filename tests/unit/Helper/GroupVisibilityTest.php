<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Helper;

use OCA\Tables\Helper\GroupVisibility;
use PHPUnit\Framework\TestCase;

class GroupVisibilityTest extends TestCase {
	public function testNullAndAnEmptyListMeanEveryone(): void {
		$this->assertNull(GroupVisibility::encode(null));
		$this->assertNull(GroupVisibility::encode([]));
		$this->assertNull(GroupVisibility::decode(null));
		$this->assertNull(GroupVisibility::decode('[]'));
		$this->assertNull(GroupVisibility::normalize([]));
		$this->assertTrue(GroupVisibility::allows(null, []));
	}

	public function testAListAllowsOnlyItsMembers(): void {
		$this->assertTrue(GroupVisibility::allows(['a', 'b'], ['b', 'c']));
		$this->assertFalse(GroupVisibility::allows(['a'], ['b']));
		$this->assertFalse(GroupVisibility::allows(['a'], []));
	}

	public function testAStoredListRoundTrips(): void {
		$this->assertSame(['x y', 'é'], GroupVisibility::decode(GroupVisibility::encode(['x y', 'é'])));
	}

	public function testAnUnreadableStoredValueMeansEveryone(): void {
		$this->assertNull(GroupVisibility::decode('not json'));
		$this->assertSame(['a'], GroupVisibility::decode('["a", 5, ""]'));
	}

	public function testWithoutTheLastGroupIsEveryone(): void {
		$this->assertNull(GroupVisibility::without(['a'], 'a'));
		$this->assertSame(['b'], GroupVisibility::without(['a', 'b'], 'a'));
		$this->assertNull(GroupVisibility::without(null, 'a'));
	}
}
