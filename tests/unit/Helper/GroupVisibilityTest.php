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
	public function testNullAndAnEmptyListFromARequestMeanEveryone(): void {
		$this->assertNull(GroupVisibility::encode(null));
		$this->assertNull(GroupVisibility::decode(null));
		$this->assertNull(GroupVisibility::decode(''));
		$this->assertNull(GroupVisibility::normalize([]));
		$this->assertNull(GroupVisibility::normalize(null));
		$this->assertTrue(GroupVisibility::allows(null, []));
	}

	public function testAnEmptyStoredListShowsTheItemToNoMember(): void {
		$this->assertSame('[]', GroupVisibility::encode([]));
		$this->assertSame([], GroupVisibility::decode('[]'));
		$this->assertFalse(GroupVisibility::allows([], ['a', 'b']));
	}

	public function testAListAllowsOnlyItsMembers(): void {
		$this->assertTrue(GroupVisibility::allows(['a', 'b'], ['b', 'c']));
		$this->assertFalse(GroupVisibility::allows(['a'], ['b']));
		$this->assertFalse(GroupVisibility::allows(['a'], []));
	}

	public function testAStoredListRoundTrips(): void {
		$this->assertSame(['x y', 'é'], GroupVisibility::decode(GroupVisibility::encode(['x y', 'é'])));
	}

	public function testAnUnreadableStoredValueShowsTheItemToNoMember(): void {
		$this->assertSame([], GroupVisibility::decode('not json'));
		$this->assertSame([], GroupVisibility::decode('"a"'));
		$this->assertSame(['a'], GroupVisibility::decode('["a", 5, ""]'));
	}

	public function testWithoutTheLastGroupTheItemStaysHidden(): void {
		$this->assertSame([], GroupVisibility::without(['a'], 'a'));
		$this->assertSame(['b'], GroupVisibility::without(['a', 'b'], 'a'));
		$this->assertNull(GroupVisibility::without(null, 'a'));
	}

	public function testAnImportedEmptyListStaysHiddenAndALeftOutOneIsEveryone(): void {
		$this->assertNull(GroupVisibility::imported(null));
		$this->assertSame([], GroupVisibility::imported([]));
		$this->assertSame(['a', 'b'], GroupVisibility::imported(['b', 'a', 'b']));
	}
}
