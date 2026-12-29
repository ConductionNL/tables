<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Service;

use OCA\Tables\Db\Column;
use OCA\Tables\Db\ColumnMapper;
use OCA\Tables\Db\ContextNodeRelationMapper;
use OCA\Tables\Db\Format;
use OCA\Tables\Db\FormatMapper;
use OCA\Tables\Dto\Column as ColumnDto;
use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Errors\FormatImportConflictError;
use OCA\Tables\Errors\SchemaImportConflictError;
use OCA\Tables\Formats\FormatLabelTranslator;
use OCA\Tables\Formats\FormatPackReader;
use OCA\Tables\Formats\FormatRuleEvaluator;
use OCA\Tables\JsonSchema\TableSchemaExporter;
use OCA\Tables\JsonSchema\TableSchemaParser;
use OCA\Tables\Service\ColumnService;
use OCA\Tables\Service\ContextService;
use OCA\Tables\Service\FailingValuesCounter;
use OCA\Tables\Service\FormatPackService;
use OCA\Tables\Service\FormatService;
use OCA\Tables\Service\FormatValueValidator;
use OCA\Tables\Service\PermissionsService;
use OCA\Tables\Service\RelationTargetService;
use OCA\Tables\Service\TableSchemaService;
use OCA\Tables\Service\TableService;
use OCA\Tables\Tests\Unit\JsonSchema\SchemaFixtures;
use OCA\Tables\Validation\ColumnDtoValidator;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IDBConnection;
use OCP\IGroupManager;
use OCP\IL10N;
use OCP\IURLGenerator;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class TableSchemaServiceTest extends TestCase {
	private const EXPORT_FILE = __DIR__ . '/../../formats/table-schema-export.json';

	private ColumnService&MockObject $columnService;
	private ColumnMapper&MockObject $columnMapper;
	private FormatPackService&MockObject $formatPackService;
	private bool $isAdmin = true;
	/** @var list<array{technicalName: string, status: string}> what the installed formats say about the definitions */
	private array $formatPreview = [];
	/** @var list<array<string, mixed>> */
	private array $importedColumns = [];
	private TableSchemaService $service;
	private TableService&MockObject $tableService;
	private FormatService&MockObject $formatService;
	private IGroupManager&MockObject $groupManager;
	private IL10N&MockObject $l10n;
	private RelationTargetService&MockObject $relationTargetService;
	private PermissionsService&MockObject $permissionsService;
	private ContextNodeRelationMapper&MockObject $contextNodeRelationMapper;
	private FormatValueValidator&MockObject $formatValueValidator;

	protected function setUp(): void {
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(static fn (string $text, array $parameters = []): string => vsprintf($text, $parameters));

		$installed = SchemaFixtures::formats();
		$formatService = $this->createMock(FormatService::class);
		$formatService->method('findUsableFormat')->willReturnCallback(static fn (string $technicalName): mixed => $installed[$technicalName] ?? null);

		$tableService = $this->createMock(TableService::class);
		$tableService->method('find')->willReturn(SchemaFixtures::table());
		$tableService->method('create')->willReturn(SchemaFixtures::table());

		$this->columnService = $this->createMock(ColumnService::class);
		$this->columnService->method('findAllByTable')->willReturn(SchemaFixtures::columns());
		$this->columnService->method('importColumn')->willReturnCallback(function ($table, array $column): int {
			$this->importedColumns[] = $column;
			return count($this->importedColumns);
		});

		$this->columnMapper = $this->createMock(ColumnMapper::class);
		$this->columnMapper->method('findByUuid')->willThrowException(new DoesNotExistException(''));

		$this->formatPackService = $this->createMock(FormatPackService::class);
		$this->formatPackService->method('previewDefinitions')->willReturnCallback(fn (): array => $this->formatPreview);
		$this->formatPackService->method('importDefinitions')->willReturn(['created' => [], 'replaced' => [], 'kept' => [], 'unchanged' => [], 'skipped' => []]);

		$groupManager = $this->createMock(IGroupManager::class);
		$groupManager->method('isAdmin')->willReturnCallback(fn (): bool => $this->isAdmin);

		$this->relationTargetService = $this->createMock(RelationTargetService::class);
		$this->relationTargetService->method('reference')->willReturnCallback(static fn (Column $column): ?array => SchemaFixtures::relationTargets()[$column->getId()] ?? null);

		$this->permissionsService = $this->createMock(PermissionsService::class);
		$this->contextNodeRelationMapper = $this->createMock(ContextNodeRelationMapper::class);

		$this->tableService = $tableService;
		$this->formatService = $formatService;
		$this->groupManager = $groupManager;
		$this->l10n = $l10n;
		$this->formatValueValidator = $this->createMock(FormatValueValidator::class);
		$this->formatValueValidator->method('assertPatternIsUsable')->willReturnCallback(static function (string $pattern): void {
			if ($pattern === '(?<=a)b') {
				throw new BadRequestError('The allowed pattern cannot be used');
			}
		});
		$this->service = $this->createService();
	}

	private function createService(): TableSchemaService {
		$formatService = $this->formatService;
		$l10n = $this->l10n;
		return new TableSchemaService(
			$this->tableService,
			$this->columnService,
			$this->columnMapper,
			$formatService,
			$this->formatPackService,
			new TableSchemaExporter($formatService),
			new TableSchemaParser(new FormatPackReader(new FormatRuleEvaluator(), $this->createMock(FormatMapper::class), $l10n), $l10n),
			$this->groupManager,
			new ColumnDtoValidator(),
			$this->formatValueValidator,
			$this->createMock(IDBConnection::class),
			$this->createMock(IURLGenerator::class),
			$l10n,
			$this->relationTargetService,
			$this->permissionsService,
			$this->createMock(ContextService::class),
			$this->contextNodeRelationMapper,
		);
	}

	public function testCreatesATableWithEveryColumnOfTheSchema(): void {
		$result = $this->service->importAsNewTable(self::export(), [], 'alice');

		$this->assertCount(21, $this->importedColumns);
		$this->assertSame('nl.postcode', $this->importedColumns[6]['format']);
		$this->assertSame(['bsn'], $result['brokenColumns'], 'nl.bsn is installed nowhere, so the column keeps its format and is broken');
	}

	public function testGivesNewUuidsToColumnsWhoseUuidIsTaken(): void {
		$this->columnMapper = $this->createMock(ColumnMapper::class);
		$this->columnMapper->method('findByUuid')->willReturn(new Column());
		$this->service = $this->createService();

		$this->service->importAsNewTable(self::export(), [], 'alice');

		$this->assertSame([null], array_values(array_unique(array_column($this->importedColumns, 'uuid'))));
	}

	public function testAnAdministratorChoosesForEveryConflictingFormat(): void {
		$this->formatPreview = [['technicalName' => 'nl.postcode', 'status' => 'conflict']];
		$this->columnService->expects($this->never())->method('importColumn');

		try {
			$this->service->importAsNewTable(self::export(), [], 'admin');
			$this->fail('The import replaced or kept a conflicting format without a choice.');
		} catch (FormatImportConflictError $e) {
			$this->assertSame('nl.postcode', $e->conflicts[0]['technicalName']);
		}
	}

	public function testAnAdministratorsChoiceIsPassedOn(): void {
		$this->formatPreview = [['technicalName' => 'nl.postcode', 'status' => 'conflict']];
		$this->formatPackService->expects($this->once())->method('importDefinitions')
			->with($this->anything(), 'custom', ['nl.postcode' => 'replace'], 'admin');

		$this->service->importAsNewTable(self::export(), ['nl.postcode' => 'replace'], 'admin');
	}

	public function testSomeoneElseKeepsTheInstalledFormatAndIsWarned(): void {
		$this->isAdmin = false;
		$this->formatPreview = [['technicalName' => 'nl.postcode', 'status' => 'conflict'], ['technicalName' => 'email', 'status' => 'core']];
		$this->formatPackService->expects($this->once())->method('importDefinitions')
			->with($this->anything(), 'custom', ['nl.postcode' => 'keep'], 'alice');

		$result = $this->service->importAsNewTable(self::export(), ['nl.postcode' => 'replace'], 'alice');

		$this->assertStringContainsString('Ask an administrator', $result['warnings'][0]);
		$this->assertStringContainsString('Tables ships the format email', $result['warnings'][1]);
	}

	public function testAnExportOfTheTableItselfChangesNothing(): void {
		$changes = $this->service->previewChanges(7, self::export(), 'alice');

		$this->assertSame([], $changes['columns']['add']);
		$this->assertSame([], $changes['columns']['modify']);
		$this->assertSame([], $changes['columns']['remove']);
		$this->assertFalse($changes['hasChanges']);
	}

	public function testPreviewsAddedChangedAndRemovedColumns(): void {
		$schema = self::export();
		unset($schema['properties']['notes']);
		$schema['properties']['name']['title'] = 'Full name';
		$schema['properties']['name']['maxLength'] = 200;
		$schema['properties']['vat'] = ['type' => 'string', 'title' => 'VAT number'];

		$changes = $this->service->previewChanges(7, $schema, 'alice');

		$this->assertSame(['vat'], array_column($changes['columns']['add'], 'technicalName'));
		$this->assertSame(['notes'], array_column($changes['columns']['remove'], 'technicalName'));
		$this->assertSame('name', $changes['columns']['modify'][0]['technicalName']);
		$this->assertSame(['from' => 'Name', 'to' => 'Full name'], $changes['columns']['modify'][0]['changes']['title']);
		$this->assertSame(['from' => 100, 'to' => 200], $changes['columns']['modify'][0]['changes']['textMaxLength']);
		$this->assertTrue($changes['hasChanges']);
	}

	/**
	 * @return array<string, array{string, string, mixed, string, mixed, mixed}>
	 */
	public static function changesFromAndToNothingProvider(): array {
		return [
			'a minimum of 0 where there was none' => ['employees', 'minimum', 0, 'numberMin', null, 0.0],
			'a number default of 0 where there was none' => ['revenue', 'default', 0, 'numberDefault', null, 0.0],
			'a maximum length of 0 where there was none' => ['notes', 'maxLength', 0, 'textMaxLength', null, 0],
		];
	}

	/**
	 * @dataProvider changesFromAndToNothingProvider
	 */
	public function testAChangeFromNothingToZeroIsAChange(string $property, string $keyword, mixed $value, string $field, mixed $from, mixed $to): void {
		$schema = self::export();
		$schema['properties'][$property][$keyword] = $value;

		$changes = $this->service->previewChanges(7, $schema, 'alice');

		$this->assertSame($property, $changes['columns']['modify'][0]['technicalName'] ?? null);
		$this->assertSame(['from' => $from, 'to' => $to], $changes['columns']['modify'][0]['changes'][$field]);
		$this->assertTrue($changes['hasChanges']);
	}

	public function testAnImportAppliesAMinimumOfZeroWhereThereWasNone(): void {
		$schema = self::export();
		$schema['properties']['employees']['minimum'] = 0;
		$this->columnService->expects($this->once())->method('update')
			->with(110, 'alice', $this->callback(static fn (ColumnDto $dto): bool => $dto->getNumberMin() === 0.0), true);

		$this->service->importIntoTable(7, $schema, [], [], 'alice');
	}

	public function testRemovingAMinimumOfZeroIsAChange(): void {
		$schema = self::export();
		unset($schema['properties']['revenue']['minimum']);

		$changes = $this->service->previewChanges(7, $schema, 'alice');

		$this->assertSame('revenue', $changes['columns']['modify'][0]['technicalName']);
		$this->assertSame(['from' => 0.0, 'to' => null], $changes['columns']['modify'][0]['changes']['numberMin']);
	}

	public function testAnEmptyTextDefaultIsNoDefault(): void {
		$schema = self::export();
		$schema['properties']['notes']['default'] = '';

		$this->assertFalse($this->service->previewChanges(7, $schema, 'alice')['hasChanges']);
	}

	public function testAnEmptyAllowedPatternIsNoPattern(): void {
		$schema = self::export();
		$schema['properties']['name']['x-tables-allowed-pattern'] = '';

		$this->assertFalse($this->service->previewChanges(7, $schema, 'alice')['hasChanges']);
	}

	public function testRemovingAnAllowedPatternIsAChange(): void {
		$schema = self::export();
		$schema['properties']['postcode']['x-tables-allowed-pattern'] = '';

		$changes = $this->service->previewChanges(7, $schema, 'alice');

		$this->assertSame('postcode', $changes['columns']['modify'][0]['technicalName']);
		$this->assertArrayHasKey('textAllowedPattern', $changes['columns']['modify'][0]['changes']);
	}

	public function testRemovingATextDefaultIsAChange(): void {
		$schema = self::export();
		$schema['properties']['nickname']['default'] = '';

		$changes = $this->service->previewChanges(7, $schema, 'alice');

		$this->assertSame('nickname', $changes['columns']['modify'][0]['technicalName']);
		$this->assertSame(['from' => 'none', 'to' => ''], $changes['columns']['modify'][0]['changes']['textDefault']);
	}

	public function testSettingsInAnotherOrderAreNoChange(): void {
		$schema = self::export();
		$schema['properties']['contact']['x-tables-custom-settings'] = array_reverse($schema['properties']['contact']['x-tables-custom-settings'], true);

		$this->assertFalse($this->service->previewChanges(7, $schema, 'alice')['hasChanges']);
	}

	public function testRefusesToChangeTheTypeOfAColumn(): void {
		$schema = self::export();
		$schema['properties']['notes'] = ['type' => 'integer', 'x-tables-uuid' => $schema['properties']['notes']['x-tables-uuid']];

		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage('The property notes would change the column Notes from text to number');

		$this->service->previewChanges(7, $schema, 'alice');
	}

	public function testAnImportMayChangeAColumnToAFormatThatIsMissing(): void {
		$schema = self::export();
		$schema['properties']['notes']['x-tables-subtype'] = 'line';
		$schema['properties']['notes']['x-tables-format'] = 'nl.notes';
		$this->columnService->expects($this->once())->method('update')
			->with(102, 'alice', $this->callback(static fn (ColumnDto $dto): bool => $dto->getSubtype() === 'line' && $dto->getFormat() === 'nl.notes'), true);

		$result = $this->service->importIntoTable(7, $schema, [], [], 'alice');

		$this->assertContains('notes', $result['brokenColumns']);
	}

	public function testAnImportWithoutTheFormatRemovesIt(): void {
		$schema = self::export();
		unset($schema['properties']['email']['x-tables-format']);
		$this->columnService->expects($this->once())->method('update')
			->with(105, 'alice', $this->callback(static fn (ColumnDto $dto): bool => $dto->getFormat() === ''), true);

		$this->service->importIntoTable(7, $schema, [], [], 'alice');
	}

	public function testRemovesNoColumnsUnlessTheCallerConfirmsThem(): void {
		$schema = self::export();
		unset($schema['properties']['notes'], $schema['properties']['profile']);
		$this->columnService->expects($this->never())->method('delete');

		try {
			$this->service->importIntoTable(7, $schema, [], ['notes'], 'alice');
			$this->fail('The import removed columns that were not all confirmed.');
		} catch (SchemaImportConflictError $e) {
			$this->assertFalse($e->removalConfirmed);
			$this->assertSame(['notes', 'profile'], $e->removeColumns);
		}
	}

	public function testRemovesTheColumnsTheCallerConfirms(): void {
		$schema = self::export();
		unset($schema['properties']['notes'], $schema['properties']['profile']);
		$this->columnService->expects($this->exactly(2))->method('delete')
			->with($this->logicalOr(102, 103), false, 'alice');

		$this->service->importIntoTable(7, $schema, [], ['profile', 'notes'], 'alice');
	}

	public function testAFormatConflictAlsoNamesTheColumnsToRemove(): void {
		$this->formatPreview = [['technicalName' => 'nl.postcode', 'status' => 'conflict']];
		$schema = self::export();
		unset($schema['properties']['notes']);

		try {
			$this->service->importIntoTable(7, $schema, [], ['notes'], 'admin');
			$this->fail('The import replaced or kept a conflicting format without a choice.');
		} catch (SchemaImportConflictError $e) {
			$this->assertTrue($e->removalConfirmed);
			$this->assertSame('nl.postcode', $e->conflicts[0]['technicalName']);
			$this->assertSame(['notes'], $e->removeColumns);
		}
	}

	public function testSomeoneElseInstallsNoFormat(): void {
		$this->isAdmin = false;
		$this->formatPreview = [['technicalName' => 'nl.postcode', 'status' => 'new']];
		$this->formatPackService->expects($this->once())->method('importDefinitions')
			->with([], 'custom', [], 'alice');

		$result = $this->service->importAsNewTable(self::export(), [], 'alice');

		$this->assertStringContainsString('The format nl.postcode is not installed', $result['warnings'][0]);
	}

	public function testSomeoneElseDoesNotRefreshAnInstalledFormat(): void {
		$this->isAdmin = false;
		$this->formatPreview = [['technicalName' => 'nl.postcode', 'status' => 'refresh']];
		$this->formatPackService->expects($this->once())->method('importDefinitions')
			->with([], 'custom', [], 'alice');

		$result = $this->service->importAsNewTable(self::export(), [], 'alice');

		$this->assertStringContainsString('The format nl.postcode in the schema differs from the installed one', $result['warnings'][0]);
	}

	public function testAnAdministratorRefreshesAnInstalledFormatAndThePreviewSaysSo(): void {
		$this->formatPreview = [['technicalName' => 'nl.postcode', 'status' => 'refresh']];
		$this->formatService->expects($this->atLeastOnce())->method('assertValidDefinition');

		$changes = $this->service->previewChanges(7, self::export(), 'alice');

		$this->assertTrue($changes['hasChanges']);
	}

	public function testAnAdministratorInstallsOnlyValidDefinitions(): void {
		$this->formatPreview = [['technicalName' => 'nl.postcode', 'status' => 'new']];
		$this->formatService->method('assertValidDefinition')->willThrowException(new BadRequestError('The label is too long.'));
		$this->formatPackService->expects($this->never())->method('importDefinitions');

		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage('The format nl.postcode in the schema cannot be installed: The label is too long.');

		$this->service->importAsNewTable(self::export(), [], 'admin');
	}

	public function testFormatsAreReadAgainAfterInstalling(): void {
		$this->formatService->expects($this->once())->method('forgetEnabledFormats');

		$this->service->importAsNewTable(self::export(), [], 'admin');
	}

	public function testAPreviewCountsFormatsAnAdministratorInstallsAsUsable(): void {
		$this->formatPreview = [['technicalName' => 'nl.bsn', 'status' => 'new']];

		$this->assertSame([], $this->service->previewChanges(7, self::export(), 'admin')['brokenColumns']);
		$this->isAdmin = false;
		$this->assertSame(['bsn'], $this->service->previewChanges(7, self::export(), 'alice')['brokenColumns']);
	}

	public function testASchemaWithoutTitleOrDescriptionKeepsThoseOfTheTable(): void {
		$schema = self::export();
		unset($schema['title'], $schema['description']);
		$table = SchemaFixtures::table();
		$this->tableService->expects($this->once())->method('update')
			->with(7, $table->getTitle(), $this->anything(), (string)$table->getDescription(), null, 'alice');

		$changes = $this->service->previewChanges(7, $schema, 'alice');
		$this->service->importIntoTable(7, $schema, [], [], 'alice');

		$this->assertFalse($changes['hasChanges']);
	}

	public function testATableTitleThatIsTooLongIsRefused(): void {
		$schema = self::export();
		$schema['title'] = str_repeat('t', 201);

		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage('The title of the schema cannot be the title of a table');

		$this->service->importAsNewTable($schema, [], 'alice');
	}

	public function testAReservedOrTooLongNameBecomesAnotherColumnName(): void {
		$schema = self::export();
		$schema['properties']['id'] = ['type' => 'string'];
		$schema['properties'][str_repeat('a', 210)] = ['type' => 'string', 'title' => 'Long'];

		$result = $this->service->importAsNewTable($schema, [], 'alice');

		$names = array_column($this->importedColumns, 'technicalName');
		$this->assertContains('id_column', $names);
		$this->assertContains(str_repeat('a', 180) . '_column', $names);
		$this->assertStringContainsString('The property id becomes the column id_column', $result['warnings'][0]);
	}

	public function testAColumnThatCannotBeCreatedIsRefusedByProperty(): void {
		$schema = self::export();
		$schema['properties']['name']['title'] = str_repeat('t', 201);

		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage('The property name cannot be imported');

		$this->service->importAsNewTable($schema, [], 'alice');
	}

	public function testAUuidThatTwoPropertiesCarryStaysWithTheFirst(): void {
		$schema = self::export();
		$schema['properties']['copy'] = [...$schema['properties']['name'], 'title' => 'Copy'];

		$this->service->importAsNewTable($schema, [], 'alice');

		$uuids = array_column($this->importedColumns, 'uuid', 'technicalName');
		$this->assertSame($schema['properties']['name']['x-tables-uuid'], $uuids['name']);
		$this->assertNull($uuids['copy']);
	}

	public function testAnUnusablePatternLeavesTheColumnsOwn(): void {
		$schema = self::export();
		$schema['properties']['email']['x-tables-allowed-pattern'] = '(?<=a)b';

		$changes = $this->service->previewChanges(7, $schema, 'alice');

		$this->assertSame([], $changes['columns']['modify']);
		$this->assertStringContainsString('The allowed pattern of the property email cannot be used', $changes['warnings'][0]);
	}

	public function testANewTableGetsNoUnusablePatternAndIsWarned(): void {
		$schema = self::export();
		$schema['properties']['email']['x-tables-allowed-pattern'] = '(?<=a)b';

		$result = $this->service->importAsNewTable($schema, [], 'alice');

		$columns = array_column($this->importedColumns, null, 'technicalName');
		$this->assertNull($columns['email']['textAllowedPattern']);
		$this->assertContains('The allowed pattern of the property email cannot be used, so the new column has none.', $result['warnings']);
	}

	public function testAnArrayOfTextGetsNoUnusablePatternAndIsWarned(): void {
		$schema = self::export();
		$schema['properties']['emails'] = [
			'type' => ['array', 'null'],
			'x-tables-type' => 'array',
			'x-tables-subtype' => 'text-line',
			'items' => ['type' => 'string', 'x-tables-format' => 'email', 'x-tables-allowed-pattern' => '(?<=a)b'],
			'maxItems' => 5,
		];

		$result = $this->service->importAsNewTable($schema, [], 'alice');

		$columns = array_column($this->importedColumns, null, 'technicalName');
		$this->assertNull($columns['emails']['textAllowedPattern']);
		$this->assertContains('The allowed pattern of the property emails cannot be used, so the new column has none.', $result['warnings']);
	}

	public function testAnAddedColumnGetsNoUnusablePatternAndThePreviewSaysSo(): void {
		$schema = self::export();
		$schema['properties']['work_email'] = [...$schema['properties']['email'], 'x-tables-allowed-pattern' => '(?<=a)b'];
		unset($schema['properties']['work_email']['x-tables-uuid']);

		$changes = $this->service->previewChanges(7, $schema, 'alice');
		$result = $this->service->importIntoTable(7, $schema, [], [], 'alice');

		$warning = 'The allowed pattern of the property work_email cannot be used, so the new column has none.';
		$this->assertContains($warning, $changes['warnings']);
		$this->assertContains($warning, $result['warnings']);
		$columns = array_column($this->importedColumns, null, 'technicalName');
		$this->assertNull($columns['work_email']['textAllowedPattern']);
	}

	public function testAPreviewWarnsSomeoneElseThatNoFormatIsInstalled(): void {
		$this->isAdmin = false;
		$this->formatPreview = [['technicalName' => 'nl.bsn', 'status' => 'new']];

		$changes = $this->service->previewChanges(7, self::export(), 'alice');

		$this->assertSame(['bsn'], $changes['brokenColumns']);
		$this->assertStringContainsString('The format nl.bsn is not installed', $changes['warnings'][0]);
		$this->assertFalse($changes['hasChanges'], 'nothing would change for someone who cannot install formats');
	}

	public function testAPreviewRefusesWhatTheImportRefuses(): void {
		$this->formatPreview = [['technicalName' => 'nl.postcode', 'status' => 'new']];
		$this->formatService->method('assertValidDefinition')->willThrowException(new BadRequestError('The label is too long.'));

		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage('The format nl.postcode in the schema cannot be installed');

		$this->service->previewChanges(7, self::export(), 'admin');
	}

	public function testNothingToRemoveNeedsNoConfirmation(): void {
		$this->columnService->expects($this->never())->method('delete');

		$this->service->importIntoTable(7, self::export(), [], ['gone'], 'alice');
	}

	public function testARenamedColumnDoesNotTakeTheNameOfAColumnOfTheTable(): void {
		$taken = new Column();
		$taken->setId(150);
		$taken->setTechnicalName('id_column');
		$taken->setTitle('Taken');
		$taken->setType('text');
		$taken->setSubtype('line');
		$this->columnService = $this->createMock(ColumnService::class);
		$this->columnService->method('findAllByTable')->willReturn([...SchemaFixtures::columns(), $taken]);
		$this->service = $this->createService();
		$schema = self::export();
		$schema['properties']['id'] = ['type' => 'string'];
		$schema['properties']['id_column'] = ['type' => 'string', 'title' => 'Taken'];

		$changes = $this->service->previewChanges(7, $schema, 'alice');

		$this->assertSame(['id_column_2'], array_column($changes['columns']['add'], 'technicalName'));
	}

	public function testImportsNullableProperties(): void {
		$schema = [
			'$schema' => 'https://json-schema.org/draft/2020-12/schema',
			'type' => 'object',
			'properties' => [
				'name' => ['type' => 'string'],
				'nickname' => ['type' => ['string', 'null']],
				'age' => ['type' => ['integer', 'null']],
				'status' => ['type' => ['string', 'null'], 'enum' => ['open', 'closed', null]],
				'active' => ['type' => ['boolean', 'null']],
			],
			'required' => ['name'],
		];

		$this->service->importAsNewTable($schema, [], 'alice');

		$columns = array_column($this->importedColumns, null, 'technicalName');
		$this->assertSame('text', $columns['nickname']['type']);
		$this->assertSame('number', $columns['age']['type']);
		$this->assertSame('selection', $columns['status']['type']);
		$this->assertSame(['open', 'closed'], array_column($columns['status']['selectionOptions'], 'label'));
		$this->assertSame('check', $columns['active']['subtype']);
		$this->assertTrue($columns['name']['mandatory']);
		$this->assertFalse($columns['nickname']['mandatory']);
	}

	public function testARelationIsCreatedWithoutTargetAndPointedAtItOnceAllColumnsExist(): void {
		$this->tableService->expects($this->once())->method('create')
			->with('Customers', 'custom', '🏢', 'Everyone we work for', 'alice', '0192a6e4-0000-7000-8000-000000000007');
		$this->relationTargetService->expects($this->once())->method('attach')
			->with(20, SchemaFixtures::relationTargets()[120], 'alice', ['table:0192a6e4-0000-7000-8000-000000000007' => 7])
			->willReturnCallback(function (): bool {
				$this->assertCount(21, $this->importedColumns, 'the target is attached after the last column is created');
				return true;
			});

		$result = $this->service->importAsNewTable(self::export(), [], 'alice');

		$this->assertSame(['width' => 200, Column::RELATION_ON_DELETE => 'unlink', Column::RELATION_ON_TARGET_DELETE => 'unlink'], $this->importedColumns[19]['customSettings']);
		$this->assertSame([], $result['unresolvedRelations']);
	}

	public function testAnImportReportsTheRelationsWhoseTargetDidNotResolve(): void {
		$this->relationTargetService->method('attach')->willReturn(false);

		$result = $this->service->importAsNewTable(self::export(), [], 'alice');

		$this->assertSame(['contact'], $result['unresolvedRelations']);
	}

	public function testThePreviewReportsTheChangedRelationsWhoseTargetWouldNotResolve(): void {
		$schema = self::export();
		$schema['properties']['contact']['x-tables-relation-target']['uuid'] = '0192a6e4-0000-7000-8000-000000000004';
		$this->relationTargetService->expects($this->once())->method('canResolve')
			->with($schema['properties']['contact']['x-tables-relation-target'], 'alice', ['table:0192a6e4-0000-7000-8000-000000000007' => true])
			->willReturn(false);

		$changes = $this->service->previewChanges(7, $schema, 'alice');

		$this->assertSame(['contact'], $changes['unresolvedRelations']);
	}

	public function testThePreviewLeavesOutTheRelationsTheImportDoesNotTouch(): void {
		$this->relationTargetService->expects($this->never())->method('canResolve');

		$changes = $this->service->previewChanges(7, self::export(), 'alice');

		$this->assertSame([], $changes['unresolvedRelations']);
		$this->assertFalse($changes['hasChanges'], 'the same reference is no change');
	}

	public function testASchemaWithoutRelationTargetKeepsTheTargetOfAnExistingColumn(): void {
		$schema = self::export();
		unset($schema['properties']['contact']['x-tables-relation-target']);
		$this->columnService->expects($this->never())->method('update');

		$changes = $this->service->previewChanges(7, $schema, 'alice');
		$result = $this->service->importIntoTable(7, $schema, [], [], 'alice');

		$this->assertFalse($changes['hasChanges'], 'no target stated is no change');
		$this->assertSame([], $result['unresolvedRelations']);
	}

	public function testAChangedRelationColumnWithoutRelationTargetKeepsItsTarget(): void {
		$schema = self::export();
		unset($schema['properties']['contact']['x-tables-relation-target']);
		$schema['properties']['contact']['title'] = 'Main contact';
		$this->relationTargetService->expects($this->once())->method('importSettings')
			->with(['width' => 200, Column::RELATION_ON_DELETE => 'unlink', Column::RELATION_ON_TARGET_DELETE => 'unlink'], ['relationType' => 'table', 'targetId' => 3, 'labelColumn' => 12, 'targetSetBy' => 'alice', 'width' => 200], 'alice')
			->willReturn(['width' => 200, 'relationType' => 'table', 'targetId' => 3, 'labelColumn' => 12]);
		$this->columnService->expects($this->once())->method('update')
			->with(120, 'alice', $this->callback(static fn (ColumnDto $dto): bool => json_decode((string)$dto->getCustomSettings(), true) === ['width' => 200, 'relationType' => 'table', 'targetId' => 3, 'labelColumn' => 12]), true);

		$result = $this->service->importIntoTable(7, $schema, [], [], 'alice');

		$this->assertSame([], $result['unresolvedRelations']);
	}

	public function testAnImportResolvesAChangedRelationTargetOfAnExistingColumn(): void {
		$schema = self::export();
		$schema['properties']['contact']['x-tables-relation-target']['uuid'] = '0192a6e4-0000-7000-8000-000000000004';
		$this->relationTargetService->expects($this->once())->method('importSettings')
			->with(['width' => 200, Column::RELATION_ON_DELETE => 'unlink', Column::RELATION_ON_TARGET_DELETE => 'unlink', 'relationTarget' => $schema['properties']['contact']['x-tables-relation-target']], ['relationType' => 'table', 'targetId' => 3, 'labelColumn' => 12, 'targetSetBy' => 'alice', 'width' => 200], 'alice', ['table:0192a6e4-0000-7000-8000-000000000007' => 7])
			->willReturn(['width' => 200, 'relationType' => 'table', 'targetId' => 4]);
		$this->columnService->expects($this->once())->method('update')
			->with(120, 'alice', $this->callback(static fn (ColumnDto $dto): bool => json_decode((string)$dto->getCustomSettings(), true) === ['width' => 200, 'relationType' => 'table', 'targetId' => 4]), true);

		$result = $this->service->importIntoTable(7, $schema, [], [], 'alice');

		$this->assertSame([], $result['unresolvedRelations']);
	}

	public function testAnImportReportsAChangedRelationTargetThatDidNotResolve(): void {
		$schema = self::export();
		$schema['properties']['contact']['x-tables-relation-target']['uuid'] = '0192a6e4-0000-7000-8000-000000000004';
		$this->relationTargetService->method('importSettings')->willReturn(['width' => 200]);

		$result = $this->service->importIntoTable(7, $schema, [], [], 'alice');

		$this->assertSame(['contact'], $result['unresolvedRelations']);
	}

	public function testARelationThatBecomesAListIsAChangeOfItsCustomSettings(): void {
		$schema = self::export();
		$contact = $schema['properties']['contact'];
		$schema['properties']['contact'] = ['type' => 'array', 'items' => ['type' => 'string', 'format' => 'uuid'], 'uniqueItems' => true] + $contact;
		unset($schema['properties']['contact']['format']);

		$changes = $this->service->previewChanges(7, $schema, 'alice');

		$this->assertSame('contact', $changes['columns']['modify'][0]['technicalName']);
		$this->assertSame(['customSettings'], array_keys($changes['columns']['modify'][0]['changes']));
		$this->assertTrue($changes['columns']['modify'][0]['changes']['customSettings']['to'][Column::RELATION_MULTIPLE_ITEMS]);
		$this->assertArrayNotHasKey(Column::RELATION_MULTIPLE_ITEMS, $changes['columns']['modify'][0]['changes']['customSettings']['from']);
	}

	public function testASchemaWithoutDeleteBehavioursKeepsTheStoredOnesWithoutAChange(): void {
		$this->withContactSettings([Column::RELATION_ON_TARGET_DELETE => 'restrict']);
		$schema = self::export();
		unset($schema['properties']['contact']['x-tables-custom-settings'][Column::RELATION_ON_DELETE], $schema['properties']['contact']['x-tables-custom-settings'][Column::RELATION_ON_TARGET_DELETE]);

		$changes = $this->service->previewChanges(7, $schema, 'alice');

		$this->assertSame([], $changes['columns']['modify']);
		$this->assertFalse($changes['hasChanges']);
	}

	public function testASchemaThatSaysUnlinkChangesAStoredDeleteBehaviour(): void {
		$this->withContactSettings([Column::RELATION_ON_TARGET_DELETE => 'restrict']);
		$schema = self::export();
		$schema['properties']['contact']['x-tables-custom-settings'][Column::RELATION_ON_TARGET_DELETE] = 'unlink';

		$changes = $this->service->previewChanges(7, $schema, 'alice');

		$this->assertSame('contact', $changes['columns']['modify'][0]['technicalName']);
		$this->assertSame('restrict', $changes['columns']['modify'][0]['changes']['customSettings']['from'][Column::RELATION_ON_TARGET_DELETE]);
		$this->assertSame('unlink', $changes['columns']['modify'][0]['changes']['customSettings']['to'][Column::RELATION_ON_TARGET_DELETE]);
	}

	public function testASchemaThatSaysUnlinkIsNoChangeForARelationWithoutDeleteBehaviours(): void {
		$schema = self::export();
		$this->assertSame('unlink', $schema['properties']['contact']['x-tables-custom-settings'][Column::RELATION_ON_TARGET_DELETE]);

		$changes = $this->service->previewChanges(7, $schema, 'alice');

		$this->assertSame([], $changes['columns']['modify']);
	}

	public function testATableWithAnArrayColumnImportsIntoItselfWithoutChangesOrBrokenColumns(): void {
		$installed = SchemaFixtures::formats();
		$this->formatService = $this->createMock(FormatService::class);
		$this->formatService->method('findUsableFormat')->willReturnCallback(
			static fn (string $technicalName, string $columnType): ?Format => ($installed[$technicalName] ?? null)?->getType() === $columnType ? $installed[$technicalName] : null,
		);
		$emails = new Column();
		$emails->setId(1);
		$emails->setUuid('0192a6e4-0000-7000-8000-000000000101');
		$emails->setTechnicalName('emails');
		$emails->setTitle('Emails');
		$emails->setType(Column::TYPE_ARRAY);
		$emails->setSubtype('text-line');
		$emails->setFormat('email');
		$emails->setMandatory(false);
		$emails->setDescription('');
		$emails->setCustomSettings(json_encode([Column::ARRAY_MAX_ITEMS => 5]));
		$this->columnService = $this->createMock(ColumnService::class);
		$this->columnService->method('findAllByTable')->willReturn([$emails]);
		$this->service = $this->createService();

		$schema = json_decode(json_encode($this->service->export(7, 'alice'), JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);
		$changes = $this->service->previewChanges(7, $schema, 'alice');

		$this->assertSame(['add' => [], 'modify' => [], 'remove' => []], $changes['columns']);
		$this->assertSame([], $changes['brokenColumns']);
	}

	public function testSomeoneElsesPreviewOfAConflictingFormatCountsNoValues(): void {
		$this->isAdmin = false;
		$validator = $this->createMock(FormatValueValidator::class);
		$validator->expects($this->never())->method('previewFormatChange');
		$this->useFormatPackServiceWithConflictingPostcode($validator);

		$changes = $this->service->previewChanges(7, self::export(), 'alice');

		$formats = array_column($changes['formats'], null, 'technicalName');
		$this->assertSame('conflict', $formats['nl.postcode']['status']);
		$this->assertNull($formats['nl.postcode']['columnsCount']);
		$this->assertNull($formats['nl.postcode']['failingValuesCount']);
	}

	public function testSomeoneElsesImportOfAConflictingFormatCountsNoValues(): void {
		$this->isAdmin = false;
		$validator = $this->createMock(FormatValueValidator::class);
		$validator->expects($this->never())->method('previewFormatChange');
		$this->useFormatPackServiceWithConflictingPostcode($validator);

		$result = $this->service->importAsNewTable(self::export(), ['nl.postcode' => 'replace'], 'alice');

		$this->assertSame(['nl.postcode'], $result['formats']['kept']);
	}

	public function testAnAdministratorsPreviewCountsTheValuesAConflictingFormatFails(): void {
		$validator = $this->createMock(FormatValueValidator::class);
		$validator->expects($this->once())->method('previewFormatChange')
			->willReturn(['columnsCount' => 3, 'failingValuesCount' => 12, 'failingValuesCapped' => false]);
		$this->useFormatPackServiceWithConflictingPostcode($validator);

		$changes = $this->service->previewChanges(7, self::export(), 'admin');

		$formats = array_column($changes['formats'], null, 'technicalName');
		$this->assertSame(3, $formats['nl.postcode']['columnsCount']);
		$this->assertSame(12, $formats['nl.postcode']['failingValuesCount']);
	}

	public function testAnAdministratorsImportCountsValuesOnlyForTheConflictsToChooseFor(): void {
		$validator = $this->createMock(FormatValueValidator::class);
		$validator->expects($this->once())->method('previewFormatChange')
			->willReturn(['columnsCount' => 3, 'failingValuesCount' => 12, 'failingValuesCapped' => false]);
		$this->useFormatPackServiceWithConflictingPostcode($validator);

		try {
			$this->service->importAsNewTable(self::export(), [], 'admin');
			$this->fail('The import replaced or kept a conflicting format without a choice.');
		} catch (FormatImportConflictError $e) {
			$this->assertSame([['nl.postcode', 12]], array_map(static fn (array $item): array => [$item['technicalName'], $item['failingValuesCount']], $e->conflicts));
		}
		$this->service->importAsNewTable(self::export(), ['nl.postcode' => 'keep'], 'admin');
	}

	/**
	 * A real FormatPackService, with nl.postcode installed from another source with another rule.
	 */
	private function useFormatPackServiceWithConflictingPostcode(FormatValueValidator&MockObject $validator): void {
		$postcode = new Format();
		$postcode->setTechnicalName('nl.postcode');
		$postcode->setLabel('Postal code (NL)');
		$postcode->setType('text');
		$postcode->setRule('{"match":[{"var":"value"},"^[0-9]{4}[A-Z]{2}$"]}');
		$postcode->setSource('pack:nl');
		$postcode->setVersion('1.0.0');
		$postcode->setEnabled(true);
		$formatMapper = $this->createMock(FormatMapper::class);
		$formatMapper->method('findAll')->willReturn([$postcode]);
		$columnMapper = $this->createMock(ColumnMapper::class);
		$columnMapper->expects($this->never())->method('findAllUsingFormat');
		$db = $this->createMock(IDBConnection::class);
		$this->formatPackService = $this->getMockBuilder(FormatPackService::class)
			->setConstructorArgs([
				$this->createMock(FormatPackReader::class),
				$formatMapper,
				$columnMapper,
				$validator,
				new FormatLabelTranslator($this->l10n),
				$this->createMock(ITimeFactory::class),
				$db,
				$this->l10n,
				$this->createMock(FailingValuesCounter::class),
			])
			->onlyMethods([])
			->getMock();
		$this->service = $this->createService();
	}

	/**
	 * @return array<string, mixed>
	 */
	private static function export(): array {
		return json_decode((string)file_get_contents(self::EXPORT_FILE), true, flags: JSON_THROW_ON_ERROR);
	}

	/**
	 * @param array<string, string> $behaviours
	 */
	private function withContactSettings(array $behaviours): void {
		$columns = SchemaFixtures::columns();
		foreach ($columns as $column) {
			if ($column->getTechnicalName() === 'contact') {
				$column->setCustomSettings(json_encode($column->getCustomSettingsArray() + $behaviours));
			}
		}
		$this->columnService = $this->createMock(ColumnService::class);
		$this->columnService->method('findAllByTable')->willReturn($columns);
		$this->service = $this->createService();
	}

	/**
	 * @return array<string, mixed> a schema with a child table whose code has the format xx.code, defined in the schema
	 */
	private static function schemaWithChildFormat(string $pattern = '^[0-9]+$'): array {
		return ['title' => 'Customers', 'type' => 'object', 'properties' => [
			'name' => ['type' => 'string'],
			'address' => ['type' => 'object', 'properties' => [
				'code' => ['type' => 'string', 'x-tables-type' => 'text', 'x-tables-subtype' => 'line', 'x-tables-format' => 'xx.code', 'x-tables-allowed-pattern' => $pattern, 'x-tables-format-definition' => [
					'technicalName' => 'xx.code', 'label' => 'Code', 'type' => 'text', 'version' => '1.0.0', 'example' => '1234', 'rule' => ['match' => [['var' => 'value'], '^[0-9]+$']],
				]],
			]],
		]];
	}

	public function testSomeoneElseInstallsNoFormatFromAChildTable(): void {
		$this->isAdmin = false;
		$this->formatPreview = [['technicalName' => 'xx.code', 'status' => 'new']];
		$this->formatPackService->expects($this->once())->method('importDefinitions')
			->with([], 'custom', [], 'alice');

		$result = $this->service->importAsNewTable(self::schemaWithChildFormat(), [], 'alice');

		$this->assertContains('The format xx.code is not installed, so the columns with it are broken. Ask an administrator to import the schema or install the format.', $result['warnings']);
	}

	public function testAnAdministratorInstallsAFormatFromAChildTableOnlyWhenItIsValid(): void {
		$this->formatPreview = [['technicalName' => 'xx.code', 'status' => 'new']];
		$this->formatService->method('assertValidDefinition')->willThrowException(new BadRequestError('The label is too long.'));
		$this->formatPackService->expects($this->never())->method('importDefinitions');

		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage('The format xx.code in the schema cannot be installed: The label is too long.');

		$this->service->importAsNewTable(self::schemaWithChildFormat(), [], 'admin');
	}

	public function testAnUnusablePatternInAChildTableIsLeftOutWithAWarningNamingItsPath(): void {
		$result = $this->service->importAsNewTable(self::schemaWithChildFormat('(?<=a)b'), [], 'alice');

		$columns = array_column($this->importedColumns, null, 'technicalName');
		$this->assertNull($columns['code']['textAllowedPattern']);
		$this->assertContains('The allowed pattern of the property address.code cannot be used, so the new column has none.', $result['warnings']);
	}
}
