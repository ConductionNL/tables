<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Service;

use OCA\Tables\AppInfo\Application;
use OCA\Tables\Db\Column;
use OCA\Tables\Db\ColumnMapper;
use OCA\Tables\Db\Row2Mapper;
use OCA\Tables\Db\RowCellRelationMapper;
use OCA\Tables\Db\RowSleeveMapper;
use OCA\Tables\Db\TableMapper;
use OCA\Tables\Db\View;
use OCA\Tables\Db\ViewMapper;
use OCA\Tables\Errors\InternalError;
use OCA\Tables\Errors\RowDeleteRefusedError;
use OCA\Tables\Model\RowDeletionPlan;
use OCA\Tables\Model\TableDeleteRelationMode;
use OCP\DB\Exception;
use OCP\IL10N;
use Psr\Log\LoggerInterface;

/**
 * Works out what a row delete does to the relations of the deleted rows, as set per relation
 * column: relationOnDelete for the targets of a deleted row, relationOnTargetDelete for the
 * rows that point at a deleted row. Each is unlink (the default), cascade or restrict.
 *
 * A cascade follows the relations of the rows it reaches as well, visits each row once, goes
 * at most MAX_CASCADE_DEPTH relations deep and reaches at most MAX_CASCADED_ROWS rows. The
 * delete is refused as a whole when a restricting link would remain, when a cascade reaches a
 * row the user may not delete, or when it would go deeper or reach more rows.
 *
 * Deleting a table plans the delete of all its rows, without listing them: only the relations
 * of other tables that point at the table count, as the table's own relation columns go with
 * it, and a link from or to one of its rows never holds the delete back.
 */
class RowDeletionPlanner {
	public const MAX_CASCADE_DEPTH = 5;
	public const MAX_CASCADED_ROWS = 1_000;

	/** @var array<int, list<Column>> relation columns by the table that holds them */
	private array $relationsBySourceTable = [];
	/** @var array<int, list<Column>> relation columns by the table their target rows belong to */
	private array $relationsByTargetTable = [];
	/** @var array<int, int> the table of each relation column's target rows, by column id */
	private array $targetTableByColumnId = [];
	/** @var array<int, View> view targets by id */
	private array $targetViews = [];
	/** @var array<string, bool> */
	private array $permissionCache = [];
	/** the table whose rows all go, while planning a table delete */
	private ?int $deletedTableId = null;
	/** whether cascades skip the permission checks and refusals name every table */
	private bool $asAdmin = false;
	/** the number of rows the cascades of the planned delete reach */
	private int $cascadedRowCount = 0;

	public function __construct(
		private readonly ColumnMapper $columnMapper,
		private readonly ViewMapper $viewMapper,
		private readonly TableMapper $tableMapper,
		private readonly RowSleeveMapper $rowSleeveMapper,
		private readonly RowCellRelationMapper $rowCellRelationMapper,
		private readonly Row2Mapper $row2Mapper,
		private readonly PermissionsService $permissionsService,
		private readonly IL10N $l10n,
		private readonly LoggerInterface $logger,
	) {
	}

	/**
	 * @param array<int, int> $requestedTableIdByRowId the table of each row the user deletes directly,
	 *                                                 whose permission the caller has checked
	 * @param string $userId the user deleting; an empty id (a link share) may not cascade
	 * @throws RowDeleteRefusedError
	 * @throws InternalError
	 */
	public function plan(array $requestedTableIdByRowId, string $userId): RowDeletionPlan {
		$this->reset(null, false);
		try {
			$this->loadRelations();
			$tableIdByRowId = $this->collectRows($requestedTableIdByRowId, $userId);
		} catch (Exception $e) {
			$this->logger->error($e->getMessage(), ['exception' => $e]);
			throw new InternalError(static::class . ' - ' . __FUNCTION__ . ': ' . $e->getMessage());
		}

		return new RowDeletionPlan($tableIdByRowId, array_keys($requestedTableIdByRowId), $this->collectUnlinks($tableIdByRowId));
	}

