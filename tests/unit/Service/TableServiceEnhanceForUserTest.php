<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Service;

use OCA\Tables\Activity\ActivityManager;
use OCA\Tables\Db\Table;
use OCA\Tables\Db\TableMapper;
use OCA\Tables\Helper\UserHelper;
use OCA\Tables\Service\ApplicationService;
use OCA\Tables\Service\ColumnService;
use OCA\Tables\Service\FavoritesService;
use OCA\Tables\Service\FederationService;
use OCA\Tables\Service\PermissionsService;
use OCA\Tables\Service\RowService;
use OCA\Tables\Service\ShareService;
use OCA\Tables\Service\Support\AuditLogServiceInterface;
use OCA\Tables\Service\TableService;
use OCA\Tables\Service\TableTemplateService;
use OCA\Tables\Service\ViewService;
use OCP\App\IAppManager;
use OCP\Defaults;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IDBConnection;
use OCP\IL10N;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final /**
 * A table is enhanced for the user the caller names, also where no user is signed
 * in, such as a repair step on the command line.
 */
class TableServiceEnhanceForUserTest extends TestCase {
	public function testTheViewsOfATableAreLoadedForTheNamedUserWithoutASignedInUser(): void {
		$permissionsService = $this->createMock(PermissionsService::class);
		$permissionsService->method('preCheckUserId')->willReturnCallback(static fn (?string $userId = null): string => $userId ?? '');
		$permissionsService->method('canReadTable')->willReturn(true);
		$table = new Table();
		$table->setId(1);
		$table->setTitle('Projects');
		$table->setOwnership('admin');
		$mapper = $this->createMock(TableMapper::class);
		$mapper->method('find')->with(1)->willReturn($table);
		$viewService = $this->createMock(ViewService::class);
		$viewService->expects($this->once())->method('findAll')->with($table, 'admin')->willReturn([]);

		$service = new TableService(
			$permissionsService,
			$this->createMock(LoggerInterface::class),
			null,
			$mapper,
			$this->createMock(TableTemplateService::class),
			$this->createMock(ColumnService::class),
			$this->createMock(RowService::class),
			$viewService,
			$this->createMock(ShareService::class),
			$this->createMock(UserHelper::class),
			$this->createMock(FavoritesService::class),
			$this->createMock(IEventDispatcher::class),
			$this->createMock(ApplicationService::class),
			$this->createMock(IAppManager::class),
			$this->createMock(IDBConnection::class),
			$this->createMock(IL10N::class),
			$this->createMock(Defaults::class),
			$this->createMock(ActivityManager::class),
			$this->createMock(FederationService::class),
			$this->createMock(AuditLogServiceInterface::class),
			$this->createMock(\OCA\Tables\Service\SearchIndexService::class),
		);

		$this->assertSame($table, $service->find(1, false, 'admin'));
	}
}
