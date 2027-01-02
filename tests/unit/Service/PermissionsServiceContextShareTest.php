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
use OCA\Tables\Db\TableMapper;
use OCA\Tables\Db\ViewMapper;
use OCA\Tables\Helper\CircleHelper;
use OCA\Tables\Helper\UserHelper;
use OCP\DB\Exception;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Test\TestCase;

/**
 * Rights on a node reached through an application (context) are the node's
 * permissions limited by the rights on the shares that reach the user. Only
 * the owner of the application manages its nodes.
 */
class PermissionsServiceContextShareTest extends TestCase {
	private const NODE_ALL_BUT_MANAGE = Application::PERMISSION_READ | Application::PERMISSION_CREATE
		| Application::PERMISSION_UPDATE | Application::PERMISSION_DELETE;

	private ApplicationMapper&MockObject $contextMapper;
	private ShareMapper&MockObject $shareMapper;
	private UserHelper&MockObject $userHelper;

	protected function setUp(): void {
		parent::setUp();
		$this->contextMapper = $this->createMock(ApplicationMapper::class);
		$this->shareMapper = $this->createMock(ShareMapper::class);
		$this->userHelper = $this->createMock(UserHelper::class);
		$this->userHelper->method('getGroupIdsForUser')->willReturn(['editors']);
	}

	private function service(): PermissionsService {
		return new PermissionsService(
			$this->createMock(LoggerInterface::class),
			'alice',
			$this->createMock(TableMapper::class),
			$this->createMock(ViewMapper::class),
			$this->shareMapper,
			$this->contextMapper,
			$this->userHelper,
			$this->createMock(CircleHelper::class),
			false,
		);
	}

	private function context(int $nodePermissions, string $ownerId = 'builder'): ApplicationEntity {
		$context = new ApplicationEntity();
		$context->setId(7);
		$context->setOwnerType(Application::OWNER_TYPE_USER);
		$context->setOwnerId($ownerId);
		$context->setNodes([1 => ['id' => 1, 'node_id' => 3, 'node_type' => Application::NODE_TYPE_TABLE, 'permissions' => $nodePermissions]]);
		return $context;
	}

	private function share(bool $read, bool $create, bool $update, bool $delete, bool $manage = false): Share {
		$share = new Share();
		$share->setNodeType('context');
		$share->setNodeId(7);
		$share->setPermissionRead($read);
		$share->setPermissionCreate($create);
		$share->setPermissionUpdate($update);
		$share->setPermissionDelete($delete);
		$share->setPermissionManage($manage);
		return $share;
	}

	public function testARecipientWithReadOnlyCannotChangeRows(): void {
		$this->contextMapper->method('findAllContainingNode')->willReturn([$this->context(self::NODE_ALL_BUT_MANAGE)]);
		$this->shareMapper->method('findAllSharesForNodeTo')->with('context', 7, 'alice', ['editors'], [])
			->willReturn([$this->share(true, false, false, false)]);

		$permissions = $this->service()->getPermissionArrayForNodeFromContexts(3, 'table', 'alice');

		self::assertTrue($permissions->read);
		self::assertFalse($permissions->create);
		self::assertFalse($permissions->update);
		self::assertFalse($permissions->delete);
		self::assertFalse($permissions->manage);
	}

	public function testAUserInTwoRecipientsGetsTheUnionOfTheirRights(): void {
		$this->contextMapper->method('findAllContainingNode')->willReturn([$this->context(self::NODE_ALL_BUT_MANAGE)]);
		$this->shareMapper->method('findAllSharesForNodeTo')->willReturn([
			$this->share(true, false, false, false),
			$this->share(true, true, true, false),
		]);

		$mask = $this->service()->getPermissionIfAvailableThroughContext(3, 'table', 'alice');

		self::assertSame(Application::PERMISSION_READ | Application::PERMISSION_CREATE | Application::PERMISSION_UPDATE, $mask);
	}

	public function testShareRightsNeverExceedTheNodePermissions(): void {
		$this->contextMapper->method('findAllContainingNode')->willReturn([$this->context(Application::PERMISSION_READ)]);
		$this->shareMapper->method('findAllSharesForNodeTo')->willReturn([$this->share(true, true, true, true, true)]);

		self::assertSame(Application::PERMISSION_READ, $this->service()->getPermissionIfAvailableThroughContext(3, 'table', 'alice'));
	}

