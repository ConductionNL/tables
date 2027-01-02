<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Db;

use OCA\Tables\Db\Column;
use OCA\Tables\Db\ColumnMapper;
use OCA\Tables\Db\Row2Mapper;
use OCA\Tables\Db\RowSleeveMapper;
use OCA\Tables\Db\SearchIndexMapper;
use OCA\Tables\Db\View;
use OCA\Tables\Db\ViewMapper;
use OCA\Tables\Helper\CircleHelper;
use OCA\Tables\Helper\ColumnsHelper;
use OCA\Tables\Helper\UserHelper;
use OCA\Tables\Model\RowListQuery;
use OCA\Tables\Service\PermissionsService;
use OCA\Tables\Service\RowQueryResolver;
use OCA\Tables\Tests\Unit\Database\DatabaseTestCase;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use Psr\Log\LoggerInterface;

/**
 * Filters and sorts the tasks of a table whose relations point at people in another table,
 * through RowQueryResolver and Row2Mapper on the real database.
 */
class Row2MapperRelationTest extends DatabaseTestCase {
	private const TARGET_VIEW_ID = 900001;
	private const PERSON_OF_THE_USER_VIEW_ID = 900002;
	private const RANKS_ONLY_VIEW_ID = 900003;

	private Row2Mapper $mapper;
	private RowQueryResolver $resolver;
	/** @var array<int, Column> */
	private array $columnsById = [];
	/** @var array<string, Column> */
	private array $taskColumns = [];
	/** @var array<string, int> row id per person */
	private array $personIds = [];
	private int $otherTableRowId;
	private int $peopleTableId;
	private int $taskTableId;
	/** @var list<int> */
	private array $tableIds = [];
	/** @var array<int, View> */
	private array $views = [];
	/** @var list<string> the users who may not read the people table */
	private array $peopleHiddenFrom = [];

	protected function setUp(): void {
		parent::setUp();
		$logger = $this->createMock(LoggerInterface::class);
		$userHelper = $this->createMock(UserHelper::class);
		$rowSleeveMapper = new RowSleeveMapper($this->connectionAdapter, $logger);
		$columnMapper = $this->createMock(ColumnMapper::class);
		$columnMapper->method('find')->willReturnCallback(
			fn (int $id): Column => $this->columnsById[$id] ?? throw new DoesNotExistException('No column ' . $id),
		);
		$viewMapper = $this->createMock(ViewMapper::class);
		$viewMapper->method('find')->willReturnCallback(
			fn (int $id): View => $this->views[$id] ?? throw new DoesNotExistException('No view ' . $id),
		);
		$permissionsService = $this->createMock(PermissionsService::class);
		$permissionsService->method('canReadRelationTarget')->willReturnCallback(
			fn (string $relationType, int $targetId, ?string $userId): bool => !in_array($userId, $this->peopleHiddenFrom, true),
		);
		$this->mapper = new Row2Mapper(
			'user1',
			$this->connectionAdapter,
			$logger,
			$userHelper,
			$rowSleeveMapper,
			new ColumnsHelper($userHelper, $this->createMock(CircleHelper::class)),
			$columnMapper,
			$viewMapper,
			$permissionsService,
			new SearchIndexMapper($this->connectionAdapter),
		);

		$this->createFixture();

		$this->resolver = new RowQueryResolver($rowSleeveMapper, $viewMapper, $logger);
	}

	protected function tearDown(): void {
		foreach (['text', 'number', 'selection', 'relation'] as $cellType) {
			$qb = $this->connection->getQueryBuilder();
			$qb->delete('tables_row_cells_' . $cellType)
				->where($qb->expr()->in('column_id', $qb->createNamedParameter(array_keys($this->columnsById), IQueryBuilder::PARAM_INT_ARRAY)))
				->executeStatement();
		}
		foreach (['tables_row_sleeves' => 'table_id', 'tables_columns' => 'table_id', 'tables_tables' => 'id'] as $table => $tableIdColumn) {
			$qb = $this->connection->getQueryBuilder();
			$qb->delete($table)
				->where($qb->expr()->in($tableIdColumn, $qb->createNamedParameter($this->tableIds, IQueryBuilder::PARAM_INT_ARRAY)))
				->executeStatement();
		}
		parent::tearDown();
	}

