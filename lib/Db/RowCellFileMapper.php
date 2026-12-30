<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Db;

use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\Files\IRootFolder;
use OCP\IDBConnection;
use OCP\IUserSession;

/**
 * Cells of file columns. The cell stores the node id only; name and mime type are read from
 * Files, and only for a user who may read the node.
 *
 * @template-extends RowCellMapperSuper<RowCellFile, int|null, array{id: int, name: string, mimetype: string}|null>
 */
class RowCellFileMapper extends RowCellMapperSuper {
	use RowCellBulkFetchTrait;

	protected string $table = 'tables_row_cells_file';

	public function __construct(
		IDBConnection $db,
		private readonly IRootFolder $rootFolder,
		private readonly IUserSession $userSession,
	) {
		parent::__construct($db, $this->table, RowCellFile::class);
	}

	/**
	 * The file with its name and mime type, or null when the current user may not read it or
	 * it no longer exists: neither the name nor the id is given away.
	 *
	 * @return array{id: int, name: string, mimetype: string}|null
	 */
	public function formatRowData(Column $column, array $row): ?array {
		if ($row['value'] === null || $row['value'] === '') {
			return null;
		}
		$nodeId = (int)$row['value'];
		$user = $this->userSession->getUser();
		if ($user === null) {
			return null;
		}
		$node = $this->rootFolder->getUserFolder($user->getUID())->getFirstNodeById($nodeId);
		if ($node === null || !$node->isReadable()) {
			return null;
		}
		return ['id' => $nodeId, 'name' => $node->getName(), 'mimetype' => $node->getMimetype()];
	}

	public function filterValueToQueryParam(Column $column, mixed $value): mixed {
		return is_numeric($value) ? (int)$value : $value;
	}

	public function applyDataToEntity(Column $column, RowCellSuper $cell, $data): void {
		$nodeId = RowCellFile::idOf($data);
		$cell->setValue(is_int($nodeId) ? $nodeId : null);
	}

	public function getDbParamType() {
		return IQueryBuilder::PARAM_INT;
	}
}
