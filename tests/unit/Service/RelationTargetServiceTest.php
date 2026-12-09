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
use OCA\Tables\Db\ContextNodeRelation;
use OCA\Tables\Db\ContextNodeRelationMapper;
use OCA\Tables\Db\Table;
use OCA\Tables\Db\TableMapper;
use OCA\Tables\Db\View;
use OCA\Tables\Db\ViewMapper;
use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Service\PermissionsService;
use OCA\Tables\Service\RelationTargetService;
use OCP\AppFramework\Db\DoesNotExistException;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * Two instances in memory: tables, views, columns and applications live in arrays the mappers read,
 * so an export of one can be imported into the other.
 */
class RelationTargetServiceTest extends TestCase {
	private const PEOPLE_UUID = '0192a6e4-0000-7000-8000-00000000a001';
	private const TASKS_UUID = '0192a6e4-0000-7000-8000-00000000a002';
	private const TOP_PEOPLE_UUID = '0192a6e4-0000-7000-8000-00000000b001';
	private const NAME_UUID = '0192a6e4-0000-7000-8000-00000000c001';
	/** The label column every readableTable() has, as column 1000 + the id of the table */
	private const LABEL = ['technicalName' => 'label'];

	/** @var array<int, Table> */
	private array $tables = [];
	/** @var array<int, View> */
	private array $views = [];
	/** @var array<int, Column> */
	private array $columns = [];
	/** @var array<int, Context> */
	private array $applications = [];
	/** @var list<ContextNodeRelation> */
	private array $nodes = [];
	/** @var array<string, true> readable targets as type:id */
	private array $readable = [];
	/** @var array<string, true> targets as type:id where the user may delete rows */
	private array $deletable = [];
	/** @var array<int, true> applications the user can access */
	private array $accessible = [];
	/** @var list<Column> */
	private array $updated = [];

	private RelationTargetService $service;
	private PermissionsService&MockObject $permissionsService;

	protected function setUp(): void {
		$tableMapper = $this->createMock(TableMapper::class);
		$tableMapper->method('find')->willReturnCallback(fn (int $id): Table => $this->tables[$id] ?? throw new DoesNotExistException(''));
		$tableMapper->method('findByUuid')->willReturnCallback(fn (string $uuid): Table => $this->findByUuid($this->tables, $uuid));
		$viewMapper = $this->createMock(ViewMapper::class);
		$viewMapper->method('find')->willReturnCallback(fn (int $id): View => $this->views[$id] ?? throw new DoesNotExistException(''));
		$viewMapper->method('findByUuid')->willReturnCallback(fn (string $uuid): View => $this->findByUuid($this->views, $uuid));
		$columnMapper = $this->createMock(ColumnMapper::class);
		$columnMapper->method('find')->willReturnCallback(fn (int $id): Column => $this->columns[$id] ?? throw new DoesNotExistException(''));
		$columnMapper->method('findAllByTable')->willReturnCallback(fn (int $tableId): array => array_values(array_filter($this->columns, static fn (Column $column): bool => $column->getTableId() === $tableId)));
		$columnMapper->method('findAll')->willReturnCallback(fn (array $ids): array => array_values(array_filter($this->columns, static fn (Column $column): bool => in_array($column->getId(), $ids, true))));
		$columnMapper->method('update')->willReturnCallback(function (Column $column): Column {
			$this->updated[] = $column;
			return $column;
		});
		$contextMapper = $this->createMock(ContextMapper::class);
		$contextMapper->method('findById')->willReturnCallback(fn (int $id): Context => $this->applications[$id]);
		$nodeMapper = $this->createMock(ContextNodeRelationMapper::class);
		$nodeMapper->method('findAllByNode')->willReturnCallback(fn (int $type, int $id): array => array_values(array_filter(
			$this->nodes,
			static fn (ContextNodeRelation $node): bool => $node->getNodeType() === $type && $node->getNodeId() === $id,
		)));
		$nodeMapper->method('findAllByApplicationSlug')->willReturnCallback(fn (string $application, string $node, int $type): array => array_values(array_filter(
			$this->nodes,
			fn (ContextNodeRelation $relation): bool => $this->applications[$relation->getContextId()]->getSlug() === $application
				&& $relation->getSlug() === $node && $relation->getNodeType() === $type,
		)));
		$this->permissionsService = $this->createMock(PermissionsService::class);
		$this->permissionsService->method('canReadRelationTarget')->willReturnCallback(fn (string $type, int $id): bool => isset($this->readable[$type . ':' . $id]));
		$this->permissionsService->method('canDeleteRowsInRelationTarget')->willReturnCallback(fn (string $type, int $id): bool => isset($this->deletable[$type . ':' . $id]));
		$this->permissionsService->method('canAccessContextById')->willReturnCallback(fn (int $id): bool => isset($this->accessible[$id]));

		$this->service = new RelationTargetService($tableMapper, $viewMapper, $columnMapper, $contextMapper, $nodeMapper, $this->permissionsService);
	}

