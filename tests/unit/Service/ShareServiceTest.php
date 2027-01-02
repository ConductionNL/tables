<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Service;

use OCA\Tables\AuditLog\Operation;
use OCA\Tables\Db\Application;
use OCA\Tables\Db\ApplicationNavigationMapper;
use OCA\Tables\Db\Share;
use OCA\Tables\Db\ShareMapper;
use OCA\Tables\Db\Table;
use OCA\Tables\Db\TableMapper;
use OCA\Tables\Db\ViewMapper;
use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Errors\InternalError;
use OCA\Tables\Errors\NotFoundError;
use OCA\Tables\Errors\PermissionError;
use OCA\Tables\Helper\CircleHelper;
use OCA\Tables\Helper\GroupHelper;
use OCA\Tables\Helper\UserHelper;
use OCA\Tables\Service\FederationService;
use OCA\Tables\Service\PermissionsService;
use OCA\Tables\Service\ShareService;
use OCA\Tables\Service\Support\AuditLogServiceInterface;
use OCA\Tables\Service\ValueObject\ShareCreate;
use OCA\Tables\Service\ValueObject\ShareToken;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\DB\Exception;
use OCP\IDBConnection;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Security\IHasher;
use OCP\Security\ISecureRandom;
use OCP\Share\IManager as IShareManager;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class ShareServiceTest extends TestCase {
	private $permissionsService;
	private $logger;
	private $mapper;
	private $tableMapper;
	private $viewMapper;
	private $userHelper;
	private $groupHelper;
	private $circleHelper;
	private $contextNavigationMapper;
	private $dbc;
	private $secureRandom;
	private $userManager;
	private $hasher;
	private $shareManager;
	protected $shareService;
	private Share $publicShare;
	private FederationService $federationService;
	private AuditLogServiceInterface&MockObject $auditLogService;
	/** @var list<string> receivers that do not exist on the instance */
	private array $missingReceivers = [];

	protected function setUp(): void {
		parent::setUp();
		$this->permissionsService = $this->createMock(PermissionsService::class);
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->mapper = $this->createMock(ShareMapper::class);
		$this->tableMapper = $this->createMock(TableMapper::class);
		$this->viewMapper = $this->createMock(ViewMapper::class);
		$this->userHelper = $this->createMock(UserHelper::class);
		$this->groupHelper = $this->createMock(GroupHelper::class);
		$this->circleHelper = $this->createMock(CircleHelper::class);
		$this->contextNavigationMapper = $this->createMock(ApplicationNavigationMapper::class);
		$this->dbc = $this->createMock(IDBConnection::class);
		$this->secureRandom = $this->createMock(ISecureRandom::class);
		$this->userManager = $this->createMock(IUserManager::class);
		$this->hasher = $this->createMock(IHasher::class);
		$this->shareManager = $this->createMock(IShareManager::class);
		$this->federationService = $this->createMock(FederationService::class);
		$this->auditLogService = $this->createMock(AuditLogServiceInterface::class);

		$this->userManager->method('userExists')->willReturnCallback(fn (string $uid): bool => !in_array($uid, $this->missingReceivers, true));
		$this->groupHelper->method('groupExists')->willReturnCallback(fn (string $gid): bool => !in_array($gid, $this->missingReceivers, true));

		$this->shareService = $this->createShareService('admin');

		$this->publicShare = new Share();
		$this->publicShare->setSender('userA');
	}

	/**
	 * @return array<string, array{string, string}>
	 */
	public static function missingReceiverProvider(): array {
		return [
			'user on a table' => ['table', 'user'],
			'group on a table' => ['table', 'group'],
			'user on a view' => ['view', 'user'],
			'user on an application' => ['context', 'user'],
			'group on an application' => ['context', 'group'],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('missingReceiverProvider')]
	public function testAShareWithAReceiverThatDoesNotExistIsRefusedAndNotStored(string $nodeType, string $receiverType): void {
		$this->missingReceivers = ['nobody'];
		$this->shareManager->method('allowGroupSharing')->willReturn(true);
		$this->mapper->expects($this->never())->method('insert');

		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage('There is no ' . ($receiverType === 'user' ? 'account' : 'group') . ' "nobody" to share with.');
		$this->shareService->create(new ShareCreate(1, $nodeType, 'nobody', $receiverType, true, false, false, false, false, 0));
	}

	public function testSharesOfAReceiverThatNoLongerExistsAreStillListed(): void {
		$share = new Share();
		$share->setId(3);
		$share->setReceiverType('user');
		$share->setReceiver('gone');
		$this->permissionsService->method('preCheckUserId')->willReturn('admin');
		$this->mapper->method('findAllSharesForNode')->willReturn([$share]);
		$this->userHelper->method('getUserDisplayName')->with('gone')->willReturn('gone');

		$shares = $this->shareService->findAll('table', 5);

		$this->assertCount(1, $shares);
		$this->assertSame('gone', $shares[0]->getReceiverDisplayName());
	}

	public function testAnApplicationShareIsCreatedWithTheRequestedRightsInOneWrite(): void {
		$this->mapper->expects($this->once())->method('insert')->willReturnCallback(fn (Share $share) => $share);
		$this->mapper->expects($this->never())->method('update');

		$share = $this->shareService->create(new ShareCreate(1, 'context', 'user1', 'user', true, false, false, false, false, 0));

		$this->assertTrue($share->getPermissionRead());
		$this->assertFalse($share->getPermissionCreate());
		$this->assertFalse($share->getPermissionUpdate());
		$this->assertFalse($share->getPermissionDelete());
		$this->assertFalse($share->getPermissionManage());
	}

	public function testAnApplicationShareCreatedWithoutFlagsGivesTheFourDataRights(): void {
		$this->mapper->expects($this->once())->method('insert')->willReturnCallback(fn (Share $share) => $share);

		$share = $this->shareService->create(new ShareCreate(1, 'context', 'user1', 'user', null, null, null, null, null, 0));

		$this->assertTrue($share->getPermissionRead());
		$this->assertTrue($share->getPermissionCreate());
		$this->assertTrue($share->getPermissionUpdate());
		$this->assertTrue($share->getPermissionDelete());
		$this->assertFalse($share->getPermissionManage());
	}

	public function testAnApplicationShareCreatedWithOnlyReadGivesReadOnly(): void {
		$this->mapper->expects($this->once())->method('insert')->willReturnCallback(fn (Share $share) => $share);

		$share = $this->shareService->create(new ShareCreate(1, 'context', 'user1', 'user', true, null, null, null, null, 0));

		$this->assertTrue($share->getPermissionRead());
		$this->assertFalse($share->getPermissionCreate());
		$this->assertFalse($share->getPermissionUpdate());
		$this->assertFalse($share->getPermissionDelete());
		$this->assertFalse($share->getPermissionManage());
	}

	public function testAnApplicationShareCreatedWithEveryFlagFalseGivesNothing(): void {
		$this->mapper->expects($this->once())->method('insert')->willReturnCallback(fn (Share $share) => $share);

		$share = $this->shareService->create(new ShareCreate(1, 'context', 'user1', 'user', false, false, false, false, false, 0));

		$this->assertFalse($share->getPermissionRead());
		$this->assertFalse($share->getPermissionCreate());
		$this->assertFalse($share->getPermissionUpdate());
		$this->assertFalse($share->getPermissionDelete());
		$this->assertFalse($share->getPermissionManage());
	}

	public function testATableShareCreatedWithoutFlagsGivesNothing(): void {
		$this->permissionsService->method('preCheckUserId')->willReturn('admin');
		$this->tableMapper->method('find')->willReturn(new Table());
		$this->mapper->expects($this->once())->method('insert')->willReturnCallback(fn (Share $share) => $share);

		$share = $this->shareService->create(new ShareCreate(1, 'table', 'user1', 'user', null, null, null, null, null, 0));

		$this->assertFalse($share->getPermissionRead());
		$this->assertFalse($share->getPermissionCreate());
		$this->assertFalse($share->getPermissionUpdate());
		$this->assertFalse($share->getPermissionDelete());
		$this->assertFalse($share->getPermissionManage());
	}

	public function testABuilderWithRestrictedSharingCreatesTheApplicationShareWithTheRequestedRights(): void {
		$this->shareManager->method('sharingDisabledForUser')->willReturn(true);
		$this->mapper->expects($this->once())->method('insert')->willReturnCallback(fn (Share $share) => $share);
		$this->mapper->expects($this->never())->method('update');

		$share = $this->shareService->create(new ShareCreate(1, 'context', 'user1', 'user', true, true, false, false, false, 0));

		$this->assertTrue($share->getPermissionRead());
		$this->assertTrue($share->getPermissionCreate());
		$this->assertFalse($share->getPermissionUpdate());
		$this->assertFalse($share->getPermissionDelete());
	}

	public function testAnApplicationShareIsNeverCreatedWithManage(): void {
		$this->mapper->expects($this->never())->method('insert');

		$this->expectException(PermissionError::class);
		$this->shareService->create(new ShareCreate(1, 'context', 'user1', 'user', true, true, true, true, true, 0));
	}

	/**
	 * @param array<string, bool> $flags
	 */
	private function exportedApplicationShare(array $flags): array {
		return array_merge([
			'nodeType' => 'context',
			'nodeId' => 4,
			'receiver' => 'user1',
			'receiverType' => 'user',
			'displayMode' => 1,
		], $flags);
	}

	public function testAnImportedApplicationShareKeepsItsRights(): void {
		$inserted = [];
		$this->mapper->method('insert')->willReturnCallback(function (Share $share) use (&$inserted) {
			$inserted[] = $share;
			return $share;
		});

		$this->shareService->importShare(9, $this->exportedApplicationShare([
			'permissionRead' => true, 'permissionCreate' => false, 'permissionUpdate' => true, 'permissionDelete' => false, 'permissionManage' => false,
		]), 'admin');

		$this->assertCount(1, $inserted);
		$this->assertSame(9, $inserted[0]->getNodeId());
		$this->assertTrue($inserted[0]->getPermissionRead());
		$this->assertFalse($inserted[0]->getPermissionCreate());
		$this->assertTrue($inserted[0]->getPermissionUpdate());
		$this->assertFalse($inserted[0]->getPermissionDelete());
		$this->assertFalse($inserted[0]->getPermissionManage());
	}

	public function testAnImportedApplicationShareDropsTheManageFlagAndNothingElseWidens(): void {
		$inserted = [];
		$this->mapper->method('insert')->willReturnCallback(function (Share $share) use (&$inserted) {
			$inserted[] = $share;
			return $share;
		});

		$this->shareService->importShare(9, $this->exportedApplicationShare([
			'permissionRead' => true, 'permissionManage' => true,
		]), 'admin');

		$this->assertCount(1, $inserted);
		$this->assertTrue($inserted[0]->getPermissionRead());
		$this->assertFalse($inserted[0]->getPermissionCreate());
		$this->assertFalse($inserted[0]->getPermissionUpdate());
		$this->assertFalse($inserted[0]->getPermissionDelete());
		$this->assertFalse($inserted[0]->getPermissionManage());
	}

	private function createTableShare(): Share {
		$share = new Share();
		$share->setId(12);
		$share->setNodeType('table');
		$share->setNodeId(5);
		$share->setReceiverType('user');
		$share->setReceiver('bob');
		$share->setToken('secret-token');
		$share->setPermissionRead(true);
		$share->setPermissionCreate(false);
		$share->setPermissionUpdate(false);
		$share->setPermissionDelete(false);
		$share->setPermissionManage(false);
		return $share;
	}

	private function expectShareAuditLog(Operation $operation, string $message, array $permissions): void {
		$this->auditLogService->expects($this->once())
			->method('log')
			->with($operation, $message, [
				'shareId' => 12,
				'nodeType' => 'table',
				'nodeId' => 5,
				'receiverType' => 'user',
				'receiver' => 'bob',
				'permissions' => $permissions,
			]);
	}

	public function testCreateContextShareLogsCriticalAction(): void {
		$this->mapper->method('insert')->willReturnCallback(function (Share $share) {
			$share->setId(3);
			return $share;
		});
		$this->auditLogService->expects($this->once())
			->method('log')
			->with(Operation::ShareCreated, 'Share %s of %s %s was created for %s "%s"', [
				'shareId' => 3,
				'nodeType' => 'context',
				'nodeId' => 1,
				'receiverType' => 'user',
				'receiver' => 'user1',
				'permissions' => ['read' => true, 'create' => true, 'update' => true, 'delete' => true, 'manage' => false],
			]);

		$this->shareService->create(new ShareCreate(1, 'context', 'user1', 'user', true, true, true, true, false, 0));
	}

	public function testUpdatePermissionLogsNewPermissions(): void {
		$this->mapper->method('find')->with(12)->willReturn($this->createTableShare());
		$this->mapper->method('update')->willReturnArgument(0);
		$this->permissionsService->method('canManageElementById')->willReturn(true);
		$this->tableMapper->method('find')->willThrowException(new DoesNotExistException(''));
		$this->expectShareAuditLog(
			Operation::SharePermissionsUpdated,
			'Permissions of share %s of %s %s for %s "%s" were changed',
			['read' => true, 'create' => true, 'update' => true, 'delete' => false, 'manage' => false],
		);

		$this->shareService->updatePermission(12, ['create' => true, 'update' => true]);
	}

	public function testDeleteLogsCriticalAction(): void {
		$this->mapper->method('find')->with(12)->willReturn($this->createTableShare());
		$this->permissionsService->method('canManageElementById')->willReturn(true);
		$this->tableMapper->method('find')->willThrowException(new DoesNotExistException(''));
		$this->expectShareAuditLog(
			Operation::ShareDeleted,
			'Share %s of %s %s for %s "%s" was deleted',
			['read' => true, 'create' => false, 'update' => false, 'delete' => false, 'manage' => false],
		);

		$this->shareService->delete(12);
	}

	public function testDeleteWithoutPermissionDoesNotLog(): void {
		$this->mapper->method('find')->with(12)->willReturn($this->createTableShare());
		$this->permissionsService->method('canManageElementById')->willReturn(false);
		$this->mapper->expects($this->never())->method('delete');
		$this->auditLogService->expects($this->never())->method('log');

		$this->expectException(PermissionError::class);

		$this->shareService->delete(12);
	}

	public function testDeleteForShareReviewLogsCriticalAction(): void {
		$this->mapper->method('find')->with(12)->willReturn($this->createTableShare());
		$this->tableMapper->method('find')->willThrowException(new DoesNotExistException(''));
		$this->expectShareAuditLog(
			Operation::ShareDeleted,
			'Share %s of %s %s for %s "%s" was deleted through the share review',
			['read' => true, 'create' => false, 'update' => false, 'delete' => false, 'manage' => false],
		);

		$this->shareService->deleteForShareReview(12);
	}

	public function testUpdatePermissionOnAContextShareIsRefusedWithoutManageRights(): void {
		$share = new Share();
		$share->setNodeType('context');
		$share->setNodeId(9);
		$this->mapper->method('find')->willReturn($share);
		$this->permissionsService->method('canManageElementById')->with(9, 'context')->willReturn(false);
		$this->mapper->expects($this->never())->method('update');

		$this->expectException(PermissionError::class);
		$this->shareService->updatePermission(1, ['manage' => true]);
	}

	private function fullApplicationShare(): Share {
		$share = new Share();
		$share->setId(1);
		$share->setNodeType('context');
		$share->setNodeId(9);
		$share->setReceiver('alice');
		$share->setReceiverType('user');
		$share->setPermissionRead(true);
		$share->setPermissionCreate(true);
		$share->setPermissionUpdate(true);
		$share->setPermissionDelete(true);
		$share->setPermissionManage(false);
		return $share;
	}

	public function testAManagerOfTheApplicationNarrowsTheRightsOfOneRecipient(): void {
		$this->mapper->method('find')->willReturn($this->fullApplicationShare());
		$this->mapper->method('update')->willReturnArgument(0);
		$this->permissionsService->method('canManageElementById')->with(9, 'context')->willReturn(true);

		$updated = $this->shareService->updatePermission(1, ['create' => false, 'update' => false, 'delete' => false]);

		self::assertTrue($updated->getPermissionRead());
		self::assertFalse($updated->getPermissionCreate());
		self::assertFalse($updated->getPermissionUpdate());
		self::assertFalse($updated->getPermissionDelete());
		self::assertFalse($updated->getPermissionManage());
	}

	public function testAManagerOfTheApplicationCannotGiveARecipientManage(): void {
		$this->mapper->method('find')->willReturn($this->fullApplicationShare());
		$this->permissionsService->method('canManageElementById')->willReturn(true);
		$this->mapper->expects($this->never())->method('update');
		$this->auditLogService->expects($this->never())->method('log');

		$this->expectException(PermissionError::class);
		$this->shareService->updatePermission(1, ['manage' => true]);
	}

	public function testIsPublicShareAccessibleReturnsTrueWhenSenderCanShare(): void {
		$senderUser = $this->createMock(IUser::class);
		$senderUser->method('isEnabled')->willReturn(true);
		$this->userManager->method('get')->with('userA')->willReturn($senderUser);
		$this->shareManager->method('sharingDisabledForUser')->with('userA')->willReturn(false);

		$this->assertTrue($this->shareService->isPublicShareAccessible($this->publicShare));
	}

	public function testIsPublicShareAccessibleReturnsFalseWhenSenderUserDisabled(): void {
		$senderUser = $this->createMock(IUser::class);
		$senderUser->method('isEnabled')->willReturn(false);
		$this->userManager->method('get')->with('userA')->willReturn($senderUser);

		$this->assertFalse($this->shareService->isPublicShareAccessible($this->publicShare));
	}

	public function testAssertPublicShareAccessibleThrowsWhenSenderCannotShare(): void {
		$senderUser = $this->createMock(IUser::class);
		$senderUser->method('isEnabled')->willReturn(false);
		$this->userManager->method('get')->with('userA')->willReturn($senderUser);

		$this->expectException(PermissionError::class);
		$this->shareService->assertPublicShareAccessible($this->publicShare);
	}

	public function testCreateLinkShareThrowsWhenPublicLinksDisabled(): void {
		$this->shareManager->method('sharingDisabledForUser')->willReturn(false);
		$this->shareManager->method('shareApiAllowLinks')->willReturn(false);

		$this->mapper->expects($this->never())->method('insert');

		$this->expectException(PermissionError::class);
		$this->expectExceptionMessage('Public link sharing is disabled by your administrator.');

		$table = new Table();
		$table->setId(1);
		$this->shareService->createLinkShare($table);
	}

	public function testAFormLinkShareAllowsSubmittingOnly(): void {
		$this->shareManager->method('sharingDisabledForUser')->willReturn(false);
		$this->shareManager->method('shareApiAllowLinks')->willReturn(true);
		$this->secureRandom->method('generate')->willReturn('formLinkToken123');
		$this->mapper->method('insert')->willReturnCallback(fn (Share $share) => $share);

		$share = $this->shareService->createFormLinkShare(12);

		$this->assertSame('page', $share->getNodeType());
		$this->assertSame(12, $share->getNodeId());
		$this->assertSame('link', $share->getReceiverType());
		$this->assertSame('formLinkToken123', $share->getToken());
		$this->assertFalse($share->getPermissionRead());
		$this->assertTrue($share->getPermissionCreate());
		$this->assertFalse($share->getPermissionUpdate());
		$this->assertFalse($share->getPermissionDelete());
		$this->assertFalse($share->getPermissionManage());
	}

	public function testTheLinkSharesOfDeletedPagesGo(): void {
		$this->mapper->expects($this->once())->method('deleteByNodeIds')->with([301, 302], 'page');

		$this->shareService->deleteAllForPages([301, 302]);
	}

	public function testCreateThrowsWhenPublicLinksDisabledForGenericLinkShare(): void {
		$this->shareManager->method('sharingDisabledForUser')->willReturn(false);
		$this->shareManager->method('shareApiAllowLinks')->willReturn(false);

		$this->mapper->expects($this->never())->method('insert');

		$this->expectException(PermissionError::class);
		$this->expectExceptionMessage('Public link sharing is disabled by your administrator.');

		$this->shareService->create(
			new ShareCreate(
				1,
				'table',
				'',
				'link',
				true,
				false,
				false,
				true,
				false,
				0,
				null,
				new ShareToken('tokenBypass2026x'),
			)
		);
	}

	public function testCreateRemoteShareDeletesShareWhenSendFails(): void {
		$this->secureRandom->method('generate')->willReturn('remoteShareToken');
		$this->mapper->method('insert')->willReturnCallback(function (Share $share) {
			$share->setId(7);
			return $share;
		});
		$this->federationService->method('sendShare')
			->willThrowException(new InternalError('Could not send federated share to remote instance'));

		$this->mapper->expects($this->once())
			->method('delete')
			->with($this->callback(fn (Share $share) => $share->getId() === 7));
		$this->auditLogService->expects($this->never())->method('log');

		$this->expectException(InternalError::class);

		$this->shareService->create(new ShareCreate(1, 'table', 'user@remote.invalid', 'remote', true, false, false, false, false, 0));
	}

	public function testDeleteForShareReviewCallsSideEffects(): void {
		$share = new Share();
		$share->setId(42);
		$share->setNodeType('table');
		$this->mapper->expects($this->once())
			->method('find')
			->with(42)
			->willReturn($share);
		$this->mapper->expects($this->once())
			->method('delete')
			->with($share);
		$this->contextNavigationMapper->expects($this->never())->method('deleteByShareId');

		$this->shareService->deleteForShareReview(42);
	}

	public function testDeleteForShareReviewCleansUpContextNavigation(): void {
		$share = new Share();
		$share->setId(7);
		$share->setNodeType('context');
		$this->mapper->expects($this->once())
			->method('find')
			->with(7)
			->willReturn($share);
		$this->mapper->expects($this->once())
			->method('delete')
			->with($share);
		$this->contextNavigationMapper->expects($this->once())
			->method('deleteByShareId')
			->with(7);

		$this->shareService->deleteForShareReview(7);
	}

	public function testDeleteForShareReviewPropagatesDoesNotExist(): void {
		$this->mapper->expects($this->once())
			->method('find')
			->with(99)
			->willThrowException(new DoesNotExistException(''));

		$this->expectException(DoesNotExistException::class);
		$this->shareService->deleteForShareReview(99);
	}

	public function testDeleteForShareReviewPropagatesDbException(): void {
		$share = new Share();
		$share->setId(5);
		$share->setNodeType('table');
		$this->mapper->method('find')->willReturn($share);
		$this->mapper->method('delete')->willThrowException($this->createMock(Exception::class));

		$this->expectException(Exception::class);
		$this->shareService->deleteForShareReview(5);
	}

	public function testDeleteAllForContextWorksWithoutASessionUser(): void {
		$shareService = $this->createShareService(null);
		$context = new Application();
		$context->setId(9);
		$share = new Share();
		$share->setId(4);

		$this->mapper->expects($this->once())->method('findAllSharesForNode')->with('context', 9)->willReturn([$share]);
		$this->contextNavigationMapper->expects($this->once())->method('deleteByShareId')->with(4);
		$this->mapper->expects($this->once())->method('deleteByNode')->with(9, 'context');

		$shareService->deleteAllForContext($context);
	}

	private function createShareService(?string $userId): ShareService {
		return new ShareService(
			$this->permissionsService,
			$this->logger,
			$userId,
			$this->mapper,
			$this->tableMapper,
			$this->viewMapper,
			$this->userHelper,
			$this->groupHelper,
			$this->circleHelper,
			$this->contextNavigationMapper,
			$this->dbc,
			$this->secureRandom,
			$this->userManager,
			$this->hasher,
			$this->shareManager,
			$this->federationService,
			$this->auditLogService,
		);
	}

	public function testAFormLinkIsDeletedOnlyFromItsOwnPage(): void {
		$link = new Share();
		$link->setNodeType('page');
		$link->setNodeId(12);
		$this->mapper->method('find')->with(30)->willReturn($link);
		$this->mapper->expects($this->once())->method('delete')->with($link);

		$this->shareService->deleteFormLinkShare(12, 30);
	}

	public function testADeletedFormLinkIsWrittenToTheAuditLog(): void {
		$link = new Share();
		$link->setId(30);
		$link->setNodeType('page');
		$link->setNodeId(12);
		$this->mapper->method('find')->with(30)->willReturn($link);
		$this->auditLogService->expects($this->once())->method('log')->with(
			Operation::ShareDeleted,
			$this->anything(),
			$this->callback(static fn (array $context): bool => $context['shareId'] === 30 && $context['nodeType'] === 'page' && $context['nodeId'] === 12),
		);

		$this->shareService->deleteFormLinkShare(12, 30);
	}

	public function testAFormLinkOfAnotherPageIsNotDeleted(): void {
		$link = new Share();
		$link->setNodeType('page');
		$link->setNodeId(13);
		$this->mapper->method('find')->with(30)->willReturn($link);
		$this->mapper->expects($this->never())->method('delete');

		$this->expectException(NotFoundError::class);
		$this->shareService->deleteFormLinkShare(12, 30);
	}

	public function testATableShareIsNotDeletedAsAFormLink(): void {
		$share = $this->createTableShare();
		$share->setNodeId(12);
		$this->mapper->method('find')->with(30)->willReturn($share);
		$this->mapper->expects($this->never())->method('delete');

		$this->expectException(NotFoundError::class);
		$this->shareService->deleteFormLinkShare(12, 30);
	}
}
