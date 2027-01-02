<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Service;

use OC\AppFramework\OCS\V2Response;
use OCA\Tables\Activity\ActivityManager;
use OCA\Tables\Db\Column;
use OCA\Tables\Db\ColumnMapper;
use OCA\Tables\Db\Row2;
use OCA\Tables\Db\Row2Mapper;
use OCA\Tables\Db\RowCellUsergroupMapper;
use OCA\Tables\Db\RowSleeveMapper;
use OCA\Tables\Db\SearchIndexMapper;
use OCA\Tables\Db\Table;
use OCA\Tables\Db\TableMapper;
use OCA\Tables\Db\View;
use OCA\Tables\Db\ViewMapper;
use OCA\Tables\Helper\CircleHelper;
use OCA\Tables\Helper\ColumnsHelper;
use OCA\Tables\Helper\UserHelper;
use OCA\Tables\Model\RowListQuery;
use OCA\Tables\Notification\NotificationHelper;
use OCA\Tables\Service\FormatValueValidator;
use OCA\Tables\Service\PermissionsService;
use OCA\Tables\Service\RowObjectInputConverter;
use OCA\Tables\Service\RowObjectSerializer;
use OCA\Tables\Service\RowObjectXmlShaper;
use OCA\Tables\Service\RowQueryResolver;
use OCA\Tables\Service\RowRelationExtender;
use OCA\Tables\Service\RowService;
use OCA\Tables\Service\RowVisibilityService;
use OCA\Tables\Tests\Unit\Database\DatabaseTestCase;
use OCA\Tables\Vendor\Symfony\Component\Uid\Uuid;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Http\DataResponse;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IConfig;
use Psr\Log\LoggerInterface;

/**
 * Extends the relations of tasks to the people they point at, through RowService,
 * RowRelationExtender and RowObjectSerializer on the real database. People have a
 * manager, a relation of their own, which an extended person keeps as a row id.
 */
class RowRelationExtenderDatabaseTest extends DatabaseTestCase {
	private const USER = 'user1';
	private const TOP_PEOPLE_VIEW_ID = 900101;
	private const MISSING_VIEW_ID = 900102;
	private const MY_PEOPLE_VIEW_ID = 900103;

	private RowService $rowService;
	private RowRelationExtender $extender;
	private RowObjectSerializer $serializer;
	/** @var array<int, Column> */
	private array $columnsById = [];
	/** @var array<string, Column> */
	private array $taskColumns = [];
	/** @var array<string, int> */
	private array $personIds = [];
	/** @var array<string, string> */
	private array $personUuids = [];
	private int $peopleTableId;
	private int $taskTableId;
	private int $otherTableRowId;
	private int $deletedPersonId;
	private Column $personName;
	private Column $personRank;
	private Column $personManager;
	/** @var list<int> */
	private array $tableIds = [];
	/** @var array<string, bool> readable nodes as type:id */
	private array $readable = [];