	/**
	 * Plans deleting all rows of a table, whose permission the caller has checked. The plan
	 * lists the rows of other tables a cascade reaches, not the rows of the table itself.
	 *
	 * @param string $userId the user deleting the table; empty for an administrator
	 * @throws RowDeleteRefusedError
	 * @throws InternalError
	 */
	public function planTableDelete(int $tableId, string $userId, TableDeleteRelationMode $mode): RowDeletionPlan {
		$this->reset($tableId, $mode === TableDeleteRelationMode::FollowAsAdmin);
		try {
			$this->loadRelations();
			$tableIdByRowId = $mode === TableDeleteRelationMode::UnlinkOnly ? [] : $this->collectRows([], $userId);
		} catch (Exception $e) {
			$this->logger->error($e->getMessage(), ['exception' => $e]);
			throw new InternalError(static::class . ' - ' . __FUNCTION__ . ': ' . $e->getMessage());
		} finally {
			$this->deletedTableId = null;
			$this->asAdmin = false;
		}

		return new RowDeletionPlan($tableIdByRowId, [], $this->collectUnlinks($tableIdByRowId), $tableId, $this->columnIdsLinkingTo($tableId));
	}

	private function reset(?int $deletedTableId, bool $asAdmin): void {
		$this->permissionCache = [];
		$this->cascadedRowCount = 0;
		$this->deletedTableId = $deletedTableId;
		$this->asAdmin = $asAdmin;
	}

	/**
	 * Follows the cascading relations level by level from the requested rows, and checks the
	 * restricting links once all rows that go are known: a link between two deleted rows does
	 * not hold the delete back.
	 *
	 * @param array<int, int> $requestedTableIdByRowId
	 * @return array<int, int>
	 * @throws Exception
	 * @throws RowDeleteRefusedError
	 * @throws InternalError
	 */
	private function collectRows(array $requestedTableIdByRowId, string $userId): array {
		$tableIdByRowId = $requestedTableIdByRowId;
		/** @var list<array{linkedRowId: int, linkedTableId: int, column: Column, byTargets: bool}> $restrictions */
		$restrictions = [];
		$level = $requestedTableIdByRowId;
		$depth = 0;
		if ($this->deletedTableId !== null) {
			$level = [];
			foreach ($this->findSourceLinksToDeletedTable() as [$column, $sourceRowId]) {
				$this->followSourceLink($column, $sourceRowId, 1, $userId, $tableIdByRowId, $level, $restrictions);
			}
			$depth = 1;
		}
		while ($level !== []) {
			$reached = [];
			foreach ($this->findTargetLinks($level) as [$column, $rowId, $targetId, $targetTableId]) {
				if ($column->getRelationDeleteBehaviour(Column::RELATION_ON_DELETE) === Column::RELATION_DELETE_RESTRICT) {
					$restrictions[] = ['linkedRowId' => $targetId, 'linkedTableId' => $targetTableId, 'column' => $column, 'byTargets' => true];
					continue;
				}
				$viaView = $this->isViewRelation($column) ? ($this->targetViews[$this->getTargetId($column)] ?? null) : null;
				$this->reach($targetId, $targetTableId, $viaView, $depth + 1, $userId, $tableIdByRowId, $reached);
			}
			foreach ($this->findSourceLinks($level) as [$column, $sourceRowId]) {
				$this->followSourceLink($column, $sourceRowId, $depth + 1, $userId, $tableIdByRowId, $reached, $restrictions);
			}
			$level = $reached;
			$depth++;
		}

		foreach ($restrictions as $restriction) {
			if (!isset($tableIdByRowId[$restriction['linkedRowId']]) && $restriction['linkedTableId'] !== $this->deletedTableId) {
				$message = $restriction['byTargets']
					? $this->restrictedByTargetsMessage($restriction['column'], $userId)
					: $this->restrictedBySourcesMessage($restriction['column'], $userId);
				throw new RowDeleteRefusedError(RowDeleteRefusedError::REASON_RESTRICTED, $message);
			}
		}
		return $tableIdByRowId;
	}