	public function testAnExportAlwaysCarriesTheUuidOfTheTarget(): void {
		$this->table(3, self::PEOPLE_UUID);

		$this->assertSame(['type' => 'table', 'uuid' => self::PEOPLE_UUID], $this->service->reference($this->relation(8, 'table', 3, null), 'alice'));
	}

	public function testATargetTheExporterCannotReadIsOnlyNamedByUuid(): void {
		$this->table(3, self::PEOPLE_UUID);
		$this->column(12, 3, self::NAME_UUID, 'full_name');
		$this->application(1, 'crm', [[Application::NODE_TYPE_TABLE, 7, 'tasks'], [Application::NODE_TYPE_TABLE, 3, 'people']]);

		$this->assertSame(['type' => 'table', 'uuid' => self::PEOPLE_UUID], $this->service->reference($this->relation(7, 'table', 3, 12), 'alice'));
	}

	public function testAnExportCarriesTheSlugsOfTheOneApplicationBothAreIn(): void {
		$this->readableTable(3, self::PEOPLE_UUID);
		$this->column(12, 3, self::NAME_UUID, 'full_name');
		$this->application(1, 'crm', [[Application::NODE_TYPE_TABLE, 7, 'tasks'], [Application::NODE_TYPE_TABLE, 3, 'people']]);
		$this->application(2, 'hr', [[Application::NODE_TYPE_TABLE, 3, 'staff']]);

		$this->assertSame([
			'type' => 'table',
			'uuid' => self::PEOPLE_UUID,
			'application' => 'crm',
			'node' => 'people',
			'labelColumn' => ['uuid' => self::NAME_UUID, 'technicalName' => 'full_name'],
		], $this->service->reference($this->relation(7, 'table', 3, 12), 'alice'));
	}

	public function testAnExportCarriesNoSlugsWithoutASharedApplication(): void {
		$this->readableTable(3, self::PEOPLE_UUID);
		$this->application(1, 'crm', [[Application::NODE_TYPE_TABLE, 3, 'people']]);

		$this->assertArrayNotHasKey('application', $this->service->reference($this->relation(7, 'table', 3, null), 'alice'));
	}

	public function testAnExportCarriesNoSlugsWhenBothShareTwoApplications(): void {
		$this->readableTable(3, self::PEOPLE_UUID);
		$this->application(1, 'crm', [[Application::NODE_TYPE_TABLE, 7, 'tasks'], [Application::NODE_TYPE_TABLE, 3, 'people']]);
		$this->application(2, 'sales', [[Application::NODE_TYPE_TABLE, 7, 'tasks'], [Application::NODE_TYPE_TABLE, 3, 'contacts']]);

		$reference = $this->service->reference($this->relation(7, 'table', 3, null), 'alice');

		$this->assertSame(['type' => 'table', 'uuid' => self::PEOPLE_UUID], $reference);
	}

	public function testTheExportedApplicationWinsWhenTheTargetIsInIt(): void {
		$this->readableTable(3, self::PEOPLE_UUID);
		$this->application(1, 'crm', [[Application::NODE_TYPE_TABLE, 7, 'tasks'], [Application::NODE_TYPE_TABLE, 3, 'people']]);
		$this->application(2, 'sales', [[Application::NODE_TYPE_TABLE, 7, 'tasks'], [Application::NODE_TYPE_TABLE, 3, 'contacts']]);

		$reference = $this->service->reference($this->relation(7, 'table', 3, null), 'alice', 2);

		$this->assertSame(['sales', 'contacts'], [$reference['application'], $reference['node']]);
	}

	public function testAnApplicationTheExporterCannotAccessIsNotShared(): void {
		$this->readableTable(3, self::PEOPLE_UUID);
		$this->application(1, 'crm', [[Application::NODE_TYPE_TABLE, 7, 'tasks'], [Application::NODE_TYPE_TABLE, 3, 'people']]);
		unset($this->accessible[1]);

		$this->assertArrayNotHasKey('application', $this->service->reference($this->relation(7, 'table', 3, null), 'alice'));
	}

