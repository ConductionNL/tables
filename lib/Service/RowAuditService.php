<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Service;

use OCA\Tables\Db\Column;
use OCA\Tables\Db\ColumnMapper;
use OCA\Tables\Db\RowAuditEntry;
use OCA\Tables\Db\RowAuditEntryMapper;
use OCA\Tables\Db\RowCellFile;
use OCA\Tables\Db\RowCellFileMapper;
use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Errors\InternalError;
use OCA\Tables\Errors\NotFoundError;
use OCA\Tables\Helper\UidHelper;
use OCA\Tables\ResponseDefinitions;
use OCP\DB\Exception;

/**
 * Reads the audit trail of one row for a user who may read the row. A file, calendar item
 * or contact cell's change reads as the reader may read the item, as on a read of the row,
 * and the changes of a deleted column are left out.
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
		private readonly ColumnMapper $columnMapper,
		private readonly RowCellFileMapper $fileMapper,
		private readonly ContactService $contacts,
		private readonly CalendarItemService $calendarItems,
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
			return $this->page($this->asReadBy(array_slice($visible, $offset, $limit), $userId), $total, $page, $limit);
		}

		return $this->page($this->asReadBy(array_map(fn (RowAuditEntry $entry): array => $entry->jsonSerialize(), $entries), $userId), $total, $page, $limit);
	}

	/**
	 * Leaves out the changes of deleted columns, and replaces the old and new value of each
	 * file, calendar item and contact cell change by the item as the user reads it: without
	 * name, id or UID when the user may not read it.
	 *
	 * @param list<TablesRowAuditEntry> $entries
	 * @return list<TablesRowAuditEntry>
	 * @throws InternalError
	 */
	private function asReadBy(array $entries, string $userId): array {
		$columnIds = [];
		foreach ($entries as $entry) {
			foreach ($entry['changes'] as $change) {
				$columnIds[$change['columnId']] = true;
			}
		}
		if ($columnIds === []) {
			return $entries;
		}
		try {
			$columns = $this->columnMapper->findAll(array_keys($columnIds));
		} catch (Exception $e) {
			throw new InternalError('Could not load the columns of the audit trail', 0, $e);
		}
		$columnsById = [];
		foreach ($columns as $column) {
			$columnsById[$column->getId()] = $column;
		}
		foreach ($entries as &$entry) {
			$changes = [];
			foreach ($entry['changes'] as $change) {
				$column = $columnsById[$change['columnId']] ?? null;
				if ($column === null) {
					continue;
				}
				$change['old'] = $this->valueAsReadBy($column, $change['old'], $userId);
				$change['new'] = $this->valueAsReadBy($column, $change['new'], $userId);
				$changes[] = $change;
			}
			$entry['changes'] = $changes;
		}
		unset($entry);
		return $entries;
	}

	private function valueAsReadBy(Column $column, mixed $value, string $userId): mixed {
		if ($column->getType() === Column::TYPE_FILE) {
			return $this->fileAsReadBy($value, $userId);
		}
		if ($column->holdsUid()) {
			return $this->uidItemAsReadBy($column, $value, $userId);
		}
		return $value;
	}

	/**
	 * A calendar item or contact value of the trail as the user reads it now, {available: false}
	 * without its UID when the user may not read it.
	 *
	 * @return array<string, mixed>|null
	 */
	private function uidItemAsReadBy(Column $column, mixed $value, string $userId): ?array {
		$uid = UidHelper::of($value);
		if (!is_string($uid) || $uid === '') {
			return null;
		}
		$item = $column->getSubtype() === Column::SUBTYPE_TEXT_CONTACT
			? $this->contacts->find($userId, $uid)
			: $this->calendarItems->find($userId, $uid);
		return $item['available'] ? $item : ['available' => false];
	}

	/**
	 * A file value of the trail, a node id or a file as it was read when written, as the user reads it now.
	 *
	 * @return array{id: int, name: string, mimetype: string}|array{accessible: false}|null
	 */
	private function fileAsReadBy(mixed $value, string $userId): ?array {
		$nodeId = RowCellFile::isNoAccess($value) ? false : RowCellFile::idOf($value);
		if ($nodeId === null) {
			return null;
		}
		return $nodeId === false ? RowCellFile::NO_ACCESS : $this->fileMapper->present($nodeId, $userId);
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
