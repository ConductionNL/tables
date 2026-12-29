<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Service;

use OCA\Tables\Db\Column;
use OCA\Tables\Db\Context;
use OCA\Tables\Db\ContextMapper;
use OCA\Tables\Db\ContextNodeRelationMapper;
use OCA\Tables\Db\MenuItemMapper;
use OCA\Tables\Db\PageContentMapper;
use OCA\Tables\Db\PageMapper;
use OCA\Tables\Db\Table;
use OCA\Tables\Db\TableMapper;
use OCA\Tables\Db\View;
use OCA\Tables\Db\ViewMapper;
use OCA\Tables\Model\TableScheme;
use OCA\Tables\Service\ColumnService;
use OCA\Tables\Service\ContextService;
use OCA\Tables\Service\GridWidgetTypes;
use OCA\Tables\Service\PermissionsService;
use OCA\Tables\Service\RelationTargetService;
use OCA\Tables\Service\ShareService;
use OCA\Tables\Service\Support\AuditLogServiceInterface;
use OCA\Tables\Service\TableService;
use OCA\Tables\Service\ViewService;
use OCA\Tables\Service\WidgetService;
use OCP\IDBConnection;
use OCP\INavigationManager;
use OCP\IURLGenerator;
use OCP\IUserManager;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Test\TestCase;

/**
 * Relations between the tables of an application scheme: exported by reference with the slugs of
 * the application, and on import pointed at the tables and views the same import creates.
 */
final class ContextServiceSchemeRelationTest extends TestCase {
	private const TASKS_UUID = '0192a6e4-0000-7000-8000-00000000a002';
	private const PEOPLE_UUID = '0192a6e4-0000-7000-8000-00000000a001';
	private const TOP_PEOPLE_UUID = '0192a6e4-0000-7000-8000-00000000b001';
	private const REFERENCE = ['type' => 'table', 'uuid' => self::PEOPLE_UUID, 'application' => 'crm', 'node' => 'people'];

	private ContextService $service;
	private ContextMapper&MockObject $contextMapper;
	private RelationTargetService&MockObject $relationTargetService;
	private TableService&MockObject $tableService;
	private ColumnService&MockObject $columnService;
	private ViewService&MockObject $viewService;
	/** @var list<string> */
	private array $events = [];

	protected function setUp(): void {
		parent::setUp();

		$this->contextMapper = $this->createMock(ContextMapper::class);
		$this->relationTargetService = $this->createMock(RelationTargetService::class);
		$this->tableService = $this->createMock(TableService::class);
		$this->columnService = $this->createMock(ColumnService::class);
		$this->viewService = $this->createMock(ViewService::class);
		$this->overwriteService(TableService::class, $this->tableService);
		$this->overwriteService(ColumnService::class, $this->columnService);
		$this->overwriteService(ViewService::class, $this->viewService);

		$this->service = new ContextService(
			$this->contextMapper,
			$this->createMock(ContextNodeRelationMapper::class),
			$this->createMock(PageMapper::class),
			$this->createMock(PageContentMapper::class),
			$this->createMock(LoggerInterface::class),
			$this->createMock(PermissionsService::class),
			$this->createMock(IUserManager::class),
			$this->createMock(AuditLogServiceInterface::class),
			$this->createMock(IDBConnection::class),
			$this->createMock(ShareService::class),
			false,
			$this->createMock(INavigationManager::class),
			$this->createMock(IURLGenerator::class),
			$this->createMock(TableMapper::class),
			$this->createMock(ViewMapper::class),
			$this->createMock(WidgetService::class),
			$this->createMock(GridWidgetTypes::class),
			$this->createMock(MenuItemMapper::class),
			$this->relationTargetService,
		);
	}

	protected function tearDown(): void {
		$this->restoreAllServices();
		parent::tearDown();
	}

	public function testTheSchemeExportsItsTablesWithTheSlugsOfItsOwnApplication(): void {
		$context = new Context();
		$context->setId(7);
		$context->setNodes([1 => ['id' => 1, 'node_id' => 5, 'node_type' => 0, 'permissions' => 1, 'slug' => 'tasks']]);
		$context->setPages([]);
		$this->contextMapper->method('findById')->willReturn($context);
		$table = new Table();
		$table->setUuid(self::TASKS_UUID);
		$this->tableService->method('find')->willReturn($table);
		$this->tableService->expects($this->once())->method('getScheme')->with(5, 'alice', 7)
			->willReturn(new TableScheme('Tasks', null, [], [], '', '2.4.0'));

		$this->service->getScheme(7, 'alice');
	}

