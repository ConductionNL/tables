<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Service;

use OCA\Tables\AppInfo\Application as AppInfo;
use OCA\Tables\Db\Application;
use OCA\Tables\Db\ApplicationMapper;
use OCA\Tables\Db\Column;
use OCA\Tables\Db\ColumnMapper;
use OCA\Tables\Db\Page;
use OCA\Tables\Db\PageMapper;
use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Errors\NotFoundError;
use OCA\Tables\Errors\PermissionError;
use OCA\Tables\Service\PageSidebarService;
use OCA\Tables\Service\PermissionsService;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class PageSidebarServiceTest extends TestCase {
	private const CONTEXT = 7;
	private const PAGE = 31;
	private const NODE_REL = 20;
	private const TABLE = 5;

	private PageMapper&MockObject $pageMapper;
	private PermissionsService&MockObject $permissionsService;
	private PageSidebarService $service;

	protected function setUp(): void {
		$this->pageMapper = $this->createMock(PageMapper::class);
		$this->permissionsService = $this->createMock(PermissionsService::class);
		$context = new Application();
		$context->setNodes([self::NODE_REL => ['id' => self::NODE_REL, 'node_type' => AppInfo::NODE_TYPE_TABLE, 'node_id' => self::TABLE]]);
		$contextMapper = $this->createMock(ApplicationMapper::class);
		$contextMapper->method('findById')->willReturn($context);
		$columnMapper = $this->createMock(ColumnMapper::class);
		$columnMapper->method('findAllByTable')->with(self::TABLE)->willReturn([self::column(11), self::column(12)]);
		$this->service = new PageSidebarService($this->pageMapper, $contextMapper, $columnMapper, $this->permissionsService);
	}

	private static function column(int $id): Column {
		$column = new Column();
		$column->setId($id);
		return $column;
	}

	private function detailPage(string $type = Page::TYPE_DETAIL, int $contextId = self::CONTEXT): Page {
		$page = Page::fromRow(['id' => self::PAGE, 'context_id' => $contextId, 'page_type' => $type, 'node_rel_id' => self::NODE_REL]);
		$this->pageMapper->method('findById')->with(self::PAGE)->willReturn($page);
		return $page;
	}

	public function testAManagerSavesTheTabsAndGetsTheSidebarAsThePageShowsIt(): void {
		$this->permissionsService->method('canManageContextById')->with(self::CONTEXT, 'manager')->willReturn(true);
		$page = $this->detailPage();
		$this->pageMapper->expects($this->once())->method('update')->willReturnArgument(0);

		$shown = $this->service->save(self::CONTEXT, self::PAGE, [['tab' => 'relations', 'columnIds' => [12]], ['tab' => 'files', 'visible' => false]], 'manager');

		$this->assertSame([['relations', true, [12]], ['files', false, []], ['activity', true, []]], array_map(static fn (array $tab): array => [$tab['tab'], $tab['visible'], $tab['columnIds']], $shown));
		$this->assertSame('[{"tab":"relations","visible":true,"columnIds":[12]},{"tab":"files","visible":false,"columnIds":[]}]', $page->getSidebar());
	}

	public function testAReaderIsRefusedBeforeThePageIsRead(): void {
		$this->permissionsService->method('canManageContextById')->willReturn(false);
		$this->pageMapper->expects($this->never())->method('findById');
		$this->pageMapper->expects($this->never())->method('update');

		$this->expectException(PermissionError::class);
		$this->service->save(self::CONTEXT, self::PAGE, [['tab' => 'files']], 'reader');
	}

	public function testAColumnOfAnotherTableIsRefusedAndNothingIsWritten(): void {
		$this->permissionsService->method('canManageContextById')->willReturn(true);
		$this->detailPage();
		$this->pageMapper->expects($this->never())->method('update');

		$this->expectException(BadRequestError::class);
		$this->service->save(self::CONTEXT, self::PAGE, [['tab' => 'files', 'columnIds' => [99]]], 'manager');
	}

	public function testAGridPageOrAPageOfAnotherApplicationIsNotFound(): void {
		$this->permissionsService->method('canManageContextById')->willReturn(true);
		$this->detailPage(Page::TYPE_GRID);

		$this->expectException(NotFoundError::class);
		$this->service->save(self::CONTEXT, self::PAGE, null, 'manager');
	}

	public function testAnEmptyListRestoresTheDefaultSidebar(): void {
		$this->permissionsService->method('canManageContextById')->willReturn(true);
		$page = $this->detailPage();
		$page->setSidebar('[{"tab":"activity","visible":false,"columnIds":[]}]');

		$shown = $this->service->save(self::CONTEXT, self::PAGE, [], 'manager');

		$this->assertNull($page->getSidebar());
		$this->assertSame(['files', 'relations', 'activity'], array_column($shown, 'tab'));
	}
}
