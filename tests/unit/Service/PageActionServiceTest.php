<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Service;

use OCA\Tables\Db\Context;
use OCA\Tables\Db\ContextMapper;
use OCA\Tables\Db\Page;
use OCA\Tables\Db\PageMapper;
use OCA\Tables\Db\View;
use OCA\Tables\Db\ViewMapper;
use OCA\Tables\Db\Widget;
use OCA\Tables\Db\WidgetMapper;
use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Errors\NotFoundError;
use OCA\Tables\Errors\PermissionError;
use OCA\Tables\Service\PageActionService;
use OCA\Tables\Service\PermissionsService;
use OCP\IDBConnection;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class PageActionServiceTest extends TestCase {
	private PageMapper&MockObject $pageMapper;
	private PermissionsService&MockObject $permissions;
	private WidgetMapper&MockObject $widgetMapper;
	private PageActionService $service;

	protected function setUp(): void {
		$contextMapper = $this->createMock(ContextMapper::class);
		$contextMapper->method('lock')->willReturn(true);
		$context = new Context();
		$context->setNodes([
			20 => ['id' => 20, 'node_id' => 3, 'node_type' => 0, 'permissions' => 1],
			22 => ['id' => 22, 'node_id' => 8, 'node_type' => 1, 'permissions' => 1],
		]);
		$contextMapper->method('findById')->willReturn($context);
		$this->pageMapper = $this->createMock(PageMapper::class);
		$this->permissions = $this->createMock(PermissionsService::class);
		$view = new View();
		$view->setColumns('[{"columnId":7,"order":1,"readonly":true,"mandatory":false},{"columnId":9,"order":2,"readonly":false,"mandatory":false}]');
		$viewMapper = $this->createMock(ViewMapper::class);
		$viewMapper->method('find')->with(8)->willReturn($view);
		$this->widgetMapper = $this->createMock(WidgetMapper::class);
		$this->service = new PageActionService($contextMapper, $this->pageMapper, $this->permissions, $this->createMock(IDBConnection::class), $viewMapper, $this->widgetMapper);
	}

	private static function page(int $id, string $slug, int $contextId = 3): Page {
		$page = new Page();
		$page->setId($id);
		$page->setContextId($contextId);
		$page->setPageType(Page::TYPE_GRID);
		$page->setSlug($slug);
		return $page;
	}

	private function allow(bool $access, bool $manage): void {
		$this->permissions->method('canAccessContextById')->willReturn($access);
		$this->permissions->method('canManageContextById')->willReturn($manage);
	}

	public function testAManagerStoresTheActions(): void {
		$this->allow(true, true);
		$page = self::page(5, 'intake');
		$this->pageMapper->method('findById')->with(5)->willReturn($page);
		$this->pageMapper->method('findByContextId')->with(3)->willReturn([$page, self::page(6, 'report')]);
		$this->pageMapper->expects($this->once())->method('update')->with($page);

		$stored = $this->service->setActions(3, 5, [['id' => 'go', 'label' => 'Report', 'kind' => 'open_page', 'settings' => ['page' => 'report']]], 'manager');

		$this->assertSame('report', $stored[0]['settings']['page']);
		$this->assertSame($stored, $page->getActionsList());
	}

	public function testAReaderMayNotWrite(): void {
		$this->allow(true, false);
		$this->pageMapper->expects($this->never())->method('update');
		$this->expectException(PermissionError::class);
		$this->service->setActions(3, 5, [], 'reader');
	}

	public function testSomeoneWithoutAccessDoesNotLearnTheApplicationExists(): void {
		$this->allow(false, false);
		$this->pageMapper->expects($this->never())->method('update');
		$this->expectException(NotFoundError::class);
		$this->service->setActions(3, 5, [], 'stranger');
	}

	public function testAPageOfAnotherApplicationIsNotFound(): void {
		$this->allow(true, true);
		$this->pageMapper->method('findById')->willReturn(self::page(5, 'intake', 4));
		$this->pageMapper->expects($this->never())->method('update');
		$this->expectException(NotFoundError::class);
		$this->service->setActions(3, 5, [], 'manager');
	}

	public function testAnActionToAPageOutsideTheApplicationIsRefused(): void {
		$this->allow(true, true);
		$page = self::page(5, 'intake');
		$this->pageMapper->method('findById')->willReturn($page);
		$this->pageMapper->method('findByContextId')->willReturn([$page]);
		$this->pageMapper->expects($this->never())->method('update');
		$this->expectException(BadRequestError::class);
		$this->service->setActions(3, 5, [['id' => 'go', 'label' => 'Report', 'kind' => 'open_page', 'settings' => ['page' => 'report']]], 'manager');
	}

	public function testAnEmptyListRemovesTheActions(): void {
		$this->allow(true, true);
		$page = self::page(5, 'intake');
		$page->setActions('[{"id":"go","label":"Go","icon":null,"kind":"open_page","settings":{"page":"intake"}}]');
		$this->pageMapper->method('findById')->willReturn($page);
		$this->pageMapper->method('findByContextId')->willReturn([$page]);

		$this->assertSame([], $this->service->setActions(3, 5, [], 'manager'));
		$this->assertNull($page->getActions());
	}

	public function testASetValueActionNamesATableOfTheApplication(): void {
		$this->allow(true, true);
		$page = self::page(5, 'intake');
		$this->pageMapper->method('findById')->willReturn($page);
		$this->pageMapper->method('findByContextId')->willReturn([$page]);

		$stored = $this->service->setActions(3, 5, [['id' => 'done', 'label' => 'Done', 'kind' => 'set_value', 'settings' => ['nodeRelId' => 20, 'columnId' => 7, 'value' => 'done']]], 'manager');
		$this->assertSame(['nodeRelId' => 20, 'columnId' => 7, 'value' => 'done'], $stored[0]['settings']);

		$this->expectException(BadRequestError::class);
		$this->service->setActions(3, 5, [['id' => 'done', 'label' => 'Done', 'kind' => 'set_value', 'settings' => ['nodeRelId' => 21, 'columnId' => 7, 'value' => 'done']]], 'manager');
	}

	public static function readOnlyWrites(): array {
		return [
			'set value' => [['id' => 'done', 'label' => 'Done', 'kind' => 'set_value', 'settings' => ['nodeRelId' => 22, 'columnId' => 7, 'value' => 'done']]],
			'create row' => [['id' => 'add', 'label' => 'Add', 'kind' => 'create_row', 'settings' => ['nodeRelId' => 22, 'values' => [['columnId' => 9, 'value' => 'a'], ['columnId' => 7, 'value' => 'b']]]]],
		];
	}

	/**
	 * @dataProvider readOnlyWrites
	 */
	public function testAnActionOnAColumnTheViewShowsReadOnlyIsRefused(array $action): void {
		$this->allow(true, true);
		$page = self::page(5, 'intake');
		$this->pageMapper->method('findById')->willReturn($page);
		$this->pageMapper->method('findByContextId')->willReturn([$page]);
		$this->pageMapper->expects($this->never())->method('update');

		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage('read-only in its view');
		$this->service->setActions(3, 5, [$action], 'manager');
	}

	public function testAnActionOnAWritableColumnOfAViewIsStored(): void {
		$this->allow(true, true);
		$page = self::page(5, 'intake');
		$this->pageMapper->method('findById')->willReturn($page);
		$this->pageMapper->method('findByContextId')->willReturn([$page]);

		$stored = $this->service->setActions(3, 5, [['id' => 'done', 'label' => 'Done', 'kind' => 'set_value', 'settings' => ['nodeRelId' => 22, 'columnId' => 9, 'value' => 'x']]], 'manager');

		$this->assertSame(9, $stored[0]['settings']['columnId']);
	}

	private static function widget(int $id, int $pageId): Widget {
		$widget = new Widget();
		$widget->setId($id);
		$widget->setPageId($pageId);
		$widget->setType('table');
		return $widget;
	}

	public function testAManagerStoresTheActionsOfAWidget(): void {
		$this->allow(true, true);
		$page = self::page(5, 'intake');
		$widget = self::widget(40, 5);
		$this->pageMapper->method('findById')->with(5)->willReturn($page);
		$this->pageMapper->method('findByContextId')->with(3)->willReturn([$page, self::page(6, 'report')]);
		$this->widgetMapper->method('findById')->with(40)->willReturn($widget);
		$this->widgetMapper->expects($this->once())->method('update')->with($widget);
		$this->pageMapper->expects($this->never())->method('update');

		$stored = $this->service->setWidgetActions(3, 5, 40, [['id' => 'add', 'label' => 'Add', 'kind' => 'create_row', 'settings' => ['nodeRelId' => 20, 'values' => [], 'page' => 'report']]], 'manager');

		$this->assertSame('create_row', $stored[0]['kind']);
		$this->assertSame($stored, $widget->getActionsList());
		$this->assertNull($page->getActionsList());
	}

	public function testAReaderMayNotChangeTheActionsOfAWidget(): void {
		$this->allow(true, false);
		$this->widgetMapper->expects($this->never())->method('update');
		$this->expectException(PermissionError::class);
		$this->service->setWidgetActions(3, 5, 40, [], 'reader');
	}

	public function testAWidgetOfAnotherPageIsNotFound(): void {
		$this->allow(true, true);
		$this->pageMapper->method('findById')->with(5)->willReturn(self::page(5, 'intake'));
		$this->widgetMapper->method('findById')->with(40)->willReturn(self::widget(40, 9));
		$this->widgetMapper->expects($this->never())->method('update');
		$this->expectException(NotFoundError::class);
		$this->service->setWidgetActions(3, 5, 40, [], 'manager');
	}

	public function testAWidgetActionOnAColumnTheViewShowsReadOnlyIsRefused(): void {
		$this->allow(true, true);
		$page = self::page(5, 'intake');
		$this->pageMapper->method('findById')->with(5)->willReturn($page);
		$this->pageMapper->method('findByContextId')->with(3)->willReturn([$page]);
		$this->widgetMapper->method('findById')->with(40)->willReturn(self::widget(40, 5));
		$this->widgetMapper->expects($this->never())->method('update');
		$this->expectException(BadRequestError::class);
		$this->service->setWidgetActions(3, 5, 40, [['id' => 'done', 'label' => 'Done', 'kind' => 'set_value', 'settings' => ['nodeRelId' => 22, 'columnId' => 7, 'value' => 'done']]], 'manager');
	}
}
