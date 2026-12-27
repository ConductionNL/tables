<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Service;

use OCA\Tables\AppInfo\Application;
use OCA\Tables\Db\Column;
use OCA\Tables\Db\ColumnMapper;
use OCA\Tables\Db\Context;
use OCA\Tables\Db\ContextMapper;
use OCA\Tables\Db\Table;
use OCA\Tables\Db\TableMapper;
use OCA\Tables\Db\View;
use OCA\Tables\Db\ViewMapper;
use OCA\Tables\Errors\PermissionError;
use OCA\Tables\Service\ContextService;
use OCA\Tables\Service\ManifestService;
use OCA\Tables\Service\ManifestValidator;
use OCA\Tables\Service\MenuService;
use OCA\Tables\Service\PermissionsService;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class ManifestServiceTest extends TestCase {
	private const OWNER = 'alice';
	private const FIXTURE = __DIR__ . '/../res/manifest/example-application.json';

	private ContextMapper&MockObject $contextMapper;
	private PermissionsService&MockObject $permissions;
	private ContextService&MockObject $contextService;
	private MenuService&MockObject $menuService;
	private ManifestService $service;
	private Context $context;

	/** @var array<int, Table> */
	private array $tables = [];
	/** @var array<int, View> */
	private array $views = [];
	/** @var array<int, list<Column>> */
	private array $columns = [];
	/** @var array<int, true> */
	private array $unreadableTables = [];

	protected function setUp(): void {
		$this->tables = [
			100 => self::table(100, 'Projects', self::OWNER, 'uuid-t-100'),
			101 => self::table(101, 'Clients & contacts', 'bob', 'uuid-t-101'),
			102 => self::table(102, 'Secret', 'carol', 'uuid-t-102'),
		];
		$this->views = [
			200 => self::view(200, 100, 'Open projects', 'open_projects', 'uuid-v-200',
				columns: [1000, 1002, -1],
				sort: [['columnId' => 1002, 'mode' => 'DESC']],
				filter: [[['columnId' => 1002, 'operator' => 'is-greater-than', 'value' => 10]]]),
			201 => self::view(201, 100, 'Hidden', 'hidden', 'uuid-v-201'),
		];
		$this->columns = [
			100 => [
				self::column(1000, 100, 'Name', 'name', Column::TYPE_TEXT, 'line', ['textMaxLength' => 120]),
				self::column(1001, 100, 'Client', null, Column::TYPE_RELATION, '', [], [Column::RELATION_TYPE => 'table', Column::RELATION_TARGET_ID => 101, Column::RELATION_LABEL_COLUMN => 1100]),
				self::column(1002, 100, 'Budget', 'budget', Column::TYPE_NUMBER, '', ['numberDecimals' => 2, 'numberPrefix' => 'EUR ']),
			],
			101 => [
				self::column(1100, 101, 'Company', 'column_1100', Column::TYPE_TEXT, 'line'),
			],
		];
		$this->unreadableTables = [102 => true];

		$this->context = new Context();
		$this->context->setId(1);
		$this->context->setName('Projects CRM');
		$this->context->setIcon('folder');
		$this->context->setDescription('Tracks projects and clients');
		$this->context->setOwnerId(self::OWNER);
		$this->context->setNodes([
			10 => ['id' => 10, 'node_id' => 100, 'node_type' => Application::NODE_TYPE_TABLE, 'permissions' => 31],
			11 => ['id' => 11, 'node_id' => 200, 'node_type' => Application::NODE_TYPE_VIEW, 'permissions' => 1],
			12 => ['id' => 12, 'node_id' => 101, 'node_type' => Application::NODE_TYPE_TABLE, 'permissions' => 1],
			13 => ['id' => 13, 'node_id' => 102, 'node_type' => Application::NODE_TYPE_TABLE, 'permissions' => 1],
		]);

		$this->context->setPages([
			5 => ['id' => 5, 'page_type' => 'grid', 'slug' => 'home', 'title' => 'Home', 'icon' => 'home', 'description' => null, 'content' => []],
			6 => ['id' => 6, 'page_type' => 'grid', 'slug' => 'page_6', 'title' => 'Client report', 'icon' => null, 'description' => null, 'content' => []],
		]);

		$this->contextMapper = $this->createMock(ContextMapper::class);
		$this->contextMapper->method('findById')->willReturn($this->context);

		$tableMapper = $this->createMock(TableMapper::class);
		$tableMapper->method('find')->willReturnCallback(fn (int $id): Table => $this->tables[$id]);
		$viewMapper = $this->createMock(ViewMapper::class);
		$viewMapper->method('find')->willReturnCallback(fn (int $id): View => $this->views[$id]);
		$viewMapper->method('findAll')->willReturnCallback(fn (?int $tableId): array => array_values(array_filter($this->views, static fn (View $v): bool => $v->getTableId() === $tableId)));
		$columnMapper = $this->createMock(ColumnMapper::class);
		$columnMapper->method('findAllByTable')->willReturnCallback(fn (int $tableId): array => $this->columns[$tableId] ?? []);

		$this->permissions = $this->createMock(PermissionsService::class);
		$this->permissions->method('canManageContext')->willReturn(true);
		$this->permissions->method('canReadTable')->willReturnCallback(fn (Table $t): bool => !isset($this->unreadableTables[$t->getId()]));
		$this->permissions->method('canReadColumnsByViewId')->willReturnCallback(static fn (int $viewId): bool => $viewId !== 201);

		$this->contextService = $this->createMock(ContextService::class);
		$this->contextService->method('getPagesWithWidgets')->willReturn([
			5 => [
				'id' => 5, 'page_type' => 'grid', 'slug' => 'home', 'title' => 'Home', 'icon' => 'home', 'description' => null,
				'widgets' => [
					['id' => 50, 'type' => 'tabs', 'title' => 'Overview', 'icon' => null, 'description' => null, 'gridX' => 0, 'gridY' => 0, 'gridWidth' => 12, 'gridHeight' => 6, 'settings' => ['tabs' => ['Open', 'All']], 'source' => null, 'parentId' => null, 'parentTab' => null],
					['id' => 51, 'type' => 'data', 'title' => 'Open', 'icon' => null, 'description' => null, 'gridX' => 0, 'gridY' => 0, 'gridWidth' => 12, 'gridHeight' => 4, 'settings' => new \stdClass(), 'source' => ['nodeRelId' => 11], 'parentId' => 50, 'parentTab' => 'Open'],
					['id' => 52, 'type' => 'data', 'title' => 'Secret', 'icon' => null, 'description' => null, 'gridX' => 0, 'gridY' => 6, 'gridWidth' => 6, 'gridHeight' => 4, 'settings' => new \stdClass(), 'source' => ['nodeRelId' => 13], 'parentId' => null, 'parentTab' => null],
				],
			],
			6 => ['id' => 6, 'page_type' => 'grid', 'slug' => 'page_6', 'title' => 'Client report', 'icon' => null, 'description' => null, 'widgets' => []],
		]);

		$this->menuService = $this->createMock(MenuService::class);
		$this->menuService->method('export')->willReturn([
			['parent' => null, 'title' => 'Start', 'displayTitle' => 'Start', 'icon' => null, 'description' => null, 'target' => ['page' => 'home']],
			['parent' => null, 'title' => null, 'displayTitle' => 'Projects', 'icon' => null, 'description' => null, 'target' => ['table' => 'uuid-t-100']],
			['parent' => 1, 'title' => 'Open', 'displayTitle' => 'Open', 'icon' => null, 'description' => null, 'target' => ['view' => 'uuid-v-200']],
			['parent' => null, 'title' => null, 'displayTitle' => 'Client report', 'icon' => null, 'description' => null, 'target' => ['page' => 'page_6']],
			['parent' => null, 'title' => 'Secret', 'displayTitle' => 'Secret', 'icon' => null, 'description' => null, 'target' => ['table' => 'uuid-t-102']],
		]);

		$this->service = new ManifestService($this->contextMapper, $tableMapper, $viewMapper, $columnMapper, $this->permissions, $this->contextService, $this->menuService, new ManifestValidator());
	}

	public function testExportMatchesTheExampleFixture(): void {
		$manifest = json_decode(json_encode($this->service->export(1, self::OWNER), JSON_THROW_ON_ERROR), true);

		$this->assertSame(json_decode((string)file_get_contents(self::FIXTURE), true), $manifest);
	}

	public function testExampleFixtureValidatesAgainstTheSchema(): void {
		$fixture = json_decode((string)file_get_contents(self::FIXTURE), true);

		$this->assertSame([], (new ManifestValidator())->validate($fixture, $this->service->schema()));
	}

	public function testExportCarriesItsFormatVersion(): void {
		$manifest = $this->service->export(1, self::OWNER);

		$this->assertSame(ManifestService::FORMAT, $manifest['format']);
		$this->assertSame(1, $manifest['formatVersion']);
	}

	public function testExportNamesNothingByDatabaseId(): void {
		$json = json_encode($this->service->export(1, self::OWNER), JSON_THROW_ON_ERROR);

		$this->assertStringNotContainsString('"id"', $json);
		$this->assertStringNotContainsString('nodeRelId', $json);
		$this->assertStringNotContainsString('uuid', $json);
		$this->assertStringNotContainsString('page_6', $json);
		$this->assertStringNotContainsString('column_1100', $json);
		foreach (['100', '101', '200', '1000', '1100'] as $id) {
			$this->assertDoesNotMatchRegularExpression('/[:\[,]' . $id . '[,\]}]/', $json, 'database id ' . $id . ' leaked');
		}
	}

	public function testRelationNamesItsTargetTableAndLabelColumn(): void {
		$manifest = $this->service->export(1, self::OWNER);
		$client = $manifest['tables'][0]['columns'][1];

		$this->assertSame('client', $client['technicalName']);
		$this->assertSame(['type' => 'table', 'target' => ['table' => 'clients-contacts'], 'labelColumn' => 'company'], $client['relation']);
	}

	public function testAFileColumnIsExported(): void {
		$this->columns[100][] = self::column(1003, 100, 'Plan', 'plan', Column::TYPE_FILE, '');

		$manifest = $this->service->export(1, self::OWNER);
		$plan = $manifest['tables'][0]['columns'][3];

		$this->assertSame('plan', $plan['technicalName']);
		$this->assertSame('file', $plan['type']);
		$this->assertArrayNotHasKey('relation', $plan);
	}

	public function testAJsonColumnCarriesItsSchemaAndAFileColumnItsAcceptedTypes(): void {
		$schema = ['type' => 'object', 'required' => ['size'], 'properties' => ['size' => ['type' => 'integer']]];
		$this->columns[100][] = self::column(1004, 100, 'Specs', 'specs', Column::TYPE_JSON, '', [], ['jsonSchema' => $schema, 'other' => 'left out']);
		$this->columns[100][] = self::column(1005, 100, 'Photo', 'photo', Column::TYPE_FILE, '', [], ['acceptedMimeTypes' => ['image/*']]);
		$this->columns[100][] = self::column(1006, 100, 'Raw', 'raw', Column::TYPE_JSON, '');

		$columns = array_column($this->service->export(1, self::OWNER)['tables'][0]['columns'], null, 'technicalName');

		$this->assertEquals((object)['jsonSchema' => $schema], $columns['specs']['settings']);
		$this->assertEquals((object)['acceptedMimeTypes' => ['image/*']], $columns['photo']['settings']);
		$this->assertEquals((object)[], $columns['raw']['settings']);
	}

	public function testUniqueIsLeftOutWhenItIsOff(): void {
		$this->columns[100][] = self::column(1007, 100, 'Code', 'code', Column::TYPE_TEXT, 'line', ['textUnique' => false]);
		$this->columns[100][] = self::column(1008, 100, 'Key', 'key', Column::TYPE_TEXT, 'line', ['textUnique' => true]);

		$columns = array_column($this->service->export(1, self::OWNER)['tables'][0]['columns'], null, 'technicalName');

		$this->assertEquals((object)[], $columns['code']['settings']);
		$this->assertEquals((object)['textUnique' => true], $columns['key']['settings']);
	}

	public function testATableOwnedBySomeoneElseIsADependency(): void {
		$manifest = $this->service->export(1, self::OWNER);

		$this->assertSame(['projects'], array_column($manifest['tables'], 'slug'));
		$this->assertSame([['slug' => 'clients-contacts', 'title' => 'Clients & contacts']], $manifest['dependencies']);
	}

	public function testUnreadableTablesAndViewsAreLeftOut(): void {
		$manifest = $this->service->export(1, self::OWNER);
		$json = json_encode($manifest, JSON_THROW_ON_ERROR);

		$this->assertStringNotContainsString('secret', $json);
		$this->assertSame(['open_projects'], array_column($manifest['tables'][0]['views'], 'technicalName'));
		$this->assertCount(2, $manifest['pages'][0]['widgets']);
		$this->assertCount(4, $manifest['menu']);
	}

	public function testAUserWhoMayNotManageCannotExport(): void {
		$permissions = $this->createMock(PermissionsService::class);
		$permissions->method('canManageContext')->willReturn(false);
		$service = new ManifestService($this->contextMapper, $this->createMock(TableMapper::class), $this->createMock(ViewMapper::class), $this->createMock(ColumnMapper::class), $permissions, $this->contextService, $this->menuService, new ManifestValidator());

		$this->expectException(PermissionError::class);
		$service->export(1, 'reader');
	}

	public function testAutomaticNamesThatCarryTheIdAreReplaced(): void {
		$manifest = $this->service->export(1, self::OWNER);

		$this->assertSame('company', $manifest['tables'][0]['columns'][1]['relation']['labelColumn']);
		$this->assertSame(['home', 'client_report'], array_column($manifest['pages'], 'slug'));
		$this->assertSame(['page' => 'client_report'], $manifest['menu'][3]['target']);
	}

	public function testAStoredTableSlugIsExportedAndRelationsNameIt(): void {
		$nodes = $this->context->getNodes();
		$nodes[10]['slug'] = 'work';
		$this->context->setNodes($nodes);

		$manifest = $this->service->export(1, self::OWNER);

		$this->assertSame(['work'], array_column($manifest['tables'], 'slug'));
		$this->assertSame('work', $manifest['nodes'][0]['table']);
		$this->assertSame([['slug' => 'clients-contacts', 'title' => 'Clients & contacts']], $manifest['dependencies']);
	}

	public function testAStoredSlugWinsOverATitleThatDerivesTheSameSlug(): void {
		$first = new Table();
		$first->setTitle('Projects');
		$second = new Table();
		$second->setTitle('Archive');
		$third = new Table();
		$third->setTitle('Notes');
		$nodes = [
			1 => ['id' => 1, 'node_id' => 7, 'node_type' => Application::NODE_TYPE_TABLE, 'permissions' => 1],
			2 => ['id' => 2, 'node_id' => 8, 'node_type' => Application::NODE_TYPE_TABLE, 'permissions' => 1, 'slug' => 'projects'],
			3 => ['id' => 3, 'node_id' => 9, 'node_type' => Application::NODE_TYPE_TABLE, 'permissions' => 1, 'slug' => null],
		];

		$this->assertSame(
			[7 => 'projects-2', 8 => 'projects', 9 => 'notes'],
			ManifestService::tableSlugs($nodes, [7 => $first, 8 => $second, 9 => $third]),
		);
	}

	public function testAStoredSlugOfAViewNodeOrAnUnreadableTableIsIgnored(): void {
		$table = new Table();
		$table->setTitle('Projects');
		$nodes = [
			1 => ['id' => 1, 'node_id' => 7, 'node_type' => Application::NODE_TYPE_VIEW, 'permissions' => 1, 'slug' => 'open'],
			2 => ['id' => 2, 'node_id' => 99, 'node_type' => Application::NODE_TYPE_TABLE, 'permissions' => 1, 'slug' => 'hidden'],
		];

		$this->assertSame([7 => 'projects'], ManifestService::tableSlugs($nodes, [7 => $table]));
	}

	public function testSlugsAreUniqueAndStartWithALetter(): void {
		$this->assertSame(
			['a' => 'projects', 'b' => 'projects-2', 'c' => 'table-2026', 'd' => 'table', 'e' => 'cafe-creme'],
			ManifestService::uniqueSlugs(['a' => 'Projects', 'b' => 'projects!', 'c' => '2026', 'd' => '', 'e' => 'Café crème'], 'table'),
		);
		$this->assertSame('first_name', ManifestService::slugify('First name', 'column', '_'));
	}

	private static function table(int $id, string $title, string $owner, string $uuid): Table {
		$table = new Table();
		$table->setId($id);
		$table->setTitle($title);
		$table->setOwnership($owner);
		$table->setUuid($uuid);
		$table->setEmoji(null);
		$table->setDescription('');
		return $table;
	}

	private static function view(int $id, int $tableId, string $title, string $technicalName, string $uuid, array $columns = [], array $sort = [], array $filter = []): View {
		$view = new View();
		$view->setId($id);
		$view->setTableId($tableId);
		$view->setTitle($title);
		$view->setTechnicalName($technicalName);
		$view->setUuid($uuid);
		$view->setColumns(json_encode($columns));
		$view->setSort(json_encode($sort));
		$view->setFilter(json_encode($filter));
		return $view;
	}

	private static function column(int $id, int $tableId, string $title, ?string $technicalName, string $type, string $subtype, array $fields = [], array $custom = []): Column {
		$column = new Column();
		$column->setId($id);
		$column->setTableId($tableId);
		$column->setTitle($title);
		$column->setTechnicalName($technicalName);
		$column->setType($type);
		$column->setSubtype($subtype);
		$column->setMandatory(false);
		$column->setDescription('');
		foreach ($fields as $key => $value) {
			$column->{'set' . ucfirst($key)}($value);
		}
		$column->setCustomSettings($custom === [] ? null : json_encode($custom));
		return $column;
	}
}
