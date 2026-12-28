<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Service;

use OCA\Tables\Activity\ActivityManager;
use OCA\Tables\Db\Link;
use OCA\Tables\Db\LinkMapper;
use OCA\Tables\Db\Table;
use OCA\Tables\Db\TableMapper;
use OCA\Tables\Helper\UserHelper;
use OCA\Tables\Service\ColumnService;
use OCA\Tables\Service\ContextService;
use OCA\Tables\Service\FavoritesService;
use OCA\Tables\Service\FederationService;
use OCA\Tables\Service\PermissionsService;
use OCA\Tables\Service\RowService;
use OCA\Tables\Service\SearchIndexService;
use OCA\Tables\Service\ShareService;
use OCA\Tables\Service\Support\AuditLogServiceInterface;
use OCA\Tables\Service\TableService;
use OCA\Tables\Service\TableTemplateService;
use OCA\Tables\Service\ViewService;
use OCP\App\IAppManager;
use OCP\DB\Exception as OcpDbException;
use OCP\Defaults;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IDBConnection;
use OCP\IL10N;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class TableServiceDeleteLinksTest extends TestCase {
	private TableMapper&MockObject $mapper;
	private LinkMapper&MockObject $linkMapper;
	private TableService $service;

	protected function setUp(): void {
		parent::setUp();

		$permissionsService = $this->createMock(PermissionsService::class);
		$permissionsService->method('preCheckUserId')->willReturn('alice');
		$permissionsService->method('canManageTable')->willReturn(true);
		$this->mapper = $this->createMock(TableMapper::class);
		$table = new Table();
		$table->setId(5);
		$this->mapper->method('find')->with(5)->willReturn($table);
		$columnService = $this->createMock(ColumnService::class);
		$columnService->method('findAllByTable')->willReturn([]);
		$this->linkMapper = $this->createMock(LinkMapper::class);

		$this->service = new TableService(
			$permissionsService,
			$this->createMock(LoggerInterface::class),
			'alice',
			$this->mapper,
			$this->createMock(TableTemplateService::class),
			$columnService,
			$this->createMock(RowService::class),
			$this->createMock(ViewService::class),
			$this->createMock(ShareService::class),
			$this->createMock(UserHelper::class),
			$this->createMock(FavoritesService::class),
			$this->createMock(IEventDispatcher::class),
			$this->createMock(ContextService::class),
			$this->createMock(IAppManager::class),
			$this->createMock(IDBConnection::class),
			$this->createMock(IL10N::class),
			$this->createMock(Defaults::class),
			$this->createMock(ActivityManager::class),
			$this->createMock(FederationService::class),
			$this->createMock(AuditLogServiceInterface::class),
			$this->createMock(SearchIndexService::class),
			$this->linkMapper,
		);
	}

	public function testDeletingATableRemovesTheLinksOfTheTableBeforeTheTable(): void {
		$order = [];
		$this->linkMapper->expects($this->once())->method('deleteForObject')
			->with(Link::TABLE_OBJECT, '5')
			->willReturnCallback(function () use (&$order): int {
				$order[] = 'links';
				return 1;
			});
		$this->mapper->expects($this->once())->method('delete')->willReturnCallback(function (Table $table) use (&$order): Table {
			$order[] = 'table';
			return $table;
		});

		$this->service->delete(5, 'alice');

		$this->assertSame(['links', 'table'], $order);
	}

	public function testATableWhoseLinksCannotBeRemovedIsStillDeleted(): void {
		$this->linkMapper->method('deleteForObject')->willThrowException(new OcpDbException('locked'));
		$this->mapper->expects($this->once())->method('delete');

		$this->service->delete(5, 'alice');
	}
}
