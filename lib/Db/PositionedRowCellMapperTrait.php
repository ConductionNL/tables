<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Db;

use OCP\DB\Exception;
use OCP\DB\QueryBuilder\IQueryBuilder;

/**
 * Writes the elements of an array cell into a cell table that has a position column.
 */
trait PositionedRowCellMapperTrait {
	/**
	 * Inserts the elements of an array cell in their order, one row per element.
	 *
	 * @param Column $elementColumn the array column as it describes one element
	 * @param list<mixed> $elements
	 * @throws Exception
	 */
	public function insertElements(Column $elementColumn, int $rowId, array $elements, string $lastEditAt, string $lastEditBy): void {
		$qb = $this->db->getQueryBuilder();
		$qb->insert($this->tableName)
			->values([
				'row_id' => $qb->createNamedParameter($rowId, IQueryBuilder::PARAM_INT),
				'column_id' => $qb->createNamedParameter($elementColumn->getId(), IQueryBuilder::PARAM_INT),
				'last_edit_at' => $qb->createNamedParameter($lastEditAt),
				'last_edit_by' => $qb->createNamedParameter($lastEditBy),
				'value' => $qb->createParameter('value'),
				'position' => $qb->createParameter('position'),
			]);

		foreach ($elements as $position => $element) {
			$cell = new $this->entityClass();
			$this->applyDataToEntity($elementColumn, $cell, $element);
			$qb->setParameter('value', $cell->getValue(), $this->getDbParamType());
			$qb->setParameter('position', $position, IQueryBuilder::PARAM_INT);
			$qb->executeStatement();
		}
	}
}
