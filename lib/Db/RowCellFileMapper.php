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
 * @template-extends RowCellMapperSuper<RowCellFile, int|null, array{id: int, name: string, mimetype: string}|array{accessible: false}|null>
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

	/** @var array<string, array{id: int, name: string, mimetype: string}|array{accessible: false}> */
	private array $presented = [];

	/**
	 * The file with its name and mime type; {accessible: false} when the current user may not
	 * read it or it no longer exists, so neither the name nor the id is given away; null for
	 * an empty cell.
	 *
	 * @return array{id: int, name: string, mimetype: string}|array{accessible: false}|null
	 */
	public function formatRowData(Column $column, array $row): ?array {
		if ($row['value'] === null || $row['value'] === '') {
			return null;
		}
		return $this->present((int)$row['value'], $this->userSession->getUser()?->getUID());
	}

	/**
	 * A stored node id as the given user reads it: the file with its name and mime type, or
	 * {accessible: false} when the user may not read it, it no longer exists or there is no user.
	 * Each node is looked up once per user and request.
	 *
	 * @return array{id: int, name: string, mimetype: string}|array{accessible: false}
	 */
	public function present(int $nodeId, ?string $userId): array {
		if ($userId === null || $userId === '') {
			return RowCellFile::NO_ACCESS;
		}
		return $this->presented[$userId . '/' . $nodeId] ??= $this->lookUp($nodeId, $userId);
	}

	/**
	 * @return array{id: int, name: string, mimetype: string}|array{accessible: false}
	 */
	private function lookUp(int $nodeId, string $userId): array {
		$node = $this->rootFolder->getUserFolder($userId)->getFirstNodeById($nodeId);
		if ($node === null || !$node->isReadable()) {
			return RowCellFile::NO_ACCESS;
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