	protected function setUp(): void {
		parent::setUp();
		$this->createFixture();

		$logger = $this->createMock(LoggerInterface::class);
		$userHelper = $this->createMock(UserHelper::class);
		$columnsHelper = new ColumnsHelper($userHelper, $this->createMock(CircleHelper::class));
		$rowSleeveMapper = new RowSleeveMapper($this->connectionAdapter, $logger);
		$columnMapper = $this->createMock(ColumnMapper::class);
		$columnMapper->method('find')->willReturnCallback(
			fn (int $id): Column => $this->columnsById[$id] ?? throw new DoesNotExistException('No column ' . $id),
		);
		$columnMapper->method('findAll')->willReturnCallback(
			fn (array $ids): array => array_values(array_filter($this->columnsById, static fn (Column $column): bool => in_array($column->getId(), $ids, true))),
		);
		$columnMapper->method('findAllByTable')->willReturnCallback(
			fn (int $tableId): array => array_values(array_filter($this->columnsById, static fn (Column $column): bool => $column->getTableId() === $tableId)),
		);
		$topPeople = new View();
		$topPeople->setId(self::TOP_PEOPLE_VIEW_ID);
		$topPeople->setTableId($this->peopleTableId);
		$topPeople->setColumns(json_encode([$this->personManager->getId(), $this->personName->getId()]));
		$topPeople->setFilter(json_encode([[['columnId' => $this->personRank->getId(), 'operator' => 'is-lower-than-or-equal', 'value' => 2]]]));
		// people created by the user reading them, by a placeholder in the filter
		$myPeople = new View();
		$myPeople->setId(self::MY_PEOPLE_VIEW_ID);
		$myPeople->setTableId($this->peopleTableId);
		$myPeople->setColumns(json_encode([$this->personName->getId()]));
		$myPeople->setFilter(json_encode([[['columnId' => Column::TYPE_META_CREATED_BY, 'operator' => 'is-equal', 'value' => '@me']]]));
		$viewMapper = $this->createMock(ViewMapper::class);
		$viewMapper->method('find')->willReturnCallback(
			static fn (int $id): View => match ($id) {
				self::TOP_PEOPLE_VIEW_ID => $topPeople,
				self::MY_PEOPLE_VIEW_ID => $myPeople,
				default => throw new DoesNotExistException('No view ' . $id),
			},
		);
		$permissionsService = $this->createMock(PermissionsService::class);
		$permissionsService->method('canReadRowsByElementId')->willReturnCallback(
			fn (int $id, string $type): bool => $this->readable[$type . ':' . $id] ?? false,
		);
		$row2Mapper = new Row2Mapper(self::USER, $this->connectionAdapter, $logger, $userHelper, $rowSleeveMapper, $columnsHelper, $columnMapper, $viewMapper, $permissionsService, new SearchIndexMapper($this->connectionAdapter));
		$tableMapper = $this->createMock(TableMapper::class);
		$tableMapper->method('find')->willReturnCallback(function (int $id): Table {
			$table = new Table();
			$table->setId($id);
			if ($id === $this->peopleTableId) {
				$table->setColumnOrder(json_encode([$this->personRank->getId(), $this->personManager->getId(), $this->personName->getId()]));
			}
			return $table;
		});

		$config = $this->createMock(IConfig::class);
		$config->method('getSystemValueString')->willReturn('UTC');
		$this->serializer = new RowObjectSerializer($rowSleeveMapper, $this->createMock(RowCellUsergroupMapper::class), $logger, $this->createMock(\OCA\Tables\Service\ContactService::class), $this->createMock(\OCA\Tables\Service\CalendarItemService::class), $this->createMock(\OCP\IUserSession::class));
		$resolver = new RowQueryResolver();

		$this->rowService = new RowService(
			$logger,
			self::USER,
			$permissionsService,
			$columnMapper,
			$viewMapper,
			$tableMapper,
			$row2Mapper,
			$this->createMock(IEventDispatcher::class),
			$columnsHelper,
			$this->createMock(ActivityManager::class),
			$this->createMock(NotificationHelper::class),
			$this->createMock(RowVisibilityService::class),
			$resolver,
			$this->createMock(RowObjectInputConverter::class),
			$this->createMock(\OCA\Tables\Service\TagService::class),
			$this->createMock(\OCA\Tables\Service\SearchIndexService::class),
			$this->createMock(\OCA\Tables\Service\RowLockService::class),
			$this->createMock(FormatValueValidator::class),
			new \OCA\Tables\Service\ColumnDefaults($this->createMock(\OCP\IDateTimeZone::class)), new \OCA\Tables\RowAudit\RowWriteTransaction($this->createMock(\OCP\IDBConnection::class), $this->createMock(\OCA\Tables\Listener\RowAuditListener::class)),
		);
		$this->extender = new RowRelationExtender($this->rowService, $this->serializer);

		$this->readable = [
			'table:' . $this->taskTableId => true,
			'table:' . $this->peopleTableId => true,
			'view:' . self::TOP_PEOPLE_VIEW_ID => true,
			'view:' . self::MY_PEOPLE_VIEW_ID => true,
		];
	}