	/**
	 * Follows a link that points at a deleted row: a restricting one is kept to check once all
	 * rows that go are known, a cascading one reaches the row holding it.
	 *
	 * @param array<int, int> $tableIdByRowId
	 * @param array<int, int> $reached
	 * @param list<array{linkedRowId: int, linkedTableId: int, column: Column, byTargets: bool}> $restrictions
	 * @throws RowDeleteRefusedError
	 * @throws InternalError
	 */
	private function followSourceLink(Column $column, int $sourceRowId, int $depth, string $userId, array &$tableIdByRowId, array &$reached, array &$restrictions): void {
		if ($column->getRelationDeleteBehaviour(Column::RELATION_ON_TARGET_DELETE) === Column::RELATION_DELETE_RESTRICT) {
			$restrictions[] = ['linkedRowId' => $sourceRowId, 'linkedTableId' => $column->getTableId(), 'column' => $column, 'byTargets' => false];
			return;
		}
		$this->reach($sourceRowId, $column->getTableId(), null, $depth, $userId, $tableIdByRowId, $reached);
	}

	/**
	 * Adds a row a cascade reaches, unless it is already part of the delete.
	 *
	 * @param array<int, int> $tableIdByRowId
	 * @param array<int, int> $reached
	 * @throws RowDeleteRefusedError
	 * @throws InternalError
	 */
	private function reach(int $rowId, int $tableId, ?View $viaView, int $depth, string $userId, array &$tableIdByRowId, array &$reached): void {
		if (isset($tableIdByRowId[$rowId]) || $tableId === $this->deletedTableId) {
			return;
		}
		if ($depth > self::MAX_CASCADE_DEPTH) {
			throw new RowDeleteRefusedError(
				RowDeleteRefusedError::REASON_TOO_DEEP,
				$this->l10n->t('Nothing was deleted, because the delete would cascade through relations more than %1$s levels deep.', [self::MAX_CASCADE_DEPTH]),
			);
		}
		if (++$this->cascadedRowCount > self::MAX_CASCADED_ROWS) {
			throw new RowDeleteRefusedError(
				RowDeleteRefusedError::REASON_TOO_MANY,
				$this->l10n->t('Nothing was deleted, because the delete would cascade through relations to more than %1$s rows.', [self::MAX_CASCADED_ROWS]),
			);
		}
		if (!$this->canDeleteCascadedRow($rowId, $tableId, $viaView, $userId)) {
			throw new RowDeleteRefusedError(RowDeleteRefusedError::REASON_NO_PERMISSION, $this->noPermissionMessage($tableId, $userId));
		}
		$tableIdByRowId[$rowId] = $tableId;
		$reached[$rowId] = $tableId;
	}

	/**
	 * The targets the rows hold in relations that cascade or restrict when they are deleted,
	 * leaving out targets that no longer exist.
	 *
	 * @param array<int, int> $tableIdByRowId
	 * @return list<array{Column, int, int, int}> column, row, target and the target's table
	 * @throws Exception
	 */
	private function findTargetLinks(array $tableIdByRowId): array {
		$columns = [];
		foreach (array_unique($tableIdByRowId) as $tableId) {
			foreach ($this->relationsBySourceTable[$tableId] ?? [] as $column) {
				if ($column->getRelationDeleteBehaviour(Column::RELATION_ON_DELETE) !== Column::RELATION_DELETE_UNLINK) {
					$columns[$column->getId()] = $column;
				}
			}
		}
		$links = $this->rowCellRelationMapper->findLinksOfRows(array_keys($columns), array_keys($tableIdByRowId));
		$tableIdByTargetId = $this->findTableIds(array_column($links, 'targetId'));

		$targetLinks = [];
		foreach ($links as $link) {
			$targetTableId = $tableIdByTargetId[$link['targetId']] ?? null;
			if ($targetTableId !== null && $targetTableId === ($this->targetTableByColumnId[$link['columnId']] ?? null)) {
				$targetLinks[] = [$columns[$link['columnId']], $link['rowId'], $link['targetId'], $targetTableId];
			}
		}
		return $targetLinks;
	}

	/**
	 * The rows that point at the rows in relations that cascade or restrict when a target is
	 * deleted.
	 *
	 * @param array<int, int> $tableIdByRowId
	 * @return list<array{Column, int}> column and the row holding the link
	 * @throws Exception
	 */
	private function findSourceLinks(array $tableIdByRowId): array {
		$columns = [];
		foreach (array_unique($tableIdByRowId) as $tableId) {
			foreach ($this->relationsByTargetTable[$tableId] ?? [] as $column) {
				if ($column->getRelationDeleteBehaviour(Column::RELATION_ON_TARGET_DELETE) !== Column::RELATION_DELETE_UNLINK) {
					$columns[$column->getId()] = $column;
				}
			}
		}
		$sourceLinks = [];
		foreach ($this->rowCellRelationMapper->findLinksToRows(array_keys($columns), array_keys($tableIdByRowId)) as $link) {
			if ($tableIdByRowId[$link['targetId']] === $this->targetTableByColumnId[$link['columnId']]) {
				$sourceLinks[] = [$columns[$link['columnId']], $link['rowId']];
			}
		}
		return $sourceLinks;
	}