	/**
	 * People, of whom one has no name, the tasks pointing at them, and a row in a third table.
	 */
	private function createFixture(): void {
		$peopleTableId = $this->peopleTableId = $this->createTable();
		$personName = $this->createColumn($peopleTableId, 'name', Column::TYPE_TEXT);
		$personRank = $this->createColumn($peopleTableId, 'rank', Column::TYPE_NUMBER);
		$personLevel = $this->createColumn($peopleTableId, 'level', Column::TYPE_SELECTION);
		$people = ['alice' => ['Alice', 3, 2], 'bob' => ['Bob', 1, 3], 'carol' => ['Carol', 2, 1], 'nameless' => [null, null, null]];
		foreach ($people as $person => [$name, $rank, $levelOptionId]) {
			$this->personIds[$person] = $this->createTestRow($peopleTableId)['id'];
			if ($name !== null) {
				$this->insertCellData($this->personIds[$person], $personName->getId(), $name);
				$this->insertCellData($this->personIds[$person], $personRank->getId(), $rank);
				// the option id as a selection cell stores it, without looking up options
				$this->insertCellIntoTypeTable($this->personIds[$person], $personLevel->getId(), (string)$levelOptionId, Column::TYPE_SELECTION, 'check');
			}
		}
		$deletedPersonId = $this->createTestRow($peopleTableId)['id'];
		$qb = $this->connection->getQueryBuilder();
		$qb->delete('tables_row_sleeves')->where($qb->expr()->eq('id', $qb->createNamedParameter($deletedPersonId)))->executeStatement();

		$otherTableId = $this->createTable();
		$this->otherTableRowId = $this->createTestRow($otherTableId)['id'];

		$this->taskTableId = $this->createTable();
		$this->taskColumns = [
			'title' => $this->createColumn($this->taskTableId, 'title', Column::TYPE_TEXT),
			'owner' => $this->createColumn($this->taskTableId, 'owner', Column::TYPE_RELATION, [Column::RELATION_TYPE => Column::RELATION_TYPE_TABLE, Column::RELATION_TARGET_ID => $peopleTableId, Column::RELATION_LABEL_COLUMN => $personName->getId()]),
			'ownerByRank' => $this->createColumn($this->taskTableId, 'ownerByRank', Column::TYPE_RELATION, [Column::RELATION_TYPE => Column::RELATION_TYPE_TABLE, Column::RELATION_TARGET_ID => $peopleTableId, Column::RELATION_LABEL_COLUMN => $personRank->getId()]),
			'ownerByLevel' => $this->createColumn($this->taskTableId, 'ownerByLevel', Column::TYPE_RELATION, [Column::RELATION_TYPE => Column::RELATION_TYPE_TABLE, Column::RELATION_TARGET_ID => $peopleTableId, Column::RELATION_LABEL_COLUMN => $personLevel->getId()]),
			'viewOwner' => $this->createColumn($this->taskTableId, 'viewOwner', Column::TYPE_RELATION, [Column::RELATION_TYPE => Column::RELATION_TYPE_VIEW, Column::RELATION_TARGET_ID => self::TARGET_VIEW_ID, Column::RELATION_LABEL_COLUMN => $personName->getId()]),
			'userOwner' => $this->createColumn($this->taskTableId, 'userOwner', Column::TYPE_RELATION, [Column::RELATION_TYPE => Column::RELATION_TYPE_VIEW, Column::RELATION_TARGET_ID => self::PERSON_OF_THE_USER_VIEW_ID, Column::RELATION_LABEL_COLUMN => $personName->getId()]),
			'rankOwner' => $this->createColumn($this->taskTableId, 'rankOwner', Column::TYPE_RELATION, [Column::RELATION_TYPE => Column::RELATION_TYPE_VIEW, Column::RELATION_TARGET_ID => self::RANKS_ONLY_VIEW_ID, Column::RELATION_LABEL_COLUMN => $personName->getId()]),
			'ownerSetByAdmin' => $this->createColumn($this->taskTableId, 'ownerSetByAdmin', Column::TYPE_RELATION, [Column::RELATION_TYPE => Column::RELATION_TYPE_TABLE, Column::RELATION_TARGET_ID => $peopleTableId, Column::RELATION_LABEL_COLUMN => $personName->getId(), Column::RELATION_TARGET_SET_BY => 'admin']),
			'unlabelled' => $this->createColumn($this->taskTableId, 'unlabelled', Column::TYPE_RELATION, [Column::RELATION_TYPE => Column::RELATION_TYPE_TABLE, Column::RELATION_TARGET_ID => $peopleTableId, Column::RELATION_LABEL_COLUMN => 999999]),
		];
		$tasks = [
			'for bob' => $this->personIds['bob'],
			'for alice' => $this->personIds['alice'],
			'for nobody' => null,
			'for a deleted person' => $deletedPersonId,
			'for carol' => $this->personIds['carol'],
			'for the nameless' => $this->personIds['nameless'],
		];
		foreach ($tasks as $title => $personId) {
			$taskId = $this->createTestRow($this->taskTableId)['id'];
			$this->insertCellData($taskId, $this->taskColumns['title']->getId(), $title);
			if ($personId !== null) {
				foreach (['owner', 'ownerByRank', 'ownerByLevel', 'viewOwner', 'userOwner', 'rankOwner', 'ownerSetByAdmin', 'unlabelled'] as $relation) {
					$this->insertCellData($taskId, $this->taskColumns[$relation]->getId(), $personId);
				}
			}
		}

		$this->views = [
			// Alice, ranked 3, is outside
			self::TARGET_VIEW_ID => $this->createView($peopleTableId, [$personName, $personRank], [[['columnId' => $personRank->getId(), 'operator' => 'is-lower-than-or-equal', 'value' => 2]]]),
			self::PERSON_OF_THE_USER_VIEW_ID => $this->createView($peopleTableId, [$personName], [[['columnId' => $personName->getId(), 'operator' => 'is-equal', 'value' => '@me']]]),
			self::RANKS_ONLY_VIEW_ID => $this->createView($peopleTableId, [$personRank], []),
		];
	}

