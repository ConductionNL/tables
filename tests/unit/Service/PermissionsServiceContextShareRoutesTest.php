<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2027 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Service;

use OCA\Tables\AppInfo\Application;
use OCA\Tables\Db\Application as ApplicationEntity;
use OCA\Tables\Db\ApplicationMapper;
use OCA\Tables\Db\Share;
use OCA\Tables\Db\ShareMapper;
use OCA\Tables\Db\Table;
use OCA\Tables\Db\TableMapper;
use OCA\Tables\Db\View;
use OCA\Tables\Db\ViewMapper;
use OCA\Tables\Helper\CircleHelper;
use OCA\Tables\Helper\UserHelper;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Test\TestCase;

/**
 * A recipient of an application share is refused, before the operation runs,
 * on every group of routes whose right the share does not carry: reading and
 * changing rows, columns, views and the table itself.
 */
class PermissionsServiceContextShareRoutesTest extends TestCase {
	private const TABLE_ID = 3;
	private const VIEW_ID = 9;
	private const CONTEXT_ID = 7;
	private const NODE_DATA_ONLY = Application::PERMISSION_ALL & ~Application::PERMISSION_MANAGE;

	private ShareMapper&MockObject $shareMapper;

	protected function setUp(): void {
		parent::setUp();

		$table = new Table();
		$table->setId(self::TABLE_ID);
		$table->setOwnership('builder');

		$view = new View();
		$view->setId(self::VIEW_ID);
		$view->setTableId(self::TABLE_ID);
		$view->setOwnership('builder');

		$tableMapper = $this->createMock(TableMapper::class);
		$tableMapper->method('find')->willReturn($table);
		$viewMapper = $this->createMock(ViewMapper::class);
		$viewMapper->method('find')->willReturn($view);

		$contextMapper = $this->createMock(ApplicationMapper::class);

		$this->shareMapper = $this->createMock(ShareMapper::class);
		$userHelper = $this->createMock(UserHelper::class);
		$userHelper->method('getGroupIdsForUser')->willReturn(['editors']);

		$this->tableMapper = $tableMapper;
		$this->viewMapper = $viewMapper;
		$this->contextMapper = $contextMapper;
		$this->userHelper = $userHelper;
	}

	private TableMapper&MockObject $tableMapper;
	private ViewMapper&MockObject $viewMapper;
	private ApplicationMapper&MockObject $contextMapper;
	private UserHelper&MockObject $userHelper;

	private function service(bool $read, bool $create, bool $update, bool $delete, int $nodePermissions = self::NODE_DATA_ONLY): PermissionsService {
		$context = new ApplicationEntity();
		$context->setId(self::CONTEXT_ID);
		$context->setOwnerType(Application::OWNER_TYPE_USER);
		$context->setOwnerId('builder');
		$context->setNodes([
			1 => ['id' => 1, 'node_id' => self::TABLE_ID, 'node_type' => Application::NODE_TYPE_TABLE, 'permissions' => $nodePermissions],
			2 => ['id' => 2, 'node_id' => self::VIEW_ID, 'node_type' => Application::NODE_TYPE_VIEW, 'permissions' => $nodePermissions],
		]);
		$this->contextMapper->method('findAllContainingNode')->willReturn([$context]);

		$share = new Share();
		$share->setNodeType('context');
		$share->setNodeId(self::CONTEXT_ID);
		$share->setPermissionRead($read);
		$share->setPermissionCreate($create);
		$share->setPermissionUpdate($update);
		$share->setPermissionDelete($delete);
		$share->setPermissionManage(false);
		$this->shareMapper->method('findAllSharesForNodeTo')->willReturnCallback(
			static fn (string $nodeType): array => $nodeType === 'context' ? [$share] : [],
		);

		return new PermissionsService(
			$this->createMock(LoggerInterface::class),
			'alice',
			$this->tableMapper,
			$this->viewMapper,
			$this->shareMapper,
			$this->contextMapper,
			$this->userHelper,
			$this->createMock(CircleHelper::class),
			false,
		);
	}

