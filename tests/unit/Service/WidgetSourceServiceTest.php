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
use OCA\Tables\Db\Table;
use OCA\Tables\Db\TableMapper;
use OCA\Tables\Db\View;
use OCA\Tables\Db\ViewMapper;
use OCA\Tables\Errors\NotFoundError;
use OCA\Tables\Errors\PermissionError;
use OCA\Tables\Service\PermissionsService;
use OCA\Tables\Service\WidgetSourceService;
use OCP\AppFramework\Db\DoesNotExistException;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class WidgetSourceServiceTest extends TestCase {
	private PermissionsService&MockObject $permissions;
	private ColumnMapper&MockObject $columnMapper;
	private WidgetSourceService $service;
	private bool $viewGone = false;

	protected function setUp(): void {
		$context = new Application();
		$context->setNodes([
			['id' => 1, 'node_id' => 10, 'node_type' => AppInfo::NODE_TYPE_TABLE, 'permissions' => 1],
			['id' => 2, 'node_id' => 20, 'node_type' => AppInfo::NODE_TYPE_VIEW, 'permissions' => 1],
			['id' => 3, 'node_id' => 30, 'node_type' => AppInfo::NODE_TYPE_TABLE, 'permissions' => 1],
		]);
		$contextMapper = $this->createMock(ApplicationMapper::class);
		$contextMapper->method('findById')->willReturn($context);
		$this->permissions = $this->createMock(PermissionsService::class);
		$this->permissions->method('canManageContext')->willReturnCallback(static fn (Application $context, string $userId): bool => $userId === 'alice');
		$this->permissions->method('canReadColumnsByTableId')->willReturnCallback(static fn (int $id): bool => $id === 10);
		$this->permissions->method('canReadColumnsByViewId')->willReturn(true);
		$table = new Table();
		$table->setTitle('Projects');
		$tableMapper = $this->createMock(TableMapper::class);
		$tableMapper->method('find')->with(10)->willReturn($table);
		$view = new View();
		$view->setTitle('Open projects');
		$view->setTableId(10);
		$view->setColumns(json_encode([12]));
		$viewMapper = $this->createMock(ViewMapper::class);
		$viewMapper->method('find')->with(20)->willReturnCallback(fn (): View => $this->viewGone ? throw new DoesNotExistException('gone') : $view);
		$this->columnMapper = $this->createMock(ColumnMapper::class);
		$this->columnMapper->method('findAllByTable')->with(10)->willReturn([self::column(11, 'Name'), self::column(12, 'Budget')]);
		$this->service = new WidgetSourceService($contextMapper, $tableMapper, $viewMapper, $this->columnMapper, $this->permissions);
	}

	private static function column(int $id, string $title): Column {
		$column = new Column();
		$column->setId($id);
		$column->setTitle($title);
		$column->setType('text');
		$column->setSubtype('line');
		return $column;
	}

	public function testOnlyReadableTablesAndViewsOfTheApplicationAreSources(): void {
		$this->assertSame([
			['nodeRelId' => 1, 'type' => 'table', 'id' => 10, 'title' => 'Projects'],
			['nodeRelId' => 2, 'type' => 'view', 'id' => 20, 'title' => 'Open projects'],
		], $this->service->listSources(7, 'alice'));
	}

	public function testADeletedViewTheApplicationStillListsIsLeftOut(): void {
		$this->viewGone = true;

		$this->assertSame([['nodeRelId' => 1, 'type' => 'table', 'id' => 10, 'title' => 'Projects']], $this->service->listSources(7, 'alice'));
	}

	public function testATableSourceListsAllItsColumns(): void {
		$this->assertSame([11, 12], array_column($this->service->listFields(7, 1, 'alice'), 'id'));
	}

	public function testAViewSourceListsOnlyTheColumnsItShows(): void {
		$this->assertSame([['id' => 12, 'title' => 'Budget', 'type' => 'text', 'subtype' => 'line']], $this->service->listFields(7, 2, 'alice'));
	}

	public function testAnUnreadableOrForeignSourceIsNotFound(): void {
		foreach ([3, 99] as $nodeRelId) {
			try {
				$this->service->listFields(7, $nodeRelId, 'alice');
				$this->fail('source ' . $nodeRelId . ' was listed');
			} catch (NotFoundError) {
				$this->addToAssertionCount(1);
			}
		}
	}

	public function testAReaderWhoMayNotManageGetsNoSources(): void {
		$this->expectException(PermissionError::class);
		$this->service->listSources(7, 'reader');
	}
}
