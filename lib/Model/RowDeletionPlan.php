<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Model;

/**
 * The rows a delete removes, the ones asked for and the ones its relations cascade to, and the
 * links to them that rows outside the delete lose. When a whole table is deleted, its rows are
 * not listed: the plan names the table and the relation columns of other tables that lose
 * their links to it.
 */
final class RowDeletionPlan {
	/**
	 * @param array<int, int> $tableIdByRowId every row to delete, by its id, in the order they were reached
	 * @param list<int> $requestedRowIds the rows the user asked to delete
	 * @param array<int, list<int>> $unlinkedTargetIdsByColumnId the deleted rows each relation column may still point at
	 * @param int|null $deletedTableId the table whose rows all go, when a whole table is deleted
	 * @param list<int> $columnIdsLinkingToDeletedTable the relation columns of other tables that lose their links to the deleted table
	 */
	public function __construct(
		public readonly array $tableIdByRowId,
		public readonly array $requestedRowIds,
		public readonly array $unlinkedTargetIdsByColumnId,
		public readonly ?int $deletedTableId = null,
		public readonly array $columnIdsLinkingToDeletedTable = [],
	) {
	}

	/**
	 * @return list<int> the rows a relation cascades to, which the user did not ask to delete
	 */
	public function getCascadedRowIds(): array {
		return array_values(array_diff(array_keys($this->tableIdByRowId), $this->requestedRowIds));
	}
}