	public function testAViewTargetIsNamedByTheUuidOfTheView(): void {
		$this->table(3, self::PEOPLE_UUID);
		$this->view(30, 3, self::TOP_PEOPLE_UUID, []);
		$this->readable['view:30'] = true;
		$this->application(1, 'crm', [[Application::NODE_TYPE_TABLE, 7, 'tasks'], [Application::NODE_TYPE_VIEW, 30, 'top_people']]);

		$this->assertSame(
			['type' => 'view', 'uuid' => self::TOP_PEOPLE_UUID, 'application' => 'crm', 'node' => 'top_people'],
			$this->service->reference($this->relation(7, 'view', 30, null), 'alice'),
		);
	}

	public function testAColumnWithoutOrWithAMissingTargetHasNoReference(): void {
		$this->assertNull($this->service->reference($this->relation(7, 'table', 3, null), 'alice'));
		$this->assertNull($this->service->reference($this->relation(7, null, null, null), 'alice'));
	}

	public function testExportedSettingsCarryTheReferenceInsteadOfTheIds(): void {
		$this->table(3, self::PEOPLE_UUID);
		$column = $this->relation(7, 'table', 3, 12);

		$this->assertSame(['width' => 200, Column::RELATION_ON_DELETE => 'unlink', Column::RELATION_ON_TARGET_DELETE => 'unlink', 'relationTarget' => ['type' => 'table', 'uuid' => self::PEOPLE_UUID]], $this->service->exportSettings($column, 'alice'));
	}

	public function testAnImportResolvesByUuidFirst(): void {
		$this->readableTable(40, self::PEOPLE_UUID);
		$this->readableTable(41, self::TASKS_UUID);
		$this->application(1, 'crm', [[Application::NODE_TYPE_TABLE, 41, 'people']]);

		$resolved = $this->service->resolve(['type' => 'table', 'uuid' => self::PEOPLE_UUID, 'application' => 'crm', 'node' => 'people', 'labelColumn' => self::LABEL], 'bob');

		$this->assertSame(['relationType' => 'table', 'targetId' => 40, 'labelColumn' => 1040], $resolved);
	}

	public function testAnImportResolvesBySlugsWhenTheUuidIsUnknown(): void {
		$this->readableTable(41, self::TASKS_UUID);
		$this->application(1, 'crm', [[Application::NODE_TYPE_TABLE, 41, 'people']]);

		$resolved = $this->service->resolve(['type' => 'table', 'uuid' => self::PEOPLE_UUID, 'application' => 'crm', 'node' => 'people', 'labelColumn' => self::LABEL], 'bob');

		$this->assertSame(['relationType' => 'table', 'targetId' => 41, 'labelColumn' => 1041], $resolved);
	}

	public function testAutomaticSlugsAreNoReference(): void {
		$this->readableTable(41, self::TASKS_UUID);
		$this->application(12, 'application_12', [[Application::NODE_TYPE_TABLE, 41, 'table_3']]);

		$this->assertNull($this->service->resolve(['type' => 'table', 'uuid' => self::PEOPLE_UUID, 'application' => 'application_12', 'node' => 'table_3', 'labelColumn' => self::LABEL], 'bob'));
		$this->assertSame(
			['type' => 'table', 'uuid' => self::PEOPLE_UUID],
			RelationTargetService::referenceIn(['relationTarget' => ['type' => 'table', 'uuid' => self::PEOPLE_UUID, 'application' => 'crm', 'node' => 'table_3']]),
		);
	}

	public function testAnExportCarriesNoAutomaticSlugs(): void {
		$this->readableTable(3, self::PEOPLE_UUID);
		$this->application(1, 'application_1', [[Application::NODE_TYPE_TABLE, 7, 'tasks'], [Application::NODE_TYPE_TABLE, 3, 'people']]);
		$this->application(2, 'crm', [[Application::NODE_TYPE_TABLE, 8, 'tasks'], [Application::NODE_TYPE_TABLE, 3, 'table_3']]);

		$this->assertArrayNotHasKey('application', $this->service->reference($this->relation(7, 'table', 3, null), 'alice'));
		$this->assertArrayNotHasKey('application', $this->service->reference($this->relation(8, 'table', 3, null), 'alice'));
	}

	public function testAnUnreadableTargetIsUnresolvedEvenWhenItsUuidMatches(): void {
		$this->table(40, self::PEOPLE_UUID);
		$this->table(41, self::TASKS_UUID);
		$this->application(1, 'crm', [[Application::NODE_TYPE_TABLE, 41, 'people']]);

		$this->assertNull($this->service->resolve(['type' => 'table', 'uuid' => self::PEOPLE_UUID, 'application' => 'crm', 'node' => 'people'], 'bob'));
	}

