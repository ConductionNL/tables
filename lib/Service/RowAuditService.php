<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Service;

use OCA\Tables\Db\RowAuditEntry;
use OCA\Tables\Db\RowAuditEntryMapper;
use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Errors\InternalError;
use OCA\Tables\Errors\NotFoundError;
use OCA\Tables\ResponseDefinitions;

/**
 * Reads the audit trail of one row for a user who may read the row.
 *
 * @psalm-import-type TablesRowAuditEntry from ResponseDefinitions
 */
class RowAuditService {
	public const DEFAULT_LIMIT = 25;
	public const MAX_LIMIT = 100;

	public function __construct(
		private readonly RowAuditEntryMapper $mapper,
		private readonly RowService $rowService,
		private readonly PermissionsService $permissionsService,
	) {
	}

	/**
	 * One page of the trail of a row, newest first. Through a view only the changes to the
	 * columns of that view are returned, and an update that changed none of them is left out.
	 * The trail of a deleted row can be read through its table by a user who may read the table.
	 *
	 * @return array{results: list<TablesRowAuditEntry>, total: int, limit: int, page: int, pages: int}
	 * @throws BadRequestError
	 * @throws InternalError
	 * @throws NotFoundError
	 */
	public function findPage(int $rowId, ?int $tableId, ?int $viewId, string $userId, int $page, int $limit): array {
		if ($page < 1 || $limit < 1) {
			throw new BadRequestError('page and limit must be at least 1.');
		}
		$limit = min($limit, self::MAX_LIMIT);
		$offset = ($page - 1) * $limit;

		$visibleColumnIds = $this->visibleColumnIds($rowId, $tableId, $viewId, $userId);
		if ($visibleColumnIds === null) {
			$total = $this->mapper->countForRow($rowId);
			$entries = $this->mapper->findForRow($rowId, $limit, $offset);
		} else {
			$visible = array_values(array_filter(
				array_map(fn (RowAuditEntry $entry): ?array => $this->withVisibleChanges($entry, $visibleColumnIds), $this->mapper->findAllForRow($rowId)),
				fn (?array $entry): bool => $entry !== null,
			));
			$total = count($visible);
			return $this->page(array_slice($visible, $offset, $limit), $total, $page, $limit);
		}

		return $this->page(array_map(fn (RowAuditEntry $entry): array => $entry->jsonSerialize(), $entries), $total, $page, $limit);
	}

	/**
	 * The ids of the columns the user may see the changes of, or null for every column.
	 *
	 * @return list<int>|null
	 * @throws InternalError
	 * @throws NotFoundError
	 */
	private function visibleColumnIds(int $rowId, ?int $tableId, ?int $viewId, string $userId): ?array {
		try {
			$row = $this->rowService->findInNode($rowId, $tableId, $viewId, $userId);
		} catch (NotFoundError $e) {
			if ($tableId !== null && $this->isDeletedRowOfReadableTable($rowId, $tableId, $userId)) {
				return null;
			}
			throw $e;
		}
		if ($viewId === null) {
			return null;
		}
		$columnIds = [];
		foreach ($row->getColumnsByAlias() as $column) {
			$columnIds[] = $column->getId();
		}
		return $columnIds;
	}

	private function isDeletedRowOfReadableTable(int $rowId, int $tableId, string $userId): bool {
		return $this->mapper->findTableIdForRow($rowId) === $tableId
			&& $this->permissionsService->canReadRowsByElementId($tableId, 'table', $userId);
	}

	/**
	 * @param list<int> $visibleColumnIds
	 * @return TablesRowAuditEntry|null
	 */
	private function withVisibleChanges(RowAuditEntry $entry, array $visibleColumnIds): ?array {
		$serialized = $entry->jsonSerialize();
		$changes = array_values(array_filter(
			$serialized['changes'],
			static fn (array $change): bool => in_array($change['columnId'], $visibleColumnIds, true),
		));
		if ($changes === [] && $serialized['changes'] !== [] && $entry->getAction() === RowAuditEntry::ACTION_UPDATE) {
			return null;
		}
		$serialized['changes'] = $changes;
		return $serialized;
	}

	/**
	 * @param list<TablesRowAuditEntry> $results
	 * @return array{results: list<TablesRowAuditEntry>, total: int, limit: int, page: int, pages: int}
	 */
	private function page(array $results, int $total, int $page, int $limit): array {
		return [
			'results' => $results,
			'total' => $total,
			'limit' => $limit,
			'page' => $page,
			'pages' => max(1, (int)ceil($total / $limit)),
		];
	}
}