	public function testRelationsBetweenTablesOfTheSchemeResolveToTheNewTables(): void {
		$this->importsTablesAndViews();
		$this->tableService->expects($this->once())->method('resolveRelations')
			->with(['attach' => [1001 => self::REFERENCE], 'modify' => [], 'importedNodes' => []], 'alice', [
				'table:' . self::TASKS_UUID => 101,
				'table:' . self::PEOPLE_UUID => 102,
				'view:' . self::TOP_PEOPLE_UUID => 201,
			])
			->willReturnCallback(function (): void {
				$this->events[] = 'attach';
			});

		$this->service->importScheme(7, 'CRM', 'icon', '', [], ['addTables' => [$this->tasksScheme(), $this->peopleScheme()], 'modifyTables' => []], 'alice');

		$this->assertSame(['table:tasks', 'column:contact', 'table:people', 'column:name', 'view:top', 'attach'], $this->events, 'targets are attached once every table and view exists');
	}

	public function testAnImportedRelationColumnIsCreatedWithoutTheIdsOfTheOtherInstance(): void {
		$this->importsTablesAndViews();
		$created = [];
		$this->columnService->method('importColumn')->willReturnCallback(static function (Table $table, array $column) use (&$created): int {
			$created[] = $column['customSettings'];
			return 1000 + count($created);
		});

		$this->service->importScheme(7, 'CRM', 'icon', '', [], ['addTables' => [$this->tasksScheme()], 'modifyTables' => []], 'alice');

		$this->assertSame([['width' => 200]], $created);
	}

	public function testThePreviewReportsRelationsThatWouldNotResolve(): void {
		$context = new Context();
		$context->setId(7);
		$context->setNodes([]);
		$context->setPages([]);
		$this->contextMapper->method('findById')->willReturn($context);
		$this->tableService->method('findAll')->willReturn([]);
		$broken = self::REFERENCE;
		$broken['uuid'] = '0192a6e4-0000-7000-8000-00000000afff';
		$tasks = $this->tasksScheme();
		$tasks['columns'][] = ['uuid' => 'c2', 'title' => 'Owner', 'type' => Column::TYPE_RELATION, 'customSettings' => ['relationTarget' => $broken]];
		$tasks['columns'][] = ['uuid' => 'c4', 'title' => 'Notes', 'type' => Column::TYPE_TEXT, 'customSettings' => ['relationTarget' => $broken]];
		$this->relationTargetService->method('canResolve')->willReturnCallback(
			static fn (array $reference, string $userId, array $imported): bool => isset($imported['table:' . $reference['uuid']]),
		);

		$changes = $this->service->compareSchemeChanges(7, ['tables' => [$tasks, $this->peopleScheme()]], 'alice');

		$this->assertSame([['tableUuid' => self::TASKS_UUID, 'columnUuid' => 'c2', 'columnTitle' => 'Owner']], $changes['unresolvedRelationColumns'], 'only a relation column has a target');
		$this->assertArrayNotHasKey('unresolvedRelations', $changes);
	}

	public function testRelationsOfChangedTablesResolveOnceEveryTableIsDone(): void {
		$this->importsTablesAndViews();
		$tableMapper = $this->createMock(TableMapper::class);
		$existing = new Table();
		$existing->setId(300);
		$tableMapper->method('findByUuid')->willReturn($existing);
		$this->tableService->expects($this->once())->method('updateTableStructure')
			->willReturnCallback(function (int $tableId, array $columns, array $views, array $columnOrder, array $sort, string $userId, array $importedNodes, ?array &$pending): Table {
				$this->events[] = 'update:' . $tableId;
				$pending['importedNodes']['view:0192a6e4-0000-7000-8000-00000000b002'] = 401;
				return new Table();
			});
		$this->tableService->expects($this->once())->method('resolveRelations')
			->with(['attach' => [1001 => self::REFERENCE], 'modify' => [], 'importedNodes' => ['view:0192a6e4-0000-7000-8000-00000000b002' => 401]], 'alice', ['table:' . self::TASKS_UUID => 101])
			->willReturnCallback(function (): void {
				$this->events[] = 'resolve';
			});
		$service = $this->serviceWith($tableMapper);
		$changed = ['uuid' => '0192a6e4-0000-7000-8000-00000000a003', 'columns' => [], 'views' => [], 'columnOrder' => [], 'sort' => []];

		$service->importScheme(7, 'CRM', 'icon', '', [], ['addTables' => [$this->tasksScheme()], 'modifyTables' => [$changed]], 'alice');

		$this->assertSame(['table:tasks', 'column:contact', 'update:300', 'resolve'], $this->events);
	}

