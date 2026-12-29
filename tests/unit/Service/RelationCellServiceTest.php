<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Service;

use OCA\Tables\Db\Column;
use OCA\Tables\Db\ColumnMapper;
use OCA\Tables\Db\Row2;
use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Errors\NotFoundError;
use OCA\Tables\Errors\PermissionError;
use OCA\Tables\Service\PermissionsService;
use OCA\Tables\Service\RelationCellService;
use OCA\Tables\Service\RowService;
use OCP\AppFramework\Db\DoesNotExistException;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class RelationCellServiceTest extends TestCase {
	private ColumnMapper&MockObject $columnMapper;
	private PermissionsService&MockObject $permissionsService;
	private RowService&MockObject $rowService;
	private RelationCellService $service;

	protected function setUp(): void {
		$this->columnMapper = $this->createMock(ColumnMapper::class);
		$this->permissionsService = $this->createMock(PermissionsService::class);
		$this->rowService = $this->createMock(RowService::class);
		$this->service = new RelationCellService($this->columnMapper, $this->permissionsService, $this->rowService);
	}

	private function column(int $tableId, string $type): Column {
		$column = new Column();
		$column->setId(7);
		$column->setTableId($tableId);
		$column->setType($type);
		return $column;
	}

	private function allow(bool $read, bool $update): void {
		$this->permissionsService->method('canReadRowsByElementId')->with(3, 'table', 'alice')->willReturn($read);
		$this->permissionsService->method('canUpdateRowsByTableId')->with(3, 'alice')->willReturn($update);
	}

	public function testAnEditorSetsTheCellThroughTheRowUpdate(): void {
		$this->allow(true, true);
		$this->columnMapper->method('find')->with(7)->willReturn($this->column(3, Column::TYPE_RELATION));
		$row = new Row2();
		$this->rowService->expects($this->once())->method('updateSet')
			->with(12, null, [['columnId' => 7, 'value' => 40]], 'alice', 3)
			->willReturn($row);

		$this->assertSame($row, $this->service->set(3, 12, 7, 40, 'alice'));
	}

	public function testClearingWritesNullAndDeletesNoRow(): void {
		$this->allow(true, true);
		$this->columnMapper->method('find')->willReturn($this->column(3, Column::TYPE_RELATION));
		$this->rowService->expects($this->once())->method('updateSet')
			->with(12, null, [['columnId' => 7, 'value' => null]], 'alice', 3)
			->willReturn(new Row2());
		$this->rowService->expects($this->never())->method('delete');

		$this->service->set(3, 12, 7, null, 'alice');
	}

	public function testAReaderGetsAPermissionErrorAndNothingIsWritten(): void {
		$this->allow(true, false);
		$this->rowService->expects($this->never())->method('updateSet');

		$this->expectException(PermissionError::class);
		$this->service->set(3, 12, 7, 40, 'alice');
	}

	public function testAUserWhoMayNotReadTheTableGetsNotFound(): void {
		$this->allow(false, false);
		$this->rowService->expects($this->never())->method('updateSet');

		$this->expectException(NotFoundError::class);
		$this->service->set(3, 12, 7, 40, 'alice');
	}

	public function testAColumnOfAnotherTableIsNotFound(): void {
		$this->allow(true, true);
		$this->columnMapper->method('find')->willReturn($this->column(4, Column::TYPE_RELATION));
		$this->rowService->expects($this->never())->method('updateSet');

		$this->expectException(NotFoundError::class);
		$this->service->set(3, 12, 7, 40, 'alice');
	}

	public function testAnUnknownColumnIsNotFound(): void {
		$this->allow(true, true);
		$this->columnMapper->method('find')->willThrowException(new DoesNotExistException(''));

		$this->expectException(NotFoundError::class);
		$this->service->set(3, 12, 7, 40, 'alice');
	}

	public function testAColumnThatIsNoRelationIsABadRequest(): void {
		$this->allow(true, true);
		$this->columnMapper->method('find')->willReturn($this->column(3, Column::TYPE_TEXT));
		$this->rowService->expects($this->never())->method('updateSet');

		$this->expectException(BadRequestError::class);
		$this->service->set(3, 12, 7, 40, 'alice');
	}
}
