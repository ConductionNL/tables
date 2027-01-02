<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Db;

use OCA\Tables\Db\Column;
use OCA\Tables\Db\Row2;
use OCA\Tables\Db\View;
use OCA\Tables\Tests\Unit\Database\DatabaseTestCase;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\DB\QueryBuilder\IQueryBuilder;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Array cells keep one row per element in the cell table of their element type, ordered by
 * position; these tests check that reading, writing and filtering treat those rows as one
 * cell on the real database.
 */
class Row2MapperArrayTest extends DatabaseTestCase {
	use Row2MapperTestDependencies;

	private int $tableId;
	/** @var array<string, Column> */
	private array $columns = [];
	/** @var array<string, int> row ids by name */
	private array $rows = [];

	protected function setUp(): void {
		parent::setUp();
		$this->setupDependencies();
		$this->cleanupTablesData();

		$this->tableId = $this->createTestTable(['title' => 'Array test'])['id'];
		$this->givenColumn('words', Column::TYPE_ARRAY, 'text-line');
		$this->givenColumn('scores', Column::TYPE_ARRAY, 'number');
		$this->givenColumn('days', Column::TYPE_ARRAY, 'datetime-date');
		$this->givenColumn('name', Column::TYPE_TEXT, Column::SUBTYPE_TEXT_LINE);
		$this->columns['scores']->setNumberDecimals(1);
		$this->columnMapper->method('find')->willReturnCallback(function (int $id): Column {
			foreach ($this->columns as $column) {
				if ($column->getId() === $id) {
					return $column;
				}
			}
			throw new DoesNotExistException('test');
		});

		$this->givenRow('both', ['words' => ['alpha', 'beta', 'alpha'], 'scores' => [1.0, 5.0], 'days' => ['2026-01-01', '2026-03-01'], 'name' => 'Both']);
		$this->givenRow('beta', ['words' => ['beta'], 'scores' => [10.0], 'days' => ['2026-02-01'], 'name' => 'Beta']);
		$this->givenRow('none', ['name' => 'None']);
	}

	protected function tearDown(): void {
		$this->cleanupTablesData();
		parent::tearDown();
	}

	public function testACellReadsAsItsElementsInOrderWithDuplicates(): void {
		$both = $this->findRow('both');

		$this->assertSame(['alpha', 'beta', 'alpha'], $this->getCellValue($both, $this->columns['words']->getId()));
		$this->assertSame([1.0, 5.0], $this->getCellValue($both, $this->columns['scores']->getId()));
		$this->assertSame(['2026-01-01', '2026-03-01'], $this->getCellValue($both, $this->columns['days']->getId()));
		$this->assertSame('', $this->getCellValue($this->findRow('none'), $this->columns['words']->getId()));
	}

	public function testElementsAreStoredWithTheirPositionAndOtherCellsWithout(): void {
		$this->assertSame(
			[['alpha', 0], ['beta', 1], ['alpha', 2]],
			$this->storedElements('text', $this->columns['words']->getId(), $this->rows['both']),
		);
		$this->assertSame([['Both', null]], $this->storedElements('text', $this->columns['name']->getId(), $this->rows['both']));
	}

	public function testAnUpdateReplacesTheElementsOfTheCell(): void {
		$row = $this->findRow('both');
		$row->markAsLoaded();
		$row->insertOrUpdateCell(['columnId' => $this->columns['words']->getId(), 'value' => ['gamma', 'alpha', 'gamma', 'beta']]);

		$this->mapper->update($row, 'user1');

		$this->assertSame(['gamma', 'alpha', 'gamma', 'beta'], $this->getCellValue($this->findRow('both'), $this->columns['words']->getId()));
		$this->assertSame(
			[['gamma', 0], ['alpha', 1], ['gamma', 2], ['beta', 3]],
			$this->storedElements('text', $this->columns['words']->getId(), $this->rows['both']),
		);
	}

