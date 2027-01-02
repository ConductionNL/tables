<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Service;

use OCA\Tables\Activity\ActivityManager;
use OCA\Tables\Db\Column;
use OCA\Tables\Db\ColumnMapper;
use OCA\Tables\Db\Row2;
use OCA\Tables\Db\Row2Mapper;
use OCA\Tables\Db\Table;
use OCA\Tables\Db\TableMapper;
use OCA\Tables\Db\ViewMapper;
use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Helper\ColumnsHelper;
use OCA\Tables\Notification\NotificationHelper;
use OCA\Tables\Service\CalendarItemService;
use OCA\Tables\Service\ColumnTypes\SuperBusiness;
use OCA\Tables\Service\ColumnTypes\TextCalendarBusiness;
use OCA\Tables\Service\ColumnTypes\TextContactBusiness;
use OCA\Tables\Service\ContactService;
use OCA\Tables\Service\FormatValueValidator;
use OCA\Tables\Service\PermissionsService;
use OCA\Tables\Service\RowLockService;
use OCA\Tables\Service\RowObjectInputConverter;
use OCA\Tables\Service\RowQueryResolver;
use OCA\Tables\Service\RowService;
use OCA\Tables\Service\RowVisibilityService;
use OCA\Tables\Service\SearchIndexService;
use OCA\Tables\Service\TagService;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IL10N;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * A calendar item or contact cell on the write path: a value given back unchanged is kept
 * without a new access check, also as the cell reads it, while a new value must be an item
 * the writer can read.
 */
final class RowServiceReferenceCellTest extends TestCase {
	private Row2Mapper&MockObject $row2Mapper;
	private RowService $rowService;
	private ContactService&MockObject $contacts;
	private CalendarItemService&MockObject $calendarItems;

	protected function setUp(): void {
		$text = new Column();
		$text->setId(1);
		$text->setType(Column::TYPE_TEXT);
		$text->setTitle('Status');
		$contact = new Column();
		$contact->setId(5);
		$contact->setType(Column::TYPE_TEXT);
		$contact->setSubtype(Column::SUBTYPE_TEXT_CONTACT);
		$contact->setTitle('Applicant');
		$contact->setMandatory(true);
		$calendar = new Column();
		$calendar->setId(6);
		$calendar->setType(Column::TYPE_TEXT);
		$calendar->setSubtype(Column::SUBTYPE_TEXT_CALENDAR);
		$calendar->setTitle('Hearing');
		$columns = [$text, $contact, $calendar];

		$permissionsService = $this->createMock(PermissionsService::class);
		$permissionsService->method('canReadRowsByElementId')->willReturn(true);
		$permissionsService->method('canUpdateRowsByTableId')->willReturn(true);
		$permissionsService->method('canCreateRows')->willReturn(true);
		$columnMapper = $this->createMock(ColumnMapper::class);
		$columnMapper->method('findAllByTable')->willReturn($columns);
		$columnMapper->method('findAll')->willReturn($columns);
		$tableMapper = $this->createMock(TableMapper::class);
		$table = new Table();
		$table->setId(3);
		$tableMapper->method('find')->willReturn($table);

		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnArgument(0);
		$this->contacts = $this->createMock(ContactService::class);
		$this->contacts->method('find')->willReturnCallback(static fn (string $userId, string $uid): array => ['uid' => $uid, 'available' => false, 'displayName' => null, 'organisation' => null, 'email' => null]);
		$this->calendarItems = $this->createMock(CalendarItemService::class);
		$this->calendarItems->method('find')->willReturnCallback(static fn (string $userId, string $uid): array => ['uid' => $uid, 'available' => false, 'type' => null, 'title' => null, 'start' => null, 'end' => null, 'calendar' => null]);
		$logger = $this->createMock(LoggerInterface::class);
		$contactBusiness = new TextContactBusiness($logger, $this->contacts, $l10n);
		$calendarBusiness = new TextCalendarBusiness($logger, $this->calendarItems, $l10n);
		$textBusiness = $this->createMock(SuperBusiness::class);
		$textBusiness->method('canBeParsed')->willReturn(true);
		$textBusiness->method('parseValue')->willReturnCallback(static fn ($value): string => json_encode($value));
		$columnsHelper = $this->createMock(ColumnsHelper::class);
		$columnsHelper->method('getColumnBusinessObject')->willReturnCallback(
			static fn (Column $column) => match ($column->getSubtype()) {
				Column::SUBTYPE_TEXT_CONTACT => $contactBusiness,
				Column::SUBTYPE_TEXT_CALENDAR => $calendarBusiness,
				default => $textBusiness,
			},
		);

		$this->row2Mapper = $this->createMock(Row2Mapper::class);
		$this->row2Mapper->method('getTableIdForRow')->willReturn(3);
		$this->row2Mapper->method('find')->willReturnCallback(fn (): Row2 => $this->storedRow());
		$this->row2Mapper->method('findStoredFileIds')->willReturn([]);

		$this->rowService = new RowService(
			$logger,
			'bob',
			$permissionsService,
			$columnMapper,
			$this->createMock(ViewMapper::class),
			$tableMapper,
			$this->row2Mapper,
			$this->createMock(IEventDispatcher::class),
			$columnsHelper,
			$this->createMock(ActivityManager::class),
			$this->createMock(NotificationHelper::class),
			$this->createMock(RowVisibilityService::class),
			new RowQueryResolver(),
			$this->createMock(RowObjectInputConverter::class),
			$this->createMock(TagService::class),
			$this->createMock(SearchIndexService::class),
			$this->createMock(RowLockService::class),
			$this->createMock(FormatValueValidator::class),
			new \OCA\Tables\Service\ColumnDefaults($this->createMock(\OCP\IDateTimeZone::class)), new \OCA\Tables\RowAudit\RowWriteTransaction($this->createMock(\OCP\IDBConnection::class), $this->createMock(\OCA\Tables\Listener\RowAuditListener::class)),
		);
	}

