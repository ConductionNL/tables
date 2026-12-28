<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Db;

use OCA\Tables\AppInfo\Application;
use OCP\DB\Exception;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * The search index: tokens of row cells, and which tables are completely indexed. A table that
 * is not, because its backfill has not run yet, is searched without the index.
 */
class SearchIndexMapper {
	public const TABLE = 'tables_search_index';
	public const STATE_TABLE = 'tables_search_indexed';
	/** Rows per multi-row insert; four parameters each stays below SQLite's oldest limit of 999 */
	private const INSERT_CHUNK_SIZE = 200;

	public function __construct(
		private readonly IDBConnection $db,
	) {
	}

	/**
	 * @param list<array{tableId: int, rowId: int, columnId: int, token: string}> $entries
	 * @throws Exception
	 */
	public function insert(array $entries): void {
		if ($this->db->getDatabaseProvider() === IDBConnection::PLATFORM_ORACLE) {
			$this->insertOneByOne($entries);
			return;
		}
		foreach (array_chunk($entries, self::INSERT_CHUNK_SIZE) as $chunk) {
			$parameters = [];
			foreach ($chunk as $entry) {
				array_push($parameters, $entry['tableId'], $entry['rowId'], $entry['columnId'], $entry['token']);
			}
			$this->db->executeStatement(
				'INSERT INTO `*PREFIX*' . self::TABLE . '` (`table_id`, `row_id`, `column_id`, `token`) VALUES '
				. implode(', ', array_fill(0, count($chunk), '(?, ?, ?, ?)')),
				$parameters,
			);
		}
	}

	/**
	 * Oracle has no multi-row VALUES, so it gets one prepared insert per entry.
	 *
	 * @param list<array{tableId: int, rowId: int, columnId: int, token: string}> $entries
	 * @throws Exception
	 */
	private function insertOneByOne(array $entries): void {
		$qb = $this->db->getQueryBuilder();
		$qb->insert(self::TABLE)->values([
			'table_id' => $qb->createParameter('tableId'),
			'row_id' => $qb->createParameter('rowId'),
			'column_id' => $qb->createParameter('columnId'),
			'token' => $qb->createParameter('token'),
		]);
		foreach ($entries as $entry) {
			$qb->setParameter('tableId', $entry['tableId'], IQueryBuilder::PARAM_INT)
				->setParameter('rowId', $entry['rowId'], IQueryBuilder::PARAM_INT)
				->setParameter('columnId', $entry['columnId'], IQueryBuilder::PARAM_INT)
				->setParameter('token', $entry['token']);
			$qb->executeStatement();
		}
	}

