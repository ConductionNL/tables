<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Service;

use OCA\Tables\Activity\ActivityManager;
use OCA\Tables\Db\Column;
use OCA\Tables\Db\ColumnMapper;
use OCA\Tables\Db\Row2;
use OCA\Tables\Db\Row2Mapper;
use OCA\Tables\Db\TableMapper;
use OCA\Tables\Db\View;
use OCA\Tables\Db\ViewMapper;
use OCA\Tables\Helper\ColumnsHelper;
use OCA\Tables\Notification\NotificationHelper;
use OCA\Tables\Service\FormatValueValidator;
use OCA\Tables\Service\PermissionsService;
use OCA\Tables\Service\RowObjectInputConverter;
use OCA\Tables\Service\RowQueryResolver;
use OCA\Tables\Service\RowService;
use OCA\Tables\Service\RowVisibilityService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\EventDispatcher\IEventDispatcher;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class RowServiceFindReadableRowsTest extends TestCase {
	private PermissionsService&MockObject $permissionsService;
	private ColumnMapper&MockObject $columnMapper;
	private ViewMapper&MockObject $viewMapper;
	private Row2Mapper&MockObject $row2Mapper;
	private RowService $rowService;

	protected function setUp(): void {
		$this->permissionsService = $this->createMock(PermissionsService::class);
		$this->columnMapper = $this->createMock(ColumnMapper::class);
		$this->viewMapper = $this->createMock(ViewMapper::class);
		$this->row2Mapper = $this->createMock(Row2Mapper::class);
		$this->rowService = new RowService(
			$this->createMock(LoggerInterface::class),
			'user1',
			$this->permissionsService,
			$this->columnMapper,
			$this->viewMapper,
			$this->createMock(TableMapper::class),
			$this->row2Mapper,
			$this->createMock(IEventDispatcher::class),
			$this->createMock(ColumnsHelper::class),
			$this->createMock(ActivityManager::class),
			$this->createMock(NotificationHelper::class),
			$this->createMock(RowVisibilityService::class),
			new RowQueryResolver(),
			$this->createMock(RowObjectInputConverter::class),
			$this->createMock(\OCA\Tables\Service\TagService::class),
			$this->createMock(\OCA\Tables\Service\SearchIndexService::class),
			$this->createMock(\OCA\Tables\Service\RowLockService::class),
			$this->createMock(FormatValueValidator::class),
			new \OCA\Tables\Service\ColumnDefaults($this->createMock(\OCP\IDateTimeZone::class)), new \OCA\Tables\RowAudit\RowWriteTransaction($this->createMock(\OCP\IDBConnection::class), $this->createMock(\OCA\Tables\Listener\RowAuditListener::class)),
		);
	}

	private function column(int $id): Column {
		$column = new Column();
		$column->setId($id);
		$column->setTechnicalName('column' . $id);
		$column->setType(Column::TYPE_TEXT);
		return $column;
	}

	/**
	 * @return list<Row2>
	 */
	private function rows(array $rowIds): array {
		return array_map(static function (int $rowId): Row2 {
			$row = new Row2();
			$row->setId($rowId);
			return $row;
		}, $rowIds);
	}

	public function testTheRowsOfATableAreLoadedInOneBatch(): void {
		$this->permissionsService->method('canReadRowsByElementId')->with(40, 'table', 'user1')->willReturn(true);
		$this->columnMapper->method('findAllByTable')->with(40)->willReturn([$this->column(7), $this->column(8)]);
		$this->row2Mapper->expects($this->once())
			->method('findIdsInTable')
			->with(range(1, 2500), 40)
			->willReturn([3, 5]);
		$this->row2Mapper->expects($this->once())
			->method('findByIds')
			->with([3, 5], [7, 8])
			->willReturn($this->rows([5, 3]));

		$rows = $this->rowService->findReadableRows(range(1, 2500), 40, null, 'user1');

		$this->assertSame([5, 3], array_keys($rows));
		$this->assertSame(['column7', 'column8'], array_keys($rows[3]->getColumnsByAlias()));
	}

	public function testATableTheUserCannotReadReturnsNoRows(): void {
		$this->permissionsService->method('canReadRowsByElementId')->willReturn(false);
		$this->row2Mapper->expects($this->never())->method('findIdsInTable');
		$this->row2Mapper->expects($this->never())->method('findByIds');

		$this->assertSame([], $this->rowService->findReadableRows([3], 40, null, 'user1'));
	}

	public function testTheRowsOfAViewAreTheRowsInsideItWithItsColumns(): void {
		$view = new View();
		$view->setId(50);
		$view->setTableId(40);
		$view->setColumns(json_encode([8]));
		$this->viewMapper->method('find')->with(50)->willReturn($view);
		$this->permissionsService->method('canReadRowsByElementId')->with(50, 'view', 'user1')->willReturn(true);
		$this->columnMapper->method('findAll')->with([8])->willReturn([$this->column(8)]);
		$this->row2Mapper->expects($this->once())
			->method('findIdsInView')
			->with([3, 4], $view, 'user1')
			->willReturn([4]);
		$this->row2Mapper->expects($this->once())->method('findByIds')->with([4], [8])->willReturn($this->rows([4]));

		$rows = $this->rowService->findReadableRows([3, 4], null, 50, 'user1');

		$this->assertSame([4], array_keys($rows));
	}

	public function testAViewTheUserCannotReadReturnsNoRows(): void {
		$view = new View();
		$view->setTableId(40);
		$this->viewMapper->method('find')->willReturn($view);
		$this->permissionsService->method('canReadRowsByElementId')->willReturn(false);
		$this->row2Mapper->expects($this->never())->method('findIdsInView');

		$this->assertSame([], $this->rowService->findReadableRows([3], null, 50, 'user1'));
	}

	public function testAViewThatDoesNotExistReturnsNoRows(): void {
		$this->viewMapper->method('find')->willThrowException(new DoesNotExistException('gone'));
		$this->row2Mapper->expects($this->never())->method('findIdsInView');

		$this->assertSame([], $this->rowService->findReadableRows([3], null, 50, 'user1'));
	}

	public function testNoRowOfTheTargetIsLoadedWhenNoneIsInIt(): void {
		$this->permissionsService->method('canReadRowsByElementId')->willReturn(true);
		$this->columnMapper->method('findAllByTable')->willReturn([$this->column(7)]);
		$this->row2Mapper->method('findIdsInTable')->willReturn([]);
		$this->row2Mapper->expects($this->never())->method('findByIds');

		$this->assertSame([], $this->rowService->findReadableRows([3], 40, null, 'user1'));
	}
}