	public function testAnUnreadableUuidMatchFallsBackToTheSlugs(): void {
		$this->table(40, self::PEOPLE_UUID);
		$this->readableTable(41, self::TASKS_UUID);
		$this->application(1, 'crm', [[Application::NODE_TYPE_TABLE, 41, 'people']]);

		$resolved = $this->service->resolve(['type' => 'table', 'uuid' => self::PEOPLE_UUID, 'application' => 'crm', 'node' => 'people', 'labelColumn' => self::LABEL], 'bob');

		$this->assertSame(41, $resolved['targetId']);
	}

	public function testAnImportWithoutMatchLeavesNoTarget(): void {
		$this->readableTable(41, self::TASKS_UUID);
		$this->application(1, 'crm', [[Application::NODE_TYPE_TABLE, 41, 'people']]);

		$this->assertNull($this->service->resolve(['type' => 'table', 'uuid' => self::PEOPLE_UUID, 'application' => 'crm', 'node' => 'staff'], 'bob'));
		$this->assertNull($this->service->resolve(['type' => 'table', 'uuid' => self::PEOPLE_UUID], 'bob'));
	}

	public function testSlugsInAnApplicationTheImporterCannotAccessDoNotResolve(): void {
		$this->readableTable(41, self::TASKS_UUID);
		$this->application(1, 'crm', [[Application::NODE_TYPE_TABLE, 41, 'people']]);
		unset($this->accessible[1]);

		$this->assertNull($this->service->resolve(['type' => 'table', 'uuid' => self::PEOPLE_UUID, 'application' => 'crm', 'node' => 'people'], 'bob'));
	}

	public function testSlugsThatMatchSeveralTargetsDoNotResolve(): void {
		$this->readableTable(41, self::TASKS_UUID);
		$this->readableTable(42, '0192a6e4-0000-7000-8000-00000000a003');
		$this->application(1, 'crm', [[Application::NODE_TYPE_TABLE, 41, 'people']]);
		$this->application(2, 'crm', [[Application::NODE_TYPE_TABLE, 42, 'people']]);

		$this->assertNull($this->service->resolve(['type' => 'table', 'uuid' => self::PEOPLE_UUID, 'application' => 'crm', 'node' => 'people'], 'bob'));
	}

	public function testANodeTheImportCreatedWinsOverTheUuid(): void {
		$this->readableTable(40, self::PEOPLE_UUID);
		$this->readableTable(50, '0192a6e4-0000-7000-8000-00000000a009');
		$importedNodes = [RelationTargetService::importedNodeKey('table', self::PEOPLE_UUID) => 50];

		$this->assertSame(50, $this->service->resolve(['type' => 'table', 'uuid' => self::PEOPLE_UUID, 'labelColumn' => self::LABEL], 'bob', $importedNodes)['targetId']);
	}

	public function testTheLabelColumnResolvesByUuidThenByTechnicalName(): void {
		$this->readableTable(40, self::PEOPLE_UUID);
		$this->column(60, 40, '0192a6e4-0000-7000-8000-00000000c060', 'full_name');
		$this->column(61, 40, self::NAME_UUID, 'name');
		$reference = ['type' => 'table', 'uuid' => self::PEOPLE_UUID, 'labelColumn' => ['uuid' => self::NAME_UUID, 'technicalName' => 'full_name']];

		$this->assertSame(61, $this->service->resolve($reference, 'bob')['labelColumn']);

		$reference['labelColumn']['uuid'] = '0192a6e4-0000-7000-8000-00000000cfff';
		$this->assertSame(60, $this->service->resolve($reference, 'bob')['labelColumn']);

		$reference['labelColumn']['technicalName'] = 'nickname';
		$this->assertNull($this->service->resolve($reference, 'bob'), 'without its label column a relation has no target');
	}

	public function testALabelColumnOfAnotherTableIsNotTaken(): void {
		$this->table(40, self::PEOPLE_UUID);
		$this->readable['table:40'] = true;
		$this->column(61, 99, self::NAME_UUID, 'name');

		$this->assertNull($this->service->resolve(['type' => 'table', 'uuid' => self::PEOPLE_UUID, 'labelColumn' => ['uuid' => self::NAME_UUID]], 'bob'));
	}

	public function testAReferenceWithoutLabelColumnDoesNotResolve(): void {
		$this->readableTable(40, self::PEOPLE_UUID);

		$this->assertNull($this->service->resolve(['type' => 'table', 'uuid' => self::PEOPLE_UUID], 'bob'));
		$this->assertFalse($this->service->attach(81, ['type' => 'table', 'uuid' => self::PEOPLE_UUID], 'bob'));
		$this->assertFalse($this->service->canResolve(['type' => 'table', 'uuid' => self::PEOPLE_UUID], 'bob'));
		$this->assertSame([], $this->updated, 'no targetSetBy without a target');
	}

