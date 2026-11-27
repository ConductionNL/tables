<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Service;

use OCA\Tables\Db\Column;
use OCA\Tables\Db\ColumnMapper;
use OCA\Tables\Db\ContextNodeRelation;
use OCA\Tables\Db\ContextNodeRelationMapper;
use OCA\Tables\Db\FormatMapper;
use OCA\Tables\Db\Table;
use OCA\Tables\Dto\Column as ColumnDto;
use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Errors\ChildTablePermissionError;
use OCA\Tables\Errors\FormatImportConflictError;
use OCA\Tables\Errors\InternalError;
use OCA\Tables\Errors\NotFoundError;
use OCA\Tables\Formats\FormatPackReader;
use OCA\Tables\Formats\FormatRuleEvaluator;
use OCA\Tables\JsonSchema\TableSchemaExporter;
use OCA\Tables\JsonSchema\TableSchemaParser;
use OCA\Tables\Service\ColumnService;
use OCA\Tables\Service\ContextService;
use OCA\Tables\Service\FormatPackService;
use OCA\Tables\Service\FormatService;
use OCA\Tables\Service\PermissionsService;
use OCA\Tables\Service\RelationTargetService;
use OCA\Tables\Service\TableSchemaService;
use OCA\Tables\Service\TableService;
use OCA\Tables\Tests\Unit\JsonSchema\SchemaFixtures;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\IDBConnection;
use OCP\IGroupManager;
use OCP\IL10N;
use OCP\IURLGenerator;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * Imports schemas with nested objects and lists of objects into a set of related tables, kept in
 * memory, and exports them back.
 */
class TableSchemaNestedImportTest extends TestCase {
	/** @var array<int, Table> */
	private array $tables = [];
	/** @var array<int, Column> */
	private array $columns = [];
	private int $nextTableId = 1;
	private int $nextColumnId = 100;
	/** @var array<int, true> tables the user cannot manage */
	private array $unmanageable = [];
	/** @var array<int, true> tables the user cannot read */
	private array $unreadable = [];
	/** @var list<array{technicalName: string, status: string}> */
	private array $formatPreview = [];
	/** @var array<int, list<ContextNodeRelation>> the places of tables in applications, by table id */
	private array $places = [];
	/** @var list<array{contextId: int, nodeId: int, permissions: int}> */
	private array $placed = [];
	private ?string $failOnTitle = null;
	private IDBConnection&MockObject $db;
	private TableSchemaService $service;

	protected function setUp(): void {
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(static fn (string $text, array $parameters = []): string => vsprintf($text, $parameters));

		$installed = SchemaFixtures::formats();
		$formatService = $this->createMock(FormatService::class);
		$formatService->method('findUsableFormat')->willReturnCallback(static fn (string $technicalName): mixed => $installed[$technicalName] ?? null);

		$formatPackService = $this->createMock(FormatPackService::class);
		$formatPackService->method('previewDefinitions')->willReturnCallback(fn (): array => $this->formatPreview);
		$formatPackService->method('importDefinitions')->willReturn(['created' => [], 'replaced' => [], 'kept' => [], 'unchanged' => [], 'skipped' => []]);

		$columnMapper = $this->createMock(ColumnMapper::class);
		$columnMapper->method('findByUuid')->willReturnCallback(function (string $uuid): Column {
			foreach ($this->columns as $column) {
				if ($column->getUuid() === $uuid) {
					return $column;
				}
			}
			throw new DoesNotExistException('');
		});

		$permissionsService = $this->createMock(PermissionsService::class);
		$permissionsService->method('canManageTableById')->willReturnCallback(fn (int $id): bool => !isset($this->unmanageable[$id]));
		$permissionsService->method('canManageContextById')->willReturn(true);

		$contextService = $this->createMock(ContextService::class);
		$contextService->method('addNodeToContextById')->willReturnCallback(function (int $contextId, int $nodeId, int $nodeType, int $permissions): ContextNodeRelation {
			$this->placed[] = ['contextId' => $contextId, 'nodeId' => $nodeId, 'permissions' => $permissions];
			return $this->place($contextId, $nodeId, $permissions);
		});

		$contextNodeRelationMapper = $this->createMock(ContextNodeRelationMapper::class);
		$contextNodeRelationMapper->method('findAllByNode')->willReturnCallback(fn (int $type, int $id): array => $this->places[$id] ?? []);

		$groupManager = $this->createMock(IGroupManager::class);
		$groupManager->method('isAdmin')->willReturn(true);

		$this->db = $this->createMock(IDBConnection::class);

		$this->service = new TableSchemaService(
			$this->tableService(),
			$this->columnService(),
			$columnMapper,
			$formatService,
			$formatPackService,
			new TableSchemaExporter($formatService),
			new TableSchemaParser(new FormatPackReader(new FormatRuleEvaluator(), $this->createMock(FormatMapper::class), $l10n), $l10n),
			$groupManager,
			$this->db,
			$this->createMock(IURLGenerator::class),
			$l10n,
			$this->relationTargetService(),
			$permissionsService,
			$contextService,
			$contextNodeRelationMapper,
		);
	}

