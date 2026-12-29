<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Service;

use OCA\Tables\AppInfo\Application;
use OCA\Tables\Db\Row2Mapper;
use OCA\Tables\Db\RowLock;
use OCA\Tables\Db\RowLockMapper;
use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Errors\NotFoundError;
use OCA\Tables\Errors\PermissionError;
use OCA\Tables\Errors\RowLockedError;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\Exception as DbException;
use OCP\IAppConfig;

/**
 * Advisory edit locks on rows. A lock warns other users and refuses their saves until it
 * expires or is released; an expired lock counts as no lock and is replaced on the next take.
 */
class RowLockService {
	public const DEFAULT_SECONDS = 300;
	public const MAX_SECONDS_KEY = 'row_lock_max_seconds';
	public const DEFAULT_MAX_SECONDS = 3600;

	public function __construct(
		private readonly RowLockMapper $mapper,
		private readonly Row2Mapper $row2Mapper,
		private readonly PermissionsService $permissionsService,
		private readonly ITimeFactory $timeFactory,
		private readonly IAppConfig $appConfig,
	) {
	}

	/**
	 * Takes the lock of a row for the user, or renews it when the user already holds it.
	 *
	 * @param int|null $seconds how long the lock holds, capped at the admin maximum
	 * @throws BadRequestError
	 * @throws NotFoundError
	 * @throws PermissionError
	 * @throws RowLockedError
	 * @throws DbException
	 */
	public function take(int $tableId, int $rowId, string $userId, ?int $seconds): RowLock {
		$expiresAt = $this->expiryFor($seconds);
		$this->assertCanUpdateRow($tableId, $rowId, $userId);

		$lock = $this->mapper->findForRow($rowId);
		if ($lock !== null && $this->isHeldByOther($lock, $userId)) {
			throw new RowLockedError($lock);
		}
		if ($lock === null) {
			$lock = new RowLock();
			$lock->setRowId($rowId);
			$lock->setTableId($tableId);
			$lock->setUserId($userId);
			$lock->setExpiresAt($expiresAt);
			try {
				return $this->mapper->insert($lock);
			} catch (DbException $e) {
				if ($e->getReason() !== DbException::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
					throw $e;
				}
				$winner = $this->mapper->findForRow($rowId);
				throw new RowLockedError($winner ?? $lock);
			}
		}
		$lock->setUserId($userId);
		$lock->setExpiresAt($expiresAt);
		return $this->mapper->update($lock);
	}

	/**
	 * Extends a lock the user holds.
	 *
	 * @throws BadRequestError
	 * @throws NotFoundError
	 * @throws PermissionError
	 * @throws RowLockedError
	 * @throws DbException
	 */
	public function extend(int $tableId, int $rowId, string $userId, ?int $seconds): RowLock {
		$expiresAt = $this->expiryFor($seconds);
		$this->assertCanUpdateRow($tableId, $rowId, $userId);

		$lock = $this->findActive($rowId);
		if ($lock === null) {
			throw new NotFoundError('The row is not locked.');
		}
		if ($lock->getUserId() !== $userId) {
			throw new RowLockedError($lock);
		}
		$lock->setExpiresAt($expiresAt);
		return $this->mapper->update($lock);
	}

	/**
	 * Releases the lock of a row. Its holder and the managers of the table may release it;
	 * releasing a row without a lock does nothing.
	 *
	 * @throws NotFoundError
	 * @throws PermissionError
	 * @throws RowLockedError
	 * @throws DbException
	 */
	public function release(int $tableId, int $rowId, string $userId): void {
		$this->assertCanUpdateRow($tableId, $rowId, $userId);

		$lock = $this->findActive($rowId);
		if ($lock === null) {
			$this->mapper->deleteForRow($rowId);
			return;
		}
		if ($lock->getUserId() !== $userId && !$this->permissionsService->canManageTableById($tableId, $userId)) {
			throw new RowLockedError($lock);
		}
		$this->mapper->delete($lock);
	}

	/**
	 * The lock of a row if it has not expired.
	 *
	 * @throws DbException
	 */
	public function findActive(int $rowId): ?RowLock {
		$lock = $this->mapper->findForRow($rowId);
		if ($lock === null || $lock->isExpiredAt($this->timeFactory->getDateTime())) {
			return null;
		}
		return $lock;
	}

	/**
	 * @throws RowLockedError when another user holds a lock on the row
	 * @throws DbException
	 */
	public function assertNotLockedByOther(int $rowId, ?string $userId): void {
		$lock = $this->mapper->findForRow($rowId);
		if ($lock !== null && $this->isHeldByOther($lock, $userId)) {
			throw new RowLockedError($lock);
		}
	}

	public function maxSeconds(): int {
		return max(1, $this->appConfig->getValueInt(Application::APP_ID, self::MAX_SECONDS_KEY, self::DEFAULT_MAX_SECONDS));
	}

	private function isHeldByOther(RowLock $lock, ?string $userId): bool {
		return $lock->getUserId() !== $userId && !$lock->isExpiredAt($this->timeFactory->getDateTime());
	}

	/**
	 * @throws BadRequestError
	 */
	private function expiryFor(?int $seconds): \DateTime {
		$seconds ??= min(self::DEFAULT_SECONDS, $this->maxSeconds());
		if ($seconds < 1) {
			throw new BadRequestError('seconds must be at least 1.');
		}
		$seconds = min($seconds, $this->maxSeconds());
		return $this->timeFactory->getDateTime('+' . $seconds . ' seconds');
	}

	/**
	 * @throws NotFoundError
	 * @throws PermissionError
	 */
	private function assertCanUpdateRow(int $tableId, int $rowId, string $userId): void {
		try {
			$rowTableId = $this->row2Mapper->getTableIdForRow($rowId);
		} catch (DoesNotExistException) {
			throw new NotFoundError('Row not found.');
		}
		if ($rowTableId !== $tableId || !$this->permissionsService->canReadRowsByElementId($tableId, 'table', $userId)) {
			throw new NotFoundError('Row not found.');
		}
		if (!$this->permissionsService->canUpdateRowsByTableId($tableId, $userId)) {
			throw new PermissionError('Locking this row is not allowed.');
		}
	}
}
