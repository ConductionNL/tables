<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Service;

use OCA\Tables\AppInfo\Application as AppInfo;
use OCA\Tables\Db\Application;
use OCA\Tables\Db\ApplicationMapper;
use OCA\Tables\Db\Column;
use OCA\Tables\Db\ColumnMapper;
use OCA\Tables\Db\PageMapper;
use OCA\Tables\Db\Table;
use OCA\Tables\Db\TableMapper;
use OCA\Tables\Db\View;
use OCA\Tables\Db\ViewMapper;
use OCA\Tables\Errors\PermissionError;
use OCA\Tables\Service\ApplicationService;
use OCA\Tables\Service\GridWidgetTypes;
use OCA\Tables\Service\ManifestService;
use OCA\Tables\Service\ManifestValidator;
use OCA\Tables\Service\MenuService;
use OCA\Tables\Service\PermissionsService;
use OCP\IL10N;
use OCP\Security\ISecureRandom;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class ManifestServiceTest extends TestCase {
	private \OCA\Tables\Service\RowService&\PHPUnit\Framework\MockObject\MockObject $rowService;
	private \OCA\Tables\Service\RowObjectSerializer&\PHPUnit\Framework\MockObject\MockObject $rowSerializer;
	private \OCA\Tables\Db\RowSleeveMapper&\PHPUnit\Framework\MockObject\MockObject $rowSleeveMapper;
	private \OCA\Tables\Service\ApplicationSettingsService&\PHPUnit\Framework\MockObject\MockObject $settingsService;
	/** @var array{schema: array<string, mixed>, values: array<string, mixed>} */
	private array $settings = ['schema' => [], 'values' => []];
	private const OWNER = 'alice';
	private const FIXTURE = __DIR__ . '/../res/manifest/example-application.json';

	private ApplicationMapper&MockObject $contextMapper;
	private PermissionsService&MockObject $permissions;
	private ApplicationService&MockObject $contextService;
	private MenuService&MockObject $menuService;
	private ManifestService $service;
	private Application $context;

	/** @var array<int, Table> */
	private array $tables = [];
	/** @var array<int, View> */
	private array $views = [];
	/** @var array<int, list<Column>> */
	private array $columns = [];
	/** @var array<int, true> */
	private array $unreadableTables = [];
	/** @var array<int, array<string, mixed>> */
	private array $pagesWithWidgets = [];

	private PageMapper&MockObject $pageMapper;
	/** @var array<int, string> */
	private array $pageGroups = [];
	/** @var list<array<string, mixed>> */
	private array $menu = [];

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

		$this->context = new Application();
		$this->context->setId(1);
		$this->context->setName('Projects CRM');
		$this->context->setIcon('folder');
		$this->context->setDescription('Tracks projects and clients');
		$this->context->setOwnerId(self::OWNER);
		$this->context->setNodes([
			10 => ['id' => 10, 'node_id' => 100, 'node_type' => AppInfo::NODE_TYPE_TABLE, 'permissions' => 31],
			11 => ['id' => 11, 'node_id' => 200, 'node_type' => AppInfo::NODE_TYPE_VIEW, 'permissions' => 1],
			12 => ['id' => 12, 'node_id' => 101, 'node_type' => AppInfo::NODE_TYPE_TABLE, 'permissions' => 1],
			13 => ['id' => 13, 'node_id' => 102, 'node_type' => AppInfo::NODE_TYPE_TABLE, 'permissions' => 1],
		]);

		$this->context->setPages([
			5 => ['id' => 5, 'page_type' => 'grid', 'slug' => 'home', 'title' => 'Home', 'icon' => 'home', 'description' => null, 'content' => []],
			6 => ['id' => 6, 'page_type' => 'grid', 'slug' => 'page_6', 'title' => 'Client report', 'icon' => null, 'description' => null, 'content' => []],
		]);

		$this->contextMapper = $this->createMock(ApplicationMapper::class);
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

		$this->contextService = $this->createMock(ApplicationService::class);
		$this->pagesWithWidgets = [
			5 => [
				'id' => 5, 'page_type' => 'grid', 'slug' => 'home', 'title' => 'Home', 'icon' => 'home', 'description' => null,
				'widgets' => [
					['id' => 50, 'type' => 'tabs', 'title' => 'Overview', 'icon' => null, 'description' => null, 'gridX' => 0, 'gridY' => 0, 'gridWidth' => 12, 'gridHeight' => 6, 'settings' => ['tabs' => ['Open', 'All']], 'source' => null, 'parentId' => null, 'parentTab' => null],
					['id' => 51, 'type' => 'data', 'title' => 'Open', 'icon' => null, 'description' => null, 'gridX' => 0, 'gridY' => 0, 'gridWidth' => 12, 'gridHeight' => 4, 'settings' => new \stdClass(), 'source' => ['nodeRelId' => 11], 'parentId' => 50, 'parentTab' => 'Open'],
					['id' => 52, 'type' => 'data', 'title' => 'Secret', 'icon' => null, 'description' => null, 'gridX' => 0, 'gridY' => 6, 'gridWidth' => 6, 'gridHeight' => 4, 'settings' => new \stdClass(), 'source' => ['nodeRelId' => 13], 'parentId' => null, 'parentTab' => null],
				],
			],
			6 => ['id' => 6, 'page_type' => 'grid', 'slug' => 'page_6', 'title' => 'Client report', 'icon' => null, 'description' => null, 'widgets' => []],
		];
		$this->contextService->method('getPagesWithWidgets')->willReturnCallback(fn (): array => $this->pagesWithWidgets);

		$this->menuService = $this->createMock(MenuService::class);
		$this->rowService = $this->createMock(\OCA\Tables\Service\RowService::class);
		$this->rowSerializer = $this->createMock(\OCA\Tables\Service\RowObjectSerializer::class);
		$this->rowSleeveMapper = $this->createMock(\OCA\Tables\Db\RowSleeveMapper::class);
		$this->settingsService = $this->createMock(\OCA\Tables\Service\ApplicationSettingsService::class);
		$this->settingsService->method('export')->willReturnCallback(fn (): array => $this->settings);
		$this->menuService->method('export')->willReturnCallback(fn (): array => $this->menu);
		$this->pageMapper = $this->createMock(PageMapper::class);
		$this->pageMapper->method('findGroupsByContextId')->willReturnCallback(fn (): array => $this->pageGroups);
		$this->menu = [
			['parent' => null, 'title' => 'Start', 'displayTitle' => 'Start', 'icon' => null, 'description' => null, 'target' => ['page' => 'home']],
			['parent' => null, 'title' => null, 'displayTitle' => 'Projects', 'icon' => null, 'description' => null, 'target' => ['table' => 'uuid-t-100']],
			['parent' => 1, 'title' => 'Open', 'displayTitle' => 'Open', 'icon' => null, 'description' => null, 'target' => ['view' => 'uuid-v-200']],
			['parent' => null, 'title' => null, 'displayTitle' => 'Client report', 'icon' => null, 'description' => null, 'target' => ['page' => 'page_6']],
			['parent' => null, 'title' => 'Secret', 'displayTitle' => 'Secret', 'icon' => null, 'description' => null, 'target' => ['table' => 'uuid-t-102']],
		];

		$this->service = $this->buildService($tableMapper, $viewMapper, $columnMapper, $this->permissions);
	}

	/**
	 * The service under test with the mocks of setUp and the given mappers and permissions.
	 */
	private function buildService(TableMapper $tableMapper, ViewMapper $viewMapper, ColumnMapper $columnMapper, PermissionsService $permissions): ManifestService {
		return new ManifestService($this->contextMapper, $tableMapper, $viewMapper, $columnMapper, $permissions, $this->contextService, $this->menuService, new ManifestValidator(), $this->rowService, $this->rowSerializer, $this->rowSleeveMapper, $this->settingsService, new GridWidgetTypes($this->createMock(IL10N::class), $this->createMock(ISecureRandom::class)), $this->pageMapper);
	}

	public function testWithoutRowsTheManifestHasNone(): void {
		$this->rowService->expects($this->never())->method('findAllByTable');

		$this->assertArrayNotHasKey('rows', $this->service->export(1, self::OWNER));
	}

	public function testRowsOfAChosenTableGoAlongByUuidWithRelationsByRowUuid(): void {
		$columns = $this->columns[100];
		$row = new \OCA\Tables\Db\Row2();
		$row->setId(1);
		$row->setUuid('01890a5d-ac96-774b-bcce-b302099a8001');
		$row->setColumnsByAlias(['name' => $columns[0], 'client' => $columns[1], 'budget' => $columns[2]]);
		$row->setDataByAlias(['name' => ['value' => 'Apollo'], 'client' => ['value' => 7], 'budget' => ['value' => null]]);
		$this->rowService->expects($this->once())->method('findAllByTable')->with(100, self::OWNER)->willReturn([$row]);
		$this->rowSerializer->method('serializeAll')->willReturn([['@self' => ['id' => 1], 'name' => 'Apollo', 'client' => 7, 'budget' => null]]);
		$target = new \OCA\Tables\Db\RowSleeve();
		$target->setId(7);
		$target->setUuid('01890a5d-ac96-774b-bcce-b302099a8057');
		$this->rowSleeveMapper->expects($this->once())->method('findMultiple')->with([7])->willReturn([$target]);

		$manifest = $this->service->export(1, self::OWNER, ['projects']);

		$this->assertSame(['projects' => [['uuid' => '01890a5d-ac96-774b-bcce-b302099a8001', 'cells' => ['name' => 'Apollo', 'client' => '01890a5d-ac96-774b-bcce-b302099a8057']]]], $manifest['rows']);
	}

	public function testAMultiRelationCellGoesAlongAsTheUuidsOfItsTargets(): void {
		$follows = self::column(1003, 100, 'Follows', 'follows', Column::TYPE_RELATION, '', [], [Column::RELATION_TYPE => 'table', Column::RELATION_TARGET_ID => 100, Column::RELATION_LABEL_COLUMN => 1000, Column::RELATION_MULTIPLE_ITEMS => true]);
		$this->columns[100][] = $follows;
		$row = new \OCA\Tables\Db\Row2();
		$row->setId(1);
		$row->setUuid('01890a5d-ac96-774b-bcce-b302099a8001');
		$row->setColumnsByAlias(['follows' => $follows]);
		$row->setDataByAlias(['follows' => ['value' => [7, 8]]]);
		$this->rowService->method('findAllByTable')->willReturn([$row]);
		$this->rowSerializer->method('serializeAll')->willReturn([['follows' => [7, 8]]]);
		$targets = [];
		foreach ([7 => '01890a5d-ac96-774b-bcce-b302099a8057', 8 => '01890a5d-ac96-774b-bcce-b302099a8058'] as $id => $uuid) {
			$target = new \OCA\Tables\Db\RowSleeve();
			$target->setId($id);
			$target->setUuid($uuid);
			$targets[] = $target;
		}
		$this->rowSleeveMapper->expects($this->once())->method('findMultiple')->with([7, 8])->willReturn($targets);

		$manifest = $this->service->export(1, self::OWNER, ['projects']);

		$this->assertSame(['follows' => ['01890a5d-ac96-774b-bcce-b302099a8057', '01890a5d-ac96-774b-bcce-b302099a8058']], $manifest['rows']['projects'][0]['cells']);
	}

	public function testAContactCellGoesAlongAsTheContactUid(): void {
		$contact = self::column(1003, 100, 'Contact', 'contact', Column::TYPE_TEXT, Column::SUBTYPE_TEXT_CONTACT);
		$this->columns[100][] = $contact;
		$row = new \OCA\Tables\Db\Row2();
		$row->setId(1);
		$row->setUuid('01890a5d-ac96-774b-bcce-b302099a8001');
		$row->setColumnsByAlias(['contact' => $contact]);
		$row->setDataByAlias(['contact' => ['value' => 'uid-42']]);
		$this->rowService->method('findAllByTable')->willReturn([$row]);
		$this->rowSerializer->method('serializeAll')->willReturn([['contact' => ['uid' => 'uid-42', 'available' => true, 'displayName' => 'Ann', 'organisation' => null, 'email' => null]]]);

		$manifest = $this->service->export(1, self::OWNER, ['projects']);

		$this->assertSame(['contact' => 'uid-42'], $manifest['rows']['projects'][0]['cells']);
	}

	public function testTheSettingsOfTheApplicationGoAlong(): void {
		$this->settings = ['schema' => ['type' => 'object', 'properties' => ['maxOpen' => ['type' => 'integer']]], 'values' => ['maxOpen' => 5]];

		$manifest = json_decode(json_encode($this->service->export(1, self::OWNER), JSON_THROW_ON_ERROR), true);

		$this->assertSame($this->settings, $manifest['application']['settings']);
	}

	public function testAnApplicationWithoutSettingsCarriesNone(): void {
		$this->assertArrayNotHasKey('settings', $this->service->export(1, self::OWNER)['application']);
	}

	public function testADetailPageCarriesItsSidebarWithColumnsByTechnicalName(): void {
		$this->addBoundPages(['steps' => [['title' => null, 'columns' => [1000]]], 'afterSubmit' => 'confirm', 'confirmation' => null]);
		$this->pagesWithWidgets[7]['sidebar'] = [['tab' => 'relations', 'visible' => true, 'columnIds' => [1001, 9999]], ['tab' => 'activity', 'visible' => false, 'columnIds' => []]];

		$manifest = json_decode(json_encode($this->service->export(1, self::OWNER), JSON_THROW_ON_ERROR), true);
		$pages = array_column($manifest['pages'], null, 'slug');

		$this->assertSame([['tab' => 'relations', 'visible' => true, 'columns' => ['client']], ['tab' => 'activity', 'visible' => false, 'columns' => []]], $pages['project']['sidebar']);
		$this->assertArrayNotHasKey('sidebar', $pages['new_project']);
		$this->assertSame([], (new ManifestValidator())->validate($manifest, $this->service->schema()));
	}

	public function testAListPageCarriesItsViewAndItsListSettingsByTechnicalName(): void {
		$pages = $this->context->getPages();
		$pages[9] = ['id' => 9, 'page_type' => 'list', 'slug' => 'open_list', 'title' => 'Open projects', 'icon' => null, 'description' => null, 'node_rel_id' => 11, 'content' => [],
			'listSettings' => ['columns' => [1002, 1000], 'sort' => [['columnId' => 1002, 'mode' => 'DESC']], 'quickFilters' => [1000], 'opensDetail' => false]];
		$pages[10] = ['id' => 10, 'page_type' => 'list', 'slug' => 'all_projects', 'title' => 'All projects', 'icon' => null, 'description' => null, 'node_rel_id' => 10, 'content' => [], 'listSettings' => null];
		$this->context->setPages($pages);
		$this->pagesWithWidgets[9] = $pages[9] + ['widgets' => []];
		$this->pagesWithWidgets[10] = $pages[10] + ['widgets' => []];

		$manifest = json_decode(json_encode($this->service->export(1, self::OWNER), JSON_THROW_ON_ERROR), true);
		$exported = array_column($manifest['pages'], null, 'slug');

		$this->assertSame(['table' => 'projects', 'view' => 'open_projects'], $exported['open_list']['source']);
		$this->assertSame(['columns' => ['budget', 'name'], 'sort' => [['column' => 'budget', 'mode' => 'DESC']], 'quickFilters' => ['name'], 'opensDetail' => false], $exported['open_list']['listSettings']);
		$this->assertSame(['table' => 'projects'], $exported['all_projects']['source']);
		$this->assertNull($exported['all_projects']['listSettings']);
		$this->assertSame([], (new ManifestValidator())->validate($manifest, $this->service->schema()));
	}

	public function testARoadmapPageCarriesItsFeaturesAndRoadmap(): void {
		$settings = ['features' => [['title' => 'Search', 'description' => 'Find a row']], 'roadmap' => [['title' => 'Export', 'description' => '', 'status' => 'planned']]];
		$pages = $this->context->getPages();
		$pages[9] = ['id' => 9, 'page_type' => 'roadmap', 'slug' => 'plans', 'title' => 'Plans', 'icon' => null, 'description' => null, 'content' => [], 'settings' => $settings];
		$this->context->setPages($pages);
		$this->pagesWithWidgets[9] = $pages[9] + ['widgets' => []];

		$manifest = json_decode(json_encode($this->service->export(1, self::OWNER), JSON_THROW_ON_ERROR), true);
		$exported = array_column($manifest['pages'], null, 'slug');

		$this->assertSame($settings, $exported['plans']['settings']);
		$this->assertArrayNotHasKey('settings', $exported['home']);
		$this->assertSame([], (new ManifestValidator())->validate($manifest, $this->service->schema()));
	}

	public function testColumnsAreExportedInTheOrderOfTheTable(): void {
		$this->columns[100] = array_reverse($this->columns[100]);

		$this->assertSame(['name', 'client', 'budget'], array_column($this->service->export(1, self::OWNER)['tables'][0]['columns'], 'technicalName'));

		$this->tables[100]->setColumnOrder(json_encode([1002, 1000]));

		$this->assertSame(['budget', 'name', 'client'], array_column($this->service->export(1, self::OWNER)['tables'][0]['columns'], 'technicalName'));
	}

	public function testTheIdsNameEachColumnAsTheRowsApiDoes(): void {
		$ids = $this->service->exportWithIds(1, self::OWNER)['ids'];

		$this->assertSame(['name' => 'name', 'client' => 'column_1001', 'budget' => 'budget'], $ids['names']['projects']);
	}

	public function testRowsOfATableOutsideTheManifestAreRefused(): void {
		$this->rowService->expects($this->never())->method('findAllByTable');

		$this->expectException(\OCA\Tables\Errors\BadRequestError::class);
		$this->service->export(1, self::OWNER, ['clients-contacts']);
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
		$this->pagesWithWidgets[5]['widgets'][] = ['id' => 53, 'type' => 'links', 'title' => null, 'icon' => null, 'description' => null, 'gridX' => 0, 'gridY' => 10, 'gridWidth' => 4, 'gridHeight' => 4, 'settings' => ['heading' => '', 'items' => [
			['label' => 'Secret', 'link' => ['kind' => 'table', 'target' => '102']],
			['label' => 'Hidden', 'link' => ['kind' => 'view', 'target' => '201']],
			['label' => 'Gone', 'link' => ['kind' => 'table', 'target' => '101', 'broken' => true]],
			['label' => 'Report', 'link' => ['kind' => 'page', 'target' => 'page_6']],
		]], 'source' => null, 'parentId' => null, 'parentTab' => null];
		$json = json_encode($this->service->export(1, self::OWNER), JSON_THROW_ON_ERROR);

		$this->assertStringNotContainsString('"id"', $json);
		$this->assertStringNotContainsString('nodeRelId', $json);
		$this->assertStringNotContainsString('uuid', $json);
		$this->assertStringNotContainsString('page_6', $json);
		$this->assertStringNotContainsString('column_1100', $json);
		foreach (['100', '101', '200', '1000', '1100'] as $id) {
			$this->assertDoesNotMatchRegularExpression('/[:\[,]' . $id . '[,\]}]/', $json, 'database id ' . $id . ' leaked');
		}
		$this->assertDoesNotMatchRegularExpression('/"target":"[0-9]+"/', $json, 'a link names a database id');
	}

	public function testRelationNamesItsTargetTableAndLabelColumn(): void {
		$manifest = $this->service->export(1, self::OWNER);
		$client = $manifest['tables'][0]['columns'][1];

		$this->assertSame('client', $client['technicalName']);
		$this->assertSame(['type' => 'table', 'target' => ['table' => 'clients_contacts'], 'labelColumn' => 'company'], $client['relation']);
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
		$this->assertSame([['slug' => 'clients_contacts', 'title' => 'Clients & contacts']], $manifest['dependencies']);
	}

	public function testUnreadableTablesAndViewsAreLeftOut(): void {
		$manifest = $this->service->export(1, self::OWNER);
		$json = json_encode($manifest, JSON_THROW_ON_ERROR);

		$this->assertStringNotContainsString('secret', $json);
		$this->assertSame(['open_projects'], array_column($manifest['tables'][0]['views'], 'technicalName'));
		$this->assertCount(2, $manifest['pages'][0]['widgets']);
		$this->assertCount(4, $manifest['menu']);
	}

	public function testTheTableOfAReadableViewIsNotNamedWhenTheExporterCannotReadIt(): void {
		$this->tables[103] = self::table(103, 'HR disciplinary cases', 'carol', 'uuid-t-103');
		$this->unreadableTables[103] = true;
		$this->views[203] = self::view(203, 103, 'Open requests', 'open_requests', 'uuid-v-203');
		$nodes = $this->context->getNodes();
		$nodes[14] = ['id' => 14, 'node_id' => 203, 'node_type' => AppInfo::NODE_TYPE_VIEW, 'permissions' => 1];
		$this->context->setNodes($nodes);

		$manifest = $this->service->export(1, self::OWNER);
		$json = json_encode($manifest, JSON_THROW_ON_ERROR);

		$this->assertStringNotContainsStringIgnoringCase('disciplinary', $json);
		$this->assertContains(['slug' => 'open_requests_table', 'title' => 'open_requests_table'], $manifest['dependencies']);
		$this->assertContains(['type' => 'view', 'table' => 'open_requests_table', 'view' => 'open_requests', 'permissions' => 1], $manifest['nodes']);
	}

	public function testAUserWhoMayNotManageCannotExport(): void {
		$permissions = $this->createMock(PermissionsService::class);
		$permissions->method('canManageContext')->willReturn(false);
		$service = $this->buildService($this->createMock(TableMapper::class), $this->createMock(ViewMapper::class), $this->createMock(ColumnMapper::class), $permissions);

		$this->expectException(PermissionError::class);
		$service->export(1, 'reader');
	}

	public function testAutomaticNamesThatCarryTheIdAreReplaced(): void {
		$manifest = $this->service->export(1, self::OWNER);

		$this->assertSame('company', $manifest['tables'][0]['columns'][1]['relation']['labelColumn']);
		$this->assertSame(['home', 'client_report'], array_column($manifest['pages'], 'slug'));
		$this->assertSame(['page' => 'client_report'], $manifest['menu'][3]['target']);
	}

	public function testADetailAndAFormPageNameTheirTableAndTheFormItsColumnsByTechnicalName(): void {
		$this->addBoundPages(['steps' => [['title' => 'About', 'columns' => [1000, 1001]], ['title' => null, 'columns' => [1002]]], 'afterSubmit' => 'open', 'confirmation' => null]);

		$pages = array_column($this->service->export(1, self::OWNER)['pages'], null, 'slug');

		$this->assertSame(['table' => 'projects'], $pages['project']['source']);
		$this->assertArrayNotHasKey('form', $pages['project']);
		$this->assertSame(['table' => 'projects'], $pages['new_project']['source']);
		$this->assertSame(['steps' => [['title' => 'About', 'columns' => ['name', 'client']], ['title' => null, 'columns' => ['budget']]], 'afterSubmit' => 'open', 'confirmation' => null], $pages['new_project']['form']);
		$this->assertArrayNotHasKey('source', $pages['home']);
	}

	public function testAFormColumnLeftOutOfTheManifestIsLeftOutOfItsStep(): void {
		$this->addBoundPages(['steps' => [['title' => 'Gone', 'columns' => [9999]], ['title' => 'Kept', 'columns' => [9999, 1002]]], 'afterSubmit' => 'confirm', 'confirmation' => 'Thanks']);

		$pages = array_column($this->service->export(1, self::OWNER)['pages'], null, 'slug');

		$this->assertSame([['title' => 'Kept', 'columns' => ['budget']]], $pages['new_project']['form']['steps']);
	}

	public function testExportedBoundPagesValidateAgainstTheSchema(): void {
		$this->addBoundPages(['steps' => [['title' => null, 'columns' => [1000]]], 'afterSubmit' => 'confirm', 'confirmation' => null]);

		$manifest = json_decode(json_encode($this->service->export(1, self::OWNER), JSON_THROW_ON_ERROR), true);

		$this->assertSame([], (new ManifestValidator())->validate($manifest, $this->service->schema()));
	}

	public function testAFormPageWithoutStepsOrWithAnUnknownAfterSubmitDoesNotValidate(): void {
		$fixture = json_decode((string)file_get_contents(self::FIXTURE), true);
		$fixture['pages'][] = ['slug' => 'new_project', 'type' => 'form', 'title' => 'New project', 'icon' => null, 'description' => null, 'source' => ['table' => 'projects'],
			'form' => ['steps' => [], 'afterSubmit' => 'later', 'confirmation' => null], 'widgets' => []];

		$this->assertNotSame([], (new ManifestValidator())->validate($fixture, $this->service->schema()));
	}

	/**
	 * Adds a detail page and a form page on the projects table (node 10) to the context.
	 *
	 * @param array<string, mixed> $form
	 */
	private function addBoundPages(array $form): void {
		$pages = $this->context->getPages();
		$pages[7] = ['id' => 7, 'page_type' => 'detail', 'slug' => 'project', 'title' => 'Project', 'icon' => null, 'description' => null, 'node_rel_id' => 10, 'content' => []];
		$pages[8] = ['id' => 8, 'page_type' => 'form', 'slug' => 'new_project', 'title' => 'New project', 'icon' => null, 'description' => null, 'node_rel_id' => 10, 'form' => $form, 'content' => []];
		$this->context->setPages($pages);
		$this->pagesWithWidgets[7] = $pages[7] + ['widgets' => []];
		$this->pagesWithWidgets[8] = $pages[8] + ['widgets' => []];
	}

	public function testStoredSlugsOfTheApplicationAndItsTablesAreKept(): void {
		$this->context->setSlug('crm');
		$this->context->setNodes([
			10 => ['id' => 10, 'node_id' => 100, 'node_type' => AppInfo::NODE_TYPE_TABLE, 'permissions' => 31, 'slug' => 'client_projects'],
			11 => ['id' => 11, 'node_id' => 200, 'node_type' => AppInfo::NODE_TYPE_VIEW, 'permissions' => 1, 'slug' => 'view_200'],
			12 => ['id' => 12, 'node_id' => 101, 'node_type' => AppInfo::NODE_TYPE_TABLE, 'permissions' => 1, 'slug' => 'clients'],
		]);

		$manifest = $this->service->export(1, self::OWNER);

		$this->assertSame('crm', $manifest['application']['slug']);
		$this->assertSame(['client_projects'], array_column($manifest['tables'], 'slug'));
		$this->assertSame([['slug' => 'clients', 'title' => 'Clients & contacts']], $manifest['dependencies']);
		$this->assertSame(['type' => 'table', 'target' => ['table' => 'clients'], 'labelColumn' => 'company'], $manifest['tables'][0]['columns'][1]['relation']);
	}

	public function testAutomaticStoredSlugsAreReplacedByDerivedOnes(): void {
		$this->context->setSlug('application_1');
		$this->context->setNodes([
			10 => ['id' => 10, 'node_id' => 100, 'node_type' => AppInfo::NODE_TYPE_TABLE, 'permissions' => 31, 'slug' => 'table_100'],
			12 => ['id' => 12, 'node_id' => 101, 'node_type' => AppInfo::NODE_TYPE_TABLE, 'permissions' => 1, 'slug' => 'projects'],
		]);

		$manifest = $this->service->export(1, self::OWNER);

		$this->assertSame('projects_crm', $manifest['application']['slug']);
		$this->assertSame(['projects_2'], array_column($manifest['tables'], 'slug'));
		$this->assertSame('projects', $manifest['dependencies'][0]['slug']);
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

	public function testLinksExportByTechnicalNameAndUnknownTargetsAsBroken(): void {
		$export = ManifestService::linkExporter([100 => 'projects'], [200 => self::view(200, 100, 'Open', 'open_projects', 'u-200')], ['home' => 'home', 'page-7' => 'report']);

		$this->assertSame(['kind' => 'table', 'target' => 'projects'], $export(['kind' => 'table', 'target' => '100']));
		$this->assertSame(['kind' => 'view', 'target' => 'projects/open_projects'], $export(['kind' => 'view', 'target' => '200']));
		$this->assertSame(['kind' => 'page', 'target' => 'report'], $export(['kind' => 'page', 'target' => 'page-7']));
		$this->assertSame(['kind' => 'url', 'target' => 'https://example.org'], $export(['kind' => 'url', 'target' => 'https://example.org']));
		// a table, view or page that the manifest does not carry opens nothing after the import
		// a table, view or page that the manifest does not carry opens nothing after the import,
		// and a broken link names nothing by its database id or stored name
		$this->assertSame(['kind' => 'table', 'target' => '', 'broken' => true], $export(['kind' => 'table', 'target' => '101']));
		$this->assertSame(['kind' => 'view', 'target' => '', 'broken' => true], $export(['kind' => 'view', 'target' => '201']));
		$this->assertSame(['kind' => 'page', 'target' => '', 'broken' => true], $export(['kind' => 'page', 'target' => 'gone']));
		$this->assertSame(['kind' => 'page', 'target' => '', 'broken' => true], $export(['kind' => 'page', 'target' => 'home', 'broken' => true]));
		$this->assertSame(['kind' => 'table', 'target' => '', 'broken' => true], $export(['kind' => 'table', 'target' => '100', 'broken' => true]));
	}

	public function testAColumnSettingExportsAsTheTechnicalNameOfItsSourceTablesColumn(): void {
		$export = ManifestService::columnExporter([1000 => ['table' => 'projects', 'column' => 'status'], 1100 => ['table' => 'clients', 'column' => 'company']], 'projects');

		$this->assertSame('status', $export(1000));
		$this->assertSame('status', $export('1000'));
		// a column of another table, or one that is gone, could name an unrelated column after an import
		$this->assertNull($export(1100));
		$this->assertNull($export(1001));
		$this->assertNull(ManifestService::columnExporter([1000 => ['table' => 'projects', 'column' => 'status']], null)(1000));
	}

	public function testGroupsOfPagesAndMenuItemsAreExported(): void {
		$this->pageGroups = [6 => '["staff","admin"]'];
		$this->menu[3]['groups'] = ['staff'];

		$manifest = $this->service->export(1, self::OWNER);

		$this->assertArrayNotHasKey('groups', $manifest['pages'][0]);
		$this->assertSame(['staff', 'admin'], $manifest['pages'][1]['groups']);
		$limited = array_values(array_filter($manifest['menu'], static fn (array $item): bool => isset($item['groups'])));
		$this->assertCount(1, $limited);
		$this->assertSame(['staff'], $limited[0]['groups']);
		$this->assertSame(['page' => $manifest['pages'][1]['slug']], $limited[0]['target']);
	}

	public function testTheGroupsAndTheStyleOfAWidgetAreExportedAndValidate(): void {
		$this->pagesWithWidgets[5]['widgets'][0]['groups'] = ['staff'];
		$this->pagesWithWidgets[5]['widgets'][0]['style'] = ['background' => 'warning', 'border' => null];
		$this->pagesWithWidgets[5]['widgets'][1]['groups'] = [];
		$this->pagesWithWidgets[5]['widgets'][1]['style'] = null;

		$manifest = $this->service->export(1, self::OWNER);

		[$tabs, $open] = $manifest['pages'][0]['widgets'];
		$this->assertSame(['staff'], $tabs['groups']);
		$this->assertSame(['background' => 'warning', 'border' => null], $tabs['style']);
		$this->assertSame([], $open['groups']);
		$this->assertArrayNotHasKey('style', $open);
		$this->assertSame([], (new ManifestValidator())->validate(json_decode(json_encode($manifest, JSON_THROW_ON_ERROR), true), $this->service->schema()));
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
