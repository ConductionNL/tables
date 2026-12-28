<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Db;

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
	 * Removes the relation cells that point at the row.
	 *
	 * @throws Exception
	 */
	public function deleteAllPointingToRow(int $rowId): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->tableName)
			->where($qb->expr()->eq('value', $qb->createNamedParameter($rowId, IQueryBuilder::PARAM_INT)));
		$qb->executeStatement();
	}

	/**
	 * Removes the relation cells that point at a row of the table. Runs before the table's
	 * rows are deleted.
	 *
	 * @throws Exception
	 */
	public function deleteAllPointingToTable(int $tableId): void {
		$qb = $this->db->getQueryBuilder();
		$rowsOfTable = $this->db->getQueryBuilder();
		$rowsOfTable->select('id')
			->from('tables_row_sleeves')
			->where($rowsOfTable->expr()->eq('table_id', $qb->createNamedParameter($tableId, IQueryBuilder::PARAM_INT)));
		$qb->delete($this->tableName)
			->where($qb->expr()->in('value', $qb->createFunction($rowsOfTable->getSQL())));
		$qb->executeStatement();
	}
}
