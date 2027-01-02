<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Service;

use DateTime;
use OCA\Tables\Db\Column;
use OCA\Tables\Db\ColumnMapper;
use OCA\Tables\Db\Row2;
use OCA\Tables\Db\RowAuditEntry;
use OCA\Tables\Db\RowAuditEntryMapper;
use OCA\Tables\Db\RowCellFile;
use OCA\Tables\Db\RowCellFileMapper;
use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Errors\NotFoundError;
use OCA\Tables\Service\CalendarItemService;
use OCA\Tables\Service\ContactService;
use OCA\Tables\Service\PermissionsService;
use OCA\Tables\Service\RowAuditService;
use OCA\Tables\Service\RowService;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

final class RowAuditServiceTest extends TestCase {
	private RowAuditEntryMapper&MockObject $mapper;
	private RowService&MockObject $rowService;
	private PermissionsService&MockObject $permissionsService;
	private ColumnMapper&MockObject $columnMapper;
	private RowCellFileMapper&MockObject $fileMapper;
	private ContactService&MockObject $contacts;
	private CalendarItemService&MockObject $calendarItems;
	private RowAuditService $service;

	protected function setUp(): void {
		$this->mapper = $this->createMock(RowAuditEntryMapper::class);
		$this->rowService = $this->createMock(RowService::class);
		$this->permissionsService = $this->createMock(PermissionsService::class);
		$this->columnMapper = $this->createMock(ColumnMapper::class);
		// column 40 has been deleted; 11 holds contacts and 12 calendar items
		$this->columnMapper->method('findAll')->willReturnCallback(fn (array $ids): array => array_values(array_map(
			static function (int $id): Column {
				$column = new Column();
				$column->setId($id);
				$column->setType($id === 9 ? Column::TYPE_FILE : Column::TYPE_TEXT);
				$column->setSubtype(match ($id) {
					11 => Column::SUBTYPE_TEXT_CONTACT,
					12 => Column::SUBTYPE_TEXT_CALENDAR,
					default => '',
				});
				return $column;
			},
			array_filter($ids, static fn (int $id): bool => $id !== 40),
		)));
		$this->fileMapper = $this->createMock(RowCellFileMapper::class);
		$this->contacts = $this->createMock(ContactService::class);
		$this->calendarItems = $this->createMock(CalendarItemService::class);
		$this->service = new RowAuditService($this->mapper, $this->rowService, $this->permissionsService, $this->columnMapper, $this->fileMapper, $this->contacts, $this->calendarItems);
	}

	public function testAFileChangeReadsAsTheReaderMayReadTheFile(): void {
		$this->rowService->method('findInNode')->willReturn(new Row2());
		$this->mapper->method('countForRow')->willReturn(2);
		$this->mapper->method('findForRow')->willReturn([
			$this->entry(2, RowAuditEntry::ACTION_UPDATE, [[1, 'a', 'b'], [9, 717, 718]]),
			// an entry written before only the node id was kept
			$this->entry(1, RowAuditEntry::ACTION_CREATE, [[9, null, ['id' => 717, 'name' => 'contract-smith.pdf', 'mimetype' => 'application/pdf']]]),
		]);
		$this->fileMapper->method('present')->willReturnCallback(
			static fn (int $nodeId, ?string $userId): array => $userId === 'reader' && $nodeId === 718
				? ['id' => 718, 'name' => 'shared.pdf', 'mimetype' => 'application/pdf']
				: RowCellFile::NO_ACCESS,
		);

		$results = $this->service->findPage(7, 3, null, 'reader', 1, 25)['results'];

		$this->assertSame([
			['columnId' => 1, 'old' => 'a', 'new' => 'b'],
			['columnId' => 9, 'old' => ['accessible' => false], 'new' => ['id' => 718, 'name' => 'shared.pdf', 'mimetype' => 'application/pdf']],
		], $results[0]['changes']);
		$this->assertSame([['columnId' => 9, 'old' => null, 'new' => ['accessible' => false]]], $results[1]['changes']);
		$this->assertStringNotContainsString('contract-smith', json_encode($results, JSON_THROW_ON_ERROR));
		$this->assertStringNotContainsString('717', json_encode($results, JSON_THROW_ON_ERROR));
	}