	/**
	 * @param list<Column> $columns
	 */
	private function createView(int $tableId, array $columns, array $filter): View {
		$view = new View();
		$view->setTableId($tableId);
		$view->setColumns(json_encode(array_map(static fn (Column $column): int => $column->getId(), $columns)));
		$view->setFilter(json_encode($filter));
		return $view;
	}

	private function createTable(): int {
		$tableId = $this->createTestTable()['id'];
		$this->tableIds[] = $tableId;
		return $tableId;
	}

	private function createColumn(int $tableId, string $technicalName, string $type, array $customSettings = []): Column {
		$columnId = $this->createTestColumn($tableId, ['title' => $technicalName, 'type' => $type, 'custom_settings' => json_encode($customSettings)])['id'];
		$column = new Column();
		$column->setId($columnId);
		$column->setTableId($tableId);
		$column->setTitle($technicalName);
		$column->setTechnicalName($technicalName);
		$column->setType($type);
		$column->setSubtype('');
		$column->setCustomSettings(json_encode($customSettings));
		$this->columnsById[$columnId] = $column;
		return $column;
	}

	/**
	 * @return list<string> the titles of the tasks the listing returns, in order
	 */
	private function listTasks(?string $sort, mixed $filter = null, string $userId = 'user1'): array {
		$query = RowListQuery::createFromRequest(null, null, null, $sort, null, null, $filter);
		$criteria = $this->resolver->resolve($query, array_values($this->taskColumns), [], []);
		if ($criteria['matchesNothing']) {
			return [];
		}
		return $this->titlesOf($this->mapper->findAll($criteria['columnIds'], $this->taskTableId, null, null, $criteria['filter'] ?: null, $criteria['sort'] ?: null, $userId));
	}

	/**
	 * @return list<string>
	 */
	private function titlesOf(array $rows): array {
		$titleColumnId = $this->taskColumns['title']->getId();
		$titles = [];
		foreach ($rows as $row) {
			foreach ($row->getData() as $cell) {
				if ($cell['columnId'] === $titleColumnId) {
					$titles[] = $cell['value'];
				}
			}
		}
		return $titles;
	}

	/**
	 * Empty cells sort where the database puts NULL: first ascending on MySQL, MariaDB and
	 * SQLite, last ascending on PostgreSQL and Oracle, which the other column types share.
	 *
	 * @param list<string> $withValue
	 * @param list<string> $empty in the order of their row ids
	 * @return list<string>
	 */
	private function withEmptyRows(array $withValue, array $empty, string $mode): array {
		$isNullLargest = in_array($this->connectionAdapter->getDatabaseProvider(), [IDBConnection::PLATFORM_POSTGRES, IDBConnection::PLATFORM_ORACLE], true);
		$emptyFirst = $isNullLargest ? $mode === 'DESC' : $mode === 'ASC';
		return $emptyFirst ? [...$empty, ...$withValue] : [...$withValue, ...$empty];
	}

