<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Service;

use DateTime;
use OCA\Tables\Db\Row2Mapper;
use OCA\Tables\Db\RowLock;
use OCA\Tables\Db\RowLockMapper;
use OCA\Tables\Db\View;
use OCA\Tables\Db\ViewMapper;
use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Errors\NotFoundError;
use OCA\Tables\Errors\PermissionError;
use OCA\Tables\Errors\RowLockedError;
use OCA\Tables\Service\PermissionsService;
use OCA\Tables\Service\RowLockService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IAppConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

final class RowLockServiceTest extends TestCase {
	private const NOW = '2026-12-19T10:00:00+00:00';

	private RowLockMapper&MockObject $mapper;
	private Row2Mapper&MockObject $row2Mapper;
	private PermissionsService&MockObject $permissions;
	private IAppConfig&MockObject $appConfig;
	private ViewMapper&MockObject $viewMapper;
	private RowLockService $service;
	private ?RowLock $stored = null;

	private bool $takeOverWins = true;

	protected function setUp(): void {
		$this->mapper = $this->createMock(RowLockMapper::class);
		$this->mapper->method('findForRow')->willReturnCallback(fn (): ?RowLock => $this->stored);
		$this->mapper->method('insert')->willReturnCallback(fn (RowLock $lock): RowLock => $this->stored = $lock);
		$this->mapper->method('update')->willReturnCallback(fn (RowLock $lock): RowLock => $this->stored = $lock);
		$this->mapper->method('takeOver')->willReturnCallback(function (RowLock $lock, string $userId, DateTime $expiresAt): bool {
			if (!$this->takeOverWins) {
				return false;
			}
			$lock->setUserId($userId);
			$lock->setExpiresAt($expiresAt);
			$this->stored = $lock;
			return true;
		});
		$this->mapper->method('delete')->willReturnCallback(function (RowLock $lock): RowLock {
			$this->stored = null;
			return $lock;
		});
		$this->row2Mapper = $this->createMock(Row2Mapper::class);
		$this->row2Mapper->method('getTableIdForRow')->willReturn(3);
		$this->permissions = $this->createMock(PermissionsService::class);
		$this->permissions->method('canReadRowsByElementId')->willReturn(true);
		$this->permissions->method('canUpdateRowsByTableId')->willReturnCallback(fn (int $tableId, string $userId): bool => $userId !== 'reader');
		$this->permissions->method('canManageTableById')->willReturnCallback(fn (int $tableId, string $userId): bool => $userId === 'manager');
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getDateTime')->willReturnCallback(fn (string $relative = 'now'): DateTime => (new DateTime(self::NOW))->modify($relative));
		$this->appConfig = $this->createMock(IAppConfig::class);
		$this->appConfig->method('getValueInt')->willReturnCallback(fn (string $app, string $key, int $default): int => $default);
		$this->viewMapper = $this->createMock(ViewMapper::class);
		$view = new View();
		$view->setId(9);
		$view->setTableId(3);
		$this->viewMapper->method('find')->willReturnCallback(fn (int $id): View => $id === 9 ? $view : throw new DoesNotExistException(''));
		$this->service = new RowLockService($this->mapper, $this->row2Mapper, $this->permissions, $time, $this->appConfig, $this->viewMapper);
	}

	public function testTakeStoresTheHolderAndTheDefaultExpiry(): void {
		$lock = $this->service->take(3, 7, 'alice', null);

		$this->assertSame('alice', $lock->getUserId());
		$this->assertSame(7, $lock->getRowId());
		$this->assertEquals(new DateTime('2026-12-19T10:05:00+00:00'), $lock->getExpiresAt());
	}

	public function testTakeIsCappedAtTheAdminMaximum(): void {
		$lock = $this->service->take(3, 7, 'alice', 100000);

		$this->assertEquals(new DateTime('2026-12-19T11:00:00+00:00'), $lock->getExpiresAt());
	}

	public function testTakeOfALockHeldByAnotherIsRefused(): void {
		$this->service->take(3, 7, 'alice', 60);

		try {
			$this->service->take(3, 7, 'bob', 60);
			$this->fail('A lock held by another user was taken.');
		} catch (RowLockedError $e) {
			$this->assertSame('alice', $e->lock->getUserId());
		}
	}

	public function testAnExpiredLockIsReplacedOnTheNextTake(): void {
		$this->stored = $this->lockOf('alice', '2026-12-19T09:59:59+00:00');

		$lock = $this->service->take(3, 7, 'bob', 60);

		$this->assertSame('bob', $lock->getUserId());
		$this->assertEquals(new DateTime('2026-12-19T10:01:00+00:00'), $lock->getExpiresAt());
	}

	public function testAnExpiredLockTakenOverByAnotherCallerFirstIsRefused(): void {
		$this->stored = $this->lockOf('carol', '2026-12-19T09:59:59+00:00');
		$this->takeOverWins = false;
		$this->mapper->expects($this->never())->method('update');

		$this->expectException(RowLockedError::class);
		$this->service->take(3, 7, 'bob', 60);
	}

	public function testAnExpiredLockIsNotActive(): void {
		$this->stored = $this->lockOf('alice', self::NOW);

		$this->assertNull($this->service->findActive(7));
		$this->service->assertNotLockedByOther(7, 'bob');
		$this->addToAssertionCount(1);
	}

