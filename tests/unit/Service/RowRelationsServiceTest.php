<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Service;

use OCA\Tables\Constants\FilterOperator;
use OCA\Tables\Db\Column;
use OCA\Tables\Db\ColumnMapper;
use OCA\Tables\Db\Row2;
use OCA\Tables\Db\Table;
use OCA\Tables\Db\TableMapper;
use OCA\Tables\Db\View;
use OCA\Tables\Db\ViewMapper;
use OCA\Tables\Errors\NotFoundError;
use OCA\Tables\Errors\PermissionError;
use OCA\Tables\Model\RowListQuery;
use OCA\Tables\Service\RowRelationsService;
use OCA\Tables\Service\RowService;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class RowRelationsServiceTest extends TestCase {
	private RowService&MockObject $rowService;
	private ColumnMapper&MockObject $columnMapper;
	private RowRelationsService $service;
	/** @var array<int, Column> */
	private array $columns = [];

	protected function setUp(): void {
		$this->rowService = $this->createMock(RowService::class);
		$this->columnMapper = $this->createMock(ColumnMapper::class);
		$tableMapper = $this->createMock(TableMapper::class);
		$tableMapper->method('find')->willReturnCallback(static function (int $id): Table {
			$table = new Table();
			$table->setTitle([1 => 'Cases', 2 => 'Documents', 3 => 'Secrets'][$id] ?? 'Other');
			return $table;
		});
		$viewMapper = $this->createMock(ViewMapper::class);
		$viewMapper->method('find')->willReturnCallback(static function (int $id): View {
			$view = new View();
			$view->setTableId([100 => 1, 200 => 2][$id] ?? 0);
			return $view;
		});
		$this->service = new RowRelationsService($this->rowService, $this->columnMapper, $tableMapper, $viewMapper, $this->createMock(LoggerInterface::class));

		// Cases(1): subject 10, view 100 "Open cases". Documents(2): name 20, case 21 -> Cases, view 200.
		// Secrets(3): case 31 -> Cases. Notes(4): case 41 -> view 100 of Cases, document 42 -> view 200 of Documents.
		$this->columns = [
			10 => $this->column(10, 1, 'Subject', 'text', 'line'),
			20 => $this->column(20, 2, 'Name', 'text', 'line'),
			21 => $this->column(21, 2, 'Case', 'relation', '', ['relationType' => 'table', 'targetId' => 1]),
			31 => $this->column(31, 3, 'Case', 'relation', '', ['relationType' => 'table', 'targetId' => 1]),
			41 => $this->column(41, 4, 'Open case', 'relation', '', ['relationType' => 'view', 'targetId' => 100]),
			42 => $this->column(42, 4, 'Document', 'relation', '', ['relationType' => 'view', 'targetId' => 200]),
		];
		$this->columnMapper->method('find')->willReturnCallback(fn (int $id): Column => $this->columns[$id]);
		$this->columnMapper->method('findAllByTable')->willReturnCallback(fn (int $tableId): array => array_values(array_filter($this->columns, static fn (Column $c): bool => $c->getTableId() === $tableId)));
		$this->columnMapper->method('findAllByType')->with('relation')->willReturnCallback(fn (): array => [$this->columns[21], $this->columns[31]]);
	}

	public function testARelationColumnThatTargetsAViewOfTheTableCountsAsIncoming(): void {
		$this->columnMapper = $this->createMock(ColumnMapper::class);
		$this->columnMapper->method('find')->willReturnCallback(fn (int $id): Column => $this->columns[$id]);
		$this->columnMapper->method('findAllByTable')->willReturnCallback(fn (int $tableId): array => array_values(array_filter($this->columns, static fn (Column $c): bool => $c->getTableId() === $tableId)));
		$this->columnMapper->method('findAllByType')->willReturn([$this->columns[21], $this->columns[41], $this->columns[42]]);
		$viewMapper = $this->createMock(ViewMapper::class);
		$viewMapper->expects($this->exactly(2))->method('find')->willReturnCallback(static function (int $id): View {
			$view = new View();
			$view->setTableId([100 => 1, 200 => 2][$id]);
			return $view;
		});
		$tableMapper = $this->createMock(TableMapper::class);
		$tableMapper->method('find')->willReturnCallback(static function (int $id): Table {
			$table = new Table();
			$table->setTitle([1 => 'Cases', 2 => 'Documents', 4 => 'Notes'][$id]);
			return $table;
		});
		$service = new RowRelationsService($this->rowService, $this->columnMapper, $tableMapper, $viewMapper, $this->createMock(LoggerInterface::class));

		$this->rowService->method('findInNode')->with(5, 1, null, 'alice')->willReturn($this->row(5, 1, [10 => 'Broken street light']));
		$read = [];
		$this->rowService->method('findPage')->willReturnCallback(function (RowListQuery $query, ?int $tableId) use (&$read): array {
			$read[] = [$tableId, $query->filters[0]['field']];
			return match ($tableId) {
				2 => ['rows' => [$this->row(7, 2, [20 => 'Photo', 21 => 5])], 'total' => 1, 'extendColumnIds' => []],
				4 => ['rows' => [$this->row(9, 4, [41 => 5])], 'total' => 1, 'extendColumnIds' => []],
			};
		});

		$incoming = $service->find(5, 1, null, 'alice')['incoming'];

		$this->assertSame([[2, 'column_21'], [4, 'column_41']], $read, 'the column that targets a view of Documents is not asked');
		$this->assertSame([
			['columnId' => 21, 'columnTitle' => 'Case', 'tableId' => 2, 'tableTitle' => 'Documents', 'total' => 1,
				'rows' => [['tableId' => 2, 'rowId' => 7, 'title' => 'Photo']]],
			['columnId' => 41, 'columnTitle' => 'Open case', 'tableId' => 4, 'tableTitle' => 'Notes', 'total' => 1,
				'rows' => [['tableId' => 4, 'rowId' => 9, 'title' => 'Row 9']]],
		], $incoming);
	}

	public function testAViewThatNoLongerExistsMatchesNoTable(): void {
		$this->columnMapper = $this->createMock(ColumnMapper::class);
		$this->columnMapper->method('findAllByType')->willReturn([$this->columns[41]]);
		$viewMapper = $this->createMock(ViewMapper::class);
		$viewMapper->method('find')->willThrowException(new \OCP\AppFramework\Db\DoesNotExistException('gone'));
		$service = new RowRelationsService($this->rowService, $this->columnMapper, $this->createMock(TableMapper::class), $viewMapper, $this->createMock(LoggerInterface::class));
		$this->rowService->method('findInNode')->willReturn($this->row(5, 1, []));
		$this->rowService->expects($this->never())->method('findPage');

		$this->assertSame([], $service->find(5, 1, null, 'alice')['incoming']);
	}

	public function testIncomingRowsAreGroupedPerColumnAndUnreadableTablesAreLeftOut(): void {
		$case = $this->row(5, 1, [10 => 'Broken street light']);
		$this->rowService->method('findInNode')->with(5, 1, null, 'alice')->willReturn($case);
		$filters = [];
		$this->rowService->method('findPage')->willReturnCallback(function (RowListQuery $query, ?int $tableId) use (&$filters): array {
			$filters[$tableId] = $query->filters;
			if ($tableId === 3) {
				throw new PermissionError('no read access to table id = 3');
			}
			return ['rows' => [$this->row(7, 2, [20 => 'Photo', 21 => 5])], 'total' => 1, 'extendColumnIds' => []];
		});

		$relations = $this->service->find(5, 1, null, 'alice');

		$this->assertSame([], $relations['outgoing']);
		$this->assertSame([[
			'columnId' => 21, 'columnTitle' => 'Case', 'tableId' => 2, 'tableTitle' => 'Documents', 'total' => 1,
			'rows' => [['tableId' => 2, 'rowId' => 7, 'title' => 'Photo']],
		]], $relations['incoming']);
		$this->assertSame([['field' => 'column_21', 'operator' => FilterOperator::IS_EQUAL, 'value' => '5']], $filters[2]);
	}

	public function testOutgoingRowsAreReadAsTheUserAndUnreadableOnesAreLeftOut(): void {
		$document = $this->row(7, 2, [20 => 'Photo', 21 => 5]);
		$hidden = $this->row(8, 2, [20 => 'Hidden', 21 => 6]);
		$this->rowService->method('findInNode')->willReturnCallback(function (int $rowId) use ($document, $hidden): Row2 {
			return match ($rowId) {
				7 => $document,
				8 => $hidden,
				5 => $this->row(5, 1, [10 => 'Broken street light']),
				default => throw new NotFoundError('Row not found.'),
			};
		});
		$this->columnMapper->method('findAllByType')->willReturn([]);

		$this->assertSame([[
			'columnId' => 21, 'columnTitle' => 'Case', 'tableId' => 1, 'tableTitle' => 'Cases', 'total' => 1,
			'rows' => [['tableId' => 1, 'rowId' => 5, 'title' => 'Broken street light']],
		]], $this->service->find(7, 2, null, 'alice')['outgoing']);
		$this->assertSame([], $this->service->find(8, 2, null, 'bob')['outgoing']);
	}

	public function testARowTheUserMayNotReadHasNoRelations(): void {
		$this->rowService->method('findInNode')->willThrowException(new NotFoundError('Row not found.'));
		$this->rowService->expects($this->never())->method('findPage');

		$this->expectException(NotFoundError::class);
		$this->service->find(5, 1, null, 'carol');
	}

	private function column(int $id, int $tableId, string $title, string $type, string $subtype, ?array $settings = null): Column {
		$column = new Column();
		$column->setId($id);
		$column->setTableId($tableId);
		$column->setTitle($title);
		$column->setType($type);
		$column->setSubtype($subtype);
		$column->setTechnicalName('column_' . $id);
		$column->setCustomSettings($settings === null ? null : json_encode($settings));
		return $column;
	}

	/**
	 * @param array<int, mixed> $values
	 */
	private function row(int $id, int $tableId, array $values): Row2 {
		$row = new Row2();
		$row->setId($id);
		$row->setTableId($tableId);
		$row->setData(array_map(static fn (int $columnId, mixed $value): array => ['columnId' => $columnId, 'value' => $value], array_keys($values), array_values($values)));
		return $row;
	}
}