	public function testFilterByTheRowIdOfTheTarget(): void {
		$this->assertSame(['for carol'], $this->listTasks(null, ['owner' => (string)$this->personIds['carol']]));
	}

	public function testFilterNotEqualToTheRowIdOfTheTarget(): void {
		$this->assertSame(
			['for alice', 'for a deleted person', 'for carol', 'for the nameless'],
			$this->listTasks(null, ['owner' => ['is-not-equal' => (string)$this->personIds['bob']]]),
		);
	}

	public function testARowIdOfARowInAnotherTableMatchesNothing(): void {
		$this->assertSame([], $this->listTasks(null, ['owner' => (string)$this->otherTableRowId]));
	}

	public function testNotEqualToARowIdOfARowInAnotherTableMatchesEveryTaskWithATarget(): void {
		$this->assertSame(
			['for bob', 'for alice', 'for a deleted person', 'for carol', 'for the nameless'],
			$this->listTasks(null, ['owner' => ['is-not-equal' => (string)$this->otherTableRowId]]),
		);
	}

	public function testFilterARelationToAViewByTheRowIdOfTheTarget(): void {
		$this->assertSame(['for alice'], $this->listTasks(null, ['viewOwner' => (string)$this->personIds['alice']]));
		$this->assertSame([], $this->listTasks(null, ['viewOwner' => (string)$this->otherTableRowId]));
	}

	public function testSortAscendingByTheLabelOfTheTarget(): void {
		$this->assertSame(
			$this->withEmptyRows(['for alice', 'for bob', 'for carol'], ['for nobody', 'for a deleted person', 'for the nameless'], 'ASC'),
			$this->listTasks('owner'),
		);
	}

	public function testSortDescendingByTheLabelOfTheTarget(): void {
		$this->assertSame(
			$this->withEmptyRows(['for carol', 'for bob', 'for alice'], ['for nobody', 'for a deleted person', 'for the nameless'], 'DESC'),
			$this->listTasks('-owner'),
		);
	}

	public function testSortByANumberLabelSortsNumerically(): void {
		$this->assertSame(
			$this->withEmptyRows(['for bob', 'for carol', 'for alice'], ['for nobody', 'for a deleted person', 'for the nameless'], 'ASC'),
			$this->listTasks('ownerByRank'),
		);
	}

	public function testSortByASelectionLabelSortsByTheOptionId(): void {
		$this->assertSame(
			$this->withEmptyRows(['for carol', 'for alice', 'for bob'], ['for nobody', 'for a deleted person', 'for the nameless'], 'ASC'),
			$this->listTasks('ownerByLevel'),
		);
	}

	public function testSortByARelationToAViewUsesTheLabelsOfTheRowsInsideIt(): void {
		$this->assertSame(
			$this->withEmptyRows(['for bob', 'for carol'], ['for alice', 'for nobody', 'for a deleted person', 'for the nameless'], 'ASC'),
			$this->listTasks('viewOwner'),
		);
	}

	public function testSortDescendingByARelationToAViewHidesTheRowsOutsideIt(): void {
		$this->assertSame(
			$this->withEmptyRows(['for carol', 'for bob'], ['for alice', 'for nobody', 'for a deleted person', 'for the nameless'], 'DESC'),
			$this->listTasks('-viewOwner'),
		);
	}

	public function testTheFilterOfATargetViewIsResolvedForTheUser(): void {
		$empty = ['for bob', 'for alice', 'for nobody', 'for a deleted person', 'for the nameless'];
		$this->assertSame(
			$this->withEmptyRows(['for carol'], $empty, 'ASC'),
			$this->listTasks('userOwner', null, 'Carol'),
		);
		$this->assertSame(
			$this->withEmptyRows(['for bob'], ['for alice', 'for nobody', 'for a deleted person', 'for carol', 'for the nameless'], 'DESC'),
			$this->listTasks('-userOwner', null, 'Bob'),
		);
	}

	public function testATargetViewThatDoesNotShowTheLabelColumnSortsEveryRowAsEmpty(): void {
		$this->assertSame(
			['for bob', 'for alice', 'for nobody', 'for a deleted person', 'for carol', 'for the nameless'],
			$this->listTasks('rankOwner'),
		);
	}

