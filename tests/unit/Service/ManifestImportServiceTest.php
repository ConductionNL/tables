<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Service;

use OCA\Tables\AppInfo\Application as AppInfo;
use OCA\Tables\Db\Table;
use OCA\Tables\Db\View;
use OCA\Tables\Dto\Column as ColumnDto;
use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Errors\PermissionError;
use OCA\Tables\Model\FormConfig;
use OCA\Tables\Model\ViewUpdateInput;
use OCA\Tables\Service\ApplicationService;
use OCA\Tables\Service\ColumnService;
use OCA\Tables\Service\GridWidgetTypes;
use OCA\Tables\Service\ManifestImportService;
use OCA\Tables\Service\ManifestService;
use OCA\Tables\Service\ManifestValidator;
use OCA\Tables\Service\MenuService;
use OCA\Tables\Service\PageService;
use OCA\Tables\Service\TableService;
use OCA\Tables\Service\ViewService;
use OCP\IDBConnection;
use OCP\IL10N;
use OCP\Security\ISecureRandom;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class ManifestImportServiceTest extends TestCase {
	private \OCA\Tables\Service\RowService&MockObject $rowService;
	private \OCA\Tables\Db\RowSleeveMapper&MockObject $rowSleeveMapper;
	private \OCA\Tables\Service\PermissionsService&MockObject $permissionsService;
	private \OCA\Tables\RowAudit\RowAuditScope $rowAuditScope;
	private \OCA\Tables\Service\ApplicationSettingsService&MockObject $settingsService;
	private \OCA\Tables\Service\PageSidebarService&MockObject $sidebarService;
	private \OCA\Tables\Service\PageListService&MockObject $pageListService;
	private \OCP\IConfig&MockObject $config;
	/** @var array<string, string> user values of alice */
	private array $userValues = [];
	private const FIXTURE = __DIR__ . '/../res/manifest/example-application.json';

	private ManifestService&MockObject $manifestService;
	private ManifestImportService $service;
	private TableService&MockObject $tableService;
	private ColumnService&MockObject $columnService;
	private ApplicationService&MockObject $contextService;
	private IDBConnection&MockObject $db;
	private ViewService&MockObject $viewService;
	private PageService&MockObject $pageService;
	private MenuService&MockObject $menuService;
	private const IDS = ['tables' => ['projects' => 100, 'clients_contacts' => 101], 'columns' => ['projects' => ['name' => 1000, 'client' => 1001, 'budget' => 1002], 'clients_contacts' => ['company' => 1100]], 'views' => ['projects' => ['open_projects' => 200]], 'pages' => ['home' => 10, 'client_report' => 11]];
	/** @var array<string, mixed> */
	private array $example;

	protected function setUp(): void {
		$this->example = json_decode((string)file_get_contents(self::FIXTURE), true, 512, JSON_THROW_ON_ERROR);
		$this->manifestService = $this->createMock(ManifestService::class);
		$this->manifestService->method('schema')->willReturn(json_decode((string)file_get_contents(ManifestService::SCHEMA_FILE), true));
		$this->manifestService->method('exportWithIds')->willReturn(['manifest' => $this->example, 'ids' => self::IDS]);
		$this->tableService = $this->createMock(TableService::class);
		$this->columnService = $this->createMock(ColumnService::class);
		$this->contextService = $this->createMock(ApplicationService::class);
		$this->db = $this->createMock(IDBConnection::class);
		$this->viewService = $this->createMock(ViewService::class);
		$this->pageService = $this->createMock(PageService::class);
		$this->menuService = $this->createMock(MenuService::class);
		$this->rowService = $this->createMock(\OCA\Tables\Service\RowService::class);
		$this->rowSleeveMapper = $this->createMock(\OCA\Tables\Db\RowSleeveMapper::class);
		$this->permissionsService = $this->createMock(\OCA\Tables\Service\PermissionsService::class);
		$this->rowAuditScope = new \OCA\Tables\RowAudit\RowAuditScope();
		$this->settingsService = $this->createMock(\OCA\Tables\Service\ApplicationSettingsService::class);
		$this->sidebarService = $this->createMock(\OCA\Tables\Service\PageSidebarService::class);
		$this->pageListService = $this->createMock(\OCA\Tables\Service\PageListService::class);
		$this->permissionsService->method('canCreateRowsById')->willReturnCallback(static fn (int $type, int $id, string $userId): bool => $userId !== 'reader');
		$this->config = $this->createMock(\OCP\IConfig::class);
		$this->config->method('getUserValue')->willReturnCallback(fn (string $userId, string $app, string $key, string $default = ''): string => $this->userValues[$key] ?? $default);
		$this->config->method('setUserValue')->willReturnCallback(function (string $userId, string $app, string $key, string $value): void {
			$this->userValues[$key] = $value;
		});
		$this->service = $this->buildService();
	}

	/**
	 * The service under test with the mocks of setUp, and a manifest service, widget types
	 * or node relation mapper of the test's own where it passes one.
	 */
	private function buildService(?ManifestService $manifestService = null, ?GridWidgetTypes $types = null, ?\OCA\Tables\Db\ApplicationNodeRelationMapper $nodeRelMapper = null, ?\OCA\Tables\Db\ShareMapper $shareMapper = null, ?\OCA\Tables\Db\ColumnMapper $columnMapper = null): ManifestImportService {
		$applicationMapper = $this->createMock(\OCA\Tables\Db\ApplicationMapper::class);
		$applicationMapper->method('findIdToNameMap')->willReturnCallback(static fn (array $ids): array => array_intersect_key([7 => 'Sales', 8 => 'Support'], array_flip($ids)));
		$viewMapper = $this->createMock(\OCA\Tables\Db\ViewMapper::class);
		$viewMapper->method('findAll')->willReturnCallback(static function (?int $tableId): array {
			$view = new View();
			$view->setId(200);
			$view->setTableId(100);
			return $tableId === 100 ? [$view] : [];
		});
		return new ManifestImportService(
			$manifestService ?? $this->manifestService,
			new ManifestValidator(),
			$this->tableService,
			$this->columnService,
			$this->contextService,
			$this->db,
			$this->viewService,
			$this->pageService,
			$this->menuService,
			$this->rowService,
			$this->rowSleeveMapper,
			$this->permissionsService,
			$this->rowAuditScope,
			new \OCA\Tables\RowAudit\RowWriteTransaction($this->createMock(\OCP\IDBConnection::class), $this->createMock(\OCA\Tables\Listener\RowAuditListener::class)),
			$this->settingsService,
			$this->sidebarService,
			$types ?? new GridWidgetTypes($this->createMock(IL10N::class), $this->createMock(ISecureRandom::class)),
			$this->config,
			$nodeRelMapper ?? $this->createMock(\OCA\Tables\Db\ApplicationNodeRelationMapper::class),
			$shareMapper ?? $this->createMock(\OCA\Tables\Db\ShareMapper::class),
			$columnMapper ?? $this->createMock(\OCA\Tables\Db\ColumnMapper::class),
			$viewMapper,
			$applicationMapper,
			$this->pageListService,
		);
	}

	public function testImportingTheSameManifestKeepsEverything(): void {
		$plan = $this->service->preview(1, $this->example, 'alice');

		$actions = self::actions($plan);
		$this->assertSame([ManifestImportService::KEEP], array_values(array_unique($actions)));
		$this->assertSame([], $plan['relations']);
	}

	public function testPlanListsCreateChangeAbsentAndRefuse(): void {
		$incoming = $this->example;
		$incoming['tables'][0]['title'] = 'All projects';
		$incoming['tables'][0]['columns'][2]['type'] = 'text';
		$incoming['tables'][0]['columns'][] = ['technicalName' => 'deadline', 'title' => 'Deadline', 'type' => 'datetime', 'subtype' => 'date', 'mandatory' => false, 'description' => '', 'settings' => []];
		unset($incoming['tables'][0]['columns'][0]);
		$incoming['tables'][0]['columns'] = array_values($incoming['tables'][0]['columns']);
		$incoming['tables'][] = ['slug' => 'invoices', 'title' => 'Invoices', 'emoji' => null, 'description' => '', 'views' => [], 'columns' => [
			['technicalName' => 'supplier', 'title' => 'Supplier', 'type' => 'relation', 'subtype' => '', 'mandatory' => false, 'description' => '', 'settings' => [], 'relation' => ['type' => 'table', 'target' => ['table' => 'suppliers'], 'labelColumn' => null]],
		]];
		$incoming['pages'][1]['title'] = 'Client overview';
		$incoming['menu'][] = ['parent' => null, 'title' => 'Invoices', 'icon' => null, 'description' => null, 'target' => ['table' => 'invoices']];

		$plan = $this->service->preview(1, $incoming, 'alice');

		$projects = $plan['tables'][0];
		$this->assertSame(['projects', ManifestImportService::CHANGE, ['title']], [$projects['slug'], $projects['action'], $projects['changed']]);
		$columns = array_column($projects['columns'], 'action', 'technicalName');
		$this->assertSame(['client' => 'keep', 'budget' => 'refuse', 'deadline' => 'create', 'name' => 'absent'], $columns);
		$this->assertSame('type number cannot become text', $projects['columns'][1]['reason']);
		$this->assertSame(['invoices', 'create'], [$plan['tables'][1]['slug'], $plan['tables'][1]['action']]);
		$this->assertSame(['slug' => 'client_report', 'action' => 'change', 'changed' => ['title']], $plan['pages'][1]);
		$this->assertSame(['target' => ['table' => 'invoices'], 'action' => 'create', 'changed' => []], $plan['menu'][4]);
		$this->assertSame([['table' => 'invoices', 'column' => 'supplier', 'target' => 'suppliers']], $plan['relations']);
	}

	public function testAManifestWithHyphenatedSlugsMatchesTheStoredUnderscoreForm(): void {
		$incoming = json_decode(str_replace('clients_contacts', 'clients-contacts', json_encode($this->example, JSON_THROW_ON_ERROR)), true);

		$plan = $this->service->preview(1, $incoming, 'alice');

		$this->assertSame([ManifestImportService::KEEP], array_values(array_unique(self::actions($plan))));
		$this->assertSame([], $plan['relations']);
	}

	public function testSettingsAColumnStoresWithoutBeingAskedPlanKeep(): void {
		$current = $this->example;
		$current['tables'][0]['columns'][] = ['technicalName' => 'state', 'title' => 'State', 'type' => 'selection', 'subtype' => '', 'mandatory' => false, 'description' => '', 'settings' => ['selectionOptions' => [['id' => 1, 'label' => 'open', 'uuid' => '01a2c680-55f0-79bc-a250-5eb4e3b29488']], 'selectionDefault' => 'null', 'textUnique' => false]];
		$incoming = $this->example;
		$incoming['tables'][0]['columns'][] = ['technicalName' => 'state', 'title' => 'State', 'type' => 'selection', 'subtype' => '', 'mandatory' => false, 'description' => '', 'settings' => ['selectionOptions' => [['id' => 1, 'label' => 'open']]]];
		$manifestService = $this->createMock(ManifestService::class);
		$manifestService->method('schema')->willReturn(json_decode((string)file_get_contents(ManifestService::SCHEMA_FILE), true));
		$manifestService->method('exportWithIds')->willReturn(['manifest' => $current, 'ids' => self::IDS]);
		$service = $this->buildService(manifestService: $manifestService);

		$this->assertSame([ManifestImportService::KEEP], array_values(array_unique(self::actions($service->preview(1, $incoming, 'alice')))));
	}

	public function testATableOwnedBySomeoneElseIsRefused(): void {
		$incoming = $this->example;
		$incoming['tables'][] = ['slug' => 'clients_contacts', 'title' => 'Clients', 'emoji' => null, 'description' => '', 'columns' => [], 'views' => []];

		$plan = $this->service->preview(1, $incoming, 'alice');

		$this->assertSame(['slug' => 'clients_contacts', 'action' => 'refuse', 'reason' => 'owned by someone else'], $plan['tables'][1]);
	}

	public function testAnInvalidManifestIsABadRequest(): void {
		$incoming = $this->example;
		$incoming['formatVersion'] = 2;

		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage('/formatVersion: must be 1');
		$this->service->preview(1, $incoming, 'alice');
	}

	public function testAReaderCannotPreview(): void {
		$manifestService = $this->createMock(ManifestService::class);
		$manifestService->method('schema')->willReturn(json_decode((string)file_get_contents(ManifestService::SCHEMA_FILE), true));
		$manifestService->method('exportWithIds')->willThrowException(new PermissionError('no'));
		$service = $this->buildService(manifestService: $manifestService);
		$this->tableService->expects($this->never())->method('create');

		foreach (['preview', 'import'] as $method) {
			try {
				$service->$method(1, $this->example, 'reader');
				$this->fail($method . ' did not refuse a reader');
			} catch (PermissionError) {
				$this->addToAssertionCount(1);
			}
		}
	}

	public function testImportPutsAJsonSchemaAndAcceptedFileTypesInTheCustomSettings(): void {
		$incoming = $this->example;
		$schema = ['type' => 'object', 'required' => ['size']];
		$incoming['tables'][] = ['slug' => 'products', 'title' => 'Products', 'emoji' => null, 'description' => '', 'views' => [], 'columns' => [
			['technicalName' => 'specs', 'title' => 'Specs', 'type' => 'json', 'subtype' => '', 'mandatory' => false, 'description' => '', 'settings' => ['jsonSchema' => $schema]],
			['technicalName' => 'photo', 'title' => 'Photo', 'type' => 'file', 'subtype' => '', 'mandatory' => false, 'description' => '', 'settings' => ['acceptedMimeTypes' => ['image/*']]],
			['technicalName' => 'raw', 'title' => 'Raw', 'type' => 'json', 'subtype' => '', 'mandatory' => false, 'description' => '', 'settings' => []],
		]];
		$incoming['nodes'][] = ['type' => 'table', 'table' => 'products', 'permissions' => 15];
		$created = new Table();
		$created->setId(300);
		$this->tableService->method('create')->willReturn($created);
		$this->tableService->method('find')->willReturn($created);
		$createdColumns = [];
		$this->columnService->expects($this->exactly(3))->method('create')->willReturnCallback(function (?string $userId, ?int $tableId, ?int $viewId, ColumnDto $dto) use (&$createdColumns) {
			$createdColumns[$dto->getTechnicalName()] = $dto->getCustomSettings();
			$column = new \OCA\Tables\Db\Column();
			$column->setId(3000 + count($createdColumns));
			return $column;
		});

		$this->service->import(1, $incoming, 'alice');

		$this->assertSame(['jsonSchema' => $schema], json_decode((string)$createdColumns['specs'], true));
		$this->assertSame(['acceptedMimeTypes' => ['image/*']], json_decode((string)$createdColumns['photo'], true));
		$this->assertNull($createdColumns['raw']);
	}

	public function testImportCreatesAndUpdatesInOneTransactionKeepingIds(): void {
		$incoming = $this->example;
		$incoming['tables'][0]['title'] = 'All projects';
		$incoming['tables'][0]['columns'][0]['title'] = 'Project name';
		$incoming['tables'][] = ['slug' => 'invoices', 'title' => 'Invoices', 'emoji' => null, 'description' => '', 'views' => [], 'columns' => [
			['technicalName' => 'amount', 'title' => 'Amount', 'type' => 'number', 'subtype' => '', 'mandatory' => true, 'description' => '', 'settings' => ['numberDecimals' => 2]],
			['technicalName' => 'project', 'title' => 'Project', 'type' => 'relation', 'subtype' => '', 'mandatory' => false, 'description' => '', 'settings' => [], 'relation' => ['type' => 'table', 'target' => ['table' => 'projects'], 'labelColumn' => 'name']],
		]];
		$incoming['nodes'][] = ['type' => 'table', 'table' => 'invoices', 'permissions' => 15];
		$incoming['tables'][0]['views'][0]['title'] = 'Running projects';
		$incoming['tables'][1]['views'][] = ['technicalName' => 'large', 'title' => 'Large', 'emoji' => null, 'description' => '', 'columns' => ['amount', 'project', 'meta:-1'], 'filter' => [[['column' => 'amount', 'operator' => 'is-greater-than', 'value' => 1000], ['column' => 'gone', 'operator' => 'is-empty', 'value' => '']]], 'sort' => [['column' => 'amount', 'mode' => 'DESC']]];
		$created = new Table();
		$created->setId(300);

		$this->db->expects($this->once())->method('beginTransaction');
		$this->db->expects($this->once())->method('commit');
		$this->db->expects($this->never())->method('rollBack');
		$this->tableService->expects($this->once())->method('create')->with('Invoices', 'custom', null, '', 'alice')->willReturn($created);
		$this->tableService->expects($this->once())->method('update')->with(100, 'All projects', null, '', null, 'alice');
		$this->contextService->expects($this->once())->method('addNodeToContextAndStartpage')->with(1, 300, AppInfo::NODE_TYPE_TABLE, 15, 100, 'alice', 'invoices');
		$this->columnService->expects($this->once())->method('update')->with(1000, 'alice', $this->callback(static fn (ColumnDto $dto): bool => $dto->getTitle() === 'Project name' && $dto->getTechnicalName() === 'name'));
		$createdColumns = [];
		$this->columnService->expects($this->exactly(2))->method('create')->willReturnCallback(function (?string $userId, ?int $tableId, ?int $viewId, ColumnDto $dto) use (&$createdColumns) {
			$createdColumns[] = [$tableId, $dto->getTechnicalName(), $dto->getCustomSettings()];
			$column = new \OCA\Tables\Db\Column();
			$column->setId(3000 + count($createdColumns));
			return $column;
		});
		$this->tableService->method('find')->with(300)->willReturn($created);
		$newView = new View();
		$newView->setId(400);
		$this->viewService->expects($this->once())->method('create')->with('Large', null, $created, 'alice', 'large')->willReturn($newView);
		$updates = [];
		$this->viewService->expects($this->exactly(2))->method('update')->willReturnCallback(function (int $id, ViewUpdateInput $input) use (&$updates) {
			$updates[$id] = $input;
			return new View();
		});

		$result = $this->service->import(1, $incoming, 'alice');

		$this->assertSame([[300, 'amount', null], [300, 'project', '{"relationType":"table","targetId":100,"labelColumn":1000}']], $createdColumns);
		$this->assertSame(['projects' => 100, 'clients_contacts' => 101, 'invoices' => 300], $result['tables']);
		$this->assertSame([200, 400], array_keys($updates));
		$this->assertSame('Running projects', self::details($updates[200])['title']);
		$large = self::details($updates[400]);
		$this->assertSame([3001, 3002, -1], array_column($large['columns'], 'columnId'));
		$this->assertSame([[['columnId' => 3001, 'operator' => 'is-greater-than', 'value' => 1000]]], $large['filter']);
		$this->assertSame([['columnId' => 3001, 'mode' => 'DESC']], $large['sort']);
	}

	public function testImportCreatesAPageAndSavesItsWidgetsWithTheApplicationsNodes(): void {
		$incoming = $this->example;
		$incoming['pages'][] = ['slug' => 'board', 'type' => 'grid', 'title' => 'Board', 'icon' => null, 'description' => 'Weekly', 'widgets' => [
			['type' => 'tabs', 'title' => 'Tabs', 'icon' => null, 'description' => null, 'layout' => ['x' => 0, 'y' => 0, 'width' => 12, 'height' => 6], 'settings' => ['tabs' => ['Open']], 'source' => null],
			['type' => 'data', 'title' => 'Open', 'icon' => null, 'description' => null, 'layout' => ['x' => 0, 'y' => 0, 'width' => 6, 'height' => 4], 'settings' => [], 'source' => ['table' => 'projects', 'view' => 'open_projects'], 'parent' => ['widget' => 0, 'tab' => 'Open']],
			['type' => 'data', 'title' => 'Clients', 'icon' => null, 'description' => null, 'layout' => ['x' => 6, 'y' => 0, 'width' => 6, 'height' => 4], 'settings' => [], 'source' => ['table' => 'clients_contacts']],
		]];
		$context = new \OCA\Tables\Db\Application();
		$context->setNodes([
			50 => ['node_type' => AppInfo::NODE_TYPE_TABLE, 'node_id' => 100],
			51 => ['node_type' => AppInfo::NODE_TYPE_VIEW, 'node_id' => 200],
		]);
		$this->contextService->method('findById')->with(1, 'alice')->willReturn($context);
		$relation = new \OCA\Tables\Db\ApplicationNodeRelation();
		$relation->setId(52);
		$this->contextService->expects($this->once())->method('addNodeToContextAndStartpage')->with(1, 101, AppInfo::NODE_TYPE_TABLE, 1, 100, 'alice')->willReturn([$relation, null]);
		$this->pageService->expects($this->once())->method('createGridPage')->with(1, 'Board', 'board', null, 'Weekly')->willReturn(['id' => 12, 'version' => 1]);
		$this->pageService->expects($this->never())->method('find');
		$saved = null;
		$this->pageService->expects($this->once())->method('update')->willReturnCallback(function (int $contextId, int $pageId, ?string $title, ?string $slug, ?string $icon, ?string $description, ?array $widgets, ?int $version) use (&$saved) {
			$saved = [$contextId, $pageId, $title, $slug, $icon, $description, $version];
			$saved['widgets'] = $widgets;
			return [];
		});

		$this->service->import(1, $incoming, 'alice');

		$this->assertSame([1, 12, 'Board', null, '', 'Weekly', 1], array_slice($saved, 0, 7));
		$this->assertSame([null, ['nodeRelId' => 51], ['nodeRelId' => 52]], array_column($saved['widgets'], 'source'));
		$this->assertSame(0, $saved['widgets'][1]['parentIndex']);
		$this->assertSame('Open', $saved['widgets'][1]['parentTab']);
		$this->assertArrayNotHasKey('parentIndex', $saved['widgets'][2]);
		$this->assertSame([6, 0, 6, 4], [$saved['widgets'][2]['gridX'], $saved['widgets'][2]['gridY'], $saved['widgets'][2]['gridWidth'], $saved['widgets'][2]['gridHeight']]);
	}

	public function testImportCreatesADetailPageOnItsTable(): void {
		$incoming = $this->example;
		$incoming['pages'][] = ['slug' => 'project', 'type' => 'detail', 'title' => 'Project', 'icon' => null, 'description' => null, 'source' => ['table' => 'projects'], 'widgets' => []];
		$context = new \OCA\Tables\Db\Application();
		$context->setNodes([50 => ['node_type' => AppInfo::NODE_TYPE_TABLE, 'node_id' => 100]]);
		$this->contextService->method('findById')->willReturn($context);
		$this->pageService->expects($this->once())->method('createDetailPage')->with(1, 'Project', 50, 'project', null, null)->willReturn(['id' => 13, 'version' => 1]);
		$this->pageService->expects($this->once())->method('update')->with(1, 13, 'Project', null, '', '', [], 1, 50, null)->willReturn([]);

		$this->service->import(1, $incoming, 'alice');
	}

	public function testImportCreatesAFormPageWithItsColumnsAsIds(): void {
		$incoming = $this->example;
		$incoming['pages'][] = ['slug' => 'new_project', 'type' => 'form', 'title' => 'New project', 'icon' => null, 'description' => null, 'source' => ['table' => 'projects'],
			'form' => ['steps' => [['title' => 'About', 'columns' => ['name', 'budget']]], 'afterSubmit' => 'open', 'confirmation' => null], 'widgets' => []];
		$context = new \OCA\Tables\Db\Application();
		$context->setNodes([50 => ['node_type' => AppInfo::NODE_TYPE_TABLE, 'node_id' => 100]]);
		$this->contextService->method('findById')->willReturn($context);
		$created = null;
		$this->pageService->expects($this->once())->method('createFormPage')->willReturnCallback(function (int $contextId, string $title, int $nodeRelId, FormConfig $form) use (&$created): array {
			$created = [$contextId, $title, $nodeRelId, $form->jsonSerialize()];
			return ['id' => 14, 'version' => 1];
		});
		$this->pageService->expects($this->once())->method('update')->with(1, 14, 'New project', null, '', '', null, 1, 50, $this->isInstanceOf(FormConfig::class))->willReturn([]);

		$this->service->import(1, $incoming, 'alice');

		$this->assertSame([1, 'New project', 50, ['steps' => [['title' => 'About', 'columns' => [1000, 1002]]], 'afterSubmit' => 'open', 'confirmation' => null]], $created);
	}

	public function testAFormPageNamingAColumnItsTableLacksIsRefused(): void {
		$incoming = $this->example;
		$incoming['pages'][] = ['slug' => 'new_project', 'type' => 'form', 'title' => 'New project', 'icon' => null, 'description' => null, 'source' => ['table' => 'projects'],
			'form' => ['steps' => [['title' => null, 'columns' => ['nope']]], 'afterSubmit' => 'confirm', 'confirmation' => null], 'widgets' => []];
		$context = new \OCA\Tables\Db\Application();
		$context->setNodes([50 => ['node_type' => AppInfo::NODE_TYPE_TABLE, 'node_id' => 100]]);
		$this->contextService->method('findById')->willReturn($context);
		$this->pageService->expects($this->never())->method('createFormPage');

		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage('lists column nope');
		$this->service->import(1, $incoming, 'alice');
	}

	public function testADetailPageWithoutATableIsRefused(): void {
		$incoming = $this->example;
		$incoming['pages'][] = ['slug' => 'project', 'type' => 'detail', 'title' => 'Project', 'icon' => null, 'description' => null, 'widgets' => []];
		$this->contextService->method('findById')->willReturn(new \OCA\Tables\Db\Application());
		$this->pageService->expects($this->never())->method('createDetailPage');

		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage('names no table under source');
		$this->service->import(1, $incoming, 'alice');
	}

	public function testImportCreatesEveryPageBeforeSavingWidgetsAndRemapsTheirLinks(): void {
		$incoming = $this->example;
		$link = static fn (string $kind, string $target): array => ['type' => 'link', 'title' => null, 'icon' => null, 'description' => null, 'layout' => ['x' => 0, 'y' => 0, 'width' => 4, 'height' => 1], 'settings' => ['label' => 'Go', 'link' => ['kind' => $kind, 'target' => $target]], 'source' => null];
		$incoming['pages'][] = ['slug' => 'board', 'type' => 'grid', 'title' => 'Board', 'icon' => null, 'description' => null, 'widgets' => [
			$link('page', 'later'),
			$link('table', 'clients_contacts'),
			$link('view', 'projects/open_projects'),
			$link('url', 'https://example.org/a'),
			['type' => 'links', 'title' => null, 'icon' => null, 'description' => null, 'layout' => ['x' => 0, 'y' => 1, 'width' => 4, 'height' => 2], 'settings' => ['items' => [
				['label' => 'Gone', 'link' => ['kind' => 'table', 'target' => '999', 'broken' => true]],
				['label' => 'Clients', 'link' => ['kind' => 'table', 'target' => 'clients_contacts']],
			]], 'source' => null],
		]];
		$incoming['pages'][] = ['slug' => 'later', 'type' => 'grid', 'title' => 'Later', 'icon' => null, 'description' => null, 'widgets' => []];
		$context = new \OCA\Tables\Db\Application();
		$context->setNodes([
			50 => ['node_type' => AppInfo::NODE_TYPE_TABLE, 'node_id' => 100],
			51 => ['node_type' => AppInfo::NODE_TYPE_VIEW, 'node_id' => 200],
		]);
		$this->contextService->method('findById')->willReturn($context);
		$relation = new \OCA\Tables\Db\ApplicationNodeRelation();
		$relation->setId(52);
		// the linked table is added to the application once, as a widget source would be
		$this->contextService->expects($this->once())->method('addNodeToContextAndStartpage')->with(1, 101, AppInfo::NODE_TYPE_TABLE, 1, 100, 'alice')->willReturn([$relation, null]);
		$calls = [];
		$this->pageService->method('createGridPage')->willReturnCallback(function (int $contextId, string $title, string $slug) use (&$calls): array {
			$calls[] = 'create ' . $slug;
			return ['id' => $slug === 'board' ? 12 : 13, 'version' => 1];
		});
		$saved = [];
		$this->pageService->method('update')->willReturnCallback(function (int $contextId, int $pageId, ?string $title, ?string $slug, ?string $icon, ?string $description, ?array $widgets) use (&$calls, &$saved): array {
			$calls[] = 'update ' . $pageId;
			$saved[$pageId] = $widgets;
			return [];
		});

		$this->service->import(1, $incoming, 'alice');

		$this->assertSame(['create board', 'create later', 'update 12', 'update 13'], $calls);
		$this->assertSame([
			['kind' => 'page', 'target' => 'later'],
			['kind' => 'table', 'target' => '101'],
			['kind' => 'view', 'target' => '200'],
			['kind' => 'url', 'target' => 'https://example.org/a'],
		], array_map(static fn (array $widget): array => $widget['settings']['link'], array_slice($saved[12], 0, 4)));
		$this->assertSame([
			['label' => 'Gone', 'link' => ['kind' => 'table', 'target' => '999', 'broken' => true]],
			['label' => 'Clients', 'link' => ['kind' => 'table', 'target' => '101']],
		], $saved[12][4]['settings']['items']);
	}

	public function testALinkToATableTheManifestLacksIsRefused(): void {
		$incoming = $this->example;
		$incoming['pages'][0]['widgets'][] = ['type' => 'link', 'title' => 'Elsewhere', 'icon' => null, 'description' => null, 'layout' => ['x' => 0, 'y' => 6, 'width' => 4, 'height' => 2], 'settings' => ['label' => 'Open', 'link' => ['kind' => 'table', 'target' => 'elsewhere']], 'source' => null];
		$this->contextService->method('findById')->willReturn(new \OCA\Tables\Db\Application());
		$relation = new \OCA\Tables\Db\ApplicationNodeRelation();
		$relation->setId(70);
		$this->contextService->method('addNodeToContextAndStartpage')->willReturn([$relation]);
		$this->db->expects($this->never())->method('commit');

		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage('A widget shows elsewhere, which is not in the manifest.');
		$this->service->import(1, $incoming, 'alice');
	}

	public function testALinkToAViewWithoutItsTableIsRefused(): void {
		$incoming = $this->example;
		$incoming['pages'][0]['widgets'][] = ['type' => 'link', 'title' => 'Elsewhere', 'icon' => null, 'description' => null, 'layout' => ['x' => 0, 'y' => 6, 'width' => 4, 'height' => 2], 'settings' => ['label' => 'Open', 'link' => ['kind' => 'view', 'target' => 'open_projects']], 'source' => null];
		$this->contextService->method('findById')->willReturn(new \OCA\Tables\Db\Application());
		$relation = new \OCA\Tables\Db\ApplicationNodeRelation();
		$relation->setId(70);
		$this->contextService->method('addNodeToContextAndStartpage')->willReturn([$relation]);
		$this->db->expects($this->never())->method('commit');

		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage('A link names view open_projects without its table.');
		$this->service->import(1, $incoming, 'alice');
	}

	public function testAColumnSettingImportsAsTheIdOfThatColumnOfTheSourceTable(): void {
		$types = $this->getMockBuilder(GridWidgetTypes::class)->disableOriginalConstructor()->onlyMethods(['all'])->getMock();
		$types->method('all')->willReturn(['stages' => ['settings' => [
			'column' => ['type' => 'column', 'title' => 'Stage column'],
			'order' => ['type' => 'enum', 'title' => 'Order'],
		]]]);
		$service = $this->buildService(types: $types);
		$incoming = $this->example;
		$incoming['pages'][] = ['slug' => 'board', 'type' => 'grid', 'title' => 'Board', 'icon' => null, 'description' => null, 'widgets' => [
			['type' => 'stages', 'title' => null, 'icon' => null, 'description' => null, 'layout' => ['x' => 0, 'y' => 0, 'width' => 12, 'height' => 2], 'settings' => ['column' => 'client', 'order' => 'reversed'], 'source' => ['table' => 'projects', 'view' => 'open_projects']],
			['type' => 'stages', 'title' => null, 'icon' => null, 'description' => null, 'layout' => ['x' => 0, 'y' => 2, 'width' => 12, 'height' => 2], 'settings' => ['column' => null], 'source' => ['table' => 'projects']],
		]];
		$context = new \OCA\Tables\Db\Application();
		$context->setNodes([
			50 => ['node_type' => AppInfo::NODE_TYPE_TABLE, 'node_id' => 100],
			51 => ['node_type' => AppInfo::NODE_TYPE_VIEW, 'node_id' => 200],
		]);
		$this->contextService->method('findById')->willReturn($context);
		$this->pageService->method('createGridPage')->willReturn(['id' => 12, 'version' => 1]);
		$saved = null;
		$this->pageService->expects($this->once())->method('update')->willReturnCallback(function (int $contextId, int $pageId, ?string $title, ?string $slug, ?string $icon, ?string $description, ?array $widgets) use (&$saved): array {
			$saved = $widgets;
			return [];
		});

		$service->import(1, $incoming, 'alice');

		$this->assertSame(['column' => 1001, 'order' => 'reversed'], $saved[0]['settings']);
		$this->assertSame(['column' => null], $saved[1]['settings']);
	}

	public function testAColumnSettingNamingAColumnTheSourceTableLacksIsRefused(): void {
		$import = ManifestImportService::columnImporter(['projects' => ['client' => 1001]], 'projects');
		$this->assertSame(1001, $import('client'));
		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage('A widget names column company, which its table projects does not have in the manifest.');
		$import('company');
	}

	public function testPageGroupsAreImportedAndTheGroupsThisInstanceLacksAreNamed(): void {
		$incoming = $this->example;
		$incoming['pages'][1]['groups'] = ['staff', 'board'];
		$incoming['menu'][] = ['parent' => null, 'title' => 'Board only', 'icon' => null, 'description' => null, 'target' => ['page' => 'client_report'], 'groups' => ['board', 'auditors']];
		$this->contextService->method('findById')->willReturn(new \OCA\Tables\Db\Application());
		$this->pageService->method('find')->willReturn(['id' => 11, 'version' => 4]);
		$this->pageService->expects($this->once())->method('importGroups')->with(1, 11, ['staff', 'board']);
		$this->pageService->expects($this->once())->method('missingGroups')->with(['staff', 'board', 'board', 'auditors'])->willReturn(['auditors', 'board']);

		$result = $this->service->import(1, $incoming, 'alice');

		$this->assertSame(['groups'], array_column($result['plan']['pages'], 'changed', 'slug')['client_report']);
		$this->assertSame(['auditors', 'board'], $result['missingGroups']);
	}

	public function testAManifestWithoutGroupsNamesNoMissingGroups(): void {
		$this->contextService->method('findById')->willReturn(new \OCA\Tables\Db\Application());
		$this->pageService->expects($this->never())->method('missingGroups');

		$this->assertSame([], $this->service->import(1, $this->example, 'alice')['missingGroups']);
	}

	public function testImportUpdatesAChangedPageInPlace(): void {
		$incoming = $this->example;
		$incoming['pages'][1]['title'] = 'Clients';
		$this->contextService->method('findById')->willReturn(new \OCA\Tables\Db\Application());
		$this->pageService->expects($this->never())->method('createGridPage');
		$this->pageService->expects($this->once())->method('find')->with(1, 11)->willReturn(['id' => 11, 'version' => 4]);
		$this->pageService->expects($this->once())->method('update')->with(1, 11, 'Clients', null, '', '', [], 4)->willReturn([]);

		$this->service->import(1, $incoming, 'alice');
	}

	public function testTheGroupsAndTheStyleOfAWidgetAreImportedAndItsMissingGroupsNamed(): void {
		$incoming = $this->example;
		$incoming['pages'][0]['title'] = 'Start';
		$incoming['pages'][0]['widgets'][0]['groups'] = ['board'];
		$incoming['pages'][0]['widgets'][0]['style'] = ['background' => 'warning'];
		$incoming['pages'][0]['widgets'][1]['groups'] = [];
		$context = new \OCA\Tables\Db\Application();
		$context->setNodes([51 => ['node_type' => AppInfo::NODE_TYPE_VIEW, 'node_id' => 200]]);
		$this->contextService->method('findById')->willReturn($context);
		$this->pageService->method('find')->willReturn(['id' => 10, 'version' => 2]);
		$saved = null;
		$this->pageService->expects($this->once())->method('update')->willReturnCallback(function (...$arguments) use (&$saved): array {
			$saved = $arguments;
			return [];
		});
		$this->pageService->expects($this->once())->method('missingGroups')->with(['board'])->willReturn(['board']);

		$result = $this->service->import(1, $incoming, 'alice');

		$this->assertSame(['board'], $saved[6][0]['groups']);
		$this->assertSame(['background' => 'warning'], $saved[6][0]['style']);
		$this->assertSame([], $saved[6][1]['groups']);
		$this->assertArrayNotHasKey('style', $saved[6][1]);
		$this->assertTrue($saved[11], 'the page is saved as an import');
		$this->assertSame(['board'], $result['missingGroups']);
	}

	public function testAStartPageThatIsNotThereIsNotCreated(): void {
		$incoming = $this->example;
		$incoming['pages'][0]['slug'] = 'welcome';
		$incoming['menu'][0]['target'] = ['page' => 'welcome'];
		$this->contextService->method('findById')->willReturn(new \OCA\Tables\Db\Application());
		$incoming['pages'][0]['type'] = 'startpage';
		$this->db->expects($this->never())->method('beginTransaction');

		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage('The import refuses: page welcome: an application has one start page');
		$this->service->import(1, $incoming, 'alice');
	}

	public function testAFailedImportRollsBack(): void {
		$incoming = $this->example;
		$incoming['tables'][0]['title'] = 'All projects';
		$this->tableService->method('update')->willThrowException(new \RuntimeException('disk full'));
		$this->db->expects($this->once())->method('rollBack');
		$this->db->expects($this->never())->method('commit');

		$this->expectException(\RuntimeException::class);
		$this->service->import(1, $incoming, 'alice');
	}

	public function testARefusedPlanIsNotApplied(): void {
		$incoming = $this->example;
		$incoming['tables'][0]['columns'][2]['type'] = 'text';
		$this->db->expects($this->never())->method('beginTransaction');

		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage('projects.budget: type number cannot become text');
		$this->service->import(1, $incoming, 'alice');
	}

	public function testImportSavesTheMenuInTheManifestsOrderAndKeepsItemsItLacks(): void {
		$incoming = $this->example;
		$incoming['menu'][0]['title'] = 'Home';
		array_splice($incoming['menu'], 3, 1);
		$context = new \OCA\Tables\Db\Application();
		$context->setNodes([
			50 => ['node_type' => AppInfo::NODE_TYPE_TABLE, 'node_id' => 100],
			51 => ['node_type' => AppInfo::NODE_TYPE_VIEW, 'node_id' => 200],
		]);
		$this->contextService->method('findById')->with(1, 'alice')->willReturn($context);
		$received = null;
		$this->menuService->expects($this->once())->method('import')->willReturnCallback(function ($ctx, array $exported, \Closure $nodeRelIdOf, \Closure $pageIdOf) use (&$received, $context) {
			$this->assertSame($context, $ctx);
			$received = [$exported, $nodeRelIdOf('table', 'projects'), $nodeRelIdOf('view', 'projects/open_projects'), $pageIdOf('client_report'), $pageIdOf('nowhere')];
			return [['index' => 9, 'title' => 'x', 'reason' => 'r']];
		});

		$result = $this->service->import(1, $incoming, 'alice');

		[$exported, $tableRelId, $viewRelId, $pageId, $noPage] = $received;
		$this->assertSame(['Home', null, 'Open', null], array_column($exported, 'title'));
		$this->assertSame([['page' => 'home'], ['table' => 'projects'], ['view' => 'projects/open_projects'], ['page' => 'client_report']], array_column($exported, 'target'));
		$this->assertSame([null, null, 1, null], array_column($exported, 'parent'));
		$this->assertSame([50, 51, 11, null], [$tableRelId, $viewRelId, $pageId, $noPage]);
		$this->assertSame([['index' => 9, 'title' => 'x', 'reason' => 'r']], $result['menuSkipped']);
	}

	public function testARelationToAnExistingViewImportsAsAViewRelation(): void {
		$incoming = $this->example;
		$incoming['tables'][0]['columns'][] = ['technicalName' => 'follow_up', 'title' => 'Follow-up', 'type' => 'relation', 'subtype' => '', 'mandatory' => false, 'description' => '', 'settings' => [], 'relation' => ['type' => 'view', 'target' => ['table' => 'projects', 'view' => 'open_projects'], 'labelColumn' => 'name']];
		$created = [];
		$this->columnService->expects($this->once())->method('create')->willReturnCallback(function (?string $userId, ?int $tableId, ?int $viewId, ColumnDto $dto) use (&$created) {
			$created[] = $dto->getCustomSettings();
			$column = new \OCA\Tables\Db\Column();
			$column->setId(3001);
			return $column;
		});
		$this->viewService->expects($this->never())->method('update');

		$this->service->import(1, $incoming, 'alice');

		$this->assertSame(['{"relationType":"view","targetId":200,"labelColumn":1000}'], $created);
	}

	public function testARelationToAViewTheImportCreatesWaitsForThatView(): void {
		$incoming = $this->example;
		$incoming['tables'][0]['views'][] = ['technicalName' => 'done', 'title' => 'Done', 'emoji' => null, 'description' => '', 'columns' => ['name'], 'filter' => [], 'sort' => []];
		$incoming['tables'][0]['views'][] = ['technicalName' => 'follow', 'title' => 'Follow-up', 'emoji' => null, 'description' => '', 'columns' => ['name', 'follow_up'], 'filter' => [], 'sort' => []];
		$incoming['tables'][0]['columns'][] = ['technicalName' => 'follow_up', 'title' => 'Follow-up', 'type' => 'relation', 'subtype' => '', 'mandatory' => false, 'description' => '', 'settings' => [], 'relation' => ['type' => 'view', 'target' => ['table' => 'projects', 'view' => 'done'], 'labelColumn' => null]];
		$table = new Table();
		$table->setId(100);
		$this->tableService->method('find')->willReturn($table);
		$order = [];
		$this->viewService->method('create')->willReturnCallback(function (string $title, ?string $emoji, Table $table, string $userId, string $name) use (&$order) {
			$order[] = 'create view ' . $name;
			$view = new View();
			$view->setId($name === 'done' ? 401 : 402);
			return $view;
		});
		$this->viewService->method('update')->willReturnCallback(function (int $id, ViewUpdateInput $input) use (&$order) {
			$order[] = 'update view ' . $id . ' ' . implode(',', array_column(self::details($input)['columns'], 'columnId'));
			return new View();
		});
		$this->columnService->method('create')->willReturnCallback(function (?string $userId, ?int $tableId, ?int $viewId, ColumnDto $dto) use (&$order) {
			$order[] = 'create column ' . $dto->getCustomSettings();
			$column = new \OCA\Tables\Db\Column();
			$column->setId(3001);
			return $column;
		});

		$this->service->import(1, $incoming, 'alice');

		$this->assertSame([
			'create view done', 'update view 401 1000',
			'create view follow', 'update view 402 1000',
			'create column {"relationType":"view","targetId":401,"labelColumn":null}',
			'update view 402 1000,3001',
		], $order);
	}

	public function testARelationToAViewNoOneHasIsAMissingTarget(): void {
		$incoming = $this->example;
		$incoming['tables'][0]['columns'][] = ['technicalName' => 'follow_up', 'title' => 'Follow-up', 'type' => 'relation', 'subtype' => '', 'mandatory' => false, 'description' => '', 'settings' => [], 'relation' => ['type' => 'view', 'target' => ['table' => 'projects', 'view' => 'archived'], 'labelColumn' => null]];

		$plan = $this->service->preview(1, $incoming, 'alice');

		$this->assertSame([['table' => 'projects', 'column' => 'follow_up', 'target' => 'projects/archived']], $plan['relations']);
	}

	public function testAPreviewAsANewApplicationCreatesEverything(): void {
		$incoming = $this->example;
		$incoming['pages'][0]['type'] = 'startpage';
		$incoming['pages'][0]['slug'] = 'dashboard';
		$incoming['menu'][0]['target'] = ['page' => 'dashboard'];
		$this->manifestService->expects($this->never())->method('exportWithIds');

		$plan = $this->service->previewNew($incoming);

		$this->assertSame(['create'], array_values(array_unique(array_merge(array_column($plan['tables'], 'action'), array_column($plan['tables'][0]['columns'], 'action'), array_column($plan['tables'][0]['views'], 'action'), array_column($plan['menu'], 'action')))));
		$this->assertSame([['dashboard', 'change'], ['client_report', 'create']], array_map(static fn (array $page): array => [$page['slug'], $page['action']], $plan['pages']));
		$this->assertSame([['table' => 'projects', 'column' => 'client', 'target' => 'clients_contacts']], $plan['relations']);
	}

	public function testANewApplicationRefusesAStartPageWithAnotherSlug(): void {
		$incoming = $this->example;
		$incoming['pages'][0]['type'] = 'startpage';
		$this->contextService->expects($this->never())->method('create');

		$this->assertSame(['home', 'refuse', 'the start page of a new application is dashboard'], array_values(array_intersect_key($this->service->previewNew($incoming)['pages'][0], ['slug' => 1, 'action' => 1, 'reason' => 1])));
		$this->expectException(BadRequestError::class);
		$this->service->importNew($incoming, 'alice');
	}

	public function testANewApplicationIsCreatedForTheUserAndDeletedWhenTheImportFails(): void {
		$incoming = $this->example;
		$incoming['tables'][0]['columns'] = array_values(array_filter($incoming['tables'][0]['columns'], static fn (array $column): bool => $column['type'] !== 'relation'));
		$incoming['dependencies'] = [];
		$context = new \OCA\Tables\Db\Application();
		$context->setId(9);
		$this->contextService->method('importableApplicationSlug')->with('projects_crm')->willReturn('projects_crm_2');
		$this->contextService->expects($this->once())->method('create')->with('Projects CRM', 'folder', 'Tracks projects and clients', [], 'alice', AppInfo::OWNER_TYPE_USER, 'projects_crm_2')->willReturn($context);
		$manifestService = $this->createMock(ManifestService::class);
		$manifestService->method('schema')->willReturn(json_decode((string)file_get_contents(ManifestService::SCHEMA_FILE), true));
		$manifestService->method('exportWithIds')->with(9, 'alice')->willThrowException(new \RuntimeException('boom'));
		$service = $this->buildService(manifestService: $manifestService);
		$this->contextService->expects($this->once())->method('delete')->with(9, 'alice');

		$this->expectException(\RuntimeException::class);
		$service->importNew($incoming, 'alice');
	}

	public function testANewApplicationFromATemplateGetsTheRowsOfTheApplicationItWasSavedFrom(): void {
		$incoming = $this->example;
		$incoming['tables'][0]['columns'] = array_values(array_filter($incoming['tables'][0]['columns'], static fn (array $column): bool => $column['type'] !== 'relation'));
		$incoming['dependencies'] = [];
		$incoming['pages'] = [];
		$incoming['menu'] = [];
		$incoming['rows'] = ['projects' => [
			['uuid' => '01890a5d-ac96-774b-bcce-b302099a8001', 'cells' => ['name' => 'Apollo']],
			['uuid' => '01890a5d-ac96-774b-bcce-b302099a8002', 'cells' => ['name' => 'Gemini']],
			['uuid' => '01890a5d-ac96-774b-bcce-b302099a8003', 'cells' => ['name' => 'Mercury']],
		]];
		$context = new \OCA\Tables\Db\Application();
		$context->setId(9);
		$context->setSlug('projects_crm_3');
		$this->contextService->method('create')->willReturn($context);
		$manifestService = $this->createMock(ManifestService::class);
		$manifestService->method('schema')->willReturn(json_decode((string)file_get_contents(ManifestService::SCHEMA_FILE), true));
		$manifestService->method('exportWithIds')->with(9, 'alice')->willReturn(['manifest' => ['tables' => [], 'dependencies' => [], 'pages' => [], 'menu' => []] + $incoming, 'ids' => ['tables' => [], 'columns' => [], 'views' => [], 'pages' => []]]);
		$table = new \OCA\Tables\Db\Table();
		$table->setId(300);
		$this->tableService->method('create')->willReturn($table);
		$this->tableService->method('find')->willReturn($table);
		$this->columnService->method('create')->willReturn(new \OCA\Tables\Db\Column());
		$view = new \OCA\Tables\Db\View();
		$view->setId(400);
		$this->viewService->method('create')->willReturn($view);
		// The source application still holds every row of the template, in its own table 100.
		$this->rowSleeveMapper->method('findByUuids')->willReturnCallback(self::foundByUuid(static function (string $uuid): \OCA\Tables\Db\RowSleeve {
			$sleeve = new \OCA\Tables\Db\RowSleeve();
			$sleeve->setId(50);
			$sleeve->setTableId(100);
			return $sleeve;
		}));
		$inserted = [];
		$this->rowSleeveMapper->method('insertImported')->willReturnCallback(static function (\OCA\Tables\Db\RowSleeve $sleeve) use (&$inserted): \OCA\Tables\Db\RowSleeve {
			$inserted[] = $sleeve->getTableId();
			$sleeve->setId(60 + count($inserted));
			return $sleeve;
		});
		$this->rowService->method('updateSet')->willReturn(new \OCA\Tables\Db\Row2());
		$service = $this->buildService(manifestService: $manifestService);

		$result = $service->importNew($incoming, 'alice');

		$this->assertSame(['inserted' => 3, 'kept' => 0, 'unresolved' => []], $result['rows']);
		$this->assertSame([300, 300, 300], $inserted);
		// a later import of the manifest updates the application this one made
		$this->assertSame(['projects_crm' => 'projects_crm_3'], json_decode($this->userValues['manifest_application_slugs'], true));
	}

	public function testAManifestImportedAgainUpdatesTheApplicationTheUserOwns(): void {
		$this->userValues['manifest_application_slugs'] = json_encode(['projects_crm' => 'projects_crm_2']);
		$own = new \OCA\Tables\Db\Application();
		$own->setId(1);
		$own->setSlug('projects_crm_2');
		$own->setOwnerId('alice');
		$own->setOwnerType(AppInfo::OWNER_TYPE_USER);
		$other = new \OCA\Tables\Db\Application();
		$other->setId(2);
		$other->setSlug('projects_crm');
		$other->setOwnerId('bob');
		$other->setOwnerType(AppInfo::OWNER_TYPE_USER);
		$this->contextService->method('findAll')->with('alice', false)->willReturn([$other, $own]);
		$this->contextService->expects($this->never())->method('create');
		$this->db->expects($this->once())->method('commit');

		$this->assertSame(1, $this->service->previewNewOrUpdate($this->example, 'alice')['context']);
		$result = $this->service->importNewOrUpdate($this->example, 'alice');

		$this->assertSame([1, true], [$result['context'], $result['updated']]);
	}

	public function testAnApplicationWhoseSlugOnlyStartsLikeTheManifestIsNotUpdated(): void {
		$application = static function (int $id, string $slug): \OCA\Tables\Db\Application {
			$own = new \OCA\Tables\Db\Application();
			$own->setId($id);
			$own->setSlug($slug);
			$own->setOwnerId('alice');
			$own->setOwnerType(AppInfo::OWNER_TYPE_USER);
			return $own;
		};
		$this->contextService->method('findAll')->with('alice', false)->willReturn([$application(3, 'projects_crm_2026'), $application(4, 'projects_crm_2')]);
		$this->manifestService->expects($this->never())->method('exportWithIds');

		// neither is the application an import of this manifest made
		$this->assertArrayNotHasKey('context', $this->service->previewNewOrUpdate($this->example, 'alice'));
	}

	public function testAManifestNoApplicationOfTheUserCameFromIsImportedAsANewOne(): void {
		$other = new \OCA\Tables\Db\Application();
		$other->setId(2);
		$other->setSlug('projects_crm');
		$other->setOwnerId('bob');
		$other->setOwnerType(AppInfo::OWNER_TYPE_USER);
		$this->contextService->method('findAll')->willReturn([$other]);
		$this->manifestService->expects($this->never())->method('exportWithIds');

		$this->assertArrayNotHasKey('context', $this->service->previewNewOrUpdate($this->example, 'alice'));
	}

	public function testWithoutTheDeleteOptionNothingIsDeleted(): void {
		$incoming = $this->example;
		array_pop($incoming['pages']);
		$this->contextService->method('findById')->willReturn(new \OCA\Tables\Db\Application());
		$this->pageService->expects($this->never())->method('delete');
		$this->tableService->expects($this->never())->method('delete');

		$plan = $this->service->import(1, $incoming, 'alice')['plan'];

		$this->assertSame('absent', $plan['pages'][1]['action']);
		$this->assertArrayNotHasKey('breaks', $plan);
	}

	public function testTheDeleteOptionDeletesWhatIsAbsentAndListsWhatBreaks(): void {
		$incoming = $this->example;
		array_pop($incoming['pages']);
		$incoming['tables'][0]['views'] = [];
		$incoming['tables'][0]['columns'] = array_values(array_filter($incoming['tables'][0]['columns'], static fn (array $column): bool => $column['technicalName'] !== 'budget'));
		$incoming['menu'] = array_values(array_filter($incoming['menu'], static fn (array $item): bool => !isset($item['target']['view']) && ($item['target']['page'] ?? null) !== 'client_report'));
		$current = $this->example;
		$current['tables'][0]['columns'][] = ['technicalName' => 'open_link', 'title' => 'Open', 'type' => 'relation', 'subtype' => '', 'mandatory' => false, 'description' => '', 'settings' => [], 'relation' => ['type' => 'view', 'target' => ['table' => 'projects', 'view' => 'open_projects'], 'labelColumn' => null]];
		$incoming['tables'][0]['columns'][] = $current['tables'][0]['columns'][3];
		$manifestService = $this->createMock(ManifestService::class);
		$manifestService->method('schema')->willReturn(json_decode((string)file_get_contents(ManifestService::SCHEMA_FILE), true));
		$manifestService->method('exportWithIds')->willReturn(['manifest' => $current, 'ids' => self::IDS]);
		$service = $this->buildService(manifestService: $manifestService);
		$this->contextService->method('findById')->willReturn(new \OCA\Tables\Db\Application());

		$this->assertSame([['table' => 'projects', 'column' => 'open_link', 'target' => 'projects/open_projects']], $service->preview(1, $incoming, 'alice', true)['breaks']);

		$this->db->expects($this->once())->method('commit');
		$this->viewService->expects($this->once())->method('delete')->with(200, 'alice');
		$this->columnService->expects($this->once())->method('delete')->with(1002, false, 'alice');
		$this->tableService->expects($this->never())->method('delete');
		$this->pageService->expects($this->once())->method('delete')->with(1, 11);
		$menu = null;
		$this->menuService->expects($this->once())->method('import')->willReturnCallback(function ($ctx, array $exported) use (&$menu) {
			$menu = $exported;
			return [];
		});

		$service->import(1, $incoming, 'alice', true);

		$this->assertSame([['page' => 'home'], ['table' => 'projects']], array_column($menu, 'target'));
	}

	public function testADeleteImportKeepsTheStartPageAndListsTheLinksAndApplicationsItBreaks(): void {
		$current = $this->example;
		array_unshift($current['pages'], ['slug' => 'dashboard', 'type' => 'startpage', 'title' => null, 'icon' => null, 'description' => null, 'widgets' => []]);
		$current['pages'][1]['widgets'][] = ['type' => 'links', 'title' => 'Go to', 'icon' => null, 'description' => null, 'layout' => ['x' => 0, 'y' => 6, 'width' => 4, 'height' => 4], 'settings' => ['heading' => '', 'items' => [
			['label' => 'Report', 'link' => ['kind' => 'page', 'target' => 'client_report']],
			['label' => 'Projects', 'link' => ['kind' => 'table', 'target' => 'projects']],
		]], 'source' => null];
		$incoming = $current;
		$incoming['pages'] = array_values(array_filter($incoming['pages'], static fn (array $page): bool => $page['slug'] === 'home'));
		$manifestService = $this->createMock(ManifestService::class);
		$manifestService->method('schema')->willReturn(json_decode((string)file_get_contents(ManifestService::SCHEMA_FILE), true));
		$manifestService->method('exportWithIds')->willReturn(['manifest' => $current, 'ids' => self::IDS + ['pages' => ['dashboard' => 9, 'home' => 10, 'client_report' => 11]]]);
		$nodeRelMapper = $this->createMock(\OCA\Tables\Db\ApplicationNodeRelationMapper::class);
		$nodeRelMapper->method('getContextIdsForNode')->willReturnCallback(static fn (int $nodeId, int $nodeType): array => $nodeId === 100 && $nodeType === AppInfo::NODE_TYPE_TABLE ? [1, 7, 8] : [1]);
		$service = $this->buildService(manifestService: $manifestService, nodeRelMapper: $nodeRelMapper);

		$plan = $service->preview(1, $incoming, 'alice', true);

		$this->assertEquals(['dashboard' => 'keep', 'home' => 'keep', 'client_report' => 'absent'], array_column($plan['pages'], 'action', 'slug'));
		$this->assertContains(['page' => 'home', 'widget' => 'Go to', 'target' => 'page:client_report'], $plan['breaks']);

		$incoming['tables'] = [];
		$incoming['nodes'] = array_values(array_filter($incoming['nodes'], static fn (array $node): bool => $node['table'] !== 'projects'));
		$incoming['menu'] = [];
		$incoming['pages'][0]['widgets'] = [];
		$plan = $service->preview(1, $incoming, 'alice', true);
		$this->assertSame([['table' => 'projects', 'reason' => 'the applications Sales and Support also use it.']], $plan['kept']);
		$this->assertSame('keep', array_column($plan['tables'], 'action', 'slug')['projects']);
		$this->assertNotContains(['page' => 'home', 'widget' => 'Go to', 'target' => 'table:projects'], $plan['breaks'], 'the widget goes with the import');
	}

	/**
	 * A manifest without the table `projects`, imported with the delete option.
	 *
	 * @return array<string, mixed>
	 */
	private function withoutProjects(): array {
		$incoming = $this->example;
		$incoming['tables'] = [];
		$incoming['nodes'] = array_values(array_filter($incoming['nodes'], static fn (array $node): bool => $node['table'] !== 'projects'));
		$incoming['menu'] = array_values(array_filter($incoming['menu'], static fn (array $item): bool => !isset($item['target']['table'])));
		foreach ($incoming['menu'] as $index => $item) {
			$incoming['menu'][$index]['parent'] = null;
		}
		$incoming['menu'] = array_values(array_filter($incoming['menu'], static fn (array $item): bool => ($item['target']['page'] ?? null) === 'home'));
		$incoming['pages'] = array_values(array_filter($incoming['pages'], static fn (array $page): bool => $page['slug'] === 'home'));
		$incoming['pages'][0]['widgets'] = [];
		$this->pageService->method('find')->willReturn(['id' => 10, 'version' => 1]);
		return $incoming;
	}

	public function testADeleteImportKeepsATableAViewOfWhichAnotherApplicationHolds(): void {
		$nodeRelMapper = $this->createMock(\OCA\Tables\Db\ApplicationNodeRelationMapper::class);
		$nodeRelMapper->method('getContextIdsForNode')->willReturnCallback(static fn (int $nodeId, int $nodeType): array => $nodeId === 200 && $nodeType === AppInfo::NODE_TYPE_VIEW ? [1, 7] : [1]);
		$service = $this->buildService(nodeRelMapper: $nodeRelMapper);
		$this->contextService->method('findById')->willReturn(new \OCA\Tables\Db\Application());
		$this->tableService->expects($this->never())->method('delete');
		$this->db->expects($this->once())->method('commit');

		$result = $service->import(1, $this->withoutProjects(), 'alice', true);

		$this->assertSame([['table' => 'projects', 'reason' => 'the application Sales also uses it.']], $result['kept']);
		$this->assertSame('keep', array_column($result['plan']['tables'], 'action', 'slug')['projects']);
	}

	public function testADeleteImportKeepsATableThatIsSharedOnItsOwn(): void {
		$shareMapper = $this->createMock(\OCA\Tables\Db\ShareMapper::class);
		$shareMapper->method('findAllSharesForNode')->willReturnCallback(static fn (string $nodeType, int $nodeId): array => $nodeType === 'table' && $nodeId === 100 ? [new \OCA\Tables\Db\Share()] : []);
		$service = $this->buildService(shareMapper: $shareMapper);
		$this->contextService->method('findById')->willReturn(new \OCA\Tables\Db\Application());
		$this->tableService->expects($this->never())->method('delete');

		$plan = $service->preview(1, $this->withoutProjects(), 'alice', true);
		$result = $service->import(1, $this->withoutProjects(), 'alice', true);

		$this->assertSame([['table' => 'projects', 'reason' => 'it is shared with others.']], $plan['kept']);
		$this->assertSame($plan['kept'], $result['kept']);
	}

	public function testADeleteImportKeepsATableARelationColumnOfAnotherTablePointsAt(): void {
		$relation = new \OCA\Tables\Db\Column();
		$relation->setTableId(555);
		$relation->setType('relation');
		$relation->setCustomSettings(json_encode(['relationType' => 'view', 'targetId' => 200]));
		$own = new \OCA\Tables\Db\Column();
		$own->setTableId(101);
		$own->setType('relation');
		$own->setCustomSettings(json_encode(['relationType' => 'table', 'targetId' => 100]));
		$columnMapper = $this->createMock(\OCA\Tables\Db\ColumnMapper::class);
		$columnMapper->method('findAllByType')->with('relation')->willReturn([$own, $relation]);
		$service = $this->buildService(columnMapper: $columnMapper);
		$this->contextService->method('findById')->willReturn(new \OCA\Tables\Db\Application());
		$this->tableService->expects($this->never())->method('delete');

		$result = $service->import(1, $this->withoutProjects(), 'alice', true);

		$this->assertSame([['table' => 'projects', 'reason' => 'a relation column in another table points at it.']], $result['kept']);
	}

	public function testADeleteImportDeletesATableOnlyThisApplicationUses(): void {
		$relation = new \OCA\Tables\Db\Column();
		$relation->setTableId(101);
		$relation->setType('relation');
		$relation->setCustomSettings(json_encode(['relationType' => 'table', 'targetId' => 100]));
		$columnMapper = $this->createMock(\OCA\Tables\Db\ColumnMapper::class);
		$columnMapper->method('findAllByType')->willReturn([$relation]);
		$service = $this->buildService(columnMapper: $columnMapper);
		$this->contextService->method('findById')->willReturn(new \OCA\Tables\Db\Application());
		$this->tableService->expects($this->once())->method('delete')->with(100, 'alice');

		$result = $service->import(1, $this->withoutProjects(), 'alice', true);

		$this->assertSame([], $result['kept']);
		$this->assertSame('absent', array_column($result['plan']['tables'], 'action', 'slug')['projects']);
	}

	public function testRowsMissingByUuidAreInsertedWithTheirUuidAndKnownRowsAreLeftAlone(): void {
		$incoming = $this->example;
		$known = '01890a5d-ac96-774b-bcce-b302099a8001';
		$first = '01890a5d-ac96-774b-bcce-b302099a8002';
		$second = '01890a5d-ac96-774b-bcce-b302099a8003';
		$gone = '01890a5d-ac96-774b-bcce-b302099a8009';
		$incoming['tables'][0]['columns'][] = ['technicalName' => 'follows', 'title' => 'Follows', 'type' => 'relation', 'subtype' => '', 'mandatory' => false, 'description' => '', 'settings' => [], 'relation' => ['type' => 'table', 'target' => ['table' => 'projects'], 'labelColumn' => 'name']];
		$incoming['rows'] = ['projects' => [
			['uuid' => $known, 'cells' => ['name' => 'Changed elsewhere']],
			['uuid' => $second, 'cells' => ['name' => 'Gemini', 'follows' => $first, 'client' => $gone]],
			['uuid' => $first, 'cells' => ['name' => 'Apollo', 'budget' => 12.5, 'follows' => $known]],
		]];
		$this->columnService->method('create')->willReturn((new \OCA\Tables\Db\Column()));
		$this->rowSleeveMapper->method('findByUuids')->willReturnCallback(self::foundByUuid(function (string $uuid) use ($known) {
			if ($uuid !== $known) {
				throw new \OCP\AppFramework\Db\DoesNotExistException('none');
			}
			$sleeve = new \OCA\Tables\Db\RowSleeve();
			$sleeve->setId(50);
			$sleeve->setTableId(100);
			return $sleeve;
		}));
		$inserted = [];
		$this->rowSleeveMapper->method('insertImported')->willReturnCallback(function (\OCA\Tables\Db\RowSleeve $sleeve, ?string $uuid) use (&$inserted) {
			$inserted[] = [$sleeve->getTableId(), $sleeve->getCreatedBy(), $uuid];
			$sleeve->setId(60 + count($inserted));
			return $sleeve;
		});
		$this->rowService->expects($this->never())->method('create');
		$updates = [];
		$this->rowService->method('updateSet')->willReturnCallback(function (int $id, ?int $viewId, \OCA\Tables\Model\RowObjectInput $input, string $userId, ?int $tableId) use (&$updates) {
			$updates[$id] = [$input->values, $tableId];
			$this->assertTrue($this->rowAuditScope->isCreation(), 'the first values of an inserted row are recorded as its creation');
			return new \OCA\Tables\Db\Row2();
		});

		$result = $this->service->import(1, $incoming, 'alice');

		$this->assertSame([[100, 'alice', $second], [100, 'alice', $first]], $inserted);
		$this->assertSame([61 => [['name' => 'Gemini', 'follows' => 62], 100], 62 => [['name' => 'Apollo', 'budget' => 12.5, 'follows' => 50], 100]], $updates);
		$this->assertSame(['inserted' => 2, 'kept' => 1, 'unresolved' => [['table' => 'projects', 'row' => $second, 'column' => 'client', 'target' => $gone]]], $result['rows']);
	}

	public function testAMultiRelationCellMapsEachTargetAndReportsEachOneItCannotFind(): void {
		$incoming = $this->example;
		$known = '01890a5d-ac96-774b-bcce-b302099a8001';
		$first = '01890a5d-ac96-774b-bcce-b302099a8002';
		$gone = '01890a5d-ac96-774b-bcce-b302099a8009';
		$incoming['tables'][0]['columns'][] = ['technicalName' => 'follows', 'title' => 'Follows', 'type' => 'relation', 'subtype' => '', 'mandatory' => false, 'description' => '', 'settings' => [], 'relation' => ['type' => 'table', 'target' => ['table' => 'projects'], 'labelColumn' => 'name']];
		$incoming['rows'] = ['projects' => [
			['uuid' => $first, 'cells' => ['name' => 'Apollo', 'follows' => [$known, $gone, $first]]],
		]];
		$this->columnService->method('create')->willReturn(new \OCA\Tables\Db\Column());
		$this->rowSleeveMapper->method('findByUuids')->willReturnCallback(self::foundByUuid(function (string $uuid) use ($known) {
			if ($uuid !== $known) {
				throw new \OCP\AppFramework\Db\DoesNotExistException('none');
			}
			$sleeve = new \OCA\Tables\Db\RowSleeve();
			$sleeve->setId(50);
			$sleeve->setTableId(900);
			return $sleeve;
		}));
		$this->rowSleeveMapper->method('insertImported')->willReturnCallback(static function (\OCA\Tables\Db\RowSleeve $sleeve): \OCA\Tables\Db\RowSleeve {
			$sleeve->setId(61);
			return $sleeve;
		});
		$updates = [];
		$this->rowService->method('updateSet')->willReturnCallback(function (int $id, ?int $viewId, \OCA\Tables\Model\RowObjectInput $input) use (&$updates) {
			$updates[$id] = $input->values;
			return new \OCA\Tables\Db\Row2();
		});

		$result = $this->service->import(1, $incoming, 'alice');

		$this->assertSame([61 => ['name' => 'Apollo', 'follows' => [50, 61]]], $updates);
		$this->assertSame([['table' => 'projects', 'row' => $first, 'column' => 'follows', 'target' => $gone]], $result['rows']['unresolved']);
	}

	/**
	 * The bulk row lookup answered by a lookup of one uuid that throws for a uuid no row has.
	 *
	 * @param callable(string): \OCA\Tables\Db\RowSleeve $find
	 * @return \Closure(list<string>): array<string, \OCA\Tables\Db\RowSleeve>
	 */
	private static function foundByUuid(callable $find): \Closure {
		return static function (array $uuids) use ($find): array {
			$found = [];
			foreach ($uuids as $uuid) {
				try {
					$found[$uuid] = $find($uuid);
				} catch (\OCP\AppFramework\Db\DoesNotExistException) {
				}
			}
			return $found;
		};
	}

	public function testTheRowsOfALargeManifestAreLookedUpInBulk(): void {
		$incoming = $this->example;
		$incoming['tables'][0]['columns'][] = ['technicalName' => 'follows', 'title' => 'Follows', 'type' => 'relation', 'subtype' => '', 'mandatory' => false, 'description' => '', 'settings' => [], 'relation' => ['type' => 'table', 'target' => ['table' => 'projects'], 'labelColumn' => 'name']];
		$outside = '01890a5d-ac96-774b-bcce-b30209900000';
		$uuids = array_map(static fn (int $i): string => sprintf('01890a5d-ac96-774b-bcce-%012d', $i + 1), range(0, 2499));
		$incoming['rows'] = ['projects' => array_map(static fn (string $uuid): array => ['uuid' => $uuid, 'cells' => ['name' => 'Row', 'follows' => $outside]], $uuids)];
		$this->columnService->method('create')->willReturn(new \OCA\Tables\Db\Column());
		$this->rowSleeveMapper->expects($this->never())->method('findByUuid');
		$asked = [];
		$this->rowSleeveMapper->method('findByUuids')
			->willReturnCallback(static function (array $uuids) use ($outside, &$asked): array {
				$asked[] = count(array_unique($uuids));
				$sleeve = new \OCA\Tables\Db\RowSleeve();
				$sleeve->setId(50);
				$sleeve->setTableId(900);
				return [$outside => $sleeve];
			});
		$free = [];
		$this->rowSleeveMapper->method('insertImported')->willReturnCallback(static function (\OCA\Tables\Db\RowSleeve $sleeve, ?string $uuid, bool $uuidIsFree) use (&$free): \OCA\Tables\Db\RowSleeve {
			$free[] = $uuidIsFree;
			$sleeve->setId(60 + count($free));
			return $sleeve;
		});
		$this->rowService->method('updateSet')->willReturn(new \OCA\Tables\Db\Row2());

		$result = $this->service->import(1, $incoming, 'alice');

		$this->assertSame(['inserted' => 2500, 'kept' => 0, 'unresolved' => []], $result['rows']);
		$this->assertSame([2500, 2501], $asked, 'the plan looks up the rows, the import the rows and their relation targets');
		$this->assertSame([true], array_values(array_unique($free)), 'a uuid the lookup did not find is not looked up again');
	}

	public function testARowWhoseUuidIsInAnotherTableIsInsertedAsACopy(): void {
		$incoming = $this->example;
		$uuid = '01890a5d-ac96-774b-bcce-b302099a8001';
		$incoming['rows'] = ['projects' => [['uuid' => $uuid, 'cells' => ['name' => 'Apollo']]]];
		$this->rowSleeveMapper->method('findByUuids')->willReturnCallback(self::foundByUuid(function (string $found) {
			$sleeve = new \OCA\Tables\Db\RowSleeve();
			$sleeve->setId(50);
			$sleeve->setTableId(900);
			return $sleeve;
		}));
		$this->rowSleeveMapper->expects($this->once())->method('insertImported')->with($this->callback(static fn (\OCA\Tables\Db\RowSleeve $sleeve): bool => $sleeve->getTableId() === 100), $uuid)->willReturnCallback(static function (\OCA\Tables\Db\RowSleeve $sleeve): \OCA\Tables\Db\RowSleeve {
			$sleeve->setId(61);
			return $sleeve;
		});
		$this->rowService->expects($this->once())->method('updateSet')->with(61, null, $this->anything(), 'alice', 100)->willReturn(new \OCA\Tables\Db\Row2());

		$result = $this->service->import(1, $incoming, 'alice');

		$this->assertSame(['inserted' => 1, 'kept' => 0, 'unresolved' => []], $result['rows']);
		$this->assertSame(['projects' => ['create' => 1, 'keep' => 0]], $this->service->preview(1, $incoming, 'alice')['rows']);
	}

	public function testAFileCellIsWrittenAsItsFileIdAndACellWithoutAFileIsLeftOut(): void {
		$incoming = $this->example;
		$incoming['tables'][0]['columns'][] = ['technicalName' => 'photo', 'title' => 'Photo', 'type' => 'file', 'subtype' => '', 'mandatory' => false, 'description' => '', 'settings' => []];
		$incoming['rows'] = ['projects' => [
			['uuid' => '01890a5d-ac96-774b-bcce-b302099a8001', 'cells' => ['name' => 'Apollo', 'photo' => ['id' => 512, 'name' => 'van.png', 'mimetype' => 'image/png']]],
			['uuid' => '01890a5d-ac96-774b-bcce-b302099a8002', 'cells' => ['name' => 'Gemini', 'photo' => ['name' => 'gone.png']]],
		]];
		$this->columnService->method('create')->willReturn(new \OCA\Tables\Db\Column());
		$this->rowSleeveMapper->method('findByUuids')->willReturn([]);
		$this->rowSleeveMapper->method('insertImported')->willReturnCallback(static function (\OCA\Tables\Db\RowSleeve $sleeve, ?string $uuid): \OCA\Tables\Db\RowSleeve {
			$sleeve->setId(str_ends_with((string)$uuid, '1') ? 61 : 62);
			return $sleeve;
		});
		$updates = [];
		$this->rowService->method('updateSet')->willReturnCallback(function (int $id, ?int $viewId, \OCA\Tables\Model\RowObjectInput $input) use (&$updates) {
			$updates[$id] = $input->values;
			return new \OCA\Tables\Db\Row2();
		});

		$this->service->import(1, $incoming, 'alice');

		$this->assertSame([61 => ['name' => 'Apollo', 'photo' => 512], 62 => ['name' => 'Gemini']], $updates);
	}

	public function testRowCellsAreWrittenUnderTheNameEachColumnHasInTheRowsApi(): void {
		$manifestService = $this->createMock(ManifestService::class);
		$manifestService->method('schema')->willReturn(json_decode((string)file_get_contents(ManifestService::SCHEMA_FILE), true));
		$manifestService->method('exportWithIds')->willReturn(['manifest' => $this->example, 'ids' => self::IDS + ['names' => ['projects' => ['name' => 'column_1000', 'client' => 'client', 'budget' => 'column_1002']]]]);
		$service = $this->buildService(manifestService: $manifestService);
		$incoming = $this->example;
		$incoming['rows'] = ['projects' => [['uuid' => '01890a5d-ac96-774b-bcce-b302099a8001', 'cells' => ['name' => 'Apollo', 'budget' => 12.5]]]];
		$this->rowSleeveMapper->method('findByUuids')->willReturn([]);
		$this->rowSleeveMapper->method('insertImported')->willReturnCallback(static function (\OCA\Tables\Db\RowSleeve $sleeve): \OCA\Tables\Db\RowSleeve {
			$sleeve->setId(61);
			return $sleeve;
		});
		$this->rowService->expects($this->once())->method('updateSet')->with(61, null, $this->callback(static fn (\OCA\Tables\Model\RowObjectInput $input): bool => $input->values === ['column_1000' => 'Apollo', 'column_1002' => 12.5]), 'alice', 100)->willReturn(new \OCA\Tables\Db\Row2());

		$service->import(1, $incoming, 'alice');
	}

	public function testARowWithAVersion4UuidIsImported(): void {
		$incoming = $this->example;
		$uuid = '6f1c2b0e-3d4a-4b5c-8d6e-7f8091a2b3c4';
		$incoming['rows'] = ['projects' => [['uuid' => $uuid, 'cells' => ['name' => 'Apollo']]]];
		$this->rowSleeveMapper->method('findByUuids')->willReturn([]);
		$this->rowSleeveMapper->expects($this->once())->method('insertImported')->with($this->anything(), $uuid)->willReturnCallback(static function (\OCA\Tables\Db\RowSleeve $sleeve): \OCA\Tables\Db\RowSleeve {
			$sleeve->setId(61);
			return $sleeve;
		});
		$this->rowService->method('updateSet')->willReturn(new \OCA\Tables\Db\Row2());

		$this->assertSame(['inserted' => 1, 'kept' => 0, 'unresolved' => []], $this->service->import(1, $incoming, 'alice')['rows']);
	}

	public function testARowUuidThatIsNotAUuidIsABadRequestNamingTheRow(): void {
		$incoming = $this->example;
		$incoming['rows'] = ['projects' => [['uuid' => 'not-a-uuid', 'cells' => []]]];
		$this->rowSleeveMapper->expects($this->never())->method('insertImported');

		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage('/rows/projects/0/uuid: does not match');
		$this->service->import(1, $incoming, 'alice');
	}

	public function testASettingsPageAndTheSettingsAreImported(): void {
		$incoming = $this->example;
		$settings = ['schema' => ['type' => 'object', 'properties' => ['maxOpen' => ['type' => 'integer', 'maximum' => 50]]], 'values' => ['maxOpen' => 10]];
		$incoming['application']['settings'] = $settings;
		$incoming['pages'][] = ['slug' => 'settings', 'type' => 'settings', 'title' => 'Settings', 'icon' => null, 'description' => null, 'widgets' => []];
		$this->contextService->method('findById')->willReturn(new \OCA\Tables\Db\Application());
		$this->settingsService->expects($this->exactly(2))->method('validateImport')->with($settings);
		$this->settingsService->expects($this->once())->method('import')->with(1, $settings, 'alice');
		$this->pageService->expects($this->once())->method('createGridPage')->with(1, 'Settings', 'settings', null, null, 'settings')->willReturn(['id' => 14, 'version' => 1]);
		$this->pageService->expects($this->once())->method('update')->with(1, 14, 'Settings', null, '', '', null, 1, null, null)->willReturn([]);

		$this->assertSame('create', array_column($this->service->preview(1, $incoming, 'alice')['pages'], 'action', 'slug')['settings']);
		$this->service->import(1, $incoming, 'alice');
	}

	public function testInvalidSettingsAreRefusedByThePreview(): void {
		$incoming = $this->example;
		$incoming['application']['settings'] = ['schema' => ['type' => 'array'], 'values' => []];
		$this->settingsService->method('validateImport')->willThrowException(new BadRequestError('The settings schema must describe an object'));

		$this->expectException(BadRequestError::class);
		$this->service->previewNew($incoming);
	}

	public function testAPageTypeThatCannotBeCreatedOrASecondSettingsPageIsRefusedByThePreview(): void {
		$incoming = $this->example;
		$incoming['pages'][] = ['slug' => 'settings', 'type' => 'settings', 'title' => 'Settings', 'icon' => null, 'description' => null, 'widgets' => []];
		$incoming['pages'][] = ['slug' => 'more_settings', 'type' => 'settings', 'title' => 'More', 'icon' => null, 'description' => null, 'widgets' => []];
		$incoming['pages'][] = ['slug' => 'calendar', 'type' => 'calendar', 'title' => 'Calendar', 'icon' => null, 'description' => null, 'widgets' => []];

		$pages = array_column($this->service->preview(1, $incoming, 'alice')['pages'], null, 'slug');

		$this->assertSame('create', $pages['settings']['action']);
		$this->assertSame(['refuse', 'an application has at most one settings page.'], [$pages['more_settings']['action'], $pages['more_settings']['reason']]);
		$this->assertSame('refuse', $pages['calendar']['action']);
		$this->db->expects($this->never())->method('beginTransaction');
		$this->expectException(BadRequestError::class);
		$this->service->import(1, $incoming, 'alice');
	}

	public function testADetailPageTakesItsSidebarWithColumnsAsIds(): void {
		$incoming = $this->example;
		$sidebar = [['tab' => 'relations', 'visible' => true, 'columns' => ['client', 'gone']], ['tab' => 'files', 'visible' => false, 'columns' => []]];
		$incoming['pages'][] = ['slug' => 'project', 'type' => 'detail', 'title' => 'Project', 'icon' => null, 'description' => null, 'source' => ['table' => 'projects'], 'sidebar' => $sidebar, 'widgets' => []];
		$context = new \OCA\Tables\Db\Application();
		$context->setNodes([50 => ['node_type' => AppInfo::NODE_TYPE_TABLE, 'node_id' => 100]]);
		$this->contextService->method('findById')->willReturn($context);
		$this->pageService->method('createDetailPage')->willReturn(['id' => 13, 'version' => 1]);
		$this->sidebarService->expects($this->once())->method('save')->with(1, 13, [['tab' => 'relations', 'visible' => true, 'columnIds' => [1001]], ['tab' => 'files', 'visible' => false, 'columnIds' => []]], 'alice');

		$this->service->import(1, $incoming, 'alice');
	}

	/**
	 * A list page as the manifest export gives it: on the view of a table, with list settings
	 * that name a column the view does not show and one the table does not have.
	 *
	 * @return array<string, mixed>
	 */
	private static function listPage(): array {
		return ['slug' => 'open_list', 'type' => 'list', 'title' => 'Open projects', 'icon' => null, 'description' => null, 'source' => ['table' => 'projects', 'view' => 'open_projects'],
			'listSettings' => ['columns' => ['budget', 'name', 'client'], 'sort' => [['column' => 'budget', 'mode' => 'DESC'], ['column' => 'gone', 'mode' => 'ASC']], 'quickFilters' => ['name'], 'opensDetail' => false], 'widgets' => []];
	}

	public function testAListPageRoundTripsThroughTheManifestAndTheArchiveLayoutWithItsViewAndListSettings(): void {
		$incoming = $this->example;
		$incoming['pages'][] = self::listPage();
		$parts = \OCA\Tables\Service\ApplicationArchiveLayout::split($incoming);
		$tables = [];
		foreach ($parts as $path => $part) {
			if (str_starts_with($path, \OCA\Tables\Service\ApplicationArchiveLayout::TABLES_DIRECTORY)) {
				$tables[(string)$part['slug']] = $part;
			}
		}
		$fromArchive = \OCA\Tables\Service\ApplicationArchiveLayout::join($parts[\OCA\Tables\Service\ApplicationArchiveLayout::METADATA_PATH], $tables, $parts[\OCA\Tables\Service\ApplicationArchiveLayout::PAGES_PATH]);
		$context = new \OCA\Tables\Db\Application();
		$context->setNodes([50 => ['node_type' => AppInfo::NODE_TYPE_TABLE, 'node_id' => 100], 51 => ['node_type' => AppInfo::NODE_TYPE_VIEW, 'node_id' => 200]]);
		$this->contextService->method('findById')->willReturn($context);
		$this->pageService->expects($this->once())->method('createListPage')->with(1, 'Open projects', 51, 'open_list', null, null)->willReturn(['id' => 15, 'version' => 1]);
		$this->pageService->expects($this->once())->method('update')->with(1, 15, 'Open projects', null, '', '', null, 1, 51, null)->willReturn([]);
		$this->pageListService->expects($this->once())->method('setListSettings')
			->with(1, 15, ['columns' => [1002, 1000], 'sort' => [['columnId' => 1002, 'mode' => 'DESC']], 'quickFilters' => [1000], 'opensDetail' => false], 'alice')
			->willReturn([]);

		$result = $this->service->import(1, $fromArchive, 'alice');

		$this->assertSame(['client', 'gone'], array_column($result['plan']['pages'], null, 'slug')['open_list']['droppedColumns']);
	}

	public function testTheDryRunNamesTheColumnsAListPageLosesAndSavesNothing(): void {
		$incoming = $this->example;
		$incoming['pages'][] = self::listPage();
		$this->pageService->expects($this->never())->method('createListPage');
		$this->pageListService->expects($this->never())->method('setListSettings');

		$page = array_column($this->service->preview(1, $incoming, 'alice')['pages'], null, 'slug')['open_list'];

		$this->assertSame(['slug' => 'open_list', 'action' => 'create', 'changed' => [], 'droppedColumns' => ['client', 'gone']], $page);
	}

	public function testAListPageOfAnOlderManifestKeepsItsStoredListSettings(): void {
		$incoming = $this->example;
		$page = self::listPage();
		unset($page['listSettings']);
		$incoming['pages'][] = $page;
		$context = new \OCA\Tables\Db\Application();
		$context->setNodes([51 => ['node_type' => AppInfo::NODE_TYPE_VIEW, 'node_id' => 200]]);
		$this->contextService->method('findById')->willReturn($context);
		$this->pageService->method('createListPage')->willReturn(['id' => 15, 'version' => 1]);
		$this->pageListService->expects($this->never())->method('setListSettings');

		$this->service->import(1, $incoming, 'alice');
	}

	public function testImportCreatesARoadmapPageWithItsFeaturesAndRoadmap(): void {
		$settings = ['features' => [['title' => 'Search', 'description' => 'Find a row']], 'roadmap' => [['title' => 'Export', 'description' => '', 'status' => 'done']]];
		$incoming = $this->example;
		$incoming['pages'][] = ['slug' => 'plans', 'type' => 'roadmap', 'title' => 'Plans', 'icon' => null, 'description' => null, 'settings' => $settings, 'widgets' => []];
		$this->contextService->method('findById')->willReturn(new \OCA\Tables\Db\Application());
		$this->pageService->expects($this->once())->method('createRoadmapPage')->with(1, 'Plans', 'plans', null, null, $settings)->willReturn(['id' => 16, 'version' => 1]);
		$this->pageService->expects($this->once())->method('update')->with(1, 16, 'Plans', null, '', '', [], 1, null, null, $settings)->willReturn([]);

		$this->service->import(1, $incoming, 'alice');
	}

	public function testThePreviewOfANewApplicationComparesTheStartPageAsTheImportDoes(): void {
		$incoming = $this->example;
		$incoming['pages'][0] = ['slug' => 'dashboard', 'type' => 'startpage', 'title' => null, 'icon' => null, 'description' => null, 'widgets' => []];
		$incoming['menu'][0]['target'] = ['page' => 'dashboard'];

		$pages = array_column($this->service->previewNew($incoming)['pages'], null, 'slug');

		$this->assertSame(['slug' => 'dashboard', 'action' => 'keep', 'changed' => []], $pages['dashboard']);
	}

	public function testAReaderCannotImportRows(): void {
		$incoming = $this->example;
		$incoming['rows'] = ['projects' => [['uuid' => '01890a5d-ac96-774b-bcce-b302099a8001', 'cells' => ['name' => 'x']]]];
		$this->rowSleeveMapper->expects($this->never())->method('insertImported');
		$this->db->expects($this->once())->method('rollBack');

		$this->expectException(\OCA\Tables\Errors\PermissionError::class);
		$this->service->import(1, $incoming, 'reader');
	}

	public function testRowsForATableTheManifestDoesNotCarryAreABadRequest(): void {
		$incoming = $this->example;
		$incoming['rows'] = ['clients_contacts' => [['uuid' => '01890a5d-ac96-774b-bcce-b302099a8001', 'cells' => []]]];
		$this->rowService->expects($this->never())->method('create');
		$this->db->expects($this->once())->method('rollBack');

		$this->expectException(BadRequestError::class);
		$this->service->import(1, $incoming, 'alice');
	}

	public function testAReorderedMenuPlansAPositionChange(): void {
		$incoming = $this->example;
		$incoming['menu'] = [$incoming['menu'][0], $incoming['menu'][3], $incoming['menu'][1], ['parent' => 2] + $incoming['menu'][2]];

		$plan = $this->service->preview(1, $incoming, 'alice');

		$this->assertSame([
			[['page' => 'home'], 'keep', []],
			[['page' => 'client_report'], 'change', ['position']],
			[['table' => 'projects'], 'change', ['position']],
			[['table' => 'projects', 'view' => 'open_projects'], 'change', ['position']],
		], array_map(static fn (array $item): array => [$item['target'], $item['action'], $item['changed']], $plan['menu']));
	}

	public function testAMovedParentPlansAParentChange(): void {
		$incoming = $this->example;
		$incoming['menu'][2]['parent'] = null;

		$plan = $this->service->preview(1, $incoming, 'alice');

		$this->assertSame(['change', ['parent']], [$plan['menu'][2]['action'], $plan['menu'][2]['changed']]);
		$this->assertSame(['keep', 'keep', 'keep'], [$plan['menu'][0]['action'], $plan['menu'][1]['action'], $plan['menu'][3]['action']]);
	}

	public function testAnItemOnlyTheManifestHasDoesNotMoveTheOthers(): void {
		$incoming = $this->example;
		array_unshift($incoming['menu'], ['parent' => null, 'title' => 'Board', 'icon' => null, 'description' => null, 'target' => ['page' => 'board']]);
		$incoming['menu'][3]['parent'] = 2;

		$plan = $this->service->preview(1, $incoming, 'alice');

		$this->assertSame(['create', 'keep', 'keep', 'keep', 'keep'], array_column($plan['menu'], 'action'));
	}

	public function testAReorderedMenuIsSavedInTheManifestsOrder(): void {
		$incoming = $this->example;
		$incoming['menu'] = [$incoming['menu'][0], $incoming['menu'][3], $incoming['menu'][1], ['parent' => 2] + $incoming['menu'][2]];
		$this->contextService->method('findById')->willReturn(new \OCA\Tables\Db\Application());
		$received = null;
		$this->menuService->expects($this->once())->method('import')->willReturnCallback(function ($ctx, array $exported) use (&$received) {
			$received = $exported;
			return [];
		});

		$this->service->import(1, $incoming, 'alice');

		$this->assertSame([['page' => 'home'], ['page' => 'client_report'], ['table' => 'projects'], ['view' => 'projects/open_projects']], array_column($received, 'target'));
		$this->assertSame([null, null, null, 2], array_column($received, 'parent'));
	}

	public function testAMenuItemLimitedToGroupsStaysLimited(): void {
		$incoming = $this->example;
		$incoming['menu'][3]['groups'] = ['casework'];
		$this->contextService->method('findById')->willReturn(new \OCA\Tables\Db\Application());
		$received = null;
		$this->menuService->expects($this->once())->method('import')->willReturnCallback(function ($ctx, array $exported) use (&$received) {
			$received = $exported;
			return [];
		});

		$plan = $this->service->preview(1, $incoming, 'alice');
		$this->service->import(1, $incoming, 'alice');

		$this->assertSame(['target' => ['page' => 'client_report'], 'action' => 'change', 'changed' => ['groups']], $plan['menu'][3]);
		$this->assertSame(['casework'], $received[3]['groups']);
		$this->assertArrayNotHasKey('groups', $received[0]);
	}

	public function testAnUnchangedMenuIsNotSaved(): void {
		$this->contextService->method('findById')->willReturn(new \OCA\Tables\Db\Application());
		$this->menuService->expects($this->never())->method('import');

		$result = $this->service->import(1, $this->example, 'alice');

		$this->assertSame([], $result['menuSkipped']);
	}

	public function testAMenuItemOnACreatedPageGetsThatPagesId(): void {
		$incoming = $this->example;
		$incoming['pages'][] = ['slug' => 'board', 'type' => 'grid', 'title' => 'Board', 'icon' => null, 'description' => null, 'widgets' => []];
		$incoming['menu'][] = ['parent' => null, 'title' => 'Board', 'icon' => null, 'description' => null, 'target' => ['page' => 'board']];
		$this->contextService->method('findById')->willReturn(new \OCA\Tables\Db\Application());
		$this->pageService->method('createGridPage')->willReturn(['id' => 12, 'version' => 1]);
		$pageId = null;
		$this->menuService->expects($this->once())->method('import')->willReturnCallback(function ($ctx, array $exported, \Closure $nodeRelIdOf, \Closure $pageIdOf) use (&$pageId) {
			$pageId = $pageIdOf('board');
			return [];
		});

		$this->service->import(1, $incoming, 'alice');

		$this->assertSame(12, $pageId);
	}

	/**
	 * @return array<string, mixed> what a view update sets, by parameter name
	 */
	private static function details(ViewUpdateInput $input): array {
		$details = [];
		foreach ($input->updateDetail() as $key => $value) {
			$details[$key->value] = $value instanceof \JsonSerializable ? $value->jsonSerialize() : (is_object($value) ? (string)$value : $value);
		}
		return $details;
	}

	/**
	 * @return list<string>
	 */
	private static function actions(array $plan): array {
		$actions = [];
		foreach ($plan['tables'] as $table) {
			$actions[] = $table['action'];
			array_push($actions, ...array_column($table['columns'], 'action'), ...array_column($table['views'], 'action'));
		}
		array_push($actions, ...array_column($plan['pages'], 'action'), ...array_column($plan['menu'], 'action'));
		return $actions;
	}
}
