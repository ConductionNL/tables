<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Service;

use OCA\Tables\Db\Application;
use OCA\Tables\Db\ApplicationMapper;
use OCA\Tables\Db\ApplicationNodeRelationMapper;
use OCA\Tables\Db\MenuItem;
use OCA\Tables\Db\MenuItemMapper;
use OCA\Tables\Db\TableMapper;
use OCA\Tables\Db\ViewMapper;
use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Errors\PermissionError;
use OCA\Tables\Helper\UserHelper;
use OCA\Tables\Service\MenuService;
use OCA\Tables\Service\PermissionsService;
use OCP\IDBConnection;
use OCP\IGroupManager;
use OCP\IL10N;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * Menu items limited to groups: who sees them, who may limit them, and what a deleted
 * group leaves behind.
 */
class MenuServiceGroupsTest extends TestCase {
	private MenuItemMapper&MockObject $menuItemMapper;
	private PermissionsService&MockObject $permissions;
	private IGroupManager&MockObject $groupManager;
	private UserHelper&MockObject $userHelper;
	private MenuService $service;
	private bool $manager = false;
	private \OCA\Tables\Db\PageMapper&MockObject $pageMapper;

	protected function setUp(): void {
		parent::setUp();
		$context = new Application();
		$context->id = 7;
		$context->setName('Sales');
		$contextMapper = $this->createMock(ApplicationMapper::class);
		$contextMapper->method('lock')->willReturn(true);
		$contextMapper->method('findById')->willReturn($context);
		$this->menuItemMapper = $this->createMock(MenuItemMapper::class);
		$this->pageMapper = $this->createMock(\OCA\Tables\Db\PageMapper::class);
		$this->permissions = $this->createMock(PermissionsService::class);
		$this->permissions->method('canManageContext')->willReturnCallback(fn (): bool => $this->manager);
		$this->groupManager = $this->createMock(IGroupManager::class);
		$this->userHelper = $this->createMock(UserHelper::class);
		$this->service = new MenuService($contextMapper, $this->createMock(ApplicationNodeRelationMapper::class), $this->menuItemMapper, $this->permissions, $this->createMock(TableMapper::class), $this->createMock(ViewMapper::class), $this->createMock(IDBConnection::class), $this->createMock(IL10N::class), $this->groupManager, $this->userHelper, $this->pageMapper);
	}

	public function testAReaderSeesItemsWithoutGroupsAndItemsOfTheirOwnGroups(): void {
		$this->userHelper->method('getGroupIdsForUser')->with('bob')->willReturn(['intake']);
		$this->menuItemMapper->method('findByContextId')->willReturn([
			$this->item(1, null, 'https://a.example', null),
			$this->item(2, null, 'https://b.example', ['intake', 'managers']),
			$this->item(3, null, 'https://c.example', ['managers']),
		]);

		$menu = $this->service->findAll(7, 'bob')['menu'];

		$this->assertSame([1, 2], array_column($menu, 'id'));
		$this->assertArrayNotHasKey('groups', $menu[1], 'a reader does not learn which groups an item is limited to');
	}

	public function testTheItemsOfAHiddenGroupItemAreHiddenToo(): void {
		$this->userHelper->method('getGroupIdsForUser')->willReturn([]);
		$this->menuItemMapper->method('findByContextId')->willReturn([
			$this->item(1, null, null, ['managers']),
			$this->item(2, 1, 'https://b.example', null),
			$this->item(3, null, 'https://c.example', null),
		]);

		$this->assertSame([3], array_column($this->service->findAll(7, 'bob')['menu'], 'id'));
	}

	public function testAnItemFollowsThePageItOpens(): void {
		$this->userHelper->method('getGroupIdsForUser')->willReturn(['intake']);
		$open = $this->item(1, null, null, null);
		$open->setPageId(40);
		$hidden = $this->item(2, null, null, null);
		$hidden->setPageId(41);
		$this->pageMapper->method('findGroupsByContextId')->with(7)->willReturn([40 => '["intake"]', 41 => '["managers"]']);

		// the page targets need the pages of a real application to show; the group filter is checked on its own
		$filter = new \ReflectionMethod(MenuService::class, 'itemsForGroupsOf');
		$this->assertSame([1], array_map(static fn (MenuItem $item): int => $item->getId(), $filter->invoke($this->service, [$open, $hidden], 'bob')));
	}

	public function testAManagerSeesEveryItemWithItsGroups(): void {
		$this->manager = true;
		$this->userHelper->expects($this->never())->method('getGroupIdsForUser');
		$this->menuItemMapper->method('findByContextId')->willReturn([
			$this->item(1, null, 'https://a.example', ['managers']),
			$this->item(2, null, 'https://b.example', null),
		]);

		$menu = $this->service->findAll(7, 'alice')['menu'];

		$this->assertSame([[1, ['managers']], [2, null]], array_map(null, array_column($menu, 'id'), array_column($menu, 'groups')));
	}