	public function testAnUpdateToAnEmptyListRemovesTheElements(): void {
		$row = $this->findRow('beta');
		$row->markAsLoaded();
		$row->insertOrUpdateCell(['columnId' => $this->columns['scores']->getId(), 'value' => []]);

		$this->mapper->update($row, 'user1');

		$this->assertSame([], $this->storedElements('number', $this->columns['scores']->getId(), $this->rows['beta']));
	}

	public function testDeletingARowRemovesItsElements(): void {
		$this->mapper->delete($this->findRow('both'));

		$this->assertSame([], $this->storedElements('text', $this->columns['words']->getId(), $this->rows['both']));
	}

	/**
	 * @return array<string, array{string, string, string, list<string>}>
	 */
	public static function filterProvider(): array {
		return [
			'contains' => ['words', 'contains', 'lph', ['both']],
			'begins-with' => ['words', 'begins-with', 'be', ['both', 'beta']],
			'ends-with' => ['words', 'ends-with', 'ta', ['both', 'beta']],
			'is-equal' => ['words', 'is-equal', 'beta', ['both', 'beta']],
			'contains-item of a list' => ['words', 'contains-item', '["alpha","gamma"]', ['both']],
			'contains-item of one value' => ['words', 'contains-item', 'beta', ['both', 'beta']],
			'does-not-contain: no element contains it' => ['words', 'does-not-contain', 'alph', ['beta', 'none']],
			'is-not-equal: no element equals it' => ['words', 'is-not-equal', 'beta', ['none']],
			'is-empty: no elements' => ['words', 'is-empty', '', ['none']],
			'is-not-empty' => ['words', 'is-not-empty', '', ['both', 'beta']],
			'number is-greater-than' => ['scores', 'is-greater-than', '4', ['both', 'beta']],
			'number is-greater-than-or-equal' => ['scores', 'is-greater-than-or-equal', '10', ['beta']],
			'number is-lower-than' => ['scores', 'is-lower-than', '2', ['both']],
			'number is-lower-than-or-equal' => ['scores', 'is-lower-than-or-equal', '1', ['both']],
			'number is-equal' => ['scores', 'is-equal', '10', ['beta']],
			'number is-not-equal' => ['scores', 'is-not-equal', '1', ['beta', 'none']],
			'number is-empty' => ['scores', 'is-empty', '', ['none']],
			'date is-greater-than' => ['days', 'is-greater-than', '2026-02-15', ['both']],
			'date is-lower-than' => ['days', 'is-lower-than', '2026-01-15', ['both']],
			'date is-equal' => ['days', 'is-equal', '2026-02-01', ['beta']],
			'date contains-item' => ['days', 'contains-item', '2026-03-01', ['both']],
		];
	}

	/**
	 * @param list<string> $expectedRows
	 */
	#[DataProvider('filterProvider')]
	public function testARowMatchesWhenAnyElementMatches(string $columnName, string $operator, string $value, array $expectedRows): void {
		$filter = [[['columnId' => $this->columns[$columnName]->getId(), 'operator' => $operator, 'value' => $value, 'literal' => true]]];

		$this->assertEqualsCanonicalizing($expectedRows, $this->namesOf($this->find($filter)));
		$this->assertSame(count($expectedRows), $this->mapper->countRows($this->tableId, [$this->columns[$columnName]->getId()], $filter, 'user1'));
	}

	public function testAViewFilterOnAnArrayIsCheckedForOneRow(): void {
		$view = new View();
		$view->setTableId($this->tableId);
		$view->setFilter(json_encode([[['columnId' => $this->columns['words']->getId(), 'operator' => 'does-not-contain', 'value' => 'alph']]]));

		$this->assertFalse($this->mapper->isRowInViewPresent($this->rows['both'], $view, 'user1'));
		$this->assertTrue($this->mapper->isRowInViewPresent($this->rows['beta'], $view, 'user1'));
		$this->assertTrue($this->mapper->isRowInViewPresent($this->rows['none'], $view, 'user1'));
	}