	public function testTheLabelColumnOfAViewIsAColumnOfTheView(): void {
		$this->table(40, self::PEOPLE_UUID);
		$this->column(60, 40, '0192a6e4-0000-7000-8000-00000000c060', 'name');
		$this->column(61, 40, self::NAME_UUID, 'name');
		$this->view(70, 40, self::TOP_PEOPLE_UUID, [61]);
		$this->readable['view:70'] = true;

		$resolved = $this->service->resolve(['type' => 'view', 'uuid' => self::TOP_PEOPLE_UUID, 'labelColumn' => ['technicalName' => 'name']], 'bob');

		$this->assertSame(['relationType' => 'view', 'targetId' => 70, 'labelColumn' => 61], $resolved);
	}

	public function testAttachingPointsTheColumnAtTheTargetSetByTheImporter(): void {
		$this->readableTable(40, self::PEOPLE_UUID);
		$this->column(61, 40, self::NAME_UUID, 'name');
		$column = $this->relation(80, null, null, null);
		$column->setId(81);
		$this->columns[81] = $column;

		$this->assertTrue($this->service->attach(81, ['type' => 'table', 'uuid' => self::PEOPLE_UUID, 'labelColumn' => ['uuid' => self::NAME_UUID]], 'bob'));

		$this->assertSame(
			['width' => 200, 'relationType' => 'table', 'targetId' => 40, 'labelColumn' => 61, 'targetSetBy' => 'bob'],
			$this->updated[0]->getCustomSettingsArray(),
		);
	}

	public function testAnUnresolvedTargetIsNotAttached(): void {
		$this->assertFalse($this->service->attach(81, ['type' => 'table', 'uuid' => self::PEOPLE_UUID], 'bob'));
		$this->assertSame([], $this->updated);
	}

	public function testImportedSettingsOfAnExistingColumnResolveTheReference(): void {
		$this->readableTable(40, self::PEOPLE_UUID);
		$stored = ['relationType' => 'table', 'targetId' => 3, 'labelColumn' => 12, 'targetSetBy' => 'alice'];

		$this->assertSame(
			['width' => 100, 'relationType' => 'table', 'targetId' => 40, 'labelColumn' => 1040],
			$this->service->importSettings(['width' => 100, 'targetId' => 999, 'relationTarget' => ['type' => 'table', 'uuid' => self::PEOPLE_UUID, 'labelColumn' => self::LABEL]], $stored, 'bob'),
		);
		$this->assertSame(['width' => 100], $this->service->importSettings(['width' => 100, 'relationTarget' => ['type' => 'table', 'uuid' => self::TASKS_UUID]], $stored, 'bob'), 'unresolved: no target');
		$this->assertSame(['width' => 100], $this->service->importSettings(['width' => 100, 'relationTarget' => null], $stored, 'bob'), 'no target stated: no target');
	}

	public function testImportedSettingsWithoutReferenceKeepTheStoredTarget(): void {
		$stored = ['relationType' => 'table', 'targetId' => 3, 'labelColumn' => 12, 'targetSetBy' => 'alice', 'width' => 50];

		$this->assertSame(
			['width' => 100, 'relationType' => 'table', 'targetId' => 3, 'labelColumn' => 12, 'targetSetBy' => 'alice'],
			$this->service->importSettings(['width' => 100, 'relationType' => 'table', 'targetId' => 999, 'labelColumn' => 998], $stored, 'bob'),
		);
	}

	public function testOnlyAValidReferenceIsRead(): void {
		$this->assertNull(RelationTargetService::referenceIn([]));
		$this->assertNull(RelationTargetService::referenceIn(['relationTarget' => ['type' => 'row', 'uuid' => 'x']]));
		$this->assertNull(RelationTargetService::referenceIn(['relationTarget' => ['type' => 'table', 'uuid' => '']]));
		$this->assertSame(
			['type' => 'table', 'uuid' => 'x'],
			RelationTargetService::referenceIn(['relationTarget' => ['type' => 'table', 'uuid' => 'x', 'application' => 'crm', 'labelColumn' => []]]),
		);
	}

	public function testCanResolveCountsTheNodesTheImportWouldCreate(): void {
		$reference = ['type' => 'table', 'uuid' => self::PEOPLE_UUID, 'labelColumn' => self::LABEL];

		$this->assertFalse($this->service->canResolve($reference, 'bob'));
		$this->assertTrue($this->service->canResolve($reference, 'bob', [RelationTargetService::importedNodeKey('table', self::PEOPLE_UUID) => true]));
	}