	public function testAManagerLimitsAnItemToExistingGroupsSortedAndWithoutDuplicates(): void {
		$this->manager = true;
		$this->groupManager->method('groupExists')->willReturn(true);
		$item = $this->item(2, null, 'https://b.example', null);
		$this->menuItemMapper->method('findById')->willReturn($item);
		$this->menuItemMapper->expects($this->once())->method('update')->with($item);

		$result = $this->service->setGroups(7, 2, ['managers', 'intake', 'managers'], 'alice');

		$this->assertSame(['intake', 'managers'], $result['groups']);
		$this->assertSame('["intake","managers"]', $item->getVisibleGroups());
	}

	public function testAnEmptyListShowsTheItemToEveryoneAgainAndStoresNull(): void {
		$this->manager = true;
		$item = $this->item(2, null, 'https://b.example', ['managers']);
		$this->menuItemMapper->method('findById')->willReturn($item);
		$this->menuItemMapper->expects($this->once())->method('update');

		$this->assertNull($this->service->setGroups(7, 2, [], 'alice')['groups']);
		$this->assertNull($item->getVisibleGroups());
	}

	public function testAReaderCannotLimitAnItem(): void {
		$this->groupManager->method('groupExists')->willReturn(true);
		$this->menuItemMapper->method('findById')->willReturn($this->item(2, null, 'https://b.example', null));
		$this->menuItemMapper->expects($this->never())->method('update');

		$this->expectException(PermissionError::class);
		$this->service->setGroups(7, 2, ['intake'], 'bob');
	}

	public static function invalidGroups(): array {
		return [
			'not a list' => [['a' => 'intake']],
			'not a string' => [[5]],
			'empty id' => [['']],
			'too many' => [array_map(static fn (int $i): string => 'g' . $i, range(1, 51))],
		];
	}

	#[DataProvider('invalidGroups')]
	public function testInvalidGroupsAreRefusedBeforeAnyWrite(array $groups): void {
		$this->manager = true;
		$this->groupManager->method('groupExists')->willReturn(true);
		$this->menuItemMapper->expects($this->never())->method('update');

		$this->expectException(BadRequestError::class);
		$this->service->setGroups(7, 2, $groups, 'alice');
	}

	public function testAGroupThatDoesNotExistIsRefused(): void {
		$this->manager = true;
		$this->groupManager->method('groupExists')->willReturnCallback(static fn (string $gid): bool => $gid === 'intake');
		$this->menuItemMapper->method('findById')->willReturn($this->item(2, null, 'https://b.example', null));
		$this->menuItemMapper->expects($this->never())->method('update');

		$this->expectException(BadRequestError::class);
		$this->service->setGroups(7, 2, ['intake', 'ghosts'], 'alice');
	}

	public function testAReaderLearnsNothingAboutWhichGroupsExist(): void {
		$this->groupManager->expects($this->never())->method('groupExists');
		$this->menuItemMapper->method('findById')->willReturn($this->item(2, null, 'https://b.example', null));
		$this->menuItemMapper->expects($this->never())->method('update');

		$this->expectException(PermissionError::class);
		$this->service->setGroups(7, 2, ['ghosts'], 'bob');
	}

	public function testADeletedGroupLeavesEveryListAndAnItemWithoutGroupsLeftStaysHidden(): void {
		$both = $this->item(1, null, 'https://a.example', ['intake', 'managers']);
		$only = $this->item(2, null, 'https://b.example', ['managers']);
		$lookalike = $this->item(3, null, 'https://c.example', ['managers-old']);
		$this->menuItemMapper->method('findLimitedToGroup')->with('managers')->willReturn([$both, $only, $lookalike]);
		$updated = [];
		$this->menuItemMapper->method('update')->willReturnCallback(static function (MenuItem $item) use (&$updated): MenuItem {
			$updated[] = $item->getId();
			return $item;
		});

		$this->service->removeGroup('managers');

		$this->assertSame([1, 2], $updated);
		$this->assertSame(['intake'], $both->getGroupsList());
		$this->assertSame([], $only->getGroupsList());
		$this->assertSame('[]', $only->getVisibleGroups());
		$this->assertSame(['managers-old'], $lookalike->getGroupsList());
	}

	/**
	 * @param list<string>|null $groups
	 */
	private function item(int $id, ?int $parentId, ?string $url, ?array $groups): MenuItem {
		$item = new MenuItem();
		$item->id = $id;
		$item->setContextId(7);
		$item->setParentId($parentId);
		$item->setOrder($id);
		$item->setTitle('Item ' . $id);
		$item->setUrl($url);
		$item->setGroupsList($groups);
		$item->resetUpdatedFields();
		return $item;
	}
}