	public function testASaveByAnotherUserIsRefusedWhileTheLockHolds(): void {
		$this->stored = $this->lockOf('alice', '2026-12-19T10:00:01+00:00');

		$this->service->assertNotLockedByOther(7, 'alice');
		$this->expectException(RowLockedError::class);
		$this->service->assertNotLockedByOther(7, 'bob');
	}

	public function testASaveThroughAPublicLinkIsRefusedWhileTheLockHolds(): void {
		$this->stored = $this->lockOf('alice', '2026-12-19T10:05:00+00:00');

		$this->expectException(RowLockedError::class);
		$this->service->assertNotLockedByOther(7, '');
	}

	public function testExtendMovesTheExpiryOfTheHoldersLock(): void {
		$this->service->take(3, 7, 'alice', 60);

		$lock = $this->service->extend(3, 7, 'alice', 600);

		$this->assertEquals(new DateTime('2026-12-19T10:10:00+00:00'), $lock->getExpiresAt());
	}

	public function testExtendByAnotherUserIsRefused(): void {
		$this->service->take(3, 7, 'alice', 60);

		$this->expectException(RowLockedError::class);
		$this->service->extend(3, 7, 'bob', 600);
	}

	public function testExtendWithoutALockIsNotFound(): void {
		$this->expectException(NotFoundError::class);
		$this->service->extend(3, 7, 'alice', 600);
	}

	public function testReleaseByTheHolderRemovesTheLock(): void {
		$this->service->take(3, 7, 'alice', 60);

		$this->service->release(3, 7, 'alice');

		$this->assertNull($this->stored);
	}

	public function testReleaseByAManagerBreaksTheLock(): void {
		$this->service->take(3, 7, 'alice', 60);

		$this->service->release(3, 7, 'manager');

		$this->assertNull($this->stored);
	}

	public function testReleaseByAnotherEditorIsRefused(): void {
		$this->service->take(3, 7, 'alice', 60);

		$this->expectException(RowLockedError::class);
		$this->service->release(3, 7, 'bob');
	}

	/**
	 * @return list<array{0: string}>
	 */
	public static function writes(): array {
		return [['take'], ['extend'], ['release']];
	}

	#[DataProvider('writes')]
	public function testAReaderMayNotWriteALock(string $write): void {
		$this->stored = $this->lockOf('reader', '2026-12-19T10:05:00+00:00');
		$this->mapper->expects($this->never())->method('insert');
		$this->mapper->expects($this->never())->method('update');
		$this->mapper->expects($this->never())->method('delete');

		$this->expectException(PermissionError::class);
		$write === 'release' ? $this->service->release(3, 7, 'reader') : $this->service->{$write}(3, 7, 'reader', 60);
	}

	public function testARowOfAnotherTableIsNotFound(): void {
		$this->expectException(NotFoundError::class);
		$this->service->take(4, 7, 'alice', 60);
	}

	public function testAMissingRowIsNotFound(): void {
		$row2Mapper = $this->createMock(Row2Mapper::class);
		$row2Mapper->method('getTableIdForRow')->willThrowException(new DoesNotExistException(''));
		$service = new RowLockService($this->mapper, $row2Mapper, $this->permissions, $this->createMock(ITimeFactory::class), $this->appConfig, $this->viewMapper);

		$this->expectException(NotFoundError::class);
		$service->take(3, 7, 'alice', 60);
	}

	public function testARowInAViewCanBeLockedAndReleasedThroughTheView(): void {
		$this->row2Mapper->method('isRowInViewPresent')->willReturn(true);
		$this->permissions->method('canUpdateRowsByViewId')->willReturn(true);
		$this->permissions->expects($this->never())->method('canUpdateRowsByTableId');

		$lock = $this->service->take(9, 7, 'alice', 60, 'view');
		$this->assertSame(3, $lock->getTableId());
		$this->assertSame('alice', $this->service->extend(9, 7, 'alice', 120, 'view')->getUserId());

		$this->service->release(9, 7, 'alice', 'view');
		$this->assertNull($this->stored);
	}

	public function testARowOutsideTheViewIsNotFoundThroughTheView(): void {
		$this->row2Mapper->method('isRowInViewPresent')->willReturn(false);
		$this->permissions->method('canUpdateRowsByViewId')->willReturn(true);

		$this->expectException(NotFoundError::class);
		$this->service->take(9, 7, 'alice', 60, 'view');
	}

	public function testAViewReaderMayNotLockThroughTheView(): void {
		$this->row2Mapper->method('isRowInViewPresent')->willReturn(true);
		$this->permissions->method('canUpdateRowsByViewId')->willReturn(false);

		$this->expectException(PermissionError::class);
		$this->service->take(9, 7, 'alice', 60, 'view');
	}

	public function testOnlyActiveLocksAreListedForRows(): void {
		$this->mapper->method('findForRows')->with([7, 8])->willReturn([
			7 => $this->lockOf('alice', '2026-12-19T10:05:00+00:00'),
			8 => $this->lockOf('bob', '2026-12-19T09:00:00+00:00'),
		]);

		$this->assertSame([7], array_keys($this->service->findActiveForRows([7, 8])));
	}

	public function testSecondsBelowOneIsABadRequest(): void {
		$this->expectException(BadRequestError::class);
		$this->service->take(3, 7, 'alice', 0);
	}

	private function lockOf(string $userId, string $expiresAt): RowLock {
		$lock = new RowLock();
		$lock->setRowId(7);
		$lock->setTableId(3);
		$lock->setUserId($userId);
		$lock->setExpiresAt(new DateTime($expiresAt));
		return $lock;
	}
}
