<?php

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Service;

use OCA\Tables\Db\Column;
use OCA\Tables\Db\ColumnMapper;
use OCA\Tables\Db\Row2;
use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Errors\InternalError;
use OCA\Tables\Errors\NotFoundError;
use OCA\Tables\Errors\PermissionError;
use OCA\Tables\Errors\RowValidationError;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\MultipleObjectsReturnedException;
use OCP\DB\Exception;

/**
 * Sets or clears the relation cell of one row. The write needs the update right on the
 * table that holds the relation column; clearing the cell leaves both rows in place.
 */
class RelationCellService {
	public function __construct(
		private readonly ColumnMapper $columnMapper,
		private readonly PermissionsService $permissionsService,
		private readonly RowService $rowService,
	) {
	}

	/**
	 * @param int $tableId the table that holds the relation column and the row
	 * @param int $rowId the row whose cell is written
	 * @param int $columnId the relation column
	 * @param int|null $targetRowId the row the cell points at, null clears the cell
	 * @throws BadRequestError the column is not a relation column, or the target is not a row of its target
	 * @throws NotFoundError the table, row or column is unknown, or the user may not read the table
	 * @throws PermissionError the user may read the table but not update its rows
	 * @throws InternalError
	 * @throws RowValidationError
	 */
	public function set(int $tableId, int $rowId, int $columnId, ?int $targetRowId, string $userId): Row2 {
		if (!$this->permissionsService->canReadRowsByElementId($tableId, 'table', $userId)) {
			throw new NotFoundError('Table not found.');
		}
		if (!$this->permissionsService->canUpdateRowsByTableId($tableId, $userId)) {
			throw new PermissionError('Update row is not allowed.');
		}
		$column = $this->findColumn($columnId);
		if ($column->getTableId() !== $tableId) {
			throw new NotFoundError('Column not found.');
		}
		if ($column->getType() !== Column::TYPE_RELATION) {
			throw new BadRequestError('The column is not a relation column.');
		}
		return $this->rowService->updateSet(
			$rowId,
			null,
			[['columnId' => $columnId, 'value' => $targetRowId]],
			$userId,
			$tableId,
		);
	}

	/**
	 * @throws NotFoundError
	 * @throws InternalError
	 */
	private function findColumn(int $columnId): Column {
		try {
			return $this->columnMapper->find($columnId);
		} catch (DoesNotExistException) {
			throw new NotFoundError('Column not found.');
		} catch (MultipleObjectsReturnedException|Exception $e) {
			throw new InternalError($e->getMessage());
		}
	}
}
