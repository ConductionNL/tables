<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Db;

use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\QBMapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/** @template-extends QBMapper<RowLock> */
class RowLockMapper extends QBMapper {
	public const TABLE = 'tables_row_locks';

	protected string $table = self::TABLE;

	public function __construct(IDBConnection $db) {
		parent::__construct($db, $this->table, RowLock::class);
	}

	/**
	 * The stored lock of a row, expired or not.
	 */
	public function findForRow(int $rowId): ?RowLock {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->tableName)
			->where($qb->expr()->eq('row_id', $qb->createNamedParameter($rowId, IQueryBuilder::PARAM_INT)));
		try {
			return $this->findEntity($qb);
		} catch (DoesNotExistException) {
			return null;
		}
	}

	/**
	 * The stored locks of the given rows, expired or not, keyed by row id.
	 *
	 * @param list<int> $rowIds
	 * @return array<int, RowLock>
	 */
	public function findForRows(array $rowIds): array {
		$locks = [];
		foreach (array_chunk(array_values(array_unique($rowIds)), 1000) as $chunk) {
			$qb = $this->db->getQueryBuilder();
			$qb->select('*')
				->from($this->tableName)
				->where($qb->expr()->in('row_id', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)));
			foreach ($this->findEntities($qb) as $lock) {
				$locks[$lock->getRowId()] = $lock;
			}
		}
		return $locks;
	}

	/**
	 * Gives the stored lock to the user until the given time, when the user holds it already or
	 * it has expired. It is one conditional write, so of two users taking over the same expired
	 * lock only one succeeds.
	 *
	 * @return bool whether the lock is now the user's
	 * @throws \OCP\DB\Exception
	 */
	public function takeOver(RowLock $lock, string $userId, \DateTime $expiresAt, \DateTime $now): bool {
		$qb = $this->db->getQueryBuilder();
		$qb->update($this->tableName)
			->set('user_id', $qb->createNamedParameter($userId))
			->set('expires_at', $qb->createNamedParameter($expiresAt, IQueryBuilder::PARAM_DATETIME_MUTABLE))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($lock->getId(), IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->orX(
				$qb->expr()->eq('user_id', $qb->createNamedParameter($userId)),
				$qb->expr()->lte('expires_at', $qb->createNamedParameter($now, IQueryBuilder::PARAM_DATETIME_MUTABLE)),
			));
		if ($qb->executeStatement() !== 1) {
			return false;
		}
		$lock->setUserId($userId);
		$lock->setExpiresAt($expiresAt);
		return true;
	}

	public function deleteForRow(int $rowId): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->tableName)
			->where($qb->expr()->eq('row_id', $qb->createNamedParameter($rowId, IQueryBuilder::PARAM_INT)));
		$qb->executeStatement();
	}

	public function deleteForTable(int $tableId): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->tableName)
			->where($qb->expr()->eq('table_id', $qb->createNamedParameter($tableId, IQueryBuilder::PARAM_INT)));
		$qb->executeStatement();
	}
}