	public function testAContactOrCalendarItemChangeReadsAsTheReaderMaySeeTheItem(): void {
		$this->rowService->method('findInNode')->willReturn(new Row2());
		$this->mapper->method('countForRow')->willReturn(1);
		$this->mapper->method('findForRow')->willReturn([
			$this->entry(1, RowAuditEntry::ACTION_UPDATE, [[11, 'c-secret', 'c-2'], [12, 'hearing-secret', null]]),
		]);
		$this->contacts->method('find')->willReturnCallback(static fn (string $userId, string $uid): array => $userId === 'reader' && $uid === 'c-2'
			? ['uid' => 'c-2', 'available' => true, 'displayName' => 'Jan', 'organisation' => null, 'email' => null]
			: ['uid' => $uid, 'available' => false, 'displayName' => null, 'organisation' => null, 'email' => null]);
		$this->calendarItems->method('find')->willReturnCallback(static fn (string $userId, string $uid): array => ['uid' => $uid, 'available' => false, 'type' => null, 'title' => null, 'start' => null, 'end' => null, 'calendar' => null]);

		$results = $this->service->findPage(7, 3, null, 'reader', 1, 25)['results'];

		$this->assertSame([
			['columnId' => 11, 'old' => ['available' => false], 'new' => ['uid' => 'c-2', 'available' => true, 'displayName' => 'Jan', 'organisation' => null, 'email' => null]],
			['columnId' => 12, 'old' => ['available' => false], 'new' => null],
		], $results[0]['changes']);
		$this->assertStringNotContainsString('secret', json_encode($results, JSON_THROW_ON_ERROR));
	}

	public function testTheChangesOfADeletedColumnAreLeftOut(): void {
		$this->rowService->method('findInNode')->willReturn(new Row2());
		$this->mapper->method('countForRow')->willReturn(2);
		$this->mapper->method('findForRow')->willReturn([
			$this->entry(2, RowAuditEntry::ACTION_UPDATE, [[1, 'a', 'b'], [40, 1000, 2000]]),
			$this->entry(1, RowAuditEntry::ACTION_CREATE, [[40, null, 1000]]),
		]);

		$results = $this->service->findPage(7, 3, null, 'owner', 1, 25)['results'];

		$this->assertSame([['columnId' => 1, 'old' => 'a', 'new' => 'b']], $results[0]['changes']);
		$this->assertSame([], $results[1]['changes']);
		$this->assertStringNotContainsString('1000', json_encode($results, JSON_THROW_ON_ERROR));
	}

	public function testAFileChangeThroughAViewReadsAsTheReaderMayReadTheFile(): void {
		$this->rowService->method('findInNode')->willReturn($this->rowWithColumns([9]));
		$this->mapper->method('findAllForRow')->willReturn([
			$this->entry(1, RowAuditEntry::ACTION_DELETE, [[9, 717, null]]),
		]);
		$this->fileMapper->method('present')->willReturn(RowCellFile::NO_ACCESS);

		$results = $this->service->findPage(7, null, 5, 'reader', 1, 25)['results'];

		$this->assertSame([['columnId' => 9, 'old' => ['accessible' => false], 'new' => null]], $results[0]['changes']);
	}

	public function testTablePagesInTheDatabaseWithAllChanges(): void {
		$this->rowService->expects($this->once())->method('findInNode')->with(7, 3, null, 'owner')->willReturn(new Row2());
		$this->mapper->method('countForRow')->with(7)->willReturn(30);
		$this->mapper->expects($this->once())->method('findForRow')->with(7, 10, 10)
			->willReturn([$this->entry(2, RowAuditEntry::ACTION_UPDATE, [[1, 'a', 'b'], [2, 1, 2]])]);
		$this->mapper->expects($this->never())->method('findAllForRow');

		$page = $this->service->findPage(7, 3, null, 'owner', 2, 10);

		$this->assertSame(30, $page['total']);
		$this->assertSame(2, $page['page']);
		$this->assertSame(3, $page['pages']);
		$this->assertSame(10, $page['limit']);
		$this->assertCount(1, $page['results']);
		$this->assertCount(2, $page['results'][0]['changes']);
	}

	public function testViewReturnsOnlyChangesToItsColumns(): void {
		$this->rowService->method('findInNode')->with(7, null, 5, 'reader')->willReturn($this->rowWithColumns([1]));
		$this->mapper->method('findAllForRow')->with(7)->willReturn([
			$this->entry(3, RowAuditEntry::ACTION_UPDATE, [[2, 1, 2]]),
			$this->entry(2, RowAuditEntry::ACTION_UPDATE, [[1, 'a', 'b'], [2, 0, 1]]),
			$this->entry(1, RowAuditEntry::ACTION_CREATE, [[1, null, 'a'], [2, null, 0]]),
		]);
		$this->mapper->expects($this->never())->method('findForRow');

		$page = $this->service->findPage(7, null, 5, 'reader', 1, 25);

		$this->assertSame(2, $page['total']);
		$this->assertSame([2, 1], array_column($page['results'], 'id'));
		$this->assertSame([['columnId' => 1, 'old' => 'a', 'new' => 'b']], $page['results'][0]['changes']);
		$this->assertSame([['columnId' => 1, 'old' => null, 'new' => 'a']], $page['results'][1]['changes']);
	}

	public function testViewKeepsTheDeleteEntry(): void {
		$this->rowService->method('findInNode')->willReturn($this->rowWithColumns([1]));
		$this->mapper->method('findAllForRow')->willReturn([$this->entry(4, RowAuditEntry::ACTION_DELETE, [])]);

		$page = $this->service->findPage(7, null, 5, 'reader', 1, 25);

		$this->assertSame('delete', $page['results'][0]['action']);
	}

