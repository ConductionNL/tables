<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Db;

use OCA\Tables\Db\Column;
use OCA\Tables\Db\Row2;
use OCA\Tables\Db\RowCellRelationMapper;
use OCA\Tables\Tests\Unit\Database\DatabaseTestCase;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\DB\QueryBuilder\IQueryBuilder;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * A relation with several targets keeps a cell per target, ordered by position, while a
 * relation with one target keeps one cell without a position; these tests check reading,
 * writing, filtering and switching between the two on the real database.
 */
class Row2MapperMultiRelationTest extends DatabaseTestCase {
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

		$this->tableId = $this->createTestTable(['title' => 'Relation test'])['id'];
		$this->givenColumn('parents', [Column::RELATION_MULTIPLE_ITEMS => true]);
		$this->givenColumn('owner', []);
		$this->columnMapper->method('find')->willReturnCallback(function (int $id): Column {
			foreach ($this->columns as $column) {
				if ($column->getId() === $id) {
					return $column;
				}
			}
			throw new DoesNotExistException('test');
		});

		$this->givenRow('both', ['parents' => [103, 101, 102], 'owner' => 101]);
		$this->givenRow('one', ['parents' => [102], 'owner' => 102]);
		$this->givenRow('none', []);
	}

	protected function tearDown(): void {
		$this->cleanupTablesData();
		parent::tearDown();
	}

	public function testTheTargetsAreReadInTheirOrderAsRowIds(): void {
		$this->assertSame([103, 101, 102], $this->getCellValue($this->findRow('both'), $this->columns['parents']->getId()));
		$this->assertSame([102], $this->getCellValue($this->findRow('one'), $this->columns['parents']->getId()));
		$this->assertSame('', $this->getCellValue($this->findRow('none'), $this->columns['parents']->getId()));
	}

	public function testARelationWithOneTargetIsReadAsBefore(): void {
		$this->assertSame('101', (string)$this->getCellValue($this->findRow('both'), $this->columns['owner']->getId()));
		$this->assertSame([[101, null]], $this->storedTargets('owner', 'both'));
	}

	public function testTheTargetsAreStoredWithTheirPosition(): void {
		$this->assertSame([[103, 0], [101, 1], [102, 2]], $this->storedTargets('parents', 'both'));
	}

	public function testAnUpdateReplacesTheTargets(): void {
		$row = $this->findRow('both');
		$row->markAsLoaded();
		$row->insertOrUpdateCell(['columnId' => $this->columns['parents']->getId(), 'value' => [102, 104]]);

		$this->mapper->update($row, 'user1');

		$this->assertSame([102, 104], $this->getCellValue($this->findRow('both'), $this->columns['parents']->getId()));
		$this->assertSame([[102, 0], [104, 1]], $this->storedTargets('parents', 'both'));
	}

	public function testAnUpdateToAnEmptyListRemovesTheTargets(): void {
		$row = $this->findRow('one');
		$row->markAsLoaded();
		$row->insertOrUpdateCell(['columnId' => $this->columns['parents']->getId(), 'value' => []]);

		$this->mapper->update($row, 'user1');

		$this->assertSame([], $this->storedTargets('parents', 'one'));
	}

	/**
	 * @return array<string, array{string, string, list<string>}>
	 */
	public static function filterProvider(): array {
		return [
			'is-equal: one of the targets' => ['is-equal', '101', ['both']],
			'contains: one of the targets' => ['contains', '102', ['both', 'one']],
			'contains-item of a list' => ['contains-item', '["101","999"]', ['both']],
			'contains-item of one value' => ['contains-item', '102', ['both', 'one']],
			'is-not-equal matches no row' => ['is-not-equal', '101', []],
			'does-not-contain matches no row' => ['does-not-contain', '102', []],
			'is-empty: no targets' => ['is-empty', '', ['none']],
			'is-not-empty: some targets' => ['is-not-empty', '', ['both', 'one']],
		];
	}

	/**
	 * @param list<string> $expectedRows
	 */
	#[DataProvider('filterProvider')]
	public function testARowMatchesByItsTargets(string $operator, string $value, array $expectedRows): void {
		$filter = [[['columnId' => $this->columns['parents']->getId(), 'operator' => $operator, 'value' => $value, 'literal' => true]]];

		$this->assertEqualsCanonicalizing($expectedRows, $this->namesOf($this->find($filter)));
		$this->assertSame(count($expectedRows), $this->mapper->countRows($this->tableId, [$this->columns['parents']->getId()], $filter, 'user1'));
	}

	public function testAStoredSortOnTheTargetsIsIgnored(): void {
		$rows = $this->find(null, [['columnId' => $this->columns['parents']->getId(), 'mode' => 'DESC']]);

		$this->assertSame([$this->rows['both'], $this->rows['one'], $this->rows['none']], array_map(static fn (Row2 $row): int => $row->getId(), $rows));
	}

	public function testTheStoredValuesOfTheColumnAreItsTargets(): void {
		$values = iterator_to_array($this->mapper->findStoredValues($this->columns['parents']), false);

		sort($values);
		$this->assertSame(['101', '102', '102', '103'], array_map(strval(...), $values));
	}

	public function testTheCellMapperFindsARowWithSeveralTargets(): void {
		$cellMapper = new RowCellRelationMapper($this->connectionAdapter);

		$this->assertTrue($cellMapper->hasRowWithSeveralTargets($this->columns['parents']->getId()));
		$this->assertFalse($cellMapper->hasRowWithSeveralTargets($this->columns['owner']->getId()));
	}

	public function testASingleRelationSwitchedToAListReadsAsAListOfOne(): void {
		$cellMapper = new RowCellRelationMapper($this->connectionAdapter);
		$owner = $this->columns['owner'];
		$owner->setCustomSettings(json_encode([Column::RELATION_TYPE => Column::RELATION_TYPE_TABLE, Column::RELATION_TARGET_ID => 1, Column::RELATION_MULTIPLE_ITEMS => true]));

		$cellMapper->setPositionForColumn($owner->getId(), 0);

		$this->assertSame([101], $this->getCellValue($this->findRow('both'), $owner->getId()));
		$this->assertSame([[101, 0]], $this->storedTargets('owner', 'both'));
	}

	public function testAListSwitchedToASingleRelationLosesThePosition(): void {
		$cellMapper = new RowCellRelationMapper($this->connectionAdapter);
		$parents = $this->columns['parents'];
		$parents->setCustomSettings(json_encode([Column::RELATION_TYPE => Column::RELATION_TYPE_TABLE, Column::RELATION_TARGET_ID => 1]));

		$cellMapper->setPositionForColumn($parents->getId(), null);

		$this->assertSame('102', (string)$this->getCellValue($this->findRow('one'), $parents->getId()));
		$this->assertSame([[102, null]], $this->storedTargets('parents', 'one'));
	}

	private function givenColumn(string $name, array $settings): void {
		$column = new Column();
		$column->setId($this->createTestColumn($this->tableId, ['title' => ucfirst($name), 'type' => Column::TYPE_RELATION, 'subtype' => ''])['id']);
		$column->setTableId($this->tableId);
		$column->setTitle(ucfirst($name));
		$column->setTechnicalName($name);
		$column->setType(Column::TYPE_RELATION);
		$column->setSubtype('');
		$column->setCustomSettings(json_encode([Column::RELATION_TYPE => Column::RELATION_TYPE_TABLE, Column::RELATION_TARGET_ID => 1] + $settings));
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
	 * @return list<array{int, ?int}> the target and position of each stored cell, in position order
	 */
	private function storedTargets(string $columnName, string $rowName): array {
		$qb = $this->connection->getQueryBuilder();
		$result = $qb->select('value', 'position')
			->from('tables_row_cells_relation')
			->where($qb->expr()->eq('column_id', $qb->createNamedParameter($this->columns[$columnName]->getId(), IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('row_id', $qb->createNamedParameter($this->rows[$rowName], IQueryBuilder::PARAM_INT)))
			->orderBy('position')
			->executeQuery();
		$targets = [];
		while ($cell = $result->fetch()) {
			$targets[] = [(int)$cell['value'], $cell['position'] === null ? null : (int)$cell['position']];
		}
		$result->closeCursor();
		return $targets;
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