	public function testARelationExportedOnOneInstanceResolvesToTheCopiesOnAnother(): void {
		$this->readableTable(3, self::PEOPLE_UUID);
		$this->column(12, 3, self::NAME_UUID, 'full_name');
		$this->application(1, 'crm', [[Application::NODE_TYPE_TABLE, 7, 'tasks'], [Application::NODE_TYPE_TABLE, 3, 'people']]);
		$exported = $this->service->exportSettings($this->relation(7, 'table', 3, 12), 'alice');

		$this->tables = $this->columns = $this->applications = $this->nodes = $this->readable = $this->accessible = [];
		$this->readableTable(300, self::PEOPLE_UUID);
		$this->column(301, 300, self::NAME_UUID, 'full_name');
		$this->column(400, 302, null, 'contact');

		$this->assertTrue($this->service->attach(400, RelationTargetService::referenceIn($exported), 'bob'));
		$this->assertSame(
			['relationType' => 'table', 'targetId' => 300, 'labelColumn' => 301, 'targetSetBy' => 'bob'],
			$this->updated[0]->getCustomSettingsArray(),
		);
	}

	public function testTheDeleteBehavioursTravelWithTheReferenceToAnotherInstance(): void {
		$this->readableTable(3, self::PEOPLE_UUID);
		$this->column(12, 3, self::NAME_UUID, 'full_name');
		$owner = $this->relation(7, 'table', 3, 12);
		$behaviours = [Column::RELATION_ON_DELETE => 'cascade', Column::RELATION_ON_TARGET_DELETE => 'restrict'];
		$owner->setCustomSettings(json_encode($owner->getCustomSettingsArray() + $behaviours));
		$exported = $this->service->exportSettings($owner, 'alice');
		$this->assertSame('cascade', $exported[Column::RELATION_ON_DELETE]);
		$this->assertSame('restrict', $exported[Column::RELATION_ON_TARGET_DELETE]);

		$this->tables = $this->columns = $this->applications = $this->nodes = $this->readable = $this->accessible = [];
		$this->readableTable(300, self::PEOPLE_UUID);
		$this->column(301, 300, self::NAME_UUID, 'full_name');
		$imported = new Column();
		$imported->setId(400);
		$imported->setTableId(302);
		$imported->setCustomSettings(json_encode(RelationTargetService::withoutTarget($exported)));
		$this->columns[400] = $imported;
		$this->deletable['table:300'] = true;

		$this->assertTrue($this->service->attach(400, RelationTargetService::referenceIn($exported), 'bob'));
		$this->assertSame(
			['width' => 200] + $behaviours + ['relationType' => 'table', 'targetId' => 300, 'labelColumn' => 301, 'targetSetBy' => 'bob'],
			$this->updated[0]->getCustomSettingsArray(),
		);
		$this->assertSame(
			['width' => 200] + $behaviours + ['relationType' => 'table', 'targetId' => 300, 'labelColumn' => 301],
			$this->service->importSettings($exported, ['relationType' => 'table', 'targetId' => 5], 'bob'),
			'an existing column takes the delete behaviours of the import',
		);
	}

	/**
	 * @return array<string, array{string}>
	 */
	public static function constrainingBehaviourProvider(): array {
		return ['cascade' => ['cascade'], 'restrict' => ['restrict']];
	}

	/**
	 * @dataProvider constrainingBehaviourProvider
	 */
	public function testAnImportedRelationThatConstrainsTargetDeletesNeedsDeletePermissionInTheTarget(string $behaviour): void {
		$this->readableTable(300, self::PEOPLE_UUID);
		$this->column(301, 300, self::NAME_UUID, 'full_name');
		$imported = new Column();
		$imported->setId(400);
		$imported->setTableId(302);
		$imported->setTitle('Owner');
		$imported->setCustomSettings(json_encode([Column::RELATION_ON_TARGET_DELETE => $behaviour]));
		$this->columns[400] = $imported;

		try {
			$this->service->attach(400, ['type' => 'table', 'uuid' => self::PEOPLE_UUID, 'labelColumn' => ['uuid' => self::NAME_UUID, 'technicalName' => 'full_name']], 'bob');
			$this->fail('The relation was attached.');
		} catch (BadRequestError $e) {
			$this->assertSame('The relation column "Owner" may only cascade or restrict when its targets are deleted if you may delete rows in its target.', $e->getMessage());
		}
		$this->assertSame([], $this->updated);
	}

