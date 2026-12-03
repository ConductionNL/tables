<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Service;

use OCA\Tables\Db\Column;
use OCA\Tables\Db\Row2;
use OCA\Tables\Errors\InternalError;
use OCA\Tables\ResponseDefinitions;

/**
 * Returns the target rows of relation cells in the object shape, one level deep: the
 * relations of a target stay row ids. A relation with several targets becomes the list of
 * its targets, in order. Only targets the user can read are returned: rows of
 * the target table the user can read, or rows inside a target view the user can read,
 * with the columns the user sees there. Any other value stays as it is without extending,
 * so it does not reveal whether the target exists.
 *
 * The targets of a page are loaded per target table or view, not per row.
 *
 * @psalm-import-type TablesRow from ResponseDefinitions
 * @psalm-import-type TablesRowObject from ResponseDefinitions
 * @psalm-import-type TablesRowRelationTarget from ResponseDefinitions
 * @psalm-type RelationTargets = array<int, array<int, TablesRowRelationTarget>>
 */
class RowRelationExtender {
	public function __construct(
		private readonly RowService $rowService,
		private readonly RowObjectSerializer $rowObjectSerializer,
	) {
	}

	/**
	 * @param Row2[] $rows
	 * @param list<int> $columnIds the relation columns to extend
	 * @return RelationTargets the readable target per column id and target row id
	 * @throws InternalError
	 */
	public function findTargets(array $rows, array $columnIds, string $userId): array {
		$nodes = [];
		$targetRowIdsByNode = [];
		$columnIdsByNode = [];
		foreach ($this->findColumns($rows, $columnIds) as $column) {
			$node = $this->targetNode($column);
			if ($node === null) {
				continue;
			}
			$nodeKey = $node['type'] . ':' . $node['id'];
			$nodes[$nodeKey] = $node;
			$columnIdsByNode[$nodeKey][] = $column->getId();
			$targetRowIdsByNode[$nodeKey][] = $this->targetRowIds($rows, $column->getId());
		}

		$targets = [];
		foreach ($nodes as $nodeKey => $node) {
			$targetObjects = $this->serializeByRowId($this->rowService->findReadableRows(
				array_merge(...$targetRowIdsByNode[$nodeKey]),
				$node['type'] === Column::RELATION_TYPE_TABLE ? $node['id'] : null,
				$node['type'] === Column::RELATION_TYPE_VIEW ? $node['id'] : null,
				$userId,
			));
			foreach ($columnIdsByNode[$nodeKey] as $columnId) {
				$targets[$columnId] = $targetObjects;
			}
		}
		return $targets;
	}

	/**
	 * Puts the targets in place of the relation values of rows in the object shape.
	 *
	 * @param list<TablesRowObject> $objects the rows in the object shape, in the order of $rows
	 * @param Row2[] $rows
	 * @param RelationTargets $targets
	 * @return list<TablesRowObject>
	 */
	public function extendObjects(array $objects, array $rows, array $targets): array {
		foreach (array_values($rows) as $index => $row) {
			$dataByAlias = $row->getDataByAlias();
			foreach ($row->getColumnsByAlias() as $alias => $column) {
				if (!isset($objects[$index])) {
					continue;
				}
				if ($column->isMultiRelation()) {
					$objects[$index][$alias] = $this->extendTargetList($targets[$column->getId()] ?? [], $objects[$index][$alias] ?? []);
					continue;
				}
				$target = $this->targetOf($targets, $column->getId(), $dataByAlias[$alias]['value'] ?? null);
				if ($target !== null) {
					$objects[$index][$alias] = $target;
				}
			}
		}
		return $objects;
	}

	/**
	 * Puts the targets in place of the relation values of a row in the cells shape.
	 *
	 * @param TablesRow $cells
	 * @param array<int, array<int, array<array-key, mixed>>> $targets the target per column id and target row id
	 * @return TablesRow
	 */
	public function extendCells(array $cells, array $targets): array {
		foreach ($cells['data'] ?? [] as $index => $cell) {
			$cells['data'][$index]['value'] = $this->extendCellValue($targets, (int)$cell['columnId'], $cell['value'] ?? null);
		}
		foreach ($cells['dataByAlias'] as $alias => $cell) {
			$cells['dataByAlias'][$alias]['value'] = $this->extendCellValue($targets, $cell['columnId'], $cell['value'] ?? null);
		}
		return $cells;
	}