	public function testThePreviewCountsTheViewsAddedToChangedTables(): void {
		$context = new Context();
		$context->setId(7);
		$context->setNodes([]);
		$context->setPages([]);
		$this->contextMapper->method('findById')->willReturn($context);
		$people = new Table();
		$people->setUuid(self::PEOPLE_UUID);
		$people->setId(102);
		$people->setTitle('People');
		$this->tableService->method('findAll')->willReturn([$people]);
		$this->tableService->method('compareTableSchemeChanges')->willReturn([
			'hasChanges' => true,
			'columns' => ['addColumns' => [], 'modifyColumns' => [], 'removeColumns' => []],
			'views' => ['addViews' => [['uuid' => self::TOP_PEOPLE_UUID]], 'modifyViews' => [], 'removeViews' => []],
		]);
		$toView = ['type' => 'view', 'uuid' => self::TOP_PEOPLE_UUID];
		$tasks = $this->tasksScheme();
		$tasks['columns'][0]['customSettings']['relationTarget'] = $toView;
		$this->relationTargetService->method('canResolve')->willReturnCallback(
			static fn (array $reference, string $userId, array $imported): bool => isset($imported['view:' . $reference['uuid']]),
		);

		$changes = $this->service->compareSchemeChanges(7, ['tables' => [$tasks, $this->peopleScheme()]], 'alice');

		$this->assertSame([], $changes['unresolvedRelationColumns']);
	}

	private function serviceWith(TableMapper $tableMapper): ContextService {
		return new ContextService(
			$this->contextMapper,
			$this->createMock(ContextNodeRelationMapper::class),
			$this->createMock(PageMapper::class),
			$this->createMock(PageContentMapper::class),
			$this->createMock(LoggerInterface::class),
			$this->createMock(PermissionsService::class),
			$this->createMock(IUserManager::class),
			$this->createMock(AuditLogServiceInterface::class),
			$this->createMock(IDBConnection::class),
			$this->createMock(ShareService::class),
			false,
			$this->createMock(INavigationManager::class),
			$this->createMock(IURLGenerator::class),
			$tableMapper,
			$this->createMock(ViewMapper::class),
			$this->createMock(WidgetService::class),
			$this->createMock(GridWidgetTypes::class),
			$this->createMock(MenuItemMapper::class),
			$this->relationTargetService,
		);
	}

	private function importsTablesAndViews(): void {
		$context = new Context();
		$context->setId(7);
		$context->setNodes([]);
		$context->setPages([]);
		$this->contextMapper->method('findById')->willReturn($context);
		$this->contextMapper->method('update')->willReturnArgument(0);
		$this->tableService->method('importTable')->willReturnCallback(function (array $scheme): Table {
			$this->events[] = 'table:' . strtolower($scheme['title']);
			$table = new Table();
			$table->setId($scheme['uuid'] === self::TASKS_UUID ? 101 : 102);
			return $table;
		});
		$this->columnService->method('importColumn')->willReturnCallback(function (Table $table, array $column): int {
			$this->events[] = 'column:' . $column['technicalName'];
			return $table->getId() === 101 ? 1001 : 1002;
		});
		$this->columnService->method('findAllByTable')->willReturn([]);
		$this->viewService->method('importView')->willReturnCallback(function (): View {
			$this->events[] = 'view:top';
			$view = new View();
			$view->setId(201);
			return $view;
		});
	}

	/**
	 * @return array<string, mixed>
	 */
	private function tasksScheme(): array {
		return [
			'uuid' => self::TASKS_UUID,
			'title' => 'Tasks',
			'columns' => [[
				'uuid' => 'c1',
				'title' => 'Contact',
				'technicalName' => 'contact',
				'type' => Column::TYPE_RELATION,
				'customSettings' => ['relationType' => 'table', 'targetId' => 3, 'labelColumn' => 12, 'width' => 200, 'relationTarget' => self::REFERENCE],
			]],
			'views' => [],
			'columnOrder' => [],
			'sort' => [],
		];
	}

	/**
	 * @return array<string, mixed>
	 */
	private function peopleScheme(): array {
		return [
			'uuid' => self::PEOPLE_UUID,
			'title' => 'People',
			'columns' => [['uuid' => 'c3', 'title' => 'Name', 'technicalName' => 'name', 'type' => Column::TYPE_TEXT, 'customSettings' => []]],
			'views' => [['uuid' => self::TOP_PEOPLE_UUID, 'title' => 'Top', 'columnSettings' => [], 'sort' => [], 'filter' => []]],
			'columnOrder' => [],
			'sort' => [],
		];
	}
}