	public function testViewPagesAfterFiltering(): void {
		$this->rowService->method('findInNode')->willReturn($this->rowWithColumns([1]));
		$this->mapper->method('findAllForRow')->willReturn([
			$this->entry(3, RowAuditEntry::ACTION_UPDATE, [[1, 'b', 'c']]),
			$this->entry(2, RowAuditEntry::ACTION_UPDATE, [[2, 0, 1]]),
			$this->entry(1, RowAuditEntry::ACTION_UPDATE, [[1, 'a', 'b']]),
		]);

		$page = $this->service->findPage(7, null, 5, 'reader', 2, 1);

		$this->assertSame(2, $page['total']);
		$this->assertSame(2, $page['pages']);
		$this->assertSame([1], array_column($page['results'], 'id'));
	}

	public function testDeletedRowIsReadableThroughItsTable(): void {
		$this->rowService->method('findInNode')->willThrowException(new NotFoundError('Row not found.'));
		$this->mapper->method('findTableIdForRow')->with(7)->willReturn(3);
		$this->permissionsService->expects($this->once())->method('canReadRowsByElementId')->with(3, 'table', 'owner')->willReturn(true);
		$this->mapper->method('countForRow')->willReturn(1);
		$this->mapper->method('findForRow')->willReturn([$this->entry(4, RowAuditEntry::ACTION_DELETE, [])]);

		$page = $this->service->findPage(7, 3, null, 'owner', 1, 25);

		$this->assertSame(1, $page['total']);
	}

	public function testDeletedRowOfAnotherTableIsNotFound(): void {
		$this->rowService->method('findInNode')->willThrowException(new NotFoundError('Row not found.'));
		$this->mapper->method('findTableIdForRow')->willReturn(4);
		$this->permissionsService->expects($this->never())->method('canReadRowsByElementId');
		$this->mapper->expects($this->never())->method('findForRow');

		$this->expectException(NotFoundError::class);
		$this->service->findPage(7, 3, null, 'owner', 1, 25);
	}

	public function testDeletedRowWithoutReadPermissionIsNotFound(): void {
		$this->rowService->method('findInNode')->willThrowException(new NotFoundError('Row not found.'));
		$this->mapper->method('findTableIdForRow')->willReturn(3);
		$this->permissionsService->method('canReadRowsByElementId')->willReturn(false);
		$this->mapper->expects($this->never())->method('findForRow');

		$this->expectException(NotFoundError::class);
		$this->service->findPage(7, 3, null, 'stranger', 1, 25);
	}

	public function testRowOutsideTheViewIsNotFound(): void {
		$this->rowService->method('findInNode')->willThrowException(new NotFoundError('Row not found.'));
		$this->mapper->expects($this->never())->method('findTableIdForRow');
		$this->mapper->expects($this->never())->method('findAllForRow');

		$this->expectException(NotFoundError::class);
		$this->service->findPage(7, null, 5, 'reader', 1, 25);
	}

	public function testLimitIsCapped(): void {
		$this->rowService->method('findInNode')->willReturn(new Row2());
		$this->mapper->expects($this->once())->method('findForRow')->with(7, RowAuditService::MAX_LIMIT, 0)->willReturn([]);

		$page = $this->service->findPage(7, 3, null, 'owner', 1, 5000);

		$this->assertSame(RowAuditService::MAX_LIMIT, $page['limit']);
	}

	public function testPageBelowOneIsRefused(): void {
		$this->rowService->expects($this->never())->method('findInNode');

		$this->expectException(BadRequestError::class);
		$this->service->findPage(7, 3, null, 'owner', 0, 25);
	}

	/**
	 * @param list<int> $columnIds
	 */
	private function rowWithColumns(array $columnIds): Row2 {
		$columns = [];
		foreach ($columnIds as $columnId) {
			$column = new Column();
			$column->setId($columnId);
			$columns['column_' . $columnId] = $column;
		}
		$row = new Row2();
		$row->setColumnsByAlias($columns);
		return $row;
	}

	/**
	 * @param list<array{0: int, 1: mixed, 2: mixed}> $changes
	 */
	private function entry(int $id, string $action, array $changes): RowAuditEntry {
		$entry = new RowAuditEntry();
		$entry->setId($id);
		$entry->setTableId(3);
		$entry->setRowId(7);
		$entry->setAction($action);
		$entry->setUserId('owner');
		$entry->setCreatedAt(new DateTime('2026-12-19 10:00:00'));
		$entry->setChanges(json_encode(array_map(
			static fn (array $change): array => ['columnId' => $change[0], 'old' => $change[1], 'new' => $change[2]],
			$changes,
		), JSON_THROW_ON_ERROR));
		return $entry;
	}
}
