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
use OCA\Tables\Errors\SchemaImportConflictError;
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
use OCA\Tables\Service\FormatValueValidator;
use OCA\Tables\Validation\ColumnDtoValidator;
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
	/** @var list<list<mixed>> the arguments RelationTargetService::importSettings() was called with */
	private array $importSettingsCalls = [];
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
			new ColumnDtoValidator(),
			$this->createMock(FormatValueValidator::class),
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
			$this->importSettingsCalls[] = func_get_args();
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
		$this->assertSame(['string', ['string', 'null']], [$reexported['properties']['address']['properties']['street']['type'], $reexported['properties']['address']['properties']['postcode']['type']], 'a column of a child table that is not mandatory may hold null');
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

		$result = $this->service->importIntoTable($customers->getId(), $schema, [], [], 'alice');

		$this->assertSame([['path' => 'address', 'id' => 2, 'title' => 'Addresses', 'created' => true]], $result['childTables']);
		$this->assertSame([['contextId' => 5, 'nodeId' => 2, 'permissions' => 15]], $this->placed);
	}

	public function testAChildTableOfATableInSeveralApplicationsIsInNone(): void {
		$this->service->importAsNewTable(['title' => 'Customers', 'type' => 'object', 'properties' => ['name' => ['type' => 'string']]], [], 'alice');
		$customers = $this->tableByTitle('Customers');
		$this->places[$customers->getId()] = [$this->place(5, $customers->getId(), 15), $this->place(6, $customers->getId(), 1)];
		$schema = $this->export($customers->getId());
		$schema['properties']['address'] = self::customerSchema()['$defs']['Address'];

		$this->service->importIntoTable($customers->getId(), $schema, [], [], 'alice');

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
		try {
			$this->service->importIntoTable($customersId, $schema, [], [], 'alice');
			$this->fail('The import removed a column of a child table without confirmation.');
		} catch (SchemaImportConflictError $e) {
			$this->assertSame(['orders.lines.quantity'], $e->removeColumns, 'a column of a child table is named by its path');
			$this->assertSame($tablesBefore, count($this->tables));
		}

		$imported = $this->service->importIntoTable($customersId, $schema, [], ['orders.lines.quantity'], 'alice');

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

		$this->service->importIntoTable($result['table']['id'], $schema, [], [], 'alice');
	}

	public function testAChildTableTheUserCannotManageMayStayAsItIs(): void {
		$result = $this->service->importAsNewTable(self::customerSchema(), [], 'alice');
		$schema = $this->export($result['table']['id']);
		$schema['properties']['name']['title'] = 'Full name';
		$this->unmanageable[$this->tableByTitle('Addresses')->getId()] = true;

		$this->service->importIntoTable($result['table']['id'], $schema, [], [], 'alice');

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

	/**
	 * Five levels of definitions, each with the given number of properties that refer to the next
	 * level: a schema of about a kilobyte that describes the number to the fifth child tables.
	 *
	 * @return array<string, mixed>
	 */
	private static function multiplyingSchema(int $perLevel): array {
		$defs = ['L5' => ['type' => 'object', 'properties' => ['v' => ['type' => 'string']]]];
		$properties = [];
		for ($level = 4; $level >= 0; $level--) {
			$properties = [];
			for ($i = 0; $i < $perLevel; $i++) {
				$properties['p' . $i] = ['$ref' => '#/$defs/L' . ($level + 1)];
			}
			if ($level > 0) {
				$defs['L' . $level] = ['type' => 'object', 'properties' => $properties];
			}
		}
		return ['title' => 'Customers', 'type' => 'object', 'properties' => $properties, '$defs' => $defs];
	}

	public function testASchemaThatMultipliesChildTablesByReferenceIsRefusedBeforeAnythingIsCreated(): void {
		$schema = self::multiplyingSchema(8);
		$this->assertLessThan(1500, strlen(json_encode($schema, JSON_THROW_ON_ERROR)));
		$this->db->expects($this->never())->method('beginTransaction');

		try {
			$this->service->importAsNewTable($schema, [], 'alice');
			$this->fail('A schema that describes 37448 child tables was imported.');
		} catch (BadRequestError $e) {
			$this->assertStringContainsString('more than 50 nested objects and lists of objects', $e->getMessage());
			$this->assertSame([], $this->tables);
		}
	}

	public function testThePreviewAndAnImportIntoATableRefuseTooManyChildTablesToo(): void {
		$result = $this->service->importAsNewTable(['title' => 'Customers', 'type' => 'object', 'properties' => ['name' => ['type' => 'string']]], [], 'alice');
		$tableId = $result['table']['id'];
		$schema = self::multiplyingSchema(8);

		foreach ([
			fn () => $this->service->previewChanges($tableId, $schema, 'alice'),
			fn () => $this->service->importIntoTable($tableId, $schema, [], [], 'alice'),
		] as $call) {
			try {
				$call();
				$this->fail('Too many child tables were accepted.');
			} catch (BadRequestError $e) {
				$this->assertStringContainsString('more than 50 nested objects', $e->getMessage());
			}
		}
		$this->assertCount(1, $this->tables);
	}

	/**
	 * Adds a relation column to the table that holds the child table as a nested object.
	 */
	private function addChildRelation(Table $table, string $technicalName, Table $child): Column {
		$column = new Column();
		$column->setId($this->nextColumnId++);
		$column->setTableId($table->getId());
		$column->setTitle($technicalName);
		$column->setTechnicalName($technicalName);
		$column->setType(Column::TYPE_RELATION);
		$column->setSubtype('');
		$column->setCustomSettings(json_encode([
			Column::RELATION_TYPE => 'table', Column::RELATION_TARGET_ID => $child->getId(),
			Column::RELATION_ON_DELETE => Column::RELATION_DELETE_CASCADE, Column::RELATION_CHILD_TABLE => true,
		]));
		return $this->columns[$column->getId()] = $column;
	}

	public function testAnExportHoldsEachChildTableOnceAndRefersToItElsewhere(): void {
		$result = $this->service->importAsNewTable(['title' => 'Customers', 'type' => 'object', 'properties' => [
			'home' => ['type' => 'object', 'title' => 'Addresses', 'properties' => ['street' => ['type' => 'string']]],
		]], [], 'alice');
		$customers = $this->tableByTitle('Customers');
		$addresses = $this->tableByTitle('Addresses');
		$this->addChildRelation($customers, 'work', $addresses);

		$schema = $this->export($result['table']['id']);

		$this->assertSame(['object', 'null'], $schema['properties']['home']['type'], 'not mandatory');
		$this->assertArrayNotHasKey('x-tables-child-table', $schema['properties']['work']);
		$this->assertSame($addresses->getUuid(), $schema['properties']['work']['x-tables-relation-target']['uuid']);

		$preview = $this->service->previewChanges($customers->getId(), $schema, 'alice');
		$this->assertFalse($preview['hasChanges'], 'the export of the tables imports back into them without changes');

		$tablesBefore = count($this->tables);
		$copy = $this->service->importAsNewTable($schema, [], 'alice');
		$this->assertCount($tablesBefore + 2, $this->tables, 'the copy has one child table, as the original');
		$copiedChild = $copy['childTables'][0]['id'];
		$copied = array_values(array_filter($this->columns, static fn (Column $column): bool => $column->getTableId() === $copy['table']['id']));
		$this->assertSame([$copiedChild, $copiedChild], array_map(static fn (Column $column): int => $column->getCustomSettingsArray()[Column::RELATION_TARGET_ID], $copied));
	}

	public function testAnExportOfChildTablesThatMultiplyStaysAsLargeAsTheTables(): void {
		$this->service->importAsNewTable(['title' => 'Level 0', 'type' => 'object', 'properties' => ['name' => ['type' => 'string']]], [], 'alice');
		$levels = [$this->tableByTitle('Level 0')];
		for ($level = 1; $level <= 5; $level++) {
			$this->service->importAsNewTable(['title' => 'Level ' . $level, 'type' => 'object', 'properties' => ['name' => ['type' => 'string']]], [], 'alice');
			$levels[$level] = $this->tableByTitle('Level ' . $level);
			for ($i = 0; $i < 8; $i++) {
				$this->addChildRelation($levels[$level - 1], 'p' . $i, $levels[$level]);
			}
		}

		$json = json_encode($this->service->export($levels[0]->getId(), 'alice'), JSON_THROW_ON_ERROR);

		$this->assertSame(5, substr_count($json, '"x-tables-child-table"'), 'each level is nested once, the other relations refer to it');
	}

	public function testAnExportNestsAtMostTheChildTablesAnImportTakes(): void {
		$properties = [];
		for ($i = 0; $i <= TableSchemaParser::MAX_CHILD_TABLES; $i++) {
			$properties['p' . $i] = ['type' => 'object', 'properties' => ['v' => ['type' => 'string']]];
		}
		unset($properties['p' . TableSchemaParser::MAX_CHILD_TABLES]);
		$result = $this->service->importAsNewTable(['title' => 'Customers', 'type' => 'object', 'properties' => $properties], [], 'alice');
		$this->assertCount(TableSchemaParser::MAX_CHILD_TABLES, $result['childTables'], 'a schema can hold as many child tables as the limit');
		$customers = $this->tableByTitle('Customers');
		$this->service->importAsNewTable(['title' => 'One more', 'type' => 'object', 'properties' => ['v' => ['type' => 'string']]], [], 'alice');
		$oneMore = $this->tableByTitle('One more');
		$this->addChildRelation($customers, 'extra', $oneMore);

		$schema = $this->export($customers->getId());

		$this->assertSame(TableSchemaParser::MAX_CHILD_TABLES, substr_count(json_encode($schema, JSON_THROW_ON_ERROR), '"x-tables-child-table"'));
		$this->assertSame($oneMore->getUuid(), $schema['properties']['extra']['x-tables-relation-target']['uuid']);
		$this->service->previewChanges($customers->getId(), $schema, 'alice');
	}

	public function testAChangedEmojiOfAChildTableTheUserCannotManageIsRefused(): void {
		$result = $this->service->importAsNewTable(self::customerSchema(), [], 'alice');
		$schema = $this->export($result['table']['id']);
		$schema['properties']['address']['x-tables-child-table']['emoji'] = '🏠';
		$this->unmanageable[$this->tableByTitle('Addresses')->getId()] = true;

		$changes = null;
		try {
			$changes = $this->service->previewChanges($result['table']['id'], $schema, 'alice');
		} catch (ChildTablePermissionError) {
		}
		$this->assertNull($changes, 'the preview refuses the change as the import does');
		$this->expectException(ChildTablePermissionError::class);

		$this->service->importIntoTable($result['table']['id'], $schema, [], [], 'alice');
	}

	public function testANestedObjectForARelationToATableThatIsNotItsChildTableIsRefused(): void {
		$this->service->importAsNewTable(['title' => 'Contacts', 'type' => 'object', 'properties' => ['name' => ['type' => 'string']]], [], 'alice');
		$contacts = $this->tableByTitle('Contacts');
		$this->service->importAsNewTable(['title' => 'Customers', 'type' => 'object', 'properties' => [
			'contact' => ['type' => 'string', 'format' => 'uuid', 'title' => 'Contact', 'x-tables-relation-target' => ['type' => 'table', 'uuid' => (string)$contacts->getUuid()]],
		]], [], 'alice');
		$customers = $this->tableByTitle('Customers');
		$this->assertSame($contacts->getId(), $this->columnOf($customers, 'contact')->getCustomSettingsArray()[Column::RELATION_TARGET_ID]);
		$schema = ['title' => 'Customers', 'type' => 'object', 'properties' => [
			'contact' => ['type' => 'object', 'properties' => ['email' => ['type' => 'string']]],
		]];
		$message = 'The property contact holds a nested object, while the column Contact is a relation to the table Contacts, which is not its child table.';

		foreach ([
			fn () => $this->service->previewChanges($customers->getId(), $schema, 'alice'),
			fn () => $this->service->importIntoTable($customers->getId(), $schema, [], [], 'alice'),
		] as $call) {
			try {
				$call();
				$this->fail('A nested object changed a table that is not a child table.');
			} catch (BadRequestError $e) {
				$this->assertSame($message, $e->getMessage());
			}
		}
		$this->assertSame(['name'], array_map(static fn (Column $column): string => $column->getTechnicalName(), array_values(array_filter($this->columns, static fn (Column $column): bool => $column->getTableId() === $contacts->getId()))));
	}

	public function testASchemaOfAnotherToolKeepsTheTitleAndDescriptionOfAnExistingChildTable(): void {
		$result = $this->service->importAsNewTable(['title' => 'Customers', 'type' => 'object', 'properties' => [
			'address' => ['type' => 'object', 'properties' => ['street' => ['type' => 'string']]],
		]], [], 'alice');
		$address = $this->tableByTitle('Customers address');
		$this->tables[$address->getId()]->setTitle('Postal addresses');
		$this->tables[$address->getId()]->setDescription('Where to send the invoice');
		$this->unmanageable[$address->getId()] = true;
		$schema = $this->export($result['table']['id']);
		$schema['properties']['address'] = ['type' => 'object', 'properties' => ['street' => ['type' => 'string']]];

		$changes = $this->service->previewChanges($result['table']['id'], $schema, 'alice');
		$this->service->importIntoTable($result['table']['id'], $schema, [], [], 'alice');

		$this->assertSame(['from' => 'Postal addresses', 'to' => 'Postal addresses'], $changes['childTables']['change'][0]['title']);
		$this->assertFalse($changes['childTables']['change'][0]['hasChanges']);
		$this->assertSame('Postal addresses', $address->getTitle());
		$this->assertSame('Where to send the invoice', $address->getDescription());
	}

	public function testAnExistingChildRelationKeepsTheDeleteBehaviourTheSchemaDoesNotState(): void {
		$result = $this->service->importAsNewTable(self::customerSchema(), [], 'alice');
		$customers = $this->tableByTitle('Customers');
		$address = $this->columnOf($customers, 'address');
		$address->setCustomSettings(json_encode([Column::RELATION_ON_DELETE => Column::RELATION_DELETE_UNLINK] + $address->getCustomSettingsArray()));
		$schema = $this->export($result['table']['id']);
		unset($schema['properties']['address']['x-tables-custom-settings'][Column::RELATION_ON_DELETE]);

		$preview = $this->service->previewChanges($customers->getId(), $schema, 'alice');
		$this->service->importIntoTable($customers->getId(), $schema, [], [], 'alice');

		$this->assertFalse($preview['hasChanges'], 'a delete behaviour the schema does not state is no change');
		$this->assertSame(Column::RELATION_DELETE_UNLINK, $this->columnOf($customers, 'address')->getCustomSettingsArray()[Column::RELATION_ON_DELETE]);
	}

	public function testAChildRelationThatComesToCascadeOnTargetDeletesIsCheckedLikeAnyRelation(): void {
		$result = $this->service->importAsNewTable(self::customerSchema(), [], 'alice');
		$schema = $this->export($result['table']['id']);
		$schema['properties']['address']['x-tables-custom-settings'][Column::RELATION_ON_TARGET_DELETE] = Column::RELATION_DELETE_CASCADE;
		$this->importSettingsCalls = [];

		$this->service->importIntoTable($result['table']['id'], $schema, [], [], 'alice');

		$this->assertCount(1, $this->importSettingsCalls);
		[$incoming, $stored, , , $title] = $this->importSettingsCalls[0];
		$this->assertSame(Column::RELATION_DELETE_CASCADE, $incoming[Column::RELATION_ON_TARGET_DELETE]);
		$this->assertSame($this->tableByTitle('Addresses')->getId(), $stored[Column::RELATION_TARGET_ID], 'checked against the child table it points at');
		$this->assertSame('Addresses', $title, 'a refusal names the column');
	}

	public function testAColumnNameAChildTableCannotHaveIsRenamedWithAWarningNamingItsPath(): void {
		$result = $this->service->importAsNewTable(['title' => 'Customers', 'type' => 'object', 'properties' => [
			'address' => ['type' => 'object', 'title' => 'Addresses', 'properties' => ['id' => ['type' => 'string'], 'street' => ['type' => 'string']]],
		]], [], 'alice');

		$this->assertSame(['id_column', 'street'], array_map(static fn (Column $column): string => (string)$column->getTechnicalName(), array_values(array_filter($this->columns, fn (Column $column): bool => $column->getTableId() === $this->tableByTitle('Addresses')->getId()))));
		$this->assertContains('The property address.id becomes the column id_column, as a column cannot have that technical name.', $result['warnings']);
	}

	public function testAColumnOfAChildTableThatCannotBeCreatedIsRefusedByItsPath(): void {
		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage('The property address.street cannot be imported');

		$this->service->importAsNewTable(['title' => 'Customers', 'type' => 'object', 'properties' => [
			'address' => ['type' => 'object', 'properties' => ['street' => ['type' => 'string', 'title' => str_repeat('t', 201)]]],
		]], [], 'alice');
	}
}
