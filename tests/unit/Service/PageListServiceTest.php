<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Service;

use OCA\Tables\AppInfo\Application;
use OCA\Tables\Db\Application as ApplicationEntity;
use OCA\Tables\Db\ApplicationMapper;
use OCA\Tables\Db\ColumnMapper;
use OCA\Tables\Db\Page;
use OCA\Tables\Db\PageMapper;
use OCA\Tables\Db\View;
use OCA\Tables\Db\ViewMapper;
use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Errors\NotFoundError;
use OCA\Tables\Errors\PermissionError;
use OCA\Tables\Service\PageListService;
use OCA\Tables\Service\PermissionsService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\IDBConnection;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class PageListServiceTest extends TestCase {
	private const CONTEXT = 7;
	private const PAGE = 2;
	private const TABLE_REL = 31;
	private const VIEW_REL = 32;

	private ApplicationMapper&MockObject $contextMapper;
	private PageMapper&MockObject $pageMapper;
	private ColumnMapper&MockObject $columnMapper;
	private ViewMapper&MockObject $viewMapper;
	private PermissionsService&MockObject $permissionsService;
	private PageListService $service;

	protected function setUp(): void {
		parent::setUp();
		$this->contextMapper = $this->createMock(ApplicationMapper::class);
		$this->pageMapper = $this->createMock(PageMapper::class);
		$this->columnMapper = $this->createMock(ColumnMapper::class);
		$this->viewMapper = $this->createMock(ViewMapper::class);
		$this->permissionsService = $this->createMock(PermissionsService::class);

		$context = new ApplicationEntity();
		$context->setNodes([
			self::TABLE_REL => ['id' => self::TABLE_REL, 'node_id' => 3, 'node_type' => Application::NODE_TYPE_TABLE, 'permissions' => 1],
			self::VIEW_REL => ['id' => self::VIEW_REL, 'node_id' => 4, 'node_type' => Application::NODE_TYPE_VIEW, 'permissions' => 1],
		]);
		$this->contextMapper->method('findById')->willReturn($context);
		$this->contextMapper->method('lock')->willReturn(true);
		$this->columnMapper->method('findAllIdsByTable')->with(3)->willReturn([5, 6, 8]);
		$this->pageMapper->method('update')->willReturnArgument(0);

		$this->service = new PageListService(
			$this->contextMapper,
			$this->pageMapper,
			$this->columnMapper,
			$this->viewMapper,
			$this->permissionsService,
			$this->createMock(IDBConnection::class),
		);
	}

	private function listPage(int $nodeRelId, string $type = Page::TYPE_LIST, int $contextId = self::CONTEXT): Page {
		$page = new Page();
		$page->setId(self::PAGE);
		$page->setContextId($contextId);
		$page->setPageType($type);
		$page->setNodeRelId($nodeRelId);
		$this->pageMapper->method('findById')->with(self::PAGE)->willReturn($page);
		return $page;
	}

	private function asManager(bool $manager = true): void {
		$this->permissionsService->method('canManageContextById')->with(self::CONTEXT, 'alice')->willReturn($manager);
	}

	public function testAManagerSavesTheSettingsOfATablePage(): void {
		$this->asManager();
		$page = $this->listPage(self::TABLE_REL);

		$result = $this->service->setListSettings(self::CONTEXT, self::PAGE, ['columns' => [8, 5], 'sort' => [['columnId' => 6, 'mode' => 'DESC']]], 'alice');

		$expected = ['columns' => [8, 5], 'sort' => [['columnId' => 6, 'mode' => 'DESC']], 'quickFilters' => [], 'opensDetail' => true];
		$this->assertSame($expected, $page->getListSettingsList());
		$this->assertSame($expected, $result['listSettings']);
		$this->assertSame([], $result['widgets']);
	}

	public function testAViewPageChecksTheColumnsOfTheView(): void {
		$this->asManager();
		$this->listPage(self::VIEW_REL);
		$view = $this->createMock(View::class);
		$view->method('getColumnIds')->willReturn([5]);
		$this->viewMapper->method('find')->with(4)->willReturn($view);

		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage('a column the page does not show');
		$this->service->setListSettings(self::CONTEXT, self::PAGE, ['columns' => [6]], 'alice');
	}

	public function testAnEmptyObjectReturnsThePageToTheListOfItsTable(): void {
		$this->asManager();
		$page = $this->listPage(self::TABLE_REL);
		$page->setListSettingsList(['columns' => [5], 'sort' => [], 'quickFilters' => [], 'opensDetail' => false]);

		$result = $this->service->setListSettings(self::CONTEXT, self::PAGE, [], 'alice');

		$this->assertNull($page->getListSettings());
		$this->assertNull($result['listSettings']);
	}

	public function testAReaderIsRefusedBeforeAnythingIsRead(): void {
		$this->asManager(false);
		$this->pageMapper->expects($this->never())->method('findById');
		$this->pageMapper->expects($this->never())->method('update');

		$this->expectException(PermissionError::class);
		$this->service->setListSettings(self::CONTEXT, self::PAGE, ['columns' => [5]], 'alice');
	}

	public function testAPageOfAnotherApplicationIsNotFound(): void {
		$this->asManager();
		$this->listPage(self::TABLE_REL, Page::TYPE_LIST, 99);
		$this->pageMapper->expects($this->never())->method('update');

		$this->expectException(NotFoundError::class);
		$this->service->setListSettings(self::CONTEXT, self::PAGE, ['columns' => [5]], 'alice');
	}

	public function testAMissingPageIsNotFound(): void {
		$this->asManager();
		$this->pageMapper->method('findById')->willThrowException(new DoesNotExistException('none'));

		$this->expectException(NotFoundError::class);
		$this->service->setListSettings(self::CONTEXT, self::PAGE, null, 'alice');
	}

	public function testADetailPageHasNoListSettings(): void {
		$this->asManager();
		$this->listPage(self::TABLE_REL, Page::TYPE_DETAIL);
		$this->pageMapper->expects($this->never())->method('update');

		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage('Only a list page');
		$this->service->setListSettings(self::CONTEXT, self::PAGE, ['columns' => [5]], 'alice');
	}

	public function testANodeTakenOutOfTheApplicationIsRefused(): void {
		$this->asManager();
		$this->listPage(55);
		$this->pageMapper->expects($this->never())->method('update');

		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage('no longer in the application');
		$this->service->setListSettings(self::CONTEXT, self::PAGE, ['columns' => [5]], 'alice');
	}

	public function testADeletedColumnIsTakenOutOfEveryListPageThatNamesIt(): void {
		$naming = new Page();
		$naming->setListSettingsList(['columns' => [5, 6], 'sort' => [['columnId' => 6, 'mode' => 'ASC']], 'quickFilters' => [6], 'opensDetail' => false]);
		$other = new Page();
		$other->setListSettingsList(['columns' => [5], 'sort' => [], 'quickFilters' => [], 'opensDetail' => true]);
		// the query reads only the pages whose stored settings contain the column id as text
		$this->pageMapper->expects($this->once())->method('findListPagesWithSettings')->with(6)->willReturn([$naming, $other]);
		$this->pageMapper->expects($this->once())->method('update')->with($naming);

		$this->service->removeColumn(6);

		$this->assertSame(['columns' => [5], 'sort' => [], 'quickFilters' => [], 'opensDetail' => false], $naming->getListSettingsList());
		$this->assertSame([5], $other->getListSettingsList()['columns']);
	}

	public function testTheRepairDropsColumnsThePageNoLongerShows(): void {
		$stale = $this->storedPage(self::TABLE_REL, ['columns' => [5, 9], 'sort' => [['columnId' => 9, 'mode' => 'DESC'], ['columnId' => 5, 'mode' => 'ASC']], 'quickFilters' => [9, 6], 'opensDetail' => false]);
		$current = $this->storedPage(self::TABLE_REL, ['columns' => [5], 'sort' => [], 'quickFilters' => [], 'opensDetail' => true]);
		$this->pageMapper->method('findListPagesWithSettings')->willReturn([$stale, $current]);
		$this->pageMapper->expects($this->once())->method('update')->with($stale);

		$this->assertSame(1, $this->service->repairStoredSettings());
		$this->assertSame(['columns' => [5], 'sort' => [['columnId' => 5, 'mode' => 'ASC']], 'quickFilters' => [6], 'opensDetail' => false], $stale->getListSettingsList());
	}

	public function testTheRepairClearsSettingsThatCannotBeRead(): void {
		$broken = new Page();
		$broken->setNodeRelId(self::TABLE_REL);
		$broken->setListSettings('{"columns":"all"}');
		$this->pageMapper->method('findListPagesWithSettings')->willReturn([$broken]);
		$this->pageMapper->expects($this->once())->method('update')->with($broken);

		$this->assertSame(1, $this->service->repairStoredSettings());
		$this->assertNull($broken->getListSettings());
	}

	public function testTheRepairLeavesAPageWhoseNodeLeftTheApplication(): void {
		$orphan = $this->storedPage(99, ['columns' => [5, 9], 'sort' => [], 'quickFilters' => [], 'opensDetail' => true]);
		$this->pageMapper->method('findListPagesWithSettings')->willReturn([$orphan]);
		$this->pageMapper->expects($this->never())->method('update');

		$this->assertSame(0, $this->service->repairStoredSettings());
		$this->assertSame([5, 9], $orphan->getListSettingsList()['columns']);
	}

	private function storedPage(int $nodeRelId, array $settings): Page {
		$page = new Page();
		$page->setContextId(self::CONTEXT);
		$page->setPageType(Page::TYPE_LIST);
		$page->setNodeRelId($nodeRelId);
		$page->setListSettingsList($settings);
		return $page;
	}
}
