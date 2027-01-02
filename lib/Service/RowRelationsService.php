<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Service;

use OCA\Tables\Db\Column;
use OCA\Tables\Db\ColumnMapper;
use OCA\Tables\Db\Row2;
use OCA\Tables\Db\TableMapper;
use OCA\Tables\Db\ViewMapper;
use OCA\Tables\Errors\InternalError;
use OCA\Tables\Errors\NotFoundError;
use OCA\Tables\Errors\PermissionError;
use OCA\Tables\Model\RowListQuery;
use OCA\Tables\ResponseDefinitions;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\MultipleObjectsReturnedException;
use OCP\DB\Exception;
use OCP\IL10N;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * The rows one row relates to through its relation cells, and the rows that relate to it,
 * grouped per relation column. Rows the user may not read are left out, also from the counts.
 *
 * @psalm-import-type TablesRowRelationGroup from ResponseDefinitions
 */
class RowRelationsService {
	public const MAX_INCOMING_PER_COLUMN = 50;

	/** @var array<int, list<Column>> the columns of each table read in this request */
	private array $tableColumns = [];

	public function __construct(
		private readonly RowService $rowService,
		private readonly ColumnMapper $columnMapper,
		private readonly TableMapper $tableMapper,
		private readonly ViewMapper $viewMapper,
		private readonly IL10N $l10n,
		private readonly LoggerInterface $logger,
	) {
	}

	/**
	 * @return array{outgoing: list<TablesRowRelationGroup>, incoming: list<TablesRowRelationGroup>}
	 * @throws NotFoundError when the user may not read the row
	 * @throws InternalError
	 */
	public function find(int $rowId, ?int $tableId, ?int $viewId, string $userId): array {
		$row = $this->rowService->findInNode($rowId, $tableId, $viewId, $userId);
		try {
			return [
				'outgoing' => $this->outgoing($row, $userId),
				'incoming' => $this->incoming($row, $userId),
			];
		} catch (Exception $e) {
			$this->logger->error($e->getMessage(), ['exception' => $e]);
			throw new InternalError(static::class . ' - ' . __FUNCTION__ . ': ' . $e->getMessage());
		}
	}

	/**
	 * @return list<TablesRowRelationGroup>
	 * @throws Exception
	 */
	private function outgoing(Row2 $row, string $userId): array {
		$groups = [];
		foreach ($row->getData() ?? [] as $cell) {
			$target = $cell['value'] ?? null;
			if (!is_numeric($target)) {
				continue;
			}
			try {
				$column = $this->columnMapper->find((int)$cell['columnId']);
			} catch (DoesNotExistException|MultipleObjectsReturnedException) {
				continue;
			}
			$targetNode = $this->relationTarget($column);
			if ($column->getType() !== Column::TYPE_RELATION || $targetNode === null) {
				continue;
			}
			try {
				$related = $this->rowService->findInNode((int)$target, $targetNode[0], $targetNode[1], $userId);
			} catch (NotFoundError|PermissionError|InternalError) {
				continue;
			}
			$groups[] = $this->group($column, (int)$related->getTableId(), [$this->entry($related)]);
		}
		return $groups;
	}

	/**
	 * @return list<TablesRowRelationGroup>
	 * @throws Exception
	 */
	private function incoming(Row2 $row, string $userId): array {
		$groups = [];
		foreach ($this->columnMapper->findAllByType(Column::TYPE_RELATION) as $column) {
			if (!$this->pointsAt($column, $row, $userId)) {
				continue;
			}
			try {
				$query = RowListQuery::createFromRequest(null, null, (string)self::MAX_INCOMING_PER_COLUMN, null, null, null, [
					$column->getTechnicalName() => ['is-equal' => (string)$row->getId()],
				]);
				$page = $this->rowService->findPage($query, $column->getTableId(), null, $userId);
			} catch (NotFoundError|PermissionError) {
				continue;
			} catch (Throwable $e) {
				$this->logger->warning('Incoming relations of column ' . $column->getId() . ' could not be read', ['exception' => $e]);
				continue;
			}
			if ($page['rows'] === []) {
				continue;
			}
			$groups[] = $this->group($column, $column->getTableId(), array_map(fn (Row2 $source): array => $this->entry($source), $page['rows']), $page['total']);
		}
		return $groups;
	}

	/**
	 * Whether a relation column can point at the row: it targets the row's table, or a view of
	 * that table that shows the row to the user.
	 *
	 * @throws Exception
	 */
	private function pointsAt(Column $column, Row2 $row, string $userId): bool {
		$target = $this->relationTarget($column);
		if ($target === null) {
			return false;
		}
		if ($target[0] !== null) {
			return $target[0] === (int)$row->getTableId();
		}
		try {
			if ($this->viewMapper->find((int)$target[1])->getTableId() !== (int)$row->getTableId()) {
				return false;
			}
			$this->rowService->findInNode((int)$row->getId(), null, (int)$target[1], $userId);
			return true;
		} catch (DoesNotExistException|MultipleObjectsReturnedException|NotFoundError|PermissionError|InternalError) {
			return false;
		}
	}

	/**
	 * The table or view a relation column points at.
	 *
	 * @return array{0: ?int, 1: ?int}|null table id and view id, one of them set
	 */
	private function relationTarget(Column $column): ?array {
		$settings = json_decode((string)$column->getCustomSettings(), true);
		if (!is_array($settings) || !is_numeric($settings[Column::RELATION_TARGET_ID] ?? null)) {
			return null;
		}
		$targetId = (int)$settings[Column::RELATION_TARGET_ID];
		return match ($settings[Column::RELATION_TYPE] ?? null) {
			Column::RELATION_TYPE_TABLE => [$targetId, null],
			Column::RELATION_TYPE_VIEW => [null, $targetId],
			default => null,
		};
	}

	/**
	 * @param list<array{tableId: int, rowId: int, title: string}> $rows
	 * @return TablesRowRelationGroup
	 */
	private function group(Column $column, int $tableId, array $rows, ?int $total = null): array {
		try {
			$tableTitle = $this->tableMapper->find($tableId)->getTitle();
		} catch (Throwable) {
			$tableTitle = '';
		}
		return [
			'columnId' => $column->getId(),
			'columnTitle' => $column->getTitle(),
			'tableId' => $tableId,
			'tableTitle' => (string)$tableTitle,
			'total' => $total ?? count($rows),
			'rows' => $rows,
		];
	}

	/**
	 * @return array{tableId: int, rowId: int, title: string}
	 * @throws Exception
	 */
	private function entry(Row2 $row): array {
		$values = [];
		foreach ($row->getData() ?? [] as $cell) {
			$values[(int)($cell['columnId'] ?? 0)] = $cell['value'] ?? null;
		}
		$title = null;
		$tableId = (int)$row->getTableId();
		$this->tableColumns[$tableId] ??= $this->columnMapper->findAllByTable($tableId);
		foreach ($this->tableColumns[$tableId] as $column) {
			$value = $values[$column->getId()] ?? null;
			if ($column->getType() === Column::TYPE_TEXT && $column->getSubtype() === 'line' && is_string($value) && trim($value) !== '') {
				$title = trim($value);
				break;
			}
		}
		return ['tableId' => (int)$row->getTableId(), 'rowId' => (int)$row->getId(), 'title' => $title ?? $this->l10n->t('Row %s', [(string)$row->getId()])];
	}
}
