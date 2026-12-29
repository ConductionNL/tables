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
 * A relation with one target has one cell, with a null position; a relation with several
 * targets has a cell per target, in the order of the position.
 *
 * @template-extends RowCellMapperSuper<RowCellRelation, int|null, int|null>
 */
class RowCellRelationMapper extends RowCellMapperSuper implements IPositionedRowCellMapper {
	use PositionedRowCellMapperTrait;

	protected string $table = 'tables_row_cells_relation';

	public function __construct(IDBConnection $db) {
		parent::__construct($db, $this->table, RowCellRelation::class);
	}

	/**
	 * @inheritDoc
	 */
	public function hasMultipleValues(): bool {
		return false;
	}

	/**
	 * @inheritDoc
	 */
	public function getDbParamType() {
		return IQueryBuilder::PARAM_INT;
	}

	/**
	 * Whether a row holds more than one target in the column.
	 *
	 * @throws Exception
	 */
	public function hasRowWithSeveralTargets(int $columnId): bool {
		$qb = $this->db->getQueryBuilder();
		$qb->select('row_id')
			->from($this->tableName)
			->where($qb->expr()->eq('column_id', $qb->createNamedParameter($columnId, IQueryBuilder::PARAM_INT)))
			->groupBy('row_id')
			->having($qb->expr()->gt($qb->func()->count('id'), $qb->createNamedParameter(1, IQueryBuilder::PARAM_INT)))
			->setMaxResults(1);
		$result = $qb->executeQuery();
		try {
			return $result->fetchOne() !== false;
		} finally {
			$result->closeCursor();
		}
	}

