<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Service;

use OCA\Tables\Db\ApplicationMapper;
use OCA\Tables\Db\ColumnMapper;
use OCA\Tables\Db\MenuItemMapper;
use OCA\Tables\Db\Page;
use OCA\Tables\Db\PageContentMapper;
use OCA\Tables\Db\PageMapper;
use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Errors\NotFoundError;
use OCA\Tables\Errors\PermissionError;
use OCA\Tables\Helper\UserHelper;
use OCA\Tables\Service\GridWidgetTypes;
use OCA\Tables\Service\PageFilterService;
use OCA\Tables\Service\PageService;
use OCA\Tables\Service\ShareService;
use OCA\Tables\Service\PermissionsService;
use OCA\Tables\Service\WidgetService;
use OCP\IDBConnection;
use OCP\IGroupManager;
use OCP\IL10N;
use OCP\Security\ISecureRandom;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * Pages limited to groups: who gets them, who may limit them, what a deleted group leaves.
 */
class PageServiceGroupsTest extends TestCase {
	private PageMapper&MockObject $pageMapper;
	private PermissionsService&MockObject $permissions;
	private UserHelper&MockObject $userHelper;
	private IGroupManager&MockObject $groupManager;
	private PageService $service;
	private Page $page;
	private bool $manager = false;
	private bool $access = true;
	private WidgetService&MockObject $widgetService;
	/** @var list<array<string, mixed>> */
	private array $widgets = [];

	protected function setUp(): void {
		parent::setUp();
		$this->page = $this->page(5, ['managers']);
		$contextMapper = $this->createMock(ApplicationMapper::class);
		$contextMapper->method('lock')->willReturn(true);
		$this->pageMapper = $this->createMock(PageMapper::class);
		$this->pageMapper->method('findById')->willReturnCallback(fn (int $id): Page => $this->page);
		$this->pageMapper->method('findBySlug')->willReturnCallback(fn (): Page => $this->page);
		$this->permissions = $this->createMock(PermissionsService::class);
		$this->permissions->method('canManageContextById')->willReturnCallback(fn (): bool => $this->manager);
		$this->permissions->method('canAccessContextById')->willReturnCallback(fn (): bool => $this->access);
		$this->userHelper = $this->createMock(UserHelper::class);
		$this->groupManager = $this->createMock(IGroupManager::class);
		$this->widgetService = $this->createMock(WidgetService::class);
		$this->widgetService->method('findByPageIds')->willReturnCallback(fn (): array => [5 => $this->widgets]);
		$widgetService = $this->widgetService;
		$this->service = new PageService(
			$contextMapper,
			$this->pageMapper,
			$this->createMock(PageContentMapper::class),
			$widgetService,
			new GridWidgetTypes($this->createMock(IL10N::class), $this->createMock(ISecureRandom::class)),
			$this->createMock(IDBConnection::class),
			$this->createMock(MenuItemMapper::class),
			$this->permissions,
			$this->userHelper,
			$this->groupManager,
			$this->createMock(ColumnMapper::class),
			$this->createMock(ShareService::class),
			$this->createMock(PageFilterService::class),
			$this->createMock(\OCA\Tables\Db\ViewMapper::class),
		);
	}

	public function testAMemberOfOneOfTheGroupsGetsThePageWithoutItsGroups(): void {
		$this->userHelper->method('getGroupIdsForUser')->with('bob')->willReturn(['managers']);

		foreach ([$this->service->find(3, 5, 'bob'), $this->service->findBySlug(3, 'sales', 'bob')] as $page) {
			$this->assertSame(5, $page['id']);
			$this->assertArrayNotHasKey('groups', $page);
		}
	}

	public function testOpeningAHiddenPageDirectlyIsNotFound(): void {
		$this->userHelper->method('getGroupIdsForUser')->willReturn(['intake']);

		foreach ([fn () => $this->service->find(3, 5, 'bob'), fn () => $this->service->findBySlug(3, 'sales', 'bob')] as $open) {
			try {
				$open();
				$this->fail('Expected NotFoundError');
			} catch (NotFoundError $e) {
				$this->assertSame('Page 5 does not exist', $e->getMessage());
			}
		}
	}

