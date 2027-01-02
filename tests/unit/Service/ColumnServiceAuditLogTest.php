<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Service;

use OCA\Tables\Activity\ActivityManager;
use OCA\Tables\AuditLog\Operation;
use OCA\Tables\Db\Column;
use OCA\Tables\Db\ColumnMapper;
use OCA\Tables\Db\Page;
use OCA\Tables\Db\PageMapper;
use OCA\Tables\Db\RowCellRelationMapper;
use OCA\Tables\Db\Table;
use OCA\Tables\Db\TableMapper;
use OCA\Tables\Errors\ConflictError;
use OCA\Tables\Errors\InternalError;
use OCA\Tables\Helper\UserHelper;
use OCA\Tables\Notification\NotificationHelper;
use OCA\Tables\Service\ColumnService;
use OCA\Tables\Service\FailingValuesCounter;
use OCA\Tables\Service\FormatService;
use OCA\Tables\Service\FormatValueValidator;
use OCA\Tables\Service\PageListService;
use OCA\Tables\Service\PermissionsService;
use OCA\Tables\Service\RowService;
use OCA\Tables\Service\Support\AuditLogServiceInterface;
use OCA\Tables\Service\ViewService;
use OCA\Tables\Validation\ColumnDtoValidator;
use OCP\BackgroundJob\IJobList;
use OCP\IDBConnection;
use OCP\IL10N;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class ColumnServiceAuditLogTest extends TestCase {
	private ColumnMapper&MockObject $mapper;
	private PageMapper&MockObject $pageMapper;
	private AuditLogServiceInterface&MockObject $auditLogService;
	private PageListService&MockObject $pageListService;
	private ColumnService $service;
	private ViewService&MockObject $viewService;
	private ActivityManager&MockObject $activityManager;
	private IDBConnection&MockObject $dbc;

	protected function setUp(): void {
		parent::setUp();

		$permissionsService = $this->createMock(PermissionsService::class);
		$permissionsService->method('canDeleteColumnsByTableId')->willReturn(true);
		$permissionsService->method('canReadColumnsByTableId')->willReturnCallback(static fn (int $tableId): bool => $tableId !== 66);
		$tableMapper = $this->createMock(TableMapper::class);
		$tableMapper->method('find')->willReturn(new Table());
		$this->mapper = $this->createMock(ColumnMapper::class);
		$this->pageMapper = $this->createMock(PageMapper::class);
		$this->auditLogService = $this->createMock(AuditLogServiceInterface::class);
		$this->viewService = $this->createMock(ViewService::class);
		$this->activityManager = $this->createMock(ActivityManager::class);
		$this->dbc = $this->createMock(IDBConnection::class);
		$this->pageListService = $this->createMock(PageListService::class);

		$this->service = new ColumnService(
			$permissionsService,
			$this->createMock(LoggerInterface::class),
			'alice',
			$this->mapper,
			$tableMapper,
			$this->viewService,
			$this->createMock(RowService::class),
			$this->activityManager,
			$this->createMock(NotificationHelper::class),
			$this->createMock(IL10N::class),
			$this->createMock(UserHelper::class),
			$this->createMock(ColumnDtoValidator::class),
			$this->auditLogService,
			$this->createMock(IJobList::class),
			$this->pageMapper,
			$this->dbc,
			$this->createMock(FormatService::class),
			$this->createMock(FormatValueValidator::class),
			$this->createMock(RowCellRelationMapper::class),
			$this->createMock(FailingValuesCounter::class),
			$this->pageListService,
		);

		$column = new Column();
		$column->setId(9);
		$column->setTableId(5);
		$column->setType('text');
		$column->setCreatedBy('alice');
		$column->setLastEditBy('alice');
		$this->mapper->method('find')->with(9)->willReturn($column);
	}

	public function testDeleteLogsCriticalAction(): void {
		$this->auditLogService->expects($this->once())
			->method('log')
			->with(Operation::ColumnDeleted, 'Column with ID: %s of table with ID: %s was deleted', [
				'columnId' => 9,
				'tableId' => 5,
			]);

		$this->service->delete(9, false, 'alice');
	}

	public function testDeleteTogetherWithTableDoesNotLog(): void {
		$this->auditLogService->expects($this->never())->method('log');

		$this->service->delete(9, true, 'alice');
	}

	public function testDeleteTakesTheColumnOutOfTheSidebarsThatReadIt(): void {
		$reads = new Page();
		$reads->setSidebarList([['tab' => 'files', 'visible' => true, 'columnIds' => [9, 10]]]);
		$readsNot = new Page();
		$readsNot->setSidebarList([['tab' => 'relations', 'visible' => true, 'columnIds' => [10]]]);
		$this->pageMapper->method('findWithSidebar')->willReturn([$reads, $readsNot]);
		$this->pageMapper->expects($this->once())->method('update')->with($reads)->willReturnArgument(0);

		$this->service->delete(9, false, 'alice');

		$this->assertSame([['tab' => 'files', 'visible' => true, 'columnIds' => [10]]], $reads->getSidebarList());
	}

	public function testAFailedViewCleanUpRollsTheDeleteBackAndAnnouncesNothing(): void {
		$this->dbc->expects($this->once())->method('beginTransaction');
		$this->dbc->expects($this->once())->method('rollBack');
		$this->dbc->expects($this->never())->method('commit');
		$this->mapper->expects($this->once())->method('delete');
		$this->viewService->method('deleteColumnDataFromViews')->willThrowException(new \OCP\DB\Exception('view update failed'));
		$this->activityManager->expects($this->never())->method('triggerEvent');
		$this->auditLogService->expects($this->never())->method('log');

		$this->expectException(InternalError::class);
		$this->service->delete(9, false, 'alice');
	}

	public function testAColumnThatLabelsARelationIsRefusedWithTheRelationNamed(): void {
		$relation = new Column();
		$relation->setId(21);
		$relation->setTableId(4);
		$relation->setTitle('Customer');
		$this->mapper->method('findRelationsLabelledBy')->with(9)->willReturn([$relation]);

		$this->expectException(ConflictError::class);
		$this->expectExceptionMessage('"Customer" (column 21, table 4)');

		$this->service->assertNotARelationLabel(9);
	}

	public function testARelationInATableTheUserCannotReadIsOnlyCounted(): void {
		$readable = new Column();
		$readable->setId(21);
		$readable->setTableId(4);
		$readable->setTitle('Customer');
		$hidden = new Column();
		$hidden->setId(22);
		$hidden->setTableId(66);
		$hidden->setTitle('Salary owner');
		$this->mapper->method('findRelationsLabelledBy')->with(9)->willReturn([$readable, $hidden]);

		try {
			$this->service->assertNotARelationLabel(9, 'alice');
			$this->fail('A column that labels relations is refused.');
		} catch (ConflictError $e) {
			$this->assertStringContainsString('"Customer" (column 21, table 4)', $e->getMessage());
			$this->assertStringContainsString('1 relation column in a table you cannot see', $e->getMessage());
			$this->assertStringNotContainsString('Salary', $e->getMessage());
			$this->assertStringNotContainsString('66', $e->getMessage());
		}
	}

	public function testARelationOnlyInTablesTheUserCannotReadIsStillRefusedWithoutItsName(): void {
		$hidden = new Column();
		$hidden->setId(22);
		$hidden->setTableId(66);
		$hidden->setTitle('Salary owner');
		$this->mapper->method('findRelationsLabelledBy')->with(9)->willReturn([$hidden, $hidden]);

		$this->expectException(ConflictError::class);
		$this->expectExceptionMessage('Column 9 labels the rows of 2 relation columns in tables you cannot see.');
		$this->service->assertNotARelationLabel(9, 'alice');
	}

	public function testAColumnNoRelationUsesAsLabelMayBeDeleted(): void {
		$this->mapper->expects($this->once())->method('findRelationsLabelledBy')->with(9)->willReturn([]);

		$this->service->assertNotARelationLabel(9);
	}

	public function testDeleteTakesTheColumnOutOfForms(): void {
		$this->pageMapper->expects($this->once())->method('removeColumnFromForms')->with(9);

		$this->service->delete(9, false, 'alice');
	}

	public function testDeleteTakesTheColumnOutOfListPages(): void {
		$this->pageListService->expects($this->once())->method('removeColumn')->with(9);

		$this->service->delete(9, false, 'alice');
	}
}
