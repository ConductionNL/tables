<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2027 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Db;

use OCA\Tables\Db\Column;
use OCA\Tables\Db\ColumnMapper;
use OCA\Tables\Db\Row2;
use OCA\Tables\Db\Row2Mapper;
use OCA\Tables\Db\RowSleeveMapper;
use OCA\Tables\Db\SearchIndexMapper;
use OCA\Tables\Db\ViewMapper;
use OCA\Tables\Helper\ColumnsHelper;
use OCA\Tables\Helper\UserHelper;
use OCA\Tables\Service\PermissionsService;
use OCP\IDBConnection;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use ReflectionMethod;

/**
 * A written row gets its read-shaped tag and file cells from one column lookup, not one per cell.
 */
class Row2MapperWrittenCellsTest extends TestCase {
	public function testAWideRowLooksUpItsColumnsOnceAndNeverPerCell(): void {
		$columnIds = range(1, 40);
		$columns = array_map(static function (int $id): Column {
			$column = new Column();
			$column->setId($id);
			$column->setType(Column::TYPE_TEXT);
			return $column;
		}, $columnIds);

		$columnMapper = $this->createMock(ColumnMapper::class);
		$columnMapper->expects($this->never())->method('find');
		$columnMapper->expects($this->once())->method('findAll')->with($columnIds)->willReturn($columns);

		$row = new Row2();
		$row->setData(array_map(static fn (int $id): array => ['columnId' => $id, 'value' => 'cell ' . $id], $columnIds));

		$this->present($this->mapper($columnMapper), $row);

		$this->assertSame('cell 7', $row->getData()[6]['value']);
	}

	public function testARowWithoutCellsLooksUpNothing(): void {
		$columnMapper = $this->createMock(ColumnMapper::class);
		$columnMapper->expects($this->never())->method('find');
		$columnMapper->expects($this->never())->method('findAll');

		$row = new Row2();
		$row->setData([]);

		$this->present($this->mapper($columnMapper), $row);

		$this->assertSame([], $row->getData());
	}

	private function mapper(ColumnMapper $columnMapper): Row2Mapper {
		return new Row2Mapper(
			'alice',
			$this->createMock(IDBConnection::class),
			$this->createMock(LoggerInterface::class),
			$this->createMock(UserHelper::class),
			$this->createMock(RowSleeveMapper::class),
			$this->createMock(ColumnsHelper::class),
			$columnMapper,
			$this->createMock(ViewMapper::class),
			$this->createMock(PermissionsService::class),
			$this->createMock(SearchIndexMapper::class),
		);
	}

	private function present(Row2Mapper $mapper, Row2 $row): void {
		(new ReflectionMethod(Row2Mapper::class, 'presentWrittenCells'))->invoke($mapper, $row);
	}
}