	/**
	 * A cell value with its target, or each of its targets, in place of the row id, where the
	 * target is readable.
	 *
	 * @param array<int, array<int, array<array-key, mixed>>> $targets
	 */
	private function extendCellValue(array $targets, int $columnId, mixed $value): mixed {
		if (is_array($value) && array_is_list($value)) {
			return array_map(fn (mixed $element): mixed => $this->targetOf($targets, $columnId, $element) ?? $element, $value);
		}
		return $this->targetOf($targets, $columnId, $value) ?? $value;
	}

	/**
	 * The targets of a relation with several in place of their uuids, as the object shape
	 * reads them; a target that cannot be read stays a uuid.
	 *
	 * @param array<int, TablesRowRelationTarget> $columnTargets the readable targets of the column by row id
	 * @param mixed $read the list of targets as the object shape reads it
	 * @return list<mixed>
	 */
	private function extendTargetList(array $columnTargets, mixed $read): array {
		$targetsByReadValue = [];
		foreach ($columnTargets as $rowId => $target) {
			$targetsByReadValue[(string)($target['@self']['id'] ?? $rowId)] = $target;
		}
		return array_map(
			static fn (mixed $element): mixed => $targetsByReadValue[(string)$element] ?? $element,
			is_array($read) ? array_values($read) : [],
		);
	}

	/**
	 * @template T
	 * @param array<int, array<int, T>> $targets
	 * @return T|null
	 */
	private function targetOf(array $targets, int $columnId, mixed $value): mixed {
		if (!isset($targets[$columnId]) || !is_numeric($value)) {
			return null;
		}
		return $targets[$columnId][(int)$value] ?? null;
	}

	/**
	 * The relation columns to extend that the rows are read with.
	 *
	 * @param Row2[] $rows
	 * @param list<int> $columnIds
	 * @return array<int, Column>
	 */
	private function findColumns(array $rows, array $columnIds): array {
		$columns = [];
		foreach ($rows as $row) {
			foreach ($row->getColumnsByAlias() as $column) {
				if (in_array($column->getId(), $columnIds, true)) {
					$columns[$column->getId()] = $column;
				}
			}
		}
		return $columns;
	}

	/**
	 * The table or view the relation points to, null when it is not set.
	 *
	 * @return array{type: 'table'|'view', id: int}|null
	 */
	private function targetNode(Column $column): ?array {
		$settings = $column->getCustomSettingsArray();
		$relationType = $settings[Column::RELATION_TYPE] ?? null;
		$targetId = $settings[Column::RELATION_TARGET_ID] ?? null;
		if (!in_array($relationType, [Column::RELATION_TYPE_TABLE, Column::RELATION_TYPE_VIEW], true) || !is_numeric($targetId)) {
			return null;
		}
		return ['type' => $relationType, 'id' => (int)$targetId];
	}

	/**
	 * @param Row2[] $rows
	 * @return list<int>
	 */
	private function targetRowIds(array $rows, int $columnId): array {
		$targetRowIds = [];
		foreach ($rows as $row) {
			foreach ($row->getData() ?? [] as $cell) {
				if ((int)$cell['columnId'] === $columnId) {
					array_push($targetRowIds, ...RowObjectSerializer::targetRowIdsOf($cell['value']));
				}
			}
		}
		return $targetRowIds;
	}

	/**
	 * @param array<int, Row2> $rowsById
	 * @return array<int, TablesRowRelationTarget>
	 * @throws InternalError
	 */
	private function serializeByRowId(array $rowsById): array {
		if ($rowsById === []) {
			return [];
		}
		return array_combine(array_keys($rowsById), $this->rowObjectSerializer->serializeAll(array_values($rowsById)));
	}
}