	protected function tearDown(): void {
		foreach (['text', 'number', 'relation'] as $cellType) {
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

	private function createFixture(): void {
		$this->peopleTableId = $this->createTable();
		$this->personName = $this->createColumn($this->peopleTableId, 'name', Column::TYPE_TEXT);
		$this->personRank = $this->createColumn($this->peopleTableId, 'rank', Column::TYPE_NUMBER);
		$this->personManager = $this->createColumn($this->peopleTableId, 'manager', Column::TYPE_RELATION, [Column::RELATION_TYPE => Column::RELATION_TYPE_TABLE, Column::RELATION_TARGET_ID => $this->peopleTableId, Column::RELATION_LABEL_COLUMN => $this->personName->getId()]);
		foreach (['alice' => 1, 'bob' => 2, 'carol' => 3] as $person => $rank) {
			$this->personUuids[$person] = Uuid::v7()->toRfc4122();
			$this->personIds[$person] = $this->createTestRow($this->peopleTableId, ['uuid' => $this->personUuids[$person], 'created_by' => $person === 'bob' ? 'user2' : self::USER])['id'];
			$this->insertCellData($this->personIds[$person], $this->personName->getId(), ucfirst($person));
			$this->insertCellData($this->personIds[$person], $this->personRank->getId(), $rank);
		}
		$this->insertCellData($this->personIds['bob'], $this->personManager->getId(), $this->personIds['alice']);
		$this->deletedPersonId = $this->createTestRow($this->peopleTableId)['id'];
		$qb = $this->connection->getQueryBuilder();
		$qb->delete('tables_row_sleeves')->where($qb->expr()->eq('id', $qb->createNamedParameter($this->deletedPersonId)))->executeStatement();

		$otherTableId = $this->createTable();
		$this->otherTableRowId = $this->createTestRow($otherTableId, ['uuid' => Uuid::v7()->toRfc4122()])['id'];

		$this->taskTableId = $this->createTable();
		$peopleTarget = [Column::RELATION_TYPE => Column::RELATION_TYPE_TABLE, Column::RELATION_TARGET_ID => $this->peopleTableId, Column::RELATION_LABEL_COLUMN => $this->personName->getId()];
		$this->taskColumns = [
			'title' => $this->createColumn($this->taskTableId, 'title', Column::TYPE_TEXT),
			'owner' => $this->createColumn($this->taskTableId, 'owner', Column::TYPE_RELATION, $peopleTarget),
			'reviewer' => $this->createColumn($this->taskTableId, null, Column::TYPE_RELATION, $peopleTarget),
			'top_owner' => $this->createColumn($this->taskTableId, 'top_owner', Column::TYPE_RELATION, [Column::RELATION_TYPE => Column::RELATION_TYPE_VIEW, Column::RELATION_TARGET_ID => self::TOP_PEOPLE_VIEW_ID, Column::RELATION_LABEL_COLUMN => $this->personName->getId()]),
			'gone_view' => $this->createColumn($this->taskTableId, 'gone_view', Column::TYPE_RELATION, [Column::RELATION_TYPE => Column::RELATION_TYPE_VIEW, Column::RELATION_TARGET_ID => self::MISSING_VIEW_ID, Column::RELATION_LABEL_COLUMN => $this->personName->getId()]),
			'helpers' => $this->createColumn($this->taskTableId, 'helpers', Column::TYPE_RELATION, $peopleTarget + [Column::RELATION_MULTIPLE_ITEMS => true]),
		];
		$tasks = [
			'for bob' => ['owner' => $this->personIds['bob'], 'reviewer' => $this->personIds['carol'], 'top_owner' => $this->personIds['bob'], 'gone_view' => $this->personIds['bob']],
			'for carol' => ['owner' => $this->personIds['carol'], 'top_owner' => $this->personIds['carol']],
			'for a deleted person' => ['owner' => $this->deletedPersonId],
			'for a row of another table' => ['owner' => $this->otherTableRowId],
			'for nobody' => [],
		];
		foreach ($tasks as $title => $relations) {
			$taskId = $this->createTestRow($this->taskTableId)['id'];
			$this->insertCellData($taskId, $this->taskColumns['title']->getId(), $title);
			foreach ($relations as $relation => $personId) {
				$this->insertCellData($taskId, $this->taskColumns[$relation]->getId(), $personId);
			}
			if ($title === 'for bob') {
				$this->insertTargets($taskId, $this->taskColumns['helpers']->getId(), [$this->personIds['carol'], $this->deletedPersonId, $this->personIds['bob']]);
			}
		}
	}

	/**
	 * @param list<int> $targetRowIds
	 */
	private function insertTargets(int $rowId, int $columnId, array $targetRowIds): void {
		foreach ($targetRowIds as $position => $targetRowId) {
			$qb = $this->connection->getQueryBuilder();
			$qb->insert('tables_row_cells_relation')
				->values([
					'row_id' => $qb->createNamedParameter($rowId, IQueryBuilder::PARAM_INT),
					'column_id' => $qb->createNamedParameter($columnId, IQueryBuilder::PARAM_INT),
					'value' => $qb->createNamedParameter($targetRowId, IQueryBuilder::PARAM_INT),
					'position' => $qb->createNamedParameter($position, IQueryBuilder::PARAM_INT),
					'last_edit_at' => $qb->createNamedParameter('2026-11-26 10:00:00'),
					'last_edit_by' => $qb->createNamedParameter(self::USER),
				])
				->executeStatement();
		}
	}

	private function createTable(): int {
		$tableId = $this->createTestTable()['id'];
		$this->tableIds[] = $tableId;
		return $tableId;
	}

	private function createColumn(int $tableId, ?string $technicalName, string $type, array $customSettings = []): Column {
		$columnId = $this->createTestColumn($tableId, ['title' => $technicalName ?? 'no name', 'type' => $type, 'custom_settings' => json_encode($customSettings)])['id'];
		$column = new Column();
		$column->setId($columnId);
		$column->setTableId($tableId);
		$column->setTitle($technicalName ?? 'no name');
		$column->setTechnicalName($technicalName);
		$column->setType($type);
		$column->setSubtype('');
		$column->setCustomSettings(json_encode($customSettings));
		$this->columnsById[$columnId] = $column;
		return $column;
	}

	/**
	 * @return array{rows: list<Row2>, objects: list<array>, cells: list<array>}
	 */
	private function listTasks(?string $extend): array {
		$query = RowListQuery::createFromRequest(null, null, null, null, null, null, null, $extend);
		$found = $this->rowService->findPage($query, $this->taskTableId, null, self::USER);
		$rows = array_values($found['rows']);
		$targets = $this->extender->findTargets($rows, $found['extendColumnIds'], self::USER);
		return [
			'rows' => $rows,
			'objects' => $this->extender->extendObjects($this->serializer->serializeAll($rows), $rows, $targets),
			'cells' => array_map(fn (Row2 $row): array => $this->extender->extendCells($row->jsonSerialize(), $targets), $rows),
		];
	}

	/**
	 * @param list<array> $objects
	 */
	private function objectTitled(array $objects, string $title): array {
		foreach ($objects as $object) {
			if ($object['title'] === $title) {
				return $object;
			}
		}
		$this->fail('No task ' . $title);
	}

	public function testAnExtendedRelationIsTheWholeTargetInTheObjectShape(): void {
		$bobsTask = $this->objectTitled($this->listTasks('owner')['objects'], 'for bob');

		$this->assertSame($this->personIds['bob'], $bobsTask['owner']['@self']['id']);
		$this->assertSame($this->personUuids['bob'], $bobsTask['owner']['@self']['uuid']);
		$this->assertSame($this->peopleTableId, $bobsTask['owner']['@self']['tableId']);
		$this->assertSame('Bob', $bobsTask['owner']['name']);
		$this->assertEquals(2, $bobsTask['owner']['rank']);
	}

	public function testTheRelationsOfATargetStayRowIds(): void {
		$bobsTask = $this->objectTitled($this->listTasks('owner')['objects'], 'for bob');

		$this->assertSame($this->personIds['alice'], $bobsTask['owner']['manager']);
	}

	public function testOnlyTheNamedRelationsAreExtended(): void {
		$bobsTask = $this->objectTitled($this->listTasks('owner')['objects'], 'for bob');

		$this->assertSame($this->personIds['carol'], $bobsTask['column_' . $this->taskColumns['reviewer']->getId()]);
		$this->assertSame($this->personIds['bob'], $bobsTask['top_owner']);
	}

	public function testAColumnWithoutTechnicalNameIsExtendedByItsColumnName(): void {
		$reviewerName = 'column_' . $this->taskColumns['reviewer']->getId();

		$bobsTask = $this->objectTitled($this->listTasks($reviewerName)['objects'], 'for bob');

		$this->assertSame('Carol', $bobsTask[$reviewerName]['name']);
	}

	public function testADanglingTargetOrARowOfAnotherTableIsNotExtended(): void {
		$objects = $this->listTasks('owner')['objects'];

		$this->assertNull($this->objectTitled($objects, 'for a deleted person')['owner']);
		$this->assertSame($this->otherTableRowId, $this->objectTitled($objects, 'for a row of another table')['owner']);
		$this->assertNull($this->objectTitled($objects, 'for nobody')['owner']);
	}

	public function testATargetTableTheUserCannotReadIsNotExtended(): void {
		$this->readable['table:' . $this->peopleTableId] = false;

		$bobsTask = $this->objectTitled($this->listTasks('owner')['objects'], 'for bob');

		$this->assertSame($this->personIds['bob'], $bobsTask['owner']);
	}

	public function testAViewTargetIsExtendedWithTheColumnsOfTheView(): void {
		$bobsTask = $this->objectTitled($this->listTasks('top_owner')['objects'], 'for bob');

		$this->assertSame('Bob', $bobsTask['top_owner']['name']);
		$this->assertSame($this->personIds['alice'], $bobsTask['top_owner']['manager']);
		$this->assertArrayNotHasKey('rank', $bobsTask['top_owner']);
	}

	public function testATableTargetHasTheColumnsInTheOrderOfTheTable(): void {
		$bobsTask = $this->objectTitled($this->listTasks('owner')['objects'], 'for bob');

		$this->assertSame(['@self', 'rank', 'manager', 'name'], array_keys($bobsTask['owner']));
	}

	public function testAViewTargetHasTheColumnsInTheOrderOfTheView(): void {
		$bobsTask = $this->objectTitled($this->listTasks('top_owner')['objects'], 'for bob');

		$this->assertSame(['@self', 'manager', 'name'], array_keys($bobsTask['top_owner']));
	}

	public function testTheFilterOfATargetViewIsResolvedForTheReadingUser(): void {
		$people = array_values($this->personIds);

		$forUser1 = $this->rowService->findReadableRows($people, null, self::MY_PEOPLE_VIEW_ID, self::USER);
		$forUser2 = $this->rowService->findReadableRows($people, null, self::MY_PEOPLE_VIEW_ID, 'user2');

		$this->assertEqualsCanonicalizing([$this->personIds['alice'], $this->personIds['carol']], array_keys($forUser1));
		$this->assertSame([$this->personIds['bob']], array_keys($forUser2));
	}

	public function testATargetOutsideTheViewIsNotExtended(): void {
		$carolsTask = $this->objectTitled($this->listTasks('top_owner')['objects'], 'for carol');

		$this->assertSame($this->personIds['carol'], $carolsTask['top_owner']);
	}

	public function testAViewTargetTheUserCannotReadIsNotExtended(): void {
		$this->readable['view:' . self::TOP_PEOPLE_VIEW_ID] = false;

		$bobsTask = $this->objectTitled($this->listTasks('top_owner')['objects'], 'for bob');

		$this->assertSame($this->personIds['bob'], $bobsTask['top_owner']);
	}

	public function testATargetViewThatNoLongerExistsIsNotExtended(): void {
		$bobsTask = $this->objectTitled($this->listTasks('gone_view')['objects'], 'for bob');

		$this->assertSame($this->personIds['bob'], $bobsTask['gone_view']);
	}

	public function testInTheCellsShapeTheValueBecomesTheTarget(): void {
		$listing = $this->listTasks('owner,top_owner');
		$ownerId = $this->taskColumns['owner']->getId();
		$topOwnerId = $this->taskColumns['top_owner']->getId();
		$cellsByTitle = [];
		foreach ($listing['cells'] as $cells) {
			$cellsByTitle[$cells['dataByAlias']['title']['value']] = $cells;
		}

		$bobsCells = array_column($cellsByTitle['for bob']['data'], 'value', 'columnId');
		$this->assertSame('Bob', $bobsCells[$ownerId]['name']);
		$this->assertSame($this->personIds['bob'], $bobsCells[$ownerId]['@self']['id']);
		$this->assertSame('Bob', $cellsByTitle['for bob']['dataByAlias']['owner']['value']['name']);
		$carolsCells = array_column($cellsByTitle['for carol']['data'], 'value', 'columnId');
		$this->assertEquals($this->personIds['carol'], $carolsCells[$topOwnerId]);
		$deletedCells = array_column($cellsByTitle['for a deleted person']['data'], 'value', 'columnId');
		$this->assertEquals($this->deletedPersonId, $deletedCells[$ownerId]);
	}

	public function testAnExtendedTargetIsRenderedAsANestedRowInXml(): void {
		$objects = $this->listTasks('owner')['objects'];
		$bobsTask = (new RowObjectXmlShaper())->shapeRow($this->objectTitled($objects, 'for bob'));

		$xml = simplexml_load_string((new V2Response(new DataResponse($bobsTask), 'xml'))->render());

		$this->assertSame('for bob', (string)$xml->data->title);
		$this->assertSame((string)$this->personIds['bob'], (string)$xml->data->owner->self['id']);
		$this->assertSame($this->personUuids['bob'], (string)$xml->data->owner->self['uuid']);
		$this->assertSame('Bob', (string)$xml->data->owner->name);
		$this->assertSame((string)$this->personIds['alice'], (string)$xml->data->owner->manager);
	}

	public function testTheSingleRowIsExtendedLikeTheListing(): void {
		$taskIds = array_map(static fn (Row2 $row): int => (int)$row->getId(), $this->listTasks(null)['rows']);
		$row = $this->rowService->findInNode($taskIds[0], $this->taskTableId, null, self::USER);

		$targets = $this->extender->findTargets([$row], [$this->taskColumns['owner']->getId()], self::USER);
		$object = $this->extender->extendObjects([$this->serializer->serialize($row)], [$row], $targets)[0];

		$this->assertSame('Bob', $object['owner']['name']);
	}

	public function testReadableRowsAreFoundAmongMoreIdsThanOneQueryTakes(): void {
		$rowIds = [...range(-2000, -1), $this->personIds['carol'], $this->otherTableRowId, $this->deletedPersonId, $this->personIds['alice']];

		$rows = $this->rowService->findReadableRows($rowIds, $this->peopleTableId, null, self::USER);

		$this->assertEqualsCanonicalizing([$this->personIds['alice'], $this->personIds['carol']], array_keys($rows));
	}

	public function testSeveralTargetsAreTheirRowIdsInOrderWithoutExtend(): void {
		$tasks = $this->listTasks(null)['objects'];

		$this->assertSame([$this->personIds['carol'], $this->personIds['bob']], $this->objectTitled($tasks, 'for bob')['helpers']);
		$this->assertSame([], $this->objectTitled($tasks, 'for carol')['helpers']);
	}

	public function testSeveralExtendedTargetsAreTheWholeTargetsInOrderInTheObjectShape(): void {
		$tasks = $this->listTasks('helpers')['objects'];

		$helpers = $this->objectTitled($tasks, 'for bob')['helpers'];
		$this->assertSame([$this->personIds['carol'], $this->personIds['bob']], array_map(static fn (array $target): int => $target['@self']['id'], $helpers));
		$this->assertSame('Carol', $helpers[0]['name']);
		// the relation of a target stays a row id
		$this->assertSame($this->personIds['alice'], $helpers[1]['manager']);
		$this->assertSame([], $this->objectTitled($tasks, 'for carol')['helpers']);
	}

	public function testSeveralExtendedTargetsReplaceTheReadableRowIdsInTheCellsShape(): void {
		$listed = $this->listTasks('helpers');
		$index = array_search('for bob', array_column($listed['objects'], 'title'), true);

		$helpers = null;
		foreach ($listed['cells'][$index]['data'] as $cell) {
			if ($cell['columnId'] === $this->taskColumns['helpers']->getId()) {
				$helpers = $cell['value'];
			}
		}
		$this->assertSame('Carol', $helpers[0]['name']);
		$this->assertSame($this->deletedPersonId, $helpers[1]);
		$this->assertSame('Bob', $helpers[2]['name']);
	}

	public function testReadableRowsOfAViewAreFoundAmongMoreIdsThanOneQueryTakes(): void {
		$rowIds = [...range(-2000, -1), $this->personIds['carol'], $this->otherTableRowId, $this->personIds['bob'], $this->personIds['alice']];

		$rows = $this->rowService->findReadableRows($rowIds, null, self::TOP_PEOPLE_VIEW_ID, self::USER);

		$this->assertEqualsCanonicalizing([$this->personIds['alice'], $this->personIds['bob']], array_keys($rows));
	}
}