	public function testAManagerGetsEveryPageWithItsGroups(): void {
		$this->manager = true;
		$this->userHelper->expects($this->never())->method('getGroupIdsForUser');

		$this->assertSame(['managers'], $this->service->find(3, 5, 'alice')['groups']);
	}

	public function testAPageWithoutGroupsIsForEveryone(): void {
		$this->page = $this->page(5, null);
		$this->userHelper->method('getGroupIdsForUser')->willReturn([]);

		$this->assertSame(5, $this->service->find(3, 5, 'bob')['id']);
	}

	public function testAManagerLimitsAPage(): void {
		$this->manager = true;
		$this->page = $this->page(5, null);
		$this->groupManager->method('groupExists')->willReturn(true);
		$this->pageMapper->expects($this->once())->method('update')->willReturnArgument(0);

		$this->assertSame(['intake', 'managers'], $this->service->setGroups(3, 5, ['managers', 'intake'], 'alice')['groups']);
		$this->assertSame('["intake","managers"]', $this->page->getVisibleGroups());
	}

	public function testAReaderCannotLimitAPage(): void {
		$this->groupManager->method('groupExists')->willReturn(true);
		$this->pageMapper->expects($this->never())->method('update');

		$this->expectException(PermissionError::class);
		$this->service->setGroups(3, 5, ['intake'], 'bob');
	}

	public function testSomeoneWhoCannotOpenTheApplicationGets404(): void {
		$this->access = false;
		$this->groupManager->method('groupExists')->willReturn(true);
		$this->pageMapper->expects($this->never())->method('update');

		$this->expectException(NotFoundError::class);
		$this->service->setGroups(3, 5, ['intake'], 'eve');
	}