	/**
	 * @param list<int> $rowIds
	 * @param list<int>|null $columnIds only these columns of the rows, or all
	 * @throws Exception
	 */
	public function deleteForRows(array $rowIds, ?array $columnIds = null): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete(self::TABLE)->where($qb->expr()->in('row_id', $qb->createParameter('rowIds')));
		if ($columnIds !== null) {
			$qb->andWhere($qb->expr()->in('column_id', $qb->createNamedParameter($columnIds, IQueryBuilder::PARAM_INT_ARRAY)));
		}
		foreach (array_chunk($rowIds, Application::MAX_IN_PARAMETERS) as $chunk) {
			$qb->setParameter('rowIds', $chunk, IQueryBuilder::PARAM_INT_ARRAY);
			$qb->executeStatement();
		}
	}

	/**
	 * @throws Exception
	 */
	public function deleteForColumn(int $columnId): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete(self::TABLE)->where($qb->expr()->eq('column_id', $qb->createNamedParameter($columnId, IQueryBuilder::PARAM_INT)));
		$qb->executeStatement();
	}

	/**
	 * Removes the tokens of a table and marks it as not indexed.
	 *
	 * @throws Exception
	 */
	public function deleteForTable(int $tableId): void {
		foreach ([self::TABLE, self::STATE_TABLE] as $table) {
			$qb = $this->db->getQueryBuilder();
			$qb->delete($table)->where($qb->expr()->eq('table_id', $qb->createNamedParameter($tableId, IQueryBuilder::PARAM_INT)));
			$qb->executeStatement();
		}
	}

	/**
	 * @throws Exception
	 */
	public function isIndexed(int $tableId): bool {
		$qb = $this->db->getQueryBuilder();
		$qb->select('table_id')->from(self::STATE_TABLE)
			->where($qb->expr()->eq('table_id', $qb->createNamedParameter($tableId, IQueryBuilder::PARAM_INT)));
		$result = $qb->executeQuery();
		$indexed = $result->fetchOne() !== false;
		$result->closeCursor();
		return $indexed;
	}

	/**
	 * Marks a table as not indexed and keeps its tokens, which a rebuild replaces.
	 *
	 * @throws Exception
	 */
	public function unmarkIndexed(int $tableId): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete(self::STATE_TABLE)->where($qb->expr()->eq('table_id', $qb->createNamedParameter($tableId, IQueryBuilder::PARAM_INT)));
		$qb->executeStatement();
	}

	/**
	 * @throws Exception
	 */
	public function markIndexed(int $tableId): void {
		$this->db->insertIgnoreConflict(self::STATE_TABLE, ['table_id' => $tableId]);
	}

	/**
	 * The ids of a table's rows after the given one, in order, for walking a table in chunks.
	 *
	 * @return list<int>
	 * @throws Exception
	 */
	public function findRowIdsAfter(int $tableId, int $afterRowId, int $limit): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('id')->from('tables_row_sleeves')
			->where($qb->expr()->eq('table_id', $qb->createNamedParameter($tableId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->gt('id', $qb->createNamedParameter($afterRowId, IQueryBuilder::PARAM_INT)))
			->orderBy('id')
			->setMaxResults($limit);
		$result = $qb->executeQuery();
		$rowIds = array_map(intval(...), $result->fetchFirstColumn());
		$result->closeCursor();
		return $rowIds;
	}

	/**
	 * Rows of a table that have tokens but no longer exist, left by a failed delete.
	 *
	 * @return list<int>
	 * @throws Exception
	 */
	public function findOrphanRowIds(int $tableId, int $limit): array {
		$qb = $this->db->getQueryBuilder();
		$qb->selectDistinct('si.row_id')->from(self::TABLE, 'si')
			->leftJoin('si', 'tables_row_sleeves', 's', $qb->expr()->eq('s.id', 'si.row_id'))
			->where($qb->expr()->eq('si.table_id', $qb->createNamedParameter($tableId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->isNull('s.id'))
			->setMaxResults($limit);
		$result = $qb->executeQuery();
		$rowIds = array_map(intval(...), $result->fetchFirstColumn());
		$result->closeCursor();
		return $rowIds;
	}

	/**
	 * Where a user, group or team is in a user and group cell.
	 *
	 * @return list<array{tableId: int, rowId: int, columnId: int}>
	 * @throws Exception
	 */
	public function findUsergroupCells(int $valueType, string $id): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('s.table_id', 'c.row_id', 'c.column_id')
			->from('tables_row_cells_usergroup', 'c')
			->innerJoin('c', 'tables_row_sleeves', 's', $qb->expr()->eq('s.id', 'c.row_id'))
			->where($qb->expr()->eq('c.value', $qb->createNamedParameter($id)))
			->andWhere($qb->expr()->eq('c.value_type', $qb->createNamedParameter($valueType, IQueryBuilder::PARAM_INT)));
		$result = $qb->executeQuery();
		$cells = [];
		while ($row = $result->fetchAssociative()) {
			$cells[] = ['tableId' => (int)$row['table_id'], 'rowId' => (int)$row['row_id'], 'columnId' => (int)$row['column_id']];
		}
		$result->closeCursor();
		return $cells;
	}

	/**
	 * Tables whose index has not been built yet, after the given table id.
	 *
	 * @return list<int>
	 * @throws Exception
	 */
	public function findUnindexedTableIds(int $limit, int $afterTableId = 0): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('t.id')->from('tables_tables', 't')
			->leftJoin('t', self::STATE_TABLE, 's', $qb->expr()->eq('s.table_id', 't.id'))
			->where($qb->expr()->isNull('s.table_id'))
			->andWhere($qb->expr()->gt('t.id', $qb->createNamedParameter($afterTableId, IQueryBuilder::PARAM_INT)))
			->orderBy('t.id')
			->setMaxResults($limit);
		$result = $qb->executeQuery();
		$tableIds = array_map(intval(...), $result->fetchFirstColumn());
		$result->closeCursor();
		return $tableIds;
	}
}
