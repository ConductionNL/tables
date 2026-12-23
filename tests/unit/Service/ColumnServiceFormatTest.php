<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Service;

use OCA\Tables\Activity\ActivityManager;
use OCA\Tables\BackgroundJob\CountFailingValues;
use OCA\Tables\Db\Column;
use OCA\Tables\Db\ColumnMapper;
use OCA\Tables\Db\Format;
use OCA\Tables\Db\RowCellRelationMapper;
use OCA\Tables\Db\Table;
use OCA\Tables\Db\TableMapper;
use OCA\Tables\Dto\Column as ColumnDto;
use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Helper\UserHelper;
use OCA\Tables\Notification\NotificationHelper;
use OCA\Tables\Service\ColumnService;
use OCA\Tables\Service\FailingValuesCounter;
use OCA\Tables\Service\FormatService;
use OCA\Tables\Service\FormatValueValidator;
use OCA\Tables\Service\PermissionsService;
use OCA\Tables\Service\RowService;
use OCA\Tables\Service\Support\AuditLogServiceInterface;
use OCA\Tables\Service\ViewService;
use OCA\Tables\Validation\ColumnDtoValidator;
use OCP\BackgroundJob\IJobList;
use OCP\IL10N;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class ColumnServiceFormatTest extends TestCase {
	private const TABLE_ID = 7;

	private ColumnMapper&MockObject $columnMapper;
	private LoggerInterface&MockObject $logger;
	private ColumnService $service;
	/** @var list<array{string, mixed}> */
	private array $queuedJobs = [];
	private ?Column $insertedColumn = null;

	protected function setUp(): void {
		$this->columnMapper = $this->createMock(ColumnMapper::class);
		$this->columnMapper->method('findAllByTable')->willReturn([]);
		$this->columnMapper->method('insert')->willReturnCallback(function (Column $column): Column {
			// importColumn returns the id the database gave the column
			$column->setId(5);
			$this->insertedColumn = $column;
			return $column;
		});
		$this->columnMapper->method('update')->willReturnArgument(0);

		$permissionsService = $this->createMock(PermissionsService::class);
		$permissionsService->method('canCreateColumns')->willReturn(true);
		$permissionsService->method('canUpdateColumnsByTableId')->willReturn(true);

		$table = new Table();
		$table->setId(self::TABLE_ID);
		$tableMapper = $this->createMock(TableMapper::class);
		$tableMapper->method('find')->willReturn($table);

		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(static fn (string $text, array $parameters = []): string => vsprintf($text, $parameters));

		$email = new Format();
		$email->setTechnicalName('email');
		$email->setType(Column::TYPE_TEXT);
		$formatService = $this->createMock(FormatService::class);
		$formatService->method('findUsableFormat')->willReturnCallback(
			static fn (string $technicalName, string $columnType): ?Format => $technicalName === 'email' && $columnType === Column::TYPE_TEXT ? $email : null,
		);

		$formatValueValidator = $this->createMock(FormatValueValidator::class);
		$formatValueValidator->expects($this->never())->method('countFailingValues');
		$formatValueValidator->method('assertPatternIsUsable')->willReturnCallback(static function (string $pattern): void {
			if ($pattern === '(') {
				throw new BadRequestError('The allowed pattern ( cannot be used');
			}
		});

		$jobList = $this->createMock(IJobList::class);
		$jobList->method('add')->willReturnCallback(function (string $job, mixed $argument): void {
			$this->queuedJobs[] = [$job, $argument];
		});

		$this->logger = $this->createMock(LoggerInterface::class);
		$this->service = new ColumnService(
			$permissionsService,
			$this->logger,
			'alice',
			$this->columnMapper,
			$tableMapper,
			$this->createMock(ViewService::class),
			$this->createMock(RowService::class),
			$this->createMock(ActivityManager::class),
			$this->createMock(NotificationHelper::class),
			$l10n,
			$this->createMock(UserHelper::class),
			new ColumnDtoValidator(),
			$this->createMock(AuditLogServiceInterface::class),
			$formatService,
			$formatValueValidator,
			$this->createMock(RowCellRelationMapper::class),
			new FailingValuesCounter($this->columnMapper, $jobList),
		);
	}

	public function testCreatesATextLineColumnWithAKnownFormat(): void {
		$column = $this->service->create('alice', self::TABLE_ID, null, $this->dto(Column::TYPE_TEXT, Column::SUBTYPE_TEXT_LINE, 'email'));

		$this->assertSame(Column::SUBTYPE_TEXT_LINE, $column->getSubtype());
		$this->assertSame('email', $column->getFormat());
		$this->assertFalse($column->isBroken());
	}

	public function testCreatesAColumnWithoutAFormat(): void {
		$column = $this->service->create('alice', self::TABLE_ID, null, $this->dto(Column::TYPE_TEXT, Column::SUBTYPE_TEXT_LINE, ''));

		$this->assertNull($column->getFormat());
		$this->assertFalse($column->isBroken());
	}

	public function testRefusesToCreateAColumnWithAnUnknownFormat(): void {
		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage('There is no format nl_bsn for columns of type text.');

		$this->service->create('alice', self::TABLE_ID, null, $this->dto(Column::TYPE_TEXT, Column::SUBTYPE_TEXT_LINE, 'nl_bsn'));
	}

	public function testRefusesAFormatMeantForAnotherType(): void {
		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage('There is no format email for columns of type number.');

		$this->service->create('alice', self::TABLE_ID, null, $this->dto(Column::TYPE_NUMBER, '', 'email'));
	}

	/**
	 * @return array<string, array{string, string}>
	 */
	public static function subtypesWithoutFormatsProvider(): array {
		return [
			'long text' => [Column::TYPE_TEXT, 'long'],
			'link' => [Column::TYPE_TEXT, Column::SUBTYPE_TEXT_LINK],
			'stars' => [Column::TYPE_NUMBER, 'stars'],
			'selection' => [Column::TYPE_SELECTION, ''],
		];
	}

	/**
	 * @dataProvider subtypesWithoutFormatsProvider
	 */
	public function testRefusesAFormatOnColumnsThatCannotHaveOne(string $type, string $subtype): void {
		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage('Only text line and plain number columns can have a format.');

		$this->service->create('alice', self::TABLE_ID, null, $this->dto($type, $subtype, 'email'));
	}

	public function testEditsABrokenColumnThatKeepsItsFormat(): void {
		$this->givenStoredColumn(Column::TYPE_TEXT, Column::SUBTYPE_TEXT_LINE, 'nl_bsn');

		$column = $this->service->update(1, 'alice', new ColumnDto(title: 'Citizen number', format: 'nl_bsn'));

		$this->assertSame('Citizen number', $column->getTitle());
		$this->assertSame('nl_bsn', $column->getFormat());
		$this->assertTrue($column->isBroken());
	}

	public function testKeepsTheFormatWhenTheRequestLeavesItOut(): void {
		$this->givenStoredColumn(Column::TYPE_TEXT, Column::SUBTYPE_TEXT_LINE, 'email');

		$column = $this->service->update(1, 'alice', new ColumnDto(title: 'Email'));

		$this->assertSame('email', $column->getFormat());
	}

	public function testRefusesToChangeToAnUnknownFormat(): void {
		$this->givenStoredColumn(Column::TYPE_TEXT, Column::SUBTYPE_TEXT_LINE, null);

		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage('There is no format nl_bsn for columns of type text.');

		$this->service->update(1, 'alice', new ColumnDto(format: 'nl_bsn'));
	}

	public function testChangesToAKnownFormat(): void {
		$this->givenStoredColumn(Column::TYPE_TEXT, Column::SUBTYPE_TEXT_LINE, null);

		$column = $this->service->update(1, 'alice', new ColumnDto(format: 'email'));

		$this->assertSame('email', $column->getFormat());
		$this->assertFalse($column->isBroken());
	}

	public function testRemovesTheFormatWithAnEmptyString(): void {
		$this->givenStoredColumn(Column::TYPE_TEXT, Column::SUBTYPE_TEXT_LINE, 'nl_bsn');

		$column = $this->service->update(1, 'alice', new ColumnDto(format: ''));

		$this->assertNull($column->getFormat());
		$this->assertFalse($column->isBroken());
	}

	public function testDropsTheFormatWhenTheSubtypeChangesToOneWithoutFormats(): void {
		$this->givenStoredColumn(Column::TYPE_TEXT, Column::SUBTYPE_TEXT_LINE, 'email');

		$column = $this->service->update(1, 'alice', new ColumnDto(subtype: 'long'));

		$this->assertSame('long', $column->getSubtype());
		$this->assertNull($column->getFormat());
	}

	public function testChangingToAFormatQueuesTheCountOfStoredValuesThatFailIt(): void {
		$this->givenStoredColumn(Column::TYPE_TEXT, Column::SUBTYPE_TEXT_LINE, null);

		$column = $this->service->update(1, 'alice', new ColumnDto(format: 'email'));

		$this->assertNull($column->jsonSerialize()['failingValuesCount']);
		$this->assertTrue($column->jsonSerialize()['failingValuesCountPending']);
		$this->assertSame(1, $column->getFailingValuesCountGeneration());
		$this->assertSame([[CountFailingValues::class, ['columnId' => 1]]], $this->queuedJobs);
	}

	public function testChangingTheAllowedPatternQueuesTheCount(): void {
		$this->givenStoredColumn(Column::TYPE_TEXT, Column::SUBTYPE_TEXT_LINE, 'email');

		$column = $this->service->update(1, 'alice', new ColumnDto(textAllowedPattern: '^a'));

		$this->assertTrue($column->jsonSerialize()['failingValuesCountPending']);
		$this->assertCount(1, $this->queuedJobs);
	}

	public function testAnUpdateThatKeepsTheCriteriaQueuesNoCount(): void {
		$this->givenStoredColumn(Column::TYPE_TEXT, Column::SUBTYPE_TEXT_LINE, 'email');

		$column = $this->service->update(1, 'alice', new ColumnDto(title: 'Mail', format: 'email'));

		$this->assertFalse($column->jsonSerialize()['failingValuesCountPending']);
		$this->assertSame([], $this->queuedJobs);
	}

	public function testRefusesAnAllowedPatternThatCannotBeUsed(): void {
		$this->expectException(BadRequestError::class);

		$this->service->create('alice', self::TABLE_ID, null, new ColumnDto(title: 'Contact', technicalName: 'contact', type: Column::TYPE_TEXT, subtype: Column::SUBTYPE_TEXT_LINE, textAllowedPattern: '(', format: 'email'));
	}

	public function testImportsAColumnWithoutAnAllowedPatternThatCannotBeUsed(): void {
		$this->service->importColumn($this->importedTable(), $this->importedColumn('email', '('));

		$this->assertNull($this->insertedColumn?->getTextAllowedPattern());
		$this->assertSame('email', $this->insertedColumn?->getFormat());
	}

	public function testImportsAUsableAllowedPattern(): void {
		$this->service->importColumn($this->importedTable(), $this->importedColumn('email', '^[a-z]+@'));

		$this->assertSame('^[a-z]+@', $this->insertedColumn?->getTextAllowedPattern());
	}

	public function testRefusesAnExplicitFormatOnASubtypeWithoutFormats(): void {
		$this->givenStoredColumn(Column::TYPE_TEXT, Column::SUBTYPE_TEXT_LINE, 'email');

		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage('Only text line and plain number columns can have a format.');

		$this->service->update(1, 'alice', new ColumnDto(subtype: 'long', format: 'email'));
	}

	public function testChecksAKeptFormatAgainstANewType(): void {
		$this->givenStoredColumn(Column::TYPE_TEXT, Column::SUBTYPE_TEXT_LINE, 'email');

		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage('There is no format email for columns of type number.');

		$this->service->update(1, 'alice', new ColumnDto(type: Column::TYPE_NUMBER, subtype: '', format: 'email'));
	}

	public function testCreatesAnArrayColumnWhoseElementsHaveAFormat(): void {
		$column = $this->service->create('alice', self::TABLE_ID, null, $this->dto(Column::TYPE_ARRAY, 'text-line', 'email'));

		$this->assertSame('text-line', $column->getSubtype());
		$this->assertSame('email', $column->getFormat());
		$this->assertFalse($column->isBroken());
	}

	public function testRefusesAFormatMeantForAnotherElementType(): void {
		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage('There is no format email for columns of type number.');

		$this->service->create('alice', self::TABLE_ID, null, $this->dto(Column::TYPE_ARRAY, 'number', 'email'));
	}

	public function testRefusesAFormatOnAnArrayOfDates(): void {
		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage('Only text line and plain number columns can have a format.');

		$this->service->create('alice', self::TABLE_ID, null, $this->dto(Column::TYPE_ARRAY, 'datetime-date', 'email'));
	}

	/**
	 * @return array<string, array{ColumnDto, string}>
	 */
	public static function invalidArrayColumnProvider(): array {
		$subtypeMessage = 'The subtype of an array column is the type of its elements, one of text-line, number, datetime, datetime-date, datetime-time.';
		$maxItemsMessage = 'arrayMaxItems must be a whole number from 1 to 1000.';
		return [
			'no element type' => [new ColumnDto(title: 'List', type: Column::TYPE_ARRAY, subtype: ''), $subtypeMessage],
			'long text elements' => [new ColumnDto(title: 'List', type: Column::TYPE_ARRAY, subtype: 'text-long'), $subtypeMessage],
			'selection elements' => [new ColumnDto(title: 'List', type: Column::TYPE_ARRAY, subtype: 'selection'), $subtypeMessage],
			'no elements allowed' => [new ColumnDto(title: 'List', type: Column::TYPE_ARRAY, subtype: 'number', customSettings: '{"arrayMaxItems":0}'), $maxItemsMessage],
			'too many elements allowed' => [new ColumnDto(title: 'List', type: Column::TYPE_ARRAY, subtype: 'number', customSettings: '{"arrayMaxItems":1001}'), $maxItemsMessage],
			'a limit that is no number' => [new ColumnDto(title: 'List', type: Column::TYPE_ARRAY, subtype: 'number', customSettings: '{"arrayMaxItems":"5"}'), $maxItemsMessage],
			'a text default' => [new ColumnDto(title: 'List', type: Column::TYPE_ARRAY, subtype: 'text-line', textDefault: 'a'), 'Array columns have no default value.'],
			'a number default' => [new ColumnDto(title: 'List', type: Column::TYPE_ARRAY, subtype: 'number', numberDefault: 1.0), 'Array columns have no default value.'],
			'a datetime default' => [new ColumnDto(title: 'List', type: Column::TYPE_ARRAY, subtype: 'datetime-date', datetimeDefault: 'today'), 'Array columns have no default value.'],
		];
	}

	/**
	 * @dataProvider invalidArrayColumnProvider
	 */
	public function testRefusesAnInvalidArrayColumn(ColumnDto $dto, string $expectedMessage): void {
		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage($expectedMessage);

		$this->service->create('alice', self::TABLE_ID, null, $dto);
	}

	public function testRefusesAnAllowedPatternThatCannotBeUsedOnAnArrayOfText(): void {
		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage('The allowed pattern ( cannot be used');

		$this->service->create('alice', self::TABLE_ID, null, new ColumnDto(title: 'Contacts', technicalName: 'contacts', type: Column::TYPE_ARRAY, subtype: 'text-line', textAllowedPattern: '(', format: 'email'));
	}

	public function testImportsAnArrayColumn(): void {
		$this->columnMapper->expects($this->once())->method('insert')->willReturnCallback(static function (Column $column): Column {
			$column->setId(12);
			return $column;
		});

		$this->assertSame(12, $this->service->importColumn($this->importedTable(), $this->importedListColumn(Column::TYPE_ARRAY, 'number')));
	}

	public function testRefusesToImportAnArrayColumnOfAnUnknownElementType(): void {
		$this->columnMapper->expects($this->never())->method('insert');

		$this->expectException(BadRequestError::class);

		$this->service->importColumn($this->importedTable(), $this->importedListColumn(Column::TYPE_ARRAY, 'selection'));
	}

	private function importedTable(): Table {
		$table = new Table();
		$table->setId(self::TABLE_ID);
		$table->setOwnership('alice');
		return $table;
	}

	/**
	 * @return array<string, mixed> a column as a user migration exports it
	 */
	private function importedListColumn(string $type, string $subtype): array {
		return [
			'title' => 'List', 'technicalName' => 'list', 'createdAt' => '2026-12-01 10:00:00', 'lastEditAt' => '2026-12-01 10:00:00',
			'type' => $type, 'subtype' => $subtype, 'format' => null, 'mandatory' => false, 'description' => '',
			'numberDefault' => null, 'numberMin' => null, 'numberMax' => null, 'numberDecimals' => null, 'numberPrefix' => '', 'numberSuffix' => '',
			'textDefault' => null, 'textAllowedPattern' => null, 'textMaxLength' => null, 'textUnique' => false,
			'selectionOptions' => [], 'selectionDefault' => null, 'datetimeDefault' => null,
			'usergroupDefault' => null, 'usergroupMultipleItems' => false, 'usergroupSelectUsers' => false, 'usergroupSelectGroups' => false, 'usergroupSelectTeams' => false, 'showUserStatus' => false,
			'customSettings' => [],
		];
	}

	public function testCreatesAnArrayColumnWithItsLimit(): void {
		$column = $this->service->create('alice', self::TABLE_ID, null, new ColumnDto(title: 'List', technicalName: 'list', type: Column::TYPE_ARRAY, subtype: 'number', customSettings: '{"arrayMaxItems":1000}'));

		$this->assertSame(1000, $column->getArrayMaxItems());
	}

	/**
	 * @return array<string, array{string, string, string, string}>
	 */
	public static function storageChangeProvider(): array {
		return [
			'other element type' => [Column::TYPE_ARRAY, 'text-line', Column::TYPE_ARRAY, 'number'],
			'unknown element type' => [Column::TYPE_ARRAY, 'text-line', Column::TYPE_ARRAY, 'text-long'],
			'into an array' => [Column::TYPE_TEXT, Column::SUBTYPE_TEXT_LINE, Column::TYPE_ARRAY, 'text-line'],
			'out of an array' => [Column::TYPE_ARRAY, 'text-line', Column::TYPE_TEXT, Column::SUBTYPE_TEXT_LINE],
		];
	}

	/**
	 * @dataProvider storageChangeProvider
	 */
	public function testRefusesAChangeThatMovesTheStoredValues(string $storedType, string $storedSubtype, string $type, string $subtype): void {
		$this->givenStoredColumn($storedType, $storedSubtype, null);

		$this->expectException(BadRequestError::class);

		$this->service->update(1, 'alice', new ColumnDto(type: $type, subtype: $subtype));
	}

	public function testAnArrayCanChangeToAnElementTypeThatIsStoredTheSameWay(): void {
		$this->givenStoredColumn(Column::TYPE_ARRAY, 'datetime', null);

		$column = $this->service->update(1, 'alice', new ColumnDto(type: Column::TYPE_ARRAY, subtype: 'datetime-date'));

		$this->assertSame('datetime-date', $column->getSubtype());
	}

	/**
	 * @return array<string, array{?string, string, ?string, bool}>
	 */
	public static function importedPatternProvider(): array {
		return [
			'unusable pattern on a column with a format' => ['email', '(', null, true],
			'usable pattern on a column with a format' => ['email', '^[a-z]+@example\\.org$', '^[a-z]+@example\\.org$', false],
			'pattern on a column without a format' => [null, '(', '(', false],
		];
	}

	/**
	 * @dataProvider importedPatternProvider
	 */
	public function testImportKeepsTheColumnAndDropsOnlyAnUnusablePattern(?string $format, string $pattern, ?string $storedPattern, bool $warns): void {
		$table = new Table();
		$table->setId(self::TABLE_ID);
		$table->setOwnership('alice');
		$inserted = null;
		$this->columnMapper->expects($this->once())->method('insert')->willReturnCallback(static function (Column $column) use (&$inserted): Column {
			$column->setId(12);
			$inserted = $column;
			return $column;
		});
		$this->logger->expects($warns ? $this->once() : $this->never())->method('warning')
			->with($this->logicalAnd($this->stringContains('Postcode'), $this->stringContains((string)self::TABLE_ID), $this->logicalNot($this->stringContains($pattern))));

		$this->service->importColumn($table, $this->importedColumn($format, $pattern));

		$this->assertInstanceOf(Column::class, $inserted);
		$this->assertSame($storedPattern, $inserted->getTextAllowedPattern());
		$this->assertSame($format, $inserted->getFormat());
	}

	public function testLoweringTheLimitOfAnArrayQueuesTheCount(): void {
		$this->givenStoredArrayColumn(10, 'email');

		$column = $this->service->update(1, 'alice', new ColumnDto(format: 'email', customSettings: '{"arrayMaxItems":2}'));

		$this->assertSame(2, $column->getArrayMaxItems());
		$this->assertTrue($column->jsonSerialize()['failingValuesCountPending']);
		$this->assertSame([[CountFailingValues::class, ['columnId' => 1]]], $this->queuedJobs);
	}

	public function testRaisingTheLimitOfAnArrayQueuesTheCount(): void {
		$this->givenStoredArrayColumn(10, 'email');

		$column = $this->service->update(1, 'alice', new ColumnDto(format: 'email', customSettings: '{"arrayMaxItems":20}'));

		$this->assertTrue($column->jsonSerialize()['failingValuesCountPending']);
		$this->assertCount(1, $this->queuedJobs);
	}

	public function testKeepingTheLimitAndFormatOfAnArrayQueuesNothing(): void {
		$this->givenStoredArrayColumn(10, 'email');

		$column = $this->service->update(1, 'alice', new ColumnDto(format: 'email', customSettings: '{"arrayMaxItems":10}'));

		$this->assertFalse($column->jsonSerialize()['failingValuesCountPending']);
		$this->assertSame([], $this->queuedJobs);
	}

	private function givenStoredArrayColumn(int $maxItems, ?string $format): void {
		$column = new Column();
		$column->setId(1);
		$column->setTableId(self::TABLE_ID);
		$column->setTitle('Contacts');
		$column->setCreatedBy('alice');
		$column->setType(Column::TYPE_ARRAY);
		$column->setSubtype('text-line');
		$column->setFormat($format);
		$column->setCustomSettings(json_encode([Column::ARRAY_MAX_ITEMS => $maxItems]));
		$this->columnMapper->method('find')->willReturn($column);
	}

	/**
	 * @return array<string, mixed>
	 */
	private function importedColumn(?string $format, string $pattern): array {
		return [
			'title' => 'Postcode', 'technicalName' => 'postcode', 'createdAt' => '2026-01-01 00:00:00', 'lastEditAt' => '2026-01-01 00:00:00',
			'type' => Column::TYPE_TEXT, 'subtype' => Column::SUBTYPE_TEXT_LINE, 'format' => $format, 'mandatory' => false, 'description' => '',
			'numberDefault' => null, 'numberMin' => null, 'numberMax' => null, 'numberDecimals' => null, 'numberPrefix' => null, 'numberSuffix' => null,
			'textDefault' => null, 'textAllowedPattern' => $pattern, 'textMaxLength' => null, 'textUnique' => false,
			'selectionOptions' => [], 'selectionDefault' => null, 'datetimeDefault' => null,
			'usergroupDefault' => null, 'usergroupMultipleItems' => false, 'usergroupSelectUsers' => false, 'usergroupSelectGroups' => false,
			'usergroupSelectTeams' => false, 'showUserStatus' => false, 'customSettings' => [],
		];
	}

	public function testSchemeImportKeepsAFormatThatIsNotInstalled(): void {
		$column = $this->service->create('alice', self::TABLE_ID, null, $this->dto(Column::TYPE_TEXT, Column::SUBTYPE_TEXT_LINE, 'nl_bsn'), allowMissingFormat: true);

		$this->assertSame('nl_bsn', $column->getFormat());
		$this->assertTrue($column->isBroken());
	}

	public function testSchemeImportStillRefusesAFormatOnAColumnThatCannotHaveOne(): void {
		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage('Only text line and plain number columns can have a format.');

		$this->service->create('alice', self::TABLE_ID, null, $this->dto(Column::TYPE_TEXT, 'long', 'nl_bsn'), allowMissingFormat: true);
	}

	public function testSchemeUpdateKeepsAFormatThatIsNotInstalled(): void {
		$this->givenStoredColumn(Column::TYPE_TEXT, Column::SUBTYPE_TEXT_LINE, 'email');

		$column = $this->service->update(1, 'alice', new ColumnDto(format: 'nl_bsn'), allowMissingFormat: true);

		$this->assertSame('nl_bsn', $column->getFormat());
		$this->assertTrue($column->isBroken());
	}

	public function testImportKeepsAFormatThatIsNotInstalled(): void {
		$this->assertSame('postcode', $this->importedFormat(Column::TYPE_TEXT, Column::SUBTYPE_TEXT_LINE, 'postcode'));
	}

	public function testImportDropsAFormatOnAColumnThatCannotHaveOne(): void {
		$this->assertNull($this->importedFormat(Column::TYPE_TEXT, 'long', 'email'));
	}

	public function testImportDropsAFormatNameTooLongToStore(): void {
		$this->assertNull($this->importedFormat(Column::TYPE_TEXT, Column::SUBTYPE_TEXT_LINE, str_repeat('a', 65)));
		$this->assertSame(str_repeat('a', 64), $this->importedFormat(Column::TYPE_TEXT, Column::SUBTYPE_TEXT_LINE, str_repeat('a', 64)));
	}

	public function testSchemeImportDropsAFormatNameTooLongToStore(): void {
		$column = $this->service->create('alice', self::TABLE_ID, null, $this->dto(Column::TYPE_TEXT, Column::SUBTYPE_TEXT_LINE, str_repeat('a', 65)), allowMissingFormat: true);

		$this->assertNull($column->getFormat());
	}

	public function testSchemeUpdateDropsAFormatNameTooLongToStore(): void {
		$this->givenStoredColumn(Column::TYPE_TEXT, Column::SUBTYPE_TEXT_LINE, 'email');

		$column = $this->service->update(1, 'alice', new ColumnDto(format: str_repeat('a', 65)), allowMissingFormat: true);

		$this->assertNull($column->getFormat());
	}

	public function testColumnApiStillRefusesAFormatNameTooLongToStore(): void {
		$this->expectException(BadRequestError::class);

		$this->service->create('alice', self::TABLE_ID, null, $this->dto(Column::TYPE_TEXT, Column::SUBTYPE_TEXT_LINE, str_repeat('a', 65)));
	}

	private function importedFormat(string $type, string $subtype, string $format): ?string {
		$table = new Table();
		$table->setId(self::TABLE_ID);
		$table->setOwnership('alice');
		$this->service->importColumn($table, [
			'title' => 'Contact',
			'technicalName' => 'contact',
			'createdAt' => '2026-10-20 09:00:00',
			'lastEditAt' => '2026-10-20 09:00:00',
			'type' => $type,
			'subtype' => $subtype,
			'format' => $format,
			'mandatory' => false,
			'description' => '',
			'numberDefault' => null,
			'numberMin' => null,
			'numberMax' => null,
			'numberDecimals' => null,
			'numberPrefix' => null,
			'numberSuffix' => null,
			'textDefault' => null,
			'textAllowedPattern' => null,
			'textMaxLength' => null,
			'textUnique' => false,
			'selectionOptions' => [],
			'selectionDefault' => null,
			'datetimeDefault' => null,
			'usergroupDefault' => null,
			'usergroupMultipleItems' => null,
			'usergroupSelectUsers' => null,
			'usergroupSelectGroups' => null,
			'usergroupSelectTeams' => null,
			'showUserStatus' => null,
			'customSettings' => [],
		]);
		$this->assertInstanceOf(Column::class, $this->insertedColumn);
		return $this->insertedColumn->getFormat();
	}

	private function dto(string $type, string $subtype, string $format): ColumnDto {
		return new ColumnDto(title: 'Contact', technicalName: 'contact', type: $type, subtype: $subtype, format: $format);
	}

	private function givenStoredColumn(string $type, string $subtype, ?string $format): void {
		$column = new Column();
		$column->setId(1);
		$column->setTableId(self::TABLE_ID);
		$column->setTitle('Contact');
		$column->setCreatedBy('alice');
		$column->setType($type);
		$column->setSubtype($subtype);
		$column->setFormat($format);
		$this->columnMapper->method('find')->willReturn($column);
	}
}