	public function testNeitherAReaderNorAStrangerLearnsWhichGroupsExist(): void {
		$this->groupManager->expects($this->never())->method('groupExists');
		$this->pageMapper->expects($this->never())->method('update');

		foreach ([[true, PermissionError::class], [false, NotFoundError::class]] as [$access, $error]) {
			$this->access = $access;
			foreach ([fn () => $this->service->setGroups(3, 5, ['ghosts'], 'bob'), fn () => $this->service->setWidgetGroups(3, 5, 8, ['ghosts'], 'bob')] as $limit) {
				try {
					$limit();
					$this->fail('Expected ' . $error);
				} catch (PermissionError|NotFoundError $e) {
					$this->assertInstanceOf($error, $e);
				}
			}
		}
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	private static function widgetsWithGroups(mixed $groups): array {
		return [['id' => 8, 'type' => 'text', 'gridX' => 0, 'gridY' => 0, 'gridWidth' => 6, 'gridHeight' => 2, 'settings' => ['text' => 'Bands'], 'groups' => $groups]];
	}

	/**
	 * @return \Closure(array): bool that keeps the widgets given to the widget service
	 */
	private function sentWidgets(?array &$sent): \Closure {
		return static function (array $inputs) use (&$sent): bool {
			$sent = $inputs;
			return true;
		};
	}

	public function testAPageSaveLimitsAWidgetInTheSameTransaction(): void {
		$this->manager = true;
		$this->groupManager->method('groupExists')->willReturn(true);
		$this->pageMapper->method('raiseVersion')->willReturn(true);
		$sent = null;
		$this->widgetService->expects($this->once())->method('syncPage')->with(5, $this->callback($this->sentWidgets($sent)))->willReturn([]);
		$this->widgetService->expects($this->never())->method('keepUnchangedWidgets');

		$this->service->update(3, 5, null, null, null, null, self::widgetsWithGroups(['managers', 'intake']), 1);

		$this->assertTrue($sent[0]->hasGroups);
		$this->assertSame(['intake', 'managers'], $sent[0]->groups);
	}

	public function testAnEmptyListInAPageSaveShowsTheWidgetToEveryoneAndNoListKeepsItsGroups(): void {
		$this->pageMapper->method('raiseVersion')->willReturn(true);
		$sent = [];
		$this->widgetService->method('syncPage')->willReturnCallback(static function (int $pageId, array $inputs) use (&$sent): array {
			$sent[] = $inputs[0];
			return [];
		});
		$widgets = self::widgetsWithGroups([]);

		$this->service->update(3, 5, null, null, null, null, $widgets, 1);
		unset($widgets[0]['groups']);
		$this->service->update(3, 5, null, null, null, null, $widgets, 1);

		$this->assertTrue($sent[0]->hasGroups);
		$this->assertNull($sent[0]->groups);
		$this->assertFalse($sent[1]->hasGroups);
	}

	public function testAPageSaveWithAGroupThatDoesNotExistSavesNothing(): void {
		$this->groupManager->method('groupExists')->willReturnCallback(static fn (string $gid): bool => $gid === 'intake');
		$this->pageMapper->expects($this->never())->method('update');
		$this->widgetService->expects($this->never())->method('syncPage');

		$this->expectException(BadRequestError::class);
		$this->service->update(3, 5, null, null, null, null, self::widgetsWithGroups(['intake', 'ghosts']), 1);
	}

	public function testAnImportKeepsGroupsThisInstanceLacksAndAnEmptyListAndKeepsUnchangedWidgets(): void {
		$this->groupManager->expects($this->never())->method('groupExists');
		$this->pageMapper->method('raiseVersion')->willReturn(true);
		$this->widgetService->expects($this->once())->method('keepUnchangedWidgets')->willReturnArgument(1);
		$sent = [];
		$this->widgetService->method('syncPage')->willReturnCallback(static function (int $pageId, array $inputs) use (&$sent): array {
			$sent[] = $inputs[0];
			return [];
		});
		$widgets = self::widgetsWithGroups(['ghosts']);
		unset($widgets[0]['id']);
		$widgets[] = ['type' => 'text', 'gridX' => 0, 'gridY' => 2, 'gridWidth' => 6, 'gridHeight' => 2, 'settings' => ['text' => ''], 'groups' => []];

		$this->service->update(3, 5, null, null, null, null, $widgets, 1, null, null, null, true);

		$this->assertSame(['ghosts'], $sent[0]->groups);
	}

	public function testAnUnknownGroupIsRefused(): void {
		$this->manager = true;
		$this->groupManager->method('groupExists')->willReturn(false);
		$this->pageMapper->expects($this->never())->method('update');

		$this->expectException(BadRequestError::class);
		$this->service->setGroups(3, 5, ['ghosts'], 'alice');
	}

	public function testADeletedGroupLeavesEveryPageAndAPageWithoutGroupsLeftStaysHidden(): void {
		$both = $this->page(6, ['intake', 'managers']);
		$only = $this->page(7, ['managers']);
		$this->pageMapper->method('findLimitedToGroup')->with('managers')->willReturn([$both, $only]);
		$this->pageMapper->expects($this->exactly(2))->method('update')->willReturnArgument(0);
		$this->widgetService->expects($this->once())->method('removeGroup')->with('managers');

		$this->service->removeGroup('managers');

		$this->assertSame(['intake'], $both->getGroupsList());
		$this->assertSame([], $only->getGroupsList());
		$this->assertSame('[]', $only->getVisibleGroups());
	}

	public function testAPageLimitedToNoGroupIsNotFoundForAMemberAndShownToAManager(): void {
		$this->page = $this->page(5, []);
		$this->userHelper->method('getGroupIdsForUser')->willReturn(['intake', 'managers']);

		try {
			$this->service->find(3, 5, 'bob');
			$this->fail('Expected NotFoundError');
		} catch (NotFoundError) {
		}

		$this->manager = true;
		$this->assertSame([], $this->service->find(3, 5, 'alice')['groups']);
	}

	public function testAMemberGetsOnlyTheWidgetsOfTheirGroupsAndNotTheChildrenOfAHiddenOne(): void {
		$this->page = $this->page(5, null);
		$this->userHelper->method('getGroupIdsForUser')->willReturn(['intake']);
		$this->widgets = [
			$this->widget(1, null, null),
			$this->widget(2, null, ['intake']),
			$this->widget(3, 4, null),
			$this->widget(4, null, ['managers']),
			$this->widget(5, 3, null),
		];

		$widgets = $this->service->find(3, 5, 'bob')['widgets'];

		$this->assertSame([1, 2], array_column($widgets, 'id'), 'a child of a hidden container is hidden, also when it comes first');
		$this->assertArrayNotHasKey('groups', $widgets[1]);
	}

	public function testAManagerGetsEveryWidgetWithItsGroups(): void {
		$this->manager = true;
		$this->widgets = [$this->widget(1, null, ['managers']), $this->widget(2, null, null)];

		$this->assertSame([['managers'], null], array_column($this->service->find(3, 5, 'alice')['widgets'], 'groups'));
	}

	public function testAManagerLimitsAWidget(): void {
		$this->manager = true;
		$this->groupManager->method('groupExists')->willReturn(true);
		$this->widgetService->expects($this->once())->method('setGroups')->with(5, 9, ['intake']);

		$this->service->setWidgetGroups(3, 5, 9, ['intake'], 'alice');
	}

	public function testAReaderCannotLimitAWidget(): void {
		$this->groupManager->method('groupExists')->willReturn(true);
		$this->widgetService->expects($this->never())->method('setGroups');

		$this->expectException(PermissionError::class);
		$this->service->setWidgetGroups(3, 5, 9, ['intake'], 'bob');
	}

	public function testADeletedGroupLeavesTheWidgetsToo(): void {
		$this->pageMapper->method('findLimitedToGroup')->willReturn([]);
		$this->widgetService->expects($this->once())->method('removeGroup')->with('managers');

		$this->service->removeGroup('managers');
	}

	/**
	 * @param list<string>|null $groups
	 * @return array<string, mixed>
	 */
	/**
	 * @return array<string, mixed>
	 */
	private function linkWidget(int $id, string $type, array $settings): array {
		return ['type' => $type, 'settings' => $settings] + $this->widget($id, null, null);
	}

	public function testAMemberGetsNoLinkToAPageLimitedToOtherGroups(): void {
		$this->userHelper->method('getGroupIdsForUser')->willReturn(['managers']);
		$secret = $this->page(6, ['board']);
		$secret->setSlug('salaries');
		$open = $this->page(7, ['managers']);
		$open->setSlug('targets');
		$this->pageMapper->method('findLimitedByContextId')->with(3)->willReturn([$secret, $open]);
		$this->widgets = [
			$this->linkWidget(1, 'link', ['label' => 'Salaries', 'link' => ['kind' => 'page', 'target' => 'salaries']]),
			$this->linkWidget(2, 'link', ['label' => 'Targets', 'link' => ['kind' => 'page', 'target' => 'targets']]),
			$this->linkWidget(3, 'links', ['heading' => 'Go to', 'items' => [
				['label' => 'Salaries', 'link' => ['kind' => 'page', 'target' => 'salaries']],
				['label' => 'Site', 'link' => ['kind' => 'url', 'target' => 'https://example.org']],
			]]),
		];

		$page = $this->service->find(3, 5, 'bob');

		$this->assertSame([2, 3], array_column($page['widgets'], 'id'), 'the link widget to the hidden page is left out');
		$this->assertSame(['Site'], array_column($page['widgets'][1]['settings']['items'], 'label'));
		$this->assertStringNotContainsString('salaries', json_encode($page, JSON_THROW_ON_ERROR));
	}

	public function testAManagerKeepsTheLinksToEveryPage(): void {
		$this->manager = true;
		$this->pageMapper->expects($this->never())->method('findLimitedByContextId');
		$this->widgets = [$this->linkWidget(1, 'link', ['label' => 'Salaries', 'link' => ['kind' => 'page', 'target' => 'salaries']])];

		$this->assertSame('salaries', $this->service->find(3, 5, 'alice')['widgets'][0]['settings']['link']['target']);
	}

	private function widget(int $id, ?int $parentId, ?array $groups): array {
		return ['id' => $id, 'type' => 'text', 'title' => null, 'icon' => null, 'description' => null, 'gridX' => 0, 'gridY' => $id, 'gridWidth' => 1, 'gridHeight' => 1, 'settings' => [], 'source' => null, 'parentId' => $parentId, 'parentTab' => null, 'groups' => $groups];
	}

	/**
	 * @param list<string>|null $groups
	 */
	private function page(int $id, ?array $groups): Page {
		$page = new Page();
		$page->id = $id;
		$page->setContextId(3);
		$page->setPageType(Page::TYPE_GRID);
		$page->setSlug('sales');
		$page->setVersion(1);
		$page->setGroupsList($groups);
		$page->resetUpdatedFields();
		return $page;
	}
}