	public function testAnImportedRelationThatUnlinksNeedsNoDeletePermissionInTheTarget(): void {
		$this->readableTable(300, self::PEOPLE_UUID);
		$this->column(301, 300, self::NAME_UUID, 'full_name');
		$imported = new Column();
		$imported->setId(400);
		$imported->setTableId(302);
		$imported->setCustomSettings(json_encode([Column::RELATION_ON_DELETE => 'cascade']));
		$this->columns[400] = $imported;

		$this->assertTrue($this->service->attach(400, ['type' => 'table', 'uuid' => self::PEOPLE_UUID, 'labelColumn' => ['uuid' => self::NAME_UUID, 'technicalName' => 'full_name']], 'bob'));
	}

	public function testAnImportThatMakesAnExistingRelationRestrictNeedsDeletePermissionInTheTarget(): void {
		$this->readableTable(300, self::PEOPLE_UUID);
		$this->column(301, 300, self::NAME_UUID, 'full_name');
		$incoming = [Column::RELATION_ON_TARGET_DELETE => 'restrict', 'relationTarget' => ['type' => 'table', 'uuid' => self::PEOPLE_UUID, 'labelColumn' => ['uuid' => self::NAME_UUID, 'technicalName' => 'full_name']]];

		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage('The relation column "Owner" may only cascade or restrict');

		$this->service->importSettings($incoming, ['relationType' => 'table', 'targetId' => 300], 'bob', [], 'Owner');
	}

	public function testAnImportKeepsAStoredRestrictWithoutDeletePermissionInTheTarget(): void {
		$this->readableTable(300, self::PEOPLE_UUID);
		$incoming = [Column::RELATION_ON_TARGET_DELETE => 'restrict', 'relationTarget' => ['type' => 'table', 'uuid' => self::PEOPLE_UUID]];
		$stored = [Column::RELATION_ON_TARGET_DELETE => 'restrict', 'relationType' => 'table', 'targetId' => 300];

		$settings = $this->service->importSettings($incoming, $stored, 'bob', [], 'Owner');

		$this->assertSame('restrict', $settings[Column::RELATION_ON_TARGET_DELETE]);
	}

	public function testAnImportWithoutDeleteBehavioursKeepsTheStoredOnes(): void {
		$this->readableTable(300, self::PEOPLE_UUID);
		$this->column(301, 300, self::NAME_UUID, 'full_name');
		$incoming = ['relationTarget' => ['type' => 'table', 'uuid' => self::PEOPLE_UUID, 'labelColumn' => ['uuid' => self::NAME_UUID, 'technicalName' => 'full_name']]];
		$stored = [Column::RELATION_ON_DELETE => 'cascade', Column::RELATION_ON_TARGET_DELETE => 'restrict', 'relationType' => 'table', 'targetId' => 300, 'labelColumn' => 301];

		$settings = $this->service->importSettings($incoming, $stored, 'bob');

		$this->assertSame('cascade', $settings[Column::RELATION_ON_DELETE]);
		$this->assertSame('restrict', $settings[Column::RELATION_ON_TARGET_DELETE]);
	}

	public function testAnImportThatSaysUnlinkResetsTheStoredDeleteBehaviours(): void {
		$this->readableTable(300, self::PEOPLE_UUID);
		$this->column(301, 300, self::NAME_UUID, 'full_name');
		$incoming = [
			Column::RELATION_ON_DELETE => 'unlink',
			Column::RELATION_ON_TARGET_DELETE => 'unlink',
			'relationTarget' => ['type' => 'table', 'uuid' => self::PEOPLE_UUID, 'labelColumn' => ['uuid' => self::NAME_UUID, 'technicalName' => 'full_name']],
		];
		$stored = [Column::RELATION_ON_DELETE => 'cascade', Column::RELATION_ON_TARGET_DELETE => 'restrict', 'relationType' => 'table', 'targetId' => 300, 'labelColumn' => 301];

		$settings = $this->service->importSettings($incoming, $stored, 'bob');

		$this->assertSame('unlink', $settings[Column::RELATION_ON_DELETE]);
		$this->assertSame('unlink', $settings[Column::RELATION_ON_TARGET_DELETE]);
	}

	public function testARelationThatUnlinksExportsItsDeleteBehavioursExplicitly(): void {
		$this->readableTable(300, self::PEOPLE_UUID);
		$this->column(301, 300, self::NAME_UUID, 'full_name');

		$exported = $this->service->exportSettings($this->relation(1, 'table', 300, 301), 'alice');

		$this->assertSame('unlink', $exported[Column::RELATION_ON_DELETE]);
		$this->assertSame('unlink', $exported[Column::RELATION_ON_TARGET_DELETE]);
	}