	/**
	 * The rows of other tables that point at a row of the deleted table in relations that
	 * cascade or restrict when a target is deleted.
	 *
	 * @return list<array{Column, int}> column and the row holding the link
	 * @throws Exception
	 */
	private function findSourceLinksToDeletedTable(): array {
		$tableId = (int)$this->deletedTableId;
		$columns = [];
		foreach ($this->relationsByTargetTable[$tableId] ?? [] as $column) {
			if ($column->getTableId() !== $tableId && $column->getRelationDeleteBehaviour(Column::RELATION_ON_TARGET_DELETE) !== Column::RELATION_DELETE_UNLINK) {
				$columns[$column->getId()] = $column;
			}
		}
		$sourceLinks = [];
		foreach ($this->rowCellRelationMapper->findLinksToTable(array_keys($columns), $tableId) as $link) {
			$sourceLinks[] = [$columns[$link['columnId']], $link['rowId']];
		}
		return $sourceLinks;
	}

	/**
	 * The relation columns of other tables that point at the table.
	 *
	 * @return list<int>
	 */
	private function columnIdsLinkingTo(int $tableId): array {
		$columnIds = [];
		foreach ($this->relationsByTargetTable[$tableId] ?? [] as $column) {
			if ($column->getTableId() !== $tableId) {
				$columnIds[] = $column->getId();
			}
		}
		return $columnIds;
	}

	/**
	 * The relation columns that point at a table that loses rows, with the deleted rows of
	 * that table, so the links to them can be removed.
	 *
	 * @param array<int, int> $tableIdByRowId
	 * @return array<int, list<int>>
	 */
	private function collectUnlinks(array $tableIdByRowId): array {
		$rowIdsByTable = [];
		foreach ($tableIdByRowId as $rowId => $tableId) {
			$rowIdsByTable[$tableId][] = $rowId;
		}
		$unlinks = [];
		foreach ($rowIdsByTable as $tableId => $rowIds) {
			foreach ($this->relationsByTargetTable[$tableId] ?? [] as $column) {
				$unlinks[$column->getId()] = $rowIds;
			}
		}
		return $unlinks;
	}

	/**
	 * Reads every relation column once and indexes it by the table holding it and the table
	 * its targets belong to; the target of a relation to a view is the view's table.
	 *
	 * @throws Exception
	 */
	private function loadRelations(): void {
		$this->relationsBySourceTable = [];
		$this->relationsByTargetTable = [];
		$this->targetTableByColumnId = [];
		$relations = $this->columnMapper->findAllRelations();

		$viewIds = [];
		foreach ($relations as $column) {
			if ($this->isViewRelation($column)) {
				$viewIds[] = $this->getTargetId($column);
			}
		}
		$this->targetViews = [];
		foreach ($viewIds === [] ? [] : $this->viewMapper->findMany(array_values(array_unique($viewIds))) as $view) {
			$this->targetViews[$view->getId()] = $view;
		}

		foreach ($relations as $column) {
			$this->relationsBySourceTable[$column->getTableId()][] = $column;
			$targetTableId = $this->resolveTargetTableId($column);
			if ($targetTableId === null) {
				continue;
			}
			$this->targetTableByColumnId[$column->getId()] = $targetTableId;
			$this->relationsByTargetTable[$targetTableId][] = $column;
		}
	}

	private function resolveTargetTableId(Column $column): ?int {
		$settings = $column->getCustomSettingsArray();
		$targetId = $this->getTargetId($column);
		if ($targetId === 0) {
			return null;
		}
		return match ($settings[Column::RELATION_TYPE] ?? null) {
			Column::RELATION_TYPE_TABLE => $targetId,
			Column::RELATION_TYPE_VIEW => isset($this->targetViews[$targetId]) ? $this->targetViews[$targetId]->getTableId() : null,
			default => null,
		};
	}

