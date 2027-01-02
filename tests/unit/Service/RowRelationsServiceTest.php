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
use OCP\IL10N;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class RowRelationsServiceTest extends TestCase {
	private RowService&MockObject $rowService;
	private ColumnMapper&MockObject $columnMapper;
	private RowRelationsService $service;
	/** @var array<int, Column> */
	private array $columns = [];
	/** @var list<int> the relation columns the instance has */
	private array $relationColumnIds = [21, 31];
	private int $tableColumnReads = 0;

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
			$view->setTableId([40 => 1, 41 => 2][$id] ?? 0);
			return $view;
		});
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(static fn (string $text, array $parameters = []): string => 'NL ' . vsprintf($text, $parameters));
		$this->service = new RowRelationsService($this->rowService, $this->columnMapper, $tableMapper, $viewMapper, $l10n, $this->createMock(LoggerInterface::class));

		// Cases(1): subject 10. Documents(2): name 20, case 21 -> Cases. Secrets(3): case 31 -> Cases.
		// Notes(4): note 41 -> view 40 of Cases, link 42 -> view 41 of Documents.
		$this->columns = [
			10 => $this->column(10, 1, 'Subject', 'text', 'line'),
			20 => $this->column(20, 2, 'Name', 'text', 'line'),
			21 => $this->column(21, 2, 'Case', 'relation', '', ['relationType' => 'table', 'targetId' => 1]),
			31 => $this->column(31, 3, 'Case', 'relation', '', ['relationType' => 'table', 'targetId' => 1]),
			41 => $this->column(41, 4, 'Open case', 'relation', '', ['relationType' => 'view', 'targetId' => 40]),
			42 => $this->column(42, 4, 'Document', 'relation', '', ['relationType' => 'view', 'targetId' => 41]),
		];
		$this->columnMapper->method('find')->willReturnCallback(fn (int $id): Column => $this->columns[$id]);
		$this->columnMapper->method('findAllByTable')->willReturnCallback(function (int $tableId): array {
			$this->tableColumnReads++;
			return array_values(array_filter($this->columns, static fn (Column $c): bool => $c->getTableId() === $tableId));
		});
		$this->columnMapper->method('findAllByType')->with('relation')->willReturnCallback(fn (): array => array_map(fn (int $id): Column => $this->columns[$id], $this->relationColumnIds));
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
		$this->relationColumnIds = [];

		$this->assertSame([[
			'columnId' => 21, 'columnTitle' => 'Case', 'tableId' => 1, 'tableTitle' => 'Cases', 'total' => 1,
			'rows' => [['tableId' => 1, 'rowId' => 5, 'title' => 'Broken street light']],
		]], $this->service->find(7, 2, null, 'alice')['outgoing']);
		$this->assertSame([], $this->service->find(8, 2, null, 'bob')['outgoing']);
	}

	public function testAColumnThatTargetsAViewOfTheRowsTableListsItsRowsAsIncoming(): void {
		$this->relationColumnIds = [41, 42];
		$case = $this->row(5, 1, [10 => 'Broken street light']);
		$this->rowService->method('findInNode')->willReturnCallback(static function (int $rowId, ?int $tableId, ?int $viewId) use ($case): Row2 {
			if ($rowId === 5 && ($tableId === 1 || $viewId === 40)) {
				return $case;
			}
			throw new NotFoundError('Row not found.');
		});
		$tables = [];
		$this->rowService->method('findPage')->willReturnCallback(function (RowListQuery $query, ?int $tableId) use (&$tables): array {
			$tables[] = $tableId;
			return ['rows' => [$this->row(9, 4, [41 => 5])], 'total' => 1, 'extendColumnIds' => []];
		});

		$incoming = $this->service->find(5, 1, null, 'alice')['incoming'];

		$this->assertSame([41], array_column($incoming, 'columnId'));
		$this->assertSame([4], $tables);
	}

	public function testAColumnThatTargetsAViewThatHidesTheRowListsNothing(): void {
		$this->relationColumnIds = [41, 42];
		$case = $this->row(5, 1, [10 => 'Broken street light']);
		$this->rowService->method('findInNode')->willReturnCallback(static function (int $rowId, ?int $tableId) use ($case): Row2 {
			if ($tableId === 1) {
				return $case;
			}
			throw new NotFoundError('Row not found.');
		});
		$this->rowService->expects($this->never())->method('findPage');

		$this->assertSame([], $this->service->find(5, 1, null, 'alice')['incoming']);
	}

	public function testARowWithoutATitleIsNamedByItsIdInTheUsersLanguage(): void {
		$document = $this->row(7, 2, [21 => 5]);
		$this->rowService->method('findInNode')->willReturnCallback(fn (int $rowId): Row2 => $rowId === 7 ? $document : $this->row(5, 1, []));
		$this->relationColumnIds = [];

		$this->assertSame('NL Row 5', $this->service->find(7, 2, null, 'alice')['outgoing'][0]['rows'][0]['title']);
	}

	public function testTheColumnsOfATableAreReadOncePerRequest(): void {
		$this->rowService->method('findInNode')->willReturn($this->row(5, 1, [10 => 'Case']));
		$this->rowService->method('findPage')->willReturn(['rows' => [$this->row(7, 2, [20 => 'A', 21 => 5]), $this->row(8, 2, [20 => 'B', 21 => 5]), $this->row(9, 2, [20 => 'C', 21 => 5])], 'total' => 3, 'extendColumnIds' => []]);
		$this->relationColumnIds = [21];

		$this->service->find(5, 1, null, 'alice');

		$this->assertSame(1, $this->tableColumnReads);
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