	public function testSeveralTargetsTravelWithTheReferenceToAnotherInstance(): void {
		$this->readableTable(3, self::PEOPLE_UUID);
		$this->column(12, 3, self::NAME_UUID, 'full_name');
		$parents = $this->relation(7, 'table', 3, 12);
		$parents->setCustomSettings(json_encode($parents->getCustomSettingsArray() + [Column::RELATION_MULTIPLE_ITEMS => true]));
		$exported = $this->service->exportSettings($parents, 'alice');
		$this->assertTrue($exported[Column::RELATION_MULTIPLE_ITEMS]);

		$this->tables = $this->columns = $this->applications = $this->nodes = $this->readable = $this->accessible = [];
		$this->readableTable(300, self::PEOPLE_UUID);
		$this->column(301, 300, self::NAME_UUID, 'full_name');
		$imported = new Column();
		$imported->setId(400);
		$imported->setTableId(302);
		$imported->setCustomSettings(json_encode(RelationTargetService::withoutTarget($exported)));
		$this->columns[400] = $imported;

		$this->assertTrue($this->service->attach(400, RelationTargetService::referenceIn($exported), 'bob'));
		$this->assertSame(
			['width' => 200, Column::RELATION_MULTIPLE_ITEMS => true, Column::RELATION_ON_DELETE => 'unlink', Column::RELATION_ON_TARGET_DELETE => 'unlink', 'relationType' => 'table', 'targetId' => 300, 'labelColumn' => 301, 'targetSetBy' => 'bob'],
			$this->updated[0]->getCustomSettingsArray(),
		);
		$this->assertSame(
			['width' => 200, Column::RELATION_MULTIPLE_ITEMS => true, Column::RELATION_ON_DELETE => 'unlink', Column::RELATION_ON_TARGET_DELETE => 'unlink', 'relationType' => 'table', 'targetId' => 300, 'labelColumn' => 301],
			$this->service->importSettings($exported, ['relationType' => 'table', 'targetId' => 5], 'bob'),
			'an existing column takes the number of targets of the import',
		);
	}

	/**
	 * @template T of Table|View
	 * @param array<int, T> $nodes
	 * @return T
	 */
	private function findByUuid(array $nodes, string $uuid): Table|View {
		foreach ($nodes as $node) {
			if ($node->getUuid() === $uuid) {
				return $node;
			}
		}
		throw new DoesNotExistException('');
	}

	private function table(int $id, string $uuid): void {
		$table = new Table();
		$table->setId($id);
		$table->setUuid($uuid);
		$this->tables[$id] = $table;
	}

	private function readableTable(int $id, string $uuid): void {
		$this->table($id, $uuid);
		$this->column(1000 + $id, $id, null, 'label');
		$this->readable['table:' . $id] = true;
	}

	/**
	 * @param list<int> $columnIds
	 */
	private function view(int $id, int $tableId, string $uuid, array $columnIds): void {
		$view = new View();
		$view->setId($id);
		$view->setTableId($tableId);
		$view->setUuid($uuid);
		$view->setColumns(json_encode($columnIds));
		$this->views[$id] = $view;
	}

	private function column(int $id, int $tableId, ?string $uuid, string $technicalName): void {
		$column = new Column();
		$column->setId($id);
		$column->setTableId($tableId);
		$column->setUuid($uuid);
		$column->setTechnicalName($technicalName);
		$this->columns[$id] = $column;
	}

	private function relation(int $tableId, ?string $type, ?int $targetId, ?int $labelColumn): Column {
		$column = new Column();
		$column->setId(80);
		$column->setTableId($tableId);
		$column->setType(Column::TYPE_RELATION);
		$column->setCustomSettings(json_encode(array_filter([
			'relationType' => $type,
			'targetId' => $targetId,
			'labelColumn' => $labelColumn,
			'width' => 200,
		], static fn (mixed $value): bool => $value !== null)));
		return $column;
	}

	/**
	 * @param list<array{int, int, string}> $nodes type, id and slug of each node
	 */
	private function application(int $id, string $slug, array $nodes): void {
		$application = new Context();
		$application->setId($id);
		$application->setSlug($slug);
		$this->applications[$id] = $application;
		$this->accessible[$id] = true;
		foreach ($nodes as [$type, $nodeId, $nodeSlug]) {
			$node = new ContextNodeRelation();
			$node->setContextId($id);
			$node->setNodeType($type);
			$node->setNodeId($nodeId);
			$node->setSlug($nodeSlug);
			$this->nodes[] = $node;
		}
	}
}