	private function tableService(): TableService&MockObject {
		$tableService = $this->createMock(TableService::class);
		$tableService->method('create')->willReturnCallback(function (string $title, string $template, ?string $emoji, ?string $description, ?string $userId, ?string $uuid): Table {
			if ($title === $this->failOnTitle) {
				throw new InternalError('The table could not be created.');
			}
			foreach ($this->tables as $existing) {
				if ($existing->getUuid() === $uuid) {
					$uuid = null;
				}
			}
			$table = new Table();
			$table->setId($this->nextTableId++);
			$table->setUuid($uuid);
			$table->setTitle($title);
			$table->setDescription((string)$description);
			if ($emoji !== null) {
				$table->setEmoji($emoji);
			}
			$table->setOwnership((string)$userId);
			return $this->tables[$table->getId()] = $table;
		});
		$tableService->method('find')->willReturnCallback(function (int $id): Table {
			if (isset($this->unreadable[$id])) {
				throw new \OCA\Tables\Errors\PermissionError('');
			}
			return $this->tables[$id] ?? throw new NotFoundError('');
		});
		$tableService->method('update')->willReturnCallback(function (int $id, ?string $title, ?string $emoji, ?string $description): Table {
			$table = $this->tables[$id];
			$table->setTitle((string)$title);
			$table->setDescription((string)$description);
			return $table;
		});
		return $tableService;
	}

	private function columnService(): ColumnService&MockObject {
		$columnService = $this->createMock(ColumnService::class);
		$columnService->method('importColumn')->willReturnCallback(function (Table $table, array $data): int {
			$column = Column::fromDto(ColumnDto::createFromArray($data));
			$column->setId($this->nextColumnId++);
			$column->setTableId($table->getId());
			return ($this->columns[$column->getId()] = $column)->getId();
		});
		$columnService->method('findAllByTable')->willReturnCallback(
			fn (int $tableId): array => array_values(array_filter($this->columns, static fn (Column $column): bool => $column->getTableId() === $tableId)),
		);
		$columnService->method('update')->willReturnCallback(function (int $id, ?string $userId, ColumnDto $dto): Column {
			$stored = $this->columns[$id];
			$column = Column::fromDto($dto);
			$column->setId($id);
			$column->setTableId($stored->getTableId());
			return $this->columns[$id] = $column;
		});
		$columnService->method('delete')->willReturnCallback(function (int $id): Column {
			$column = $this->columns[$id];
			unset($this->columns[$id]);
			return $column;
		});
		return $columnService;
	}

	/**
	 * Resolves references to the tables in memory by uuid, as RelationTargetService does.
	 */
	private function relationTargetService(): RelationTargetService&MockObject {
		$service = $this->createMock(RelationTargetService::class);
		$service->method('reference')->willReturnCallback(function (Column $column): ?array {
			$settings = $column->getCustomSettingsArray();
			$target = $this->tables[(int)($settings[Column::RELATION_TARGET_ID] ?? 0)] ?? null;
			return $column->getType() === Column::TYPE_RELATION && $target !== null ? ['type' => 'table', 'uuid' => $target->getUuid()] : null;
		});
		$service->method('attach')->willReturnCallback(function (int $columnId, array $reference, string $userId, array $importedNodes): bool {
			$resolved = $this->resolve($reference, $importedNodes);
			if ($resolved === null) {
				return false;
			}
			$column = $this->columns[$columnId];
			$column->setCustomSettings(json_encode(RelationTargetService::withoutTarget($column->getCustomSettingsArray()) + $resolved));
			return true;
		});
		$service->method('importSettings')->willReturnCallback(function (array $incoming, array $stored, string $userId, array $importedNodes): array {
			$settings = RelationTargetService::withoutTarget($incoming);
			if (!array_key_exists(RelationTargetService::REFERENCE, $incoming)) {
				return $settings + array_intersect_key($stored, array_flip([Column::RELATION_TYPE, Column::RELATION_TARGET_ID, Column::RELATION_LABEL_COLUMN]));
			}
			$reference = RelationTargetService::referenceIn($incoming);
			return $settings + ($reference !== null ? ($this->resolve($reference, $importedNodes) ?? []) : []);
		});
		$service->method('canResolve')->willReturn(true);
		return $service;
	}