	private function isViewRelation(Column $column): bool {
		return ($column->getCustomSettingsArray()[Column::RELATION_TYPE] ?? null) === Column::RELATION_TYPE_VIEW;
	}

	private function getTargetId(Column $column): int {
		$targetId = $column->getCustomSettingsArray()[Column::RELATION_TARGET_ID] ?? null;
		return is_numeric($targetId) ? (int)$targetId : 0;
	}

	/**
	 * @param list<int> $rowIds
	 * @return array<int, int> the table of each row that exists
	 * @throws Exception
	 */
	private function findTableIds(array $rowIds): array {
		$tableIdByRowId = [];
		foreach (array_chunk(array_values(array_unique($rowIds)), Application::MAX_IN_PARAMETERS) as $chunk) {
			foreach ($this->rowSleeveMapper->findMultiple($chunk) as $sleeve) {
				$tableIdByRowId[$sleeve->getId()] = (int)$sleeve->getTableId();
			}
		}
		return $tableIdByRowId;
	}

	/**
	 * A cascade deletes a row only when the user could delete it directly: in its table, or in
	 * the view the relation points at when the row is part of it. A link share may not cascade.
	 *
	 * @throws InternalError
	 */
	private function canDeleteCascadedRow(int $rowId, int $tableId, ?View $viaView, string $userId): bool {
		if ($this->asAdmin) {
			return true;
		}
		if ($userId === '') {
			return false;
		}
		if ($this->canDeleteRowsIn($tableId, 'table', $userId)) {
			return true;
		}
		return $viaView !== null
			&& $this->canDeleteRowsIn($viaView->getId(), 'view', $userId)
			&& $this->row2Mapper->isRowInViewPresent($rowId, $viaView, $userId);
	}

	/**
	 * @param 'table'|'view' $nodeType
	 */
	private function canDeleteRowsIn(int $nodeId, string $nodeType, string $userId): bool {
		$key = $nodeType . ':' . $nodeId;
		if (!isset($this->permissionCache[$key])) {
			$canDelete = $nodeType === 'table'
				? $this->permissionsService->canDeleteRowsByTableId($nodeId, $userId)
				: $this->permissionsService->canDeleteRowsByViewId($nodeId, $userId);
			$this->permissionCache[$key] = $canDelete && $this->permissionsService->canReadRowsByElementId($nodeId, $nodeType, $userId);
		}
		return $this->permissionCache[$key];
	}

	/**
	 * The title of a table the user can read, or null, so that a refusal does not reveal
	 * tables the user has no access to.
	 */
	private function getReadableTableTitle(int $tableId, string $userId): ?string {
		if (!$this->asAdmin && ($userId === '' || !$this->permissionsService->canReadRowsByElementId($tableId, 'table', $userId))) {
			return null;
		}
		try {
			return $this->tableMapper->find($tableId)->getTitle();
		} catch (\Throwable $e) {
			$this->logger->warning('Could not read the title of table ' . $tableId, ['exception' => $e]);
			return null;
		}
	}

	private function noPermissionMessage(int $tableId, string $userId): string {
		$title = $this->getReadableTableTitle($tableId, $userId);
		return $title === null
			? $this->l10n->t('Nothing was deleted, because the delete would also delete rows of a table you have no access to.')
			: $this->l10n->t('Nothing was deleted, because the delete would also delete rows of "%1$s", where you may not delete rows.', [$title]);
	}

	private function restrictedByTargetsMessage(Column $column, string $userId): string {
		$title = $this->getReadableTableTitle($column->getTableId(), $userId);
		return $title === null
			? $this->l10n->t('Nothing was deleted, because rows of a table you have no access to still link to other rows.')
			: $this->l10n->t('Nothing was deleted, because rows of "%1$s" still link to other rows in column "%2$s", which prevents deleting them.', [$title, $column->getTitle()]);
	}

	private function restrictedBySourcesMessage(Column $column, string $userId): string {
		$title = $this->getReadableTableTitle($column->getTableId(), $userId);
		return $title === null
			? $this->l10n->t('Nothing was deleted, because rows of a table you have no access to link to the rows.')
			: $this->l10n->t('Nothing was deleted, because rows of "%1$s" link to the rows in column "%2$s", which prevents deleting them.', [$title, $column->getTitle()]);
	}
}
