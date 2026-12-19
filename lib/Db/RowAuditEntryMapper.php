<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Db;

use OCP\AppFramework\Db\QBMapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/** @template-extends QBMapper<RowAuditEntry> */
class RowAuditEntryMapper extends QBMapper {
	protected string $table = 'tables_row_audit';

	public function __construct(IDBConnection $db) {
		parent::__construct($db, $this->table, RowAuditEntry::class);
	}

	/**
	 * The entries of one row, newest first.
	 *
	 * @return list<RowAuditEntry>
	 */
	public function findForRow(int $rowId, int $limit, int $offset): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->tableName)
			->where($qb->expr()->eq('row_id', $qb->createNamedParameter($rowId, IQueryBuilder::PARAM_INT)))
			->orderBy('created_at', 'DESC')
			->addOrderBy('id', 'DESC')
			->setMaxResults($limit)
			->setFirstResult($offset);
		return array_values($this->findEntities($qb));
	}

	/**
	 * All entries of one row, newest first.
	 *
	 * @return list<RowAuditEntry>
	 */
	public function findAllForRow(int $rowId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->tableName)
			->where($qb->expr()->eq('row_id', $qb->createNamedParameter($rowId, IQueryBuilder::PARAM_INT)))
			->orderBy('created_at', 'DESC')
			->addOrderBy('id', 'DESC');
		return array_values($this->findEntities($qb));
	}

	public function countForRow(int $rowId): int {
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('*', 'entries'))
			->from($this->tableName)
			->where($qb->expr()->eq('row_id', $qb->createNamedParameter($rowId, IQueryBuilder::PARAM_INT)));
		$result = $qb->executeQuery();
		$count = (int)$result->fetchOne();
		$result->closeCursor();
		return $count;
	}

	/**
	 * The table a row's entries belong to, or null when the row has no entries.
	 */
	public function findTableIdForRow(int $rowId): ?int {
		$qb = $this->db->getQueryBuilder();
		$qb->select('table_id')
			->from($this->tableName)
			->where($qb->expr()->eq('row_id', $qb->createNamedParameter($rowId, IQueryBuilder::PARAM_INT)))
			->setMaxResults(1);
		$result = $qb->executeQuery();
		$tableId = $result->fetchOne();
		$result->closeCursor();
		return $tableId === false ? null : (int)$tableId;
	}

	/**
	 * Removes the entries whose table no longer exists.
	 *
	 * @return int the number of removed entries
	 */
	public function deleteWithoutTable(): int {
		$orphans = $this->db->getQueryBuilder();
		$orphans->selectDistinct('a.table_id')
			->from($this->tableName, 'a')
			->leftJoin('a', 'tables_tables', 't', $orphans->expr()->eq('t.id', 'a.table_id'))
			->where($orphans->expr()->isNull('t.id'));
		$result = $orphans->executeQuery();
		$tableIds = array_map('intval', $result->fetchFirstColumn());
		$result->closeCursor();

		$removed = 0;
		foreach ($tableIds as $tableId) {
			$removed += $this->deleteForTable($tableId);
		}
		return $removed;
	}

	public function deleteForTable(int $tableId): int {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->tableName)
			->where($qb->expr()->eq('table_id', $qb->createNamedParameter($tableId, IQueryBuilder::PARAM_INT)));
		return $qb->executeStatement();
	}
}