	/**
	 * Row 7 as stored: a contact and a calendar item that Bob, the writer, cannot read.
	 */
	private function storedRow(): Row2 {
		$row = new Row2();
		$row->setId(7);
		$row->setTableId(3);
		$row->setData([
			['columnId' => 1, 'value' => 'open'],
			['columnId' => 5, 'value' => 'c-1'],
			['columnId' => 6, 'value' => 'hearing-1'],
		]);
		$row->markAsLoaded();
		return $row;
	}

	/** @return array<string, array{0: mixed, 1: mixed}> */
	public static function unchangedValues(): array {
		return [
			'as stored' => ['c-1', 'hearing-1'],
			'as the cell reads' => [['uid' => 'c-1', 'available' => false], ['uid' => 'hearing-1', 'available' => false]],
		];
	}

	#[DataProvider('unchangedValues')]
	public function testAnUnchangedItemTheWriterCannotReadIsKept(mixed $contact, mixed $calendarItem): void {
		$this->contacts->expects($this->never())->method('find');
		$this->calendarItems->expects($this->never())->method('find');
		$this->row2Mapper->expects($this->once())->method('update')->willReturnCallback(function (Row2 $row): Row2 {
			$this->assertSame([['columnId' => 1, 'value' => 'done']], $row->getChangedCells());
			return $row;
		});

		$this->rowService->updateSet(7, null, [
			['columnId' => 1, 'value' => 'done'],
			['columnId' => 5, 'value' => $contact],
			['columnId' => 6, 'value' => $calendarItem],
		], 'bob', 3);
	}

	/** @return array<string, array{0: int, 1: mixed}> */
	public static function newValues(): array {
		return [
			'contact' => [5, 'c-2'],
			'contact as the cell reads' => [5, ['uid' => 'c-2', 'available' => false]],
			'calendar item' => [6, 'hearing-2'],
		];
	}

	#[DataProvider('newValues')]
	public function testANewItemTheWriterCannotReadIsRefused(int $columnId, mixed $value): void {
		$this->row2Mapper->expects($this->never())->method('update');

		$this->expectException(BadRequestError::class);
		$this->rowService->updateSet(7, null, [['columnId' => $columnId, 'value' => $value]], 'bob', 3);
	}

	public function testALinkVisitorCreatesARowWithoutAMandatoryContactTheyCannotPick(): void {
		$this->row2Mapper->expects($this->once())->method('insert')->willReturnCallback(static function (Row2 $row): Row2 {
			$row->setId(8);
			return $row;
		});
		$this->rowService->setPublicContext();

		$this->rowService->create(3, null, [['columnId' => 1, 'value' => 'open']], '');
	}

	public function testASignedInUserStillHasToFillAMandatoryContact(): void {
		$this->row2Mapper->expects($this->never())->method('insert');

		$this->expectException(BadRequestError::class);
		$this->rowService->create(3, null, [['columnId' => 1, 'value' => 'open']], 'bob');
	}
}