	public function testAStoredSortOnAnArrayIsIgnored(): void {
		$rows = $this->find(null, [['columnId' => $this->columns['words']->getId(), 'mode' => 'DESC']]);

		$this->assertSame([$this->rows['both'], $this->rows['beta'], $this->rows['none']], array_map(static fn (Row2 $row): int => $row->getId(), $rows));
	}

	public function testTheStoredValuesOfAnArrayAreItsElements(): void {
		$values = iterator_to_array($this->mapper->findStoredValues($this->columns['scores']), false);

		sort($values);
		$this->assertSame([1.0, 5.0, 10.0], $values);
	}

	public function testCountsTheCellsWithMoreElementsThanALimit(): void {
		// words holds 3 and 1 elements, scores 2 and 1
		$this->assertSame(1, $this->mapper->countCellsWithMoreElementsThan($this->columns['words'], 2));
		$this->assertSame(0, $this->mapper->countCellsWithMoreElementsThan($this->columns['words'], 3));
		$this->assertSame(2, $this->mapper->countCellsWithMoreElementsThan($this->columns['words'], 0));
		$this->assertSame(1, $this->mapper->countCellsWithMoreElementsThan($this->columns['scores'], 1));
	}

	private function givenColumn(string $name, string $type, string $subtype): void {
		$column = new Column();
		$column->setId($this->createTestColumn($this->tableId, ['title' => ucfirst($name), 'type' => $type, 'subtype' => $subtype])['id']);
		$column->setTableId($this->tableId);
		$column->setTitle(ucfirst($name));
		$column->setTechnicalName($name);
		$column->setType($type);
		$column->setSubtype($subtype);
		$this->columns[$name] = $column;
	}

	/**
	 * @param array<string, mixed> $valuesByName
	 */
	private function givenRow(string $name, array $valuesByName): void {
		$row = new Row2();
		$row->setTableId($this->tableId);
		$data = [];
		foreach ($valuesByName as $columnName => $value) {
			$data[] = ['columnId' => $this->columns[$columnName]->getId(), 'value' => $value];
		}
		$row->setData($data);
		$this->rows[$name] = $this->mapper->insert($row, 'user1')->getId();
	}

	/**
	 * @return list<array{mixed, ?int}> the value and position of each stored element, in position order
	 */
	private function storedElements(string $storageType, int $columnId, int $rowId): array {
		$qb = $this->connection->getQueryBuilder();
		$result = $qb->select('value', 'position')
			->from('tables_row_cells_' . $storageType)
			->where($qb->expr()->eq('column_id', $qb->createNamedParameter($columnId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('row_id', $qb->createNamedParameter($rowId, IQueryBuilder::PARAM_INT)))
			->orderBy('position')
			->executeQuery();
		$elements = [];
		while ($cell = $result->fetch()) {
			$elements[] = [$storageType === 'number' ? (float)$cell['value'] : $cell['value'], $cell['position'] === null ? null : (int)$cell['position']];
		}
		$result->closeCursor();
		return $elements;
	}

	private function findRow(string $name): Row2 {
		return $this->mapper->find($this->rows[$name], array_values($this->columns));
	}

	/**
	 * @return Row2[]
	 */
	private function find(?array $filter, ?array $sort = null): array {
		$columnIds = array_map(static fn (Column $column): int => $column->getId(), array_values($this->columns));
		return $this->mapper->findAll($columnIds, $this->tableId, null, null, $filter, $sort, 'user1');
	}

	/**
	 * @param Row2[] $rows
	 * @return list<string>
	 */
	private function namesOf(array $rows): array {
		$names = array_flip($this->rows);
		return array_map(static fn (Row2 $row): string => $names[$row->getId()], $rows);
	}
}