	public function testATargetViewWithAMalformedFilterSortsEveryRowAsEmpty(): void {
		$view = $this->views[self::TARGET_VIEW_ID];
		$rankColumnId = $view->getFilterArray()[0][0]['columnId'];
		// a list is only a valid value for contains-item; a malformed filter must hold no row
		$view->setFilter(json_encode([[['columnId' => $rankColumnId, 'operator' => 'is-not-equal', 'value' => [9]]]]));

		$this->assertSame(
			['for bob', 'for alice', 'for nobody', 'for a deleted person', 'for carol', 'for the nameless'],
			$this->listTasks('viewOwner'),
		);
	}

	public function testTheIdsInAViewAreTheRowsOfItsTableThatMatchItsFilter(): void {
		$found = $this->mapper->findIdsInView([...array_values($this->personIds), $this->otherTableRowId], $this->views[self::TARGET_VIEW_ID], 'user1');

		$this->assertContains($this->personIds['bob'], $found);
		$this->assertContains($this->personIds['carol'], $found);
		$this->assertNotContains($this->personIds['alice'], $found);
		$this->assertNotContains($this->otherTableRowId, $found);
	}

	public function testAViewWithAMalformedFilterHoldsNoIds(): void {
		$view = $this->views[self::TARGET_VIEW_ID];
		$rankColumnId = $view->getFilterArray()[0][0]['columnId'];
		$view->setFilter(json_encode([[['columnId' => $rankColumnId, 'operator' => 'is-not-equal', 'value' => [9]]]]));

		$this->assertSame([], $this->mapper->findIdsInView(array_values($this->personIds), $view, 'user1'));
	}

	public function testWithoutALabelColumnARelationSortsByTheTargetRowId(): void {
		$this->assertSame(
			$this->withEmptyRows(['for alice', 'for bob', 'for carol', 'for the nameless', 'for a deleted person'], ['for nobody'], 'ASC'),
			$this->listTasks('unlabelled'),
		);
	}

	public function testWithoutPermissionToReadTheTargetARelationSortsByTheTargetRowId(): void {
		$this->peopleHiddenFrom = ['user1'];

		$this->assertSame(
			$this->withEmptyRows(['for alice', 'for bob', 'for carol', 'for the nameless', 'for a deleted person'], ['for nobody'], 'ASC'),
			$this->listTasks('owner'),
		);
		$this->assertSame(
			$this->withEmptyRows(['for alice', 'for bob', 'for carol', 'for the nameless', 'for a deleted person'], ['for nobody'], 'ASC'),
			$this->listTasks('viewOwner'),
		);
	}

	public function testTheLabelsAreReadAsTheUserWhoSetTheTarget(): void {
		$this->peopleHiddenFrom = ['user1'];

		$this->assertSame(
			$this->withEmptyRows(['for alice', 'for bob', 'for carol'], ['for nobody', 'for a deleted person', 'for the nameless'], 'ASC'),
			$this->listTasks('ownerSetByAdmin'),
		);

		$this->peopleHiddenFrom = ['admin'];

		$this->assertSame(
			$this->withEmptyRows(['for alice', 'for bob', 'for carol', 'for the nameless', 'for a deleted person'], ['for nobody'], 'ASC'),
			$this->listTasks('ownerSetByAdmin'),
		);
	}

	public function testTheSortRuleOfAViewSortsByTheLabelOfTheTarget(): void {
		$view = new View();
		$view->setSort(json_encode([['columnId' => $this->taskColumns['owner']->getId(), 'mode' => 'DESC']]));

		$rows = $this->mapper->findAll(array_keys($this->columnsById), $this->taskTableId, null, null, null, $view->getSortArray(), 'user1');

		$this->assertSame(
			$this->withEmptyRows(['for carol', 'for bob', 'for alice'], ['for nobody', 'for a deleted person', 'for the nameless'], 'DESC'),
			$this->titlesOf($rows),
		);
	}

	public function testFilterAndSortOnRelationsTogether(): void {
		$this->assertSame(
			$this->withEmptyRows(['for bob', 'for carol', 'for alice'], ['for a deleted person', 'for the nameless'], 'ASC'),
			$this->listTasks('ownerByRank', ['owner' => ['is-not-empty' => '']]),
		);
	}
}
