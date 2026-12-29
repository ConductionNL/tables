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
use OCA\Tables\Db\Table;
use OCA\Tables\Db\TableMapper;
use OCA\Tables\Helper\UserHelper;
use OCA\Tables\Notification\NotificationHelper;
use OCA\Tables\Service\ColumnService;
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
	private ColumnService $service;

	protected function setUp(): void {
		parent::setUp();

		$permissionsService = $this->createMock(PermissionsService::class);
		$permissionsService->method('canDeleteColumnsByTableId')->willReturn(true);
		$tableMapper = $this->createMock(TableMapper::class);
		$tableMapper->method('find')->willReturn(new Table());
		$this->mapper = $this->createMock(ColumnMapper::class);
		$this->pageMapper = $this->createMock(PageMapper::class);
		$this->auditLogService = $this->createMock(AuditLogServiceInterface::class);

		$this->service = new ColumnService(
			$permissionsService,
			$this->createMock(LoggerInterface::class),
			'alice',
			$this->mapper,
			$tableMapper,
			$this->createMock(ViewService::class),
			$this->createMock(RowService::class),
			$this->createMock(ActivityManager::class),
			$this->createMock(NotificationHelper::class),
			$this->createMock(IL10N::class),
			$this->createMock(UserHelper::class),
			$this->createMock(ColumnDtoValidator::class),
			$this->auditLogService,
			$this->createMock(IJobList::class),
			$this->pageMapper,
			$this->createMock(IDBConnection::class),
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
}