	/**
	 * Every route check, with the right it needs.
	 *
	 * @return array<string, array{string, string}>
	 */
	public static function routeChecks(): array {
		return [
			'read rows of a table' => ['read', 'readRowsTable'],
			'read rows of a view' => ['read', 'readRowsView'],
			'create rows in a table' => ['create', 'createRowsTable'],
			'create rows in a view' => ['create', 'createRowsView'],
			'update rows of a table' => ['update', 'updateRowsTable'],
			'update rows of a view' => ['update', 'updateRowsView'],
			'delete rows of a table' => ['delete', 'deleteRowsTable'],
			'delete rows of a view' => ['delete', 'deleteRowsView'],
			'create columns' => ['manage', 'createColumns'],
			'update columns' => ['manage', 'updateColumns'],
			'delete columns' => ['manage', 'deleteColumns'],
			'manage the table' => ['manage', 'manageTable'],
			'manage a view' => ['manage', 'manageView'],
		];
	}

	private function check(PermissionsService $service, string $check): bool {
		$table = $this->tableMapper->find(self::TABLE_ID);
		return match ($check) {
			'readRowsTable' => $service->canReadRowsByElementId(self::TABLE_ID, 'table', 'alice'),
			'readRowsView' => $service->canReadRowsByElementId(self::VIEW_ID, 'view', 'alice'),
			'createRowsTable' => $service->canCreateRowsById(Application::NODE_TYPE_TABLE, self::TABLE_ID, 'alice'),
			'createRowsView' => $service->canCreateRowsById(Application::NODE_TYPE_VIEW, self::VIEW_ID, 'alice'),
			'updateRowsTable' => $service->canUpdateRowsByTableId(self::TABLE_ID, 'alice'),
			'updateRowsView' => $service->canUpdateRowsByViewId(self::VIEW_ID, 'alice'),
			'deleteRowsTable' => $service->canDeleteRowsByTableId(self::TABLE_ID, 'alice'),
			'deleteRowsView' => $service->canDeleteRowsByViewId(self::VIEW_ID, 'alice'),
			'createColumns' => $service->canCreateColumns($table, 'alice'),
			'updateColumns' => $service->canUpdateColumnsByTableId(self::TABLE_ID, 'alice'),
			'deleteColumns' => $service->canDeleteColumnsByTableId(self::TABLE_ID, 'alice'),
			'manageTable' => $service->canManageTableById(self::TABLE_ID, 'alice'),
			'manageView' => $service->canManageViewById(self::VIEW_ID, 'alice'),
		};
	}

	#[DataProvider('routeChecks')]
	public function testAReaderIsRefusedEveryRouteExceptReading(string $right, string $check): void {
		$service = $this->service(true, false, false, false);

		self::assertSame($right === 'read', $this->check($service, $check));
	}

	#[DataProvider('routeChecks')]
	public function testAnEditorMayChangeRowsButNotDeleteOrManage(string $right, string $check): void {
		$service = $this->service(true, true, true, false);

		self::assertSame(in_array($right, ['read', 'create', 'update'], true), $this->check($service, $check));
	}

	#[DataProvider('routeChecks')]
	public function testAReaderOfANodeWithManageIsRefusedEveryRouteExceptReading(string $right, string $check): void {
		$service = $this->service(true, false, false, false, Application::PERMISSION_ALL);

		self::assertSame($right === 'read', $this->check($service, $check));
	}

	#[DataProvider('routeChecks')]
	public function testARecipientWithEveryDataRightOnANodeWithManageDoesNotManageIt(string $right, string $check): void {
		$service = $this->service(true, true, true, true, Application::PERMISSION_ALL);

		self::assertSame($right !== 'manage', $this->check($service, $check));
	}
}