	/**
	 * Sets the position of every cell of the column: 0 when a relation starts to hold a list
	 * of targets, so that each cell is the first target of its row, and null when it holds
	 * one target again.
	 *
	 * @throws Exception
	 */
	public function setPositionForColumn(int $columnId, ?int $position): void {
		$qb = $this->db->getQueryBuilder();
		$qb->update($this->tableName)
			->set('position', $qb->createNamedParameter($position, $position === null ? IQueryBuilder::PARAM_NULL : IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('column_id', $qb->createNamedParameter($columnId, IQueryBuilder::PARAM_INT)));
		$qb->executeStatement();
	}

	/**
	 * The links the rows hold in the columns: one per target.
	 *
	 * @param list<int> $columnIds
	 * @param list<int> $rowIds
	 * @return list<array{columnId: int, rowId: int, targetId: int}>
	 * @throws Exception
	 */
	public function findLinksOfRows(array $columnIds, array $rowIds): array {
		return $this->findLinks($columnIds, 'row_id', $rowIds);
	}

	/**
	 * The links that point at the target rows in the columns: one per row holding the link.
	 *
	 * @param list<int> $columnIds
	 * @param list<int> $targetIds
	 * @return list<array{columnId: int, rowId: int, targetId: int}>
	 * @throws Exception
	 */
	public function findLinksToRows(array $columnIds, array $targetIds): array {
		return $this->findLinks($columnIds, 'value', $targetIds);
	}

	/**
	 * Removes the links to the target rows; the other targets of a list keep their order.
	 *
	 * @param array<int, list<int>> $targetIdsByColumnId the target rows, by the column that may point at them
	 * @throws Exception
	 */
	public function deleteLinksToRows(array $targetIdsByColumnId): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->tableName)
			->where($qb->expr()->eq('column_id', $qb->createParameter('column')))
			->andWhere($qb->expr()->in('value', $qb->createParameter('targets')));
		foreach ($targetIdsByColumnId as $columnId => $targetIds) {
			$qb->setParameter('column', $columnId, IQueryBuilder::PARAM_INT);
			foreach (array_chunk($targetIds, Application::MAX_IN_PARAMETERS) as $chunk) {
				$qb->setParameter('targets', $chunk, IQueryBuilder::PARAM_INT_ARRAY);
				$qb->executeStatement();
			}
		}
	}

	/**
	 * The links in the columns that point at a row of the table, found through the table's
	 * rows in the database, so that a large table does not have to be listed by row id.
	 *
	 * @param list<int> $columnIds
	 * @return list<array{columnId: int, rowId: int, targetId: int}>
	 * @throws Exception
	 */
	public function findLinksToTable(array $columnIds, int $tableId): array {
		if ($columnIds === []) {
			return [];
		}
		$qb = $this->db->getQueryBuilder();
		$qb->select('c.column_id', 'c.row_id', 'c.value')
			->from($this->tableName, 'c')
			->innerJoin('c', 'tables_row_sleeves', 's', $qb->expr()->eq('s.id', 'c.value'))
			->where($qb->expr()->in('c.column_id', $qb->createParameter('columns')))
			->andWhere($qb->expr()->eq('s.table_id', $qb->createNamedParameter($tableId, IQueryBuilder::PARAM_INT)));
		$links = [];
		foreach (array_chunk($columnIds, Application::MAX_IN_PARAMETERS) as $columnChunk) {
			$qb->setParameter('columns', $columnChunk, IQueryBuilder::PARAM_INT_ARRAY);
			$result = $qb->executeQuery();
			while ($cell = $result->fetchAssociative()) {
				$links[] = ['columnId' => (int)$cell['column_id'], 'rowId' => (int)$cell['row_id'], 'targetId' => (int)$cell['value']];
			}
			$result->closeCursor();
		}
		return $links;
	}

	/**
	 * Removes the links in the columns that point at a row of the table; the other targets of
	 * a list keep their order. Runs before the table's rows are deleted.
	 *
	 * @param list<int> $columnIds
	 * @throws Exception
	 */
	public function deleteLinksToTable(array $columnIds, int $tableId): void {
		if ($columnIds === []) {
			return;
		}
		$qb = $this->db->getQueryBuilder();
		$rowsOfTable = $this->db->getQueryBuilder();
		$rowsOfTable->select('id')
			->from('tables_row_sleeves')
			->where($rowsOfTable->expr()->eq('table_id', $qb->createNamedParameter($tableId, IQueryBuilder::PARAM_INT)));
		$qb->delete($this->tableName)
			->where($qb->expr()->in('column_id', $qb->createParameter('columns')))
			->andWhere($qb->expr()->in('value', $qb->createFunction($rowsOfTable->getSQL())));
		foreach (array_chunk($columnIds, Application::MAX_IN_PARAMETERS) as $columnChunk) {
			$qb->setParameter('columns', $columnChunk, IQueryBuilder::PARAM_INT_ARRAY);
			$qb->executeStatement();
		}
	}

	/**
	 * @param list<int> $columnIds
	 * @param 'row_id'|'value' $matchedField
	 * @param list<int> $ids
	 * @return list<array{columnId: int, rowId: int, targetId: int}>
	 * @throws Exception
	 */
	private function findLinks(array $columnIds, string $matchedField, array $ids): array {
		if ($columnIds === [] || $ids === []) {
			return [];
		}
		$qb = $this->db->getQueryBuilder();
		$qb->select('column_id', 'row_id', 'value')
			->from($this->tableName)
			->where($qb->expr()->in('column_id', $qb->createParameter('columns')))
			->andWhere($qb->expr()->in($matchedField, $qb->createParameter('ids')))
			->andWhere($qb->expr()->isNotNull('value'));
		$links = [];
		foreach (array_chunk($columnIds, Application::MAX_IN_PARAMETERS) as $columnChunk) {
			$qb->setParameter('columns', $columnChunk, IQueryBuilder::PARAM_INT_ARRAY);
			foreach (array_chunk($ids, Application::MAX_IN_PARAMETERS) as $chunk) {
				$qb->setParameter('ids', $chunk, IQueryBuilder::PARAM_INT_ARRAY);
				$result = $qb->executeQuery();
				while ($cell = $result->fetchAssociative()) {
					$links[] = ['columnId' => (int)$cell['column_id'], 'rowId' => (int)$cell['row_id'], 'targetId' => (int)$cell['value']];
				}
				$result->closeCursor();
			}
		}
		return $links;
	}
}
