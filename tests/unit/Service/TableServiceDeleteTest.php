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
use OCA\Tables\Errors\RowDeleteRefusedError;
use OCA\Tables\Helper\UserHelper;
use OCA\Tables\Model\TableDeleteRelationMode;
use OCA\Tables\Service\ColumnService;
use OCA\Tables\Service\ContextService;
use OCA\Tables\Service\FavoritesService;
use OCA\Tables\Service\FederationService;
use OCA\Tables\Service\PermissionsService;
use OCA\Tables\Service\RelationTargetService;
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
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class TableServiceDeleteTest extends TestCase {
	private TableMapper&MockObject $mapper;
	private ColumnService&MockObject $columnService;
	private RowService&MockObject $rowService;
	private ViewService&MockObject $viewService;
	private ShareService&MockObject $shareService;
	private ContextService&MockObject $contextService;
	private FederationService&MockObject $federationService;
	private TableService $service;

	protected function setUp(): void {
		parent::setUp();

		$permissionsService = $this->createMock(PermissionsService::class);
		$permissionsService->method('preCheckUserId')->willReturnArgument(0);
		$permissionsService->method('canManageTable')->willReturn(true);
		$this->mapper = $this->createMock(TableMapper::class);
		$table = new Table();
		$table->setId(5);
		$table->setTitle('Projects');
		$table->setOwnership('alice');
		$this->mapper->method('find')->with(5)->willReturn($table);
		$this->columnService = $this->createMock(ColumnService::class);
		$this->rowService = $this->createMock(RowService::class);
		$this->viewService = $this->createMock(ViewService::class);
		$this->shareService = $this->createMock(ShareService::class);
		$this->contextService = $this->createMock(ContextService::class);
		$this->federationService = $this->createMock(FederationService::class);

		$this->service = new TableService(
			$permissionsService,
			$this->createMock(LoggerInterface::class),
			'alice',
			$this->mapper,
			$this->createMock(TableTemplateService::class),
			$this->columnService,
			$this->rowService,
			$this->viewService,
			$this->shareService,
			$this->createMock(UserHelper::class),
			$this->createMock(FavoritesService::class),
			$this->createMock(IEventDispatcher::class),
			$this->contextService,
			$this->createMock(IAppManager::class),
			$this->createMock(IDBConnection::class),
			$this->createMock(IL10N::class),
			$this->createMock(Defaults::class),
			$this->createMock(ActivityManager::class),
			$this->federationService,
			$this->createMock(AuditLogServiceInterface::class),
			$this->createMock(RelationTargetService::class),
		);
	}

	public function testARefusedRowDeleteLeavesTheWholeTable(): void {
		$refusal = new RowDeleteRefusedError(RowDeleteRefusedError::REASON_RESTRICTED, 'Nothing was deleted.');
		$this->rowService->expects($this->once())->method('deleteAllByTable')->willThrowException($refusal);
		$this->viewService->expects($this->never())->method('deleteAllByTable');
		$this->columnService->expects($this->never())->method('delete');
		$this->shareService->expects($this->never())->method('deleteAllForTable');
		$this->contextService->expects($this->never())->method('deleteNodeRel');
		$this->federationService->expects($this->never())->method('notifyNodeDelete');
		$this->mapper->expects($this->never())->method('delete');

		$this->expectExceptionObject($refusal);
		$this->service->delete(5, 'alice');
	}

	/**
	 * @return array<string, array{list<TableDeleteRelationMode>, TableDeleteRelationMode}>
	 */
	public static function modeProvider(): array {
		return [
			'follow by default' => [[], TableDeleteRelationMode::Follow],
			'as admin' => [[TableDeleteRelationMode::FollowAsAdmin], TableDeleteRelationMode::FollowAsAdmin],
			'unlink only' => [[TableDeleteRelationMode::UnlinkOnly], TableDeleteRelationMode::UnlinkOnly],
		];
	}

	/**
	 * @dataProvider modeProvider
	 * @param list<TableDeleteRelationMode> $modeArgument
	 */
	public function testTheRowsAreDeletedFirstWithTheRelationMode(array $modeArgument, TableDeleteRelationMode $expected): void {
		$this->rowService->expects($this->once())->method('deleteAllByTable')->with(5, 'alice', $expected);
		$this->viewService->expects($this->once())->method('deleteAllByTable');
		$this->mapper->expects($this->once())->method('delete');

		$this->service->delete(5, 'alice', ...$modeArgument);
	}
}