	public function testAShareWithAllRightsKeepsTheNodePermissions(): void {
		$this->contextMapper->method('findAllContainingNode')->willReturn([$this->context(self::NODE_ALL_BUT_MANAGE)]);
		$this->shareMapper->method('findAllSharesForNodeTo')->willReturn([$this->share(true, true, true, true, true)]);

		self::assertSame(self::NODE_ALL_BUT_MANAGE, $this->service()->getPermissionIfAvailableThroughContext(3, 'table', 'alice'));
	}

	public function testTheOwnerOfTheApplicationKeepsEveryRight(): void {
		$this->contextMapper->method('findAllContainingNode')->willReturn([$this->context(Application::PERMISSION_READ, 'alice')]);
		$this->shareMapper->expects(self::never())->method('findAllSharesForNodeTo');

		self::assertSame(Application::PERMISSION_ALL, $this->service()->getPermissionIfAvailableThroughContext(3, 'table', 'alice'));
	}

	public function testAReadOnlyRecipientOfANodeWithManageOnlyReads(): void {
		$this->contextMapper->method('findAllContainingNode')->willReturn([$this->context(Application::PERMISSION_ALL)]);
		$this->shareMapper->method('findAllSharesForNodeTo')->willReturn([$this->share(true, false, false, false)]);

		self::assertSame(Application::PERMISSION_READ, $this->service()->getPermissionIfAvailableThroughContext(3, 'table', 'alice'));
	}

	public function testARecipientWithEveryDataRightDoesNotManageANodeWithManage(): void {
		$this->contextMapper->method('findAllContainingNode')->willReturn([$this->context(Application::PERMISSION_ALL)]);
		$this->shareMapper->method('findAllSharesForNodeTo')->willReturn([$this->share(true, true, true, true)]);

		self::assertSame(self::NODE_ALL_BUT_MANAGE, $this->service()->getPermissionIfAvailableThroughContext(3, 'table', 'alice'));
	}

	public function testAStoredManageFlagOnAnApplicationShareGivesNoRight(): void {
		$this->contextMapper->method('findAllContainingNode')->willReturn([$this->context(Application::PERMISSION_ALL)]);
		$this->contextMapper->method('findById')->willReturn($this->context(Application::PERMISSION_ALL));
		$this->shareMapper->method('findAllSharesForNodeTo')->willReturn([$this->share(true, false, false, false, true)]);
		$service = $this->service();

		self::assertFalse($service->canManageContextById(7, 'alice'));

		self::assertSame(Application::PERMISSION_READ, $service->getPermissionIfAvailableThroughContext(3, 'table', 'alice'));
		$onTheApplication = $service->getSharedPermissionsIfSharedWithMe(7, 'context', 'alice');
		self::assertTrue($onTheApplication->read);
		self::assertFalse($onTheApplication->create);
		self::assertFalse($onTheApplication->update);
		self::assertFalse($onTheApplication->delete);
		self::assertFalse($onTheApplication->manage);
	}

	public function testTheUnionOfSeveralRecipientsNeverGivesManage(): void {
		$this->contextMapper->method('findAllContainingNode')->willReturn([$this->context(Application::PERMISSION_ALL)]);
		$this->shareMapper->method('findAllSharesForNodeTo')->willReturn([
			$this->share(true, false, false, false, true),
			$this->share(true, false, false, true),
		]);

		self::assertSame(Application::PERMISSION_READ | Application::PERMISSION_DELETE, $this->service()->getPermissionIfAvailableThroughContext(3, 'table', 'alice'));
	}

	public function testAUserTheApplicationReachesWithoutAShareGetsNoRights(): void {
		$this->contextMapper->method('findAllContainingNode')->willReturn([$this->context(Application::PERMISSION_ALL)]);
		$this->shareMapper->method('findAllSharesForNodeTo')->willReturn([]);

		self::assertSame(0, $this->service()->getPermissionIfAvailableThroughContext(3, 'table', 'alice'));
	}

	public function testAShareThatCannotBeReadGivesNoRights(): void {
		$this->contextMapper->method('findAllContainingNode')->willReturn([$this->context(Application::PERMISSION_ALL)]);
		$this->shareMapper->method('findAllSharesForNodeTo')->willThrowException(new Exception('the database is gone'));

		self::assertSame(0, $this->service()->getPermissionIfAvailableThroughContext(3, 'table', 'alice'));
	}
}