	/**
	 * @param array<string, int> $importedNodes
	 * @return ?array<string, mixed>
	 */
	private function resolve(array $reference, array $importedNodes): ?array {
		$targetId = $importedNodes['table:' . $reference['uuid']] ?? null;
		foreach ($this->tables as $table) {
			$targetId ??= $table->getUuid() === $reference['uuid'] ? $table->getId() : null;
		}
		if ($targetId === null) {
			return null;
		}
		$resolved = [Column::RELATION_TYPE => 'table', Column::RELATION_TARGET_ID => $targetId];
		foreach ($this->columns as $column) {
			if ($column->getTableId() === $targetId && $column->getTechnicalName() === ($reference['labelColumn']['technicalName'] ?? null)) {
				$resolved[Column::RELATION_LABEL_COLUMN] = $column->getId();
			}
		}
		return $resolved;
	}

	private function place(int $contextId, int $tableId, int $permissions): ContextNodeRelation {
		$place = new ContextNodeRelation();
		$place->setContextId($contextId);
		$place->setNodeId($tableId);
		$place->setNodeType(0);
		$place->setPermissions($permissions);
		return $place;
	}

	/**
	 * A customer schema of another tool: an address by reference, tags, scores, and orders with
	 * order lines.
	 *
	 * @return array<string, mixed>
	 */
	private static function customerSchema(): array {
		return [
			'$schema' => 'https://json-schema.org/draft/2020-12/schema',
			'title' => 'Customers',
			'type' => 'object',
			'$defs' => [
				'Address' => [
					'type' => 'object',
					'title' => 'Addresses',
					'properties' => [
						'street' => ['type' => 'string', 'maxLength' => 100],
						'postcode' => ['type' => 'string', 'format' => 'nl.bsn'],
					],
					'required' => ['street'],
				],
			],
			'properties' => [
				'name' => ['type' => 'string'],
				'tags' => ['type' => 'array', 'items' => ['type' => 'string'], 'maxItems' => 5],
				'scores' => ['type' => 'array', 'items' => ['type' => 'integer']],
				'address' => ['$ref' => '#/$defs/Address'],
				'orders' => ['type' => 'array', 'title' => 'Orders', 'items' => [
					'type' => 'object',
					'properties' => [
						'number' => ['type' => 'string'],
						'placed' => ['type' => 'string', 'format' => 'date'],
						'lines' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => [
							'sku' => ['type' => 'string'],
							'quantity' => ['type' => 'integer'],
						]]],
					],
				]],
			],
			'required' => ['name'],
		];
	}

	private function tableByTitle(string $title): Table {
		foreach ($this->tables as $table) {
			if ($table->getTitle() === $title) {
				return $table;
			}
		}
		$this->fail('There is no table ' . $title);
	}

	private function columnOf(Table $table, string $technicalName): Column {
		foreach ($this->columns as $column) {
			if ($column->getTableId() === $table->getId() && $column->getTechnicalName() === $technicalName) {
				return $column;
			}
		}
		$this->fail('The table ' . $table->getTitle() . ' has no column ' . $technicalName);
	}

	/**
	 * @return array<string, mixed>
	 */
	private function export(int $tableId): array {
		return json_decode(json_encode($this->service->export($tableId, 'alice'), JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);
	}

	public function testASchemaWithNestedObjectsAndListsImportsIntoRelatedTables(): void {
		$this->db->expects($this->once())->method('commit');

		$result = $this->service->importAsNewTable(self::customerSchema(), [], 'alice');

		$this->assertSame(['address', 'orders', 'orders.lines'], array_column($result['childTables'], 'path'));
		$this->assertSame(['Addresses', 'Orders', 'Orders lines'], array_column($result['childTables'], 'title'));
		$this->assertSame(['address.postcode'], $result['brokenColumns']);
		$this->assertSame([], $result['unresolvedRelations']);

		$customers = $this->tableByTitle('Customers');
		$this->assertSame([Column::TYPE_ARRAY, 'text-line'], [$this->columnOf($customers, 'tags')->getType(), $this->columnOf($customers, 'tags')->getSubtype()]);
		$address = $this->columnOf($customers, 'address')->getCustomSettingsArray();
		$this->assertSame($this->tableByTitle('Addresses')->getId(), $address[Column::RELATION_TARGET_ID]);
		$this->assertSame($this->columnOf($this->tableByTitle('Addresses'), 'street')->getId(), $address[Column::RELATION_LABEL_COLUMN]);
		$this->assertSame(Column::RELATION_DELETE_CASCADE, $address[Column::RELATION_ON_DELETE]);
		$this->assertArrayNotHasKey(Column::RELATION_ON_TARGET_DELETE, $address);
		$this->assertTrue($this->columnOf($customers, 'orders')->isMultiRelation());
		$lines = $this->columnOf($this->tableByTitle('Orders'), 'lines');
		$this->assertTrue($lines->isChildRelation());
		$this->assertSame($this->tableByTitle('Orders lines')->getId(), $lines->getCustomSettingsArray()[Column::RELATION_TARGET_ID]);
		$this->assertSame('alice', $this->tableByTitle('Orders lines')->getOwnership());
	}

	public function testAnExportImportsBackAsAnEquivalentSchema(): void {
		$first = $this->service->importAsNewTable(self::customerSchema(), [], 'alice');
		$exported = $this->export($first['table']['id']);

		$second = $this->service->importAsNewTable($exported, [], 'alice');
		$reexported = $this->export($second['table']['id']);

		$this->assertCount(8, $this->tables);
		$this->assertSame(self::withoutIds($exported), self::withoutIds($reexported));
		$this->assertSame('Addresses', $reexported['properties']['address']['x-tables-child-table']['title']);
		$this->assertSame('street', $reexported['properties']['address']['x-tables-child-table']['labelColumn']);
		$this->assertSame(['street'], $reexported['properties']['address']['required']);
		$this->assertSame('object', $reexported['properties']['orders']['items']['properties']['lines']['items']['type']);
	}

	/**
	 * @param array<array-key, mixed> $schema
	 * @return array<array-key, mixed>
	 */
	private static function withoutIds(array $schema): array {
		unset($schema['$id'], $schema['x-tables-uuid'], $schema['x-tables-column-id'], $schema['uuid']);
		foreach ($schema as $key => $value) {
			if (is_array($value)) {
				$schema[$key] = self::withoutIds($value);
			}
		}
		return $schema;
	}

	public function testAFailureHalfwayLeavesNothing(): void {
		$this->failOnTitle = 'Orders lines';
		$this->db->expects($this->once())->method('beginTransaction');
		$this->db->expects($this->once())->method('rollBack');
		$this->db->expects($this->never())->method('commit');

		$this->expectException(InternalError::class);

		$this->service->importAsNewTable(self::customerSchema(), [], 'alice');
	}

	public function testAChildTableGoesInTheOneApplicationOfItsParent(): void {
		$this->service->importAsNewTable(['title' => 'Customers', 'type' => 'object', 'properties' => ['name' => ['type' => 'string']]], [], 'alice');
		$customers = $this->tableByTitle('Customers');
		$this->places[$customers->getId()] = [$this->place(5, $customers->getId(), 15)];
		$schema = $this->export($customers->getId());
		$schema['properties']['address'] = self::customerSchema()['$defs']['Address'];

		$result = $this->service->importIntoTable($customers->getId(), $schema, [], 'alice');

		$this->assertSame([['path' => 'address', 'id' => 2, 'title' => 'Addresses', 'created' => true]], $result['childTables']);
		$this->assertSame([['contextId' => 5, 'nodeId' => 2, 'permissions' => 15]], $this->placed);
	}

	public function testAChildTableOfATableInSeveralApplicationsIsInNone(): void {
		$this->service->importAsNewTable(['title' => 'Customers', 'type' => 'object', 'properties' => ['name' => ['type' => 'string']]], [], 'alice');
		$customers = $this->tableByTitle('Customers');
		$this->places[$customers->getId()] = [$this->place(5, $customers->getId(), 15), $this->place(6, $customers->getId(), 1)];
		$schema = $this->export($customers->getId());
		$schema['properties']['address'] = self::customerSchema()['$defs']['Address'];

		$this->service->importIntoTable($customers->getId(), $schema, [], 'alice');

		$this->assertSame([], $this->placed);
	}

	public function testAnExportOfTheTablesChangesNothing(): void {
		$result = $this->service->importAsNewTable(self::customerSchema(), [], 'alice');

		$changes = $this->service->previewChanges($result['table']['id'], $this->export($result['table']['id']), 'alice');

		$this->assertFalse($changes['hasChanges']);
		$this->assertSame([], $changes['childTables']['create']);
		$this->assertSame(['address', 'orders', 'orders.lines'], array_column($changes['childTables']['change'], 'path'));
		$this->assertSame([false, false, false], array_column($changes['childTables']['change'], 'hasChanges'));
		$this->assertSame([], $changes['relations']);
	}

	public function testThePreviewShowsTheChangesInChildTablesAndTheChildTablesToCreate(): void {
		$result = $this->service->importAsNewTable(self::customerSchema(), [], 'alice');
		$schema = $this->export($result['table']['id']);
		$schema['properties']['address']['properties']['city'] = ['type' => 'string', 'title' => 'City'];
		unset($schema['properties']['orders']['items']['properties']['lines']['items']['properties']['quantity']);
		$schema['properties']['contacts'] = ['type' => 'array', 'title' => 'Contacts', 'items' => ['type' => 'object', 'properties' => [
			'phone' => ['type' => 'string'],
			'notes' => ['type' => 'object', 'properties' => ['text' => ['type' => 'string']]],
		]]];

		$changes = $this->service->previewChanges($result['table']['id'], $schema, 'alice');

		$this->assertTrue($changes['hasChanges']);
		$this->assertSame(['contacts'], array_column($changes['columns']['add'], 'technicalName'));
		$byPath = array_column($changes['childTables']['change'], null, 'path');
		$this->assertSame(['city'], array_column($byPath['address']['columns']['add'], 'technicalName'));
		$this->assertTrue($byPath['address']['hasChanges']);
		$this->assertSame(['quantity'], array_column($byPath['orders.lines']['columns']['remove'], 'technicalName'));
		$this->assertFalse($byPath['orders']['hasChanges']);
		$this->assertSame(['contacts', 'contacts.notes'], array_column($changes['childTables']['create'], 'path'));
		$this->assertSame(['phone', 'notes'], array_column($changes['childTables']['create'][0]['columns'], 'technicalName'));
		$this->assertSame([
			['path' => 'contacts', 'title' => 'Contacts', 'childTable' => 'Contacts', 'multiple' => true, 'onDelete' => 'cascade'],
			['path' => 'contacts.notes', 'title' => 'notes', 'childTable' => 'Contacts notes', 'multiple' => false, 'onDelete' => 'cascade'],
		], $changes['relations']);
	}

	public function testAnImportChangesTheChildTablesAndCreatesNewOnes(): void {
		$result = $this->service->importAsNewTable(self::customerSchema(), [], 'alice');
		$customersId = $result['table']['id'];
		$schema = $this->export($customersId);
		$schema['properties']['address']['properties']['city'] = ['type' => 'string', 'title' => 'City'];
		$schema['properties']['address']['properties']['street']['maxLength'] = 200;
		unset($schema['properties']['orders']['items']['properties']['lines']['items']['properties']['quantity']);
		$schema['properties']['contacts'] = ['type' => 'array', 'title' => 'Contacts', 'items' => ['type' => 'object', 'properties' => ['phone' => ['type' => 'string']]]];
		$tablesBefore = count($this->tables);

		$imported = $this->service->importIntoTable($customersId, $schema, [], 'alice');

		$this->assertSame($tablesBefore + 1, count($this->tables));
		$addresses = $this->tableByTitle('Addresses');
		$this->assertSame('City', $this->columnOf($addresses, 'city')->getTitle());
		$this->assertSame(200, $this->columnOf($addresses, 'street')->getTextMaxLength());
		$lines = $this->tableByTitle('Orders lines');
		$this->assertSame(['sku'], array_map(static fn (Column $column): string => $column->getTechnicalName(), array_values(array_filter($this->columns, static fn (Column $column): bool => $column->getTableId() === $lines->getId()))));
		$contacts = $this->columnOf($this->tableByTitle('Customers'), 'contacts')->getCustomSettingsArray();
		$this->assertSame($this->tableByTitle('Contacts')->getId(), $contacts[Column::RELATION_TARGET_ID]);
		$this->assertSame($addresses->getId(), $this->columnOf($this->tableByTitle('Customers'), 'address')->getCustomSettingsArray()[Column::RELATION_TARGET_ID], 'a relation keeps its child table');
		$this->assertSame(['contacts', 'address', 'orders', 'orders.lines'], array_column($imported['childTables'], 'path'));
		$this->assertSame([true, false, false, false], array_column($imported['childTables'], 'created'));
		$this->assertSame(['address.postcode'], $imported['brokenColumns']);
	}

	public function testAnImportRefusesToChangeAChildTableTheUserCannotManage(): void {
		$result = $this->service->importAsNewTable(self::customerSchema(), [], 'alice');
		$schema = $this->export($result['table']['id']);
		$schema['properties']['address']['properties']['city'] = ['type' => 'string'];
		$this->unmanageable[$this->tableByTitle('Addresses')->getId()] = true;

		$this->expectException(ChildTablePermissionError::class);
		$this->expectExceptionMessage('The property address describes the table Addresses, which you cannot manage, so the import cannot change it.');

		$this->service->importIntoTable($result['table']['id'], $schema, [], 'alice');
	}

	public function testAChildTableTheUserCannotManageMayStayAsItIs(): void {
		$result = $this->service->importAsNewTable(self::customerSchema(), [], 'alice');
		$schema = $this->export($result['table']['id']);
		$schema['properties']['name']['title'] = 'Full name';
		$this->unmanageable[$this->tableByTitle('Addresses')->getId()] = true;

		$this->service->importIntoTable($result['table']['id'], $schema, [], 'alice');

		$this->assertSame('Full name', $this->columnOf($this->tableByTitle('Customers'), 'name')->getTitle());
	}

	public function testThePreviewRefusesAChildTableTheUserCannotRead(): void {
		$result = $this->service->importAsNewTable(self::customerSchema(), [], 'alice');
		$schema = $this->export($result['table']['id']);
		$this->unreadable[$this->tableByTitle('Addresses')->getId()] = true;

		$this->expectException(ChildTablePermissionError::class);
		$this->expectExceptionMessage('The property address describes a table you have no access to');

		$this->service->previewChanges($result['table']['id'], $schema, 'alice');
	}

	public function testANestedObjectForARelationToAViewIsRefused(): void {
		$this->service->importAsNewTable(['title' => 'Customers', 'type' => 'object', 'properties' => [
			'contact' => ['type' => 'string', 'format' => 'uuid', 'x-tables-relation-target' => ['type' => 'view', 'uuid' => '0192a6e4-0000-7000-8000-000000000009']],
		]], [], 'alice');
		$customers = $this->tableByTitle('Customers');
		$this->columnOf($customers, 'contact')->setCustomSettings(json_encode([Column::RELATION_TYPE => 'view', Column::RELATION_TARGET_ID => 9]));

		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage('The property contact holds a nested object, while the column contact points at a view');

		$this->service->previewChanges($customers->getId(), ['title' => 'Customers', 'type' => 'object', 'properties' => [
			'contact' => ['type' => 'object', 'properties' => ['name' => ['type' => 'string']]],
		]], 'alice');
	}

	public function testAFormatConflictInAChildTableAsksForAChoice(): void {
		$this->formatPreview = [['technicalName' => 'xx.code', 'status' => 'conflict']];
		$definition = ['technicalName' => 'xx.code', 'label' => 'Code', 'type' => 'text', 'version' => '1.0.0', 'example' => '1234', 'rule' => ['match' => [['var' => 'value'], '^[0-9]+$']]];

		try {
			$this->service->importAsNewTable(['title' => 'Customers', 'type' => 'object', 'properties' => [
				'address' => ['type' => 'object', 'properties' => [
					'code' => ['type' => 'string', 'x-tables-type' => 'text', 'x-tables-subtype' => 'line', 'x-tables-format' => 'xx.code', 'x-tables-format-definition' => $definition],
				]],
			]], [], 'admin');
			$this->fail('A conflicting format in a child table was imported without a choice.');
		} catch (FormatImportConflictError $e) {
			$this->assertSame('xx.code', $e->conflicts[0]['technicalName']);
			$this->assertSame([], $this->tables);
		}
	}
}
