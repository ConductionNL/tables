<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Service;

use OCA\Tables\Service\WidgetService;
use PHPUnit\Framework\TestCase;

final class WidgetServiceForMemberTest extends TestCase {
	/**
	 * @param list<string>|null $groups
	 * @return array{id: int, parentId: int|null, groups: list<string>|null}
	 */
	private static function widget(int $id, ?int $parentId, ?array $groups = null): array {
		return ['id' => $id, 'parentId' => $parentId, 'groups' => $groups];
	}

	/**
	 * @param list<array{id: int, parentId: int|null, groups: list<string>|null}> $widgets
	 * @return list<int>
	 */
	private static function visibleIds(array $widgets, array $userGroupIds): array {
		// @phpstan-ignore argument.type
		return array_column(WidgetService::forMember($widgets, $userGroupIds), 'id');
	}

	public function testWidgetsInsideAHiddenContainerAreHiddenAtAnyDepth(): void {
		// the container comes last in grid order, and its grandchild comes first
		$widgets = [
			self::widget(id: 4, parentId: 3),
			self::widget(id: 3, parentId: 2),
			self::widget(id: 5, parentId: null),
			self::widget(id: 2, parentId: 1),
			self::widget(id: 1, parentId: null, groups: ['managers']),
		];

		$this->assertSame([5], self::visibleIds($widgets, ['staff']));
		$this->assertSame([4, 3, 5, 2, 1], self::visibleIds($widgets, ['managers']));
	}

	public function testTheGroupsAreLeftOutOfWhatAMemberSees(): void {
		$widgets = [self::widget(id: 1, parentId: null, groups: ['staff'])];

		$this->assertSame([['id' => 1, 'parentId' => null]], WidgetService::forMember($widgets, ['staff']));
	}
}
