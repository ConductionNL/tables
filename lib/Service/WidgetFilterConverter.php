<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Service;

use OCA\Tables\AppInfo\Application as AppInfo;
use OCA\Tables\Db\ApplicationNodeRelationMapper;
use OCA\Tables\Db\Column;
use OCA\Tables\Db\ColumnMapper;
use OCA\Tables\Db\ViewMapper;
use OCA\Tables\Errors\BadRequestError;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\MultipleObjectsReturnedException;
use OCP\DB\Exception;

/**
 * The filter of a stat or chart widget is stored as a view stores its filter: groups of
 * conditions by column id, where the conditions of a group all hold and a row matches when
 * one group does. Widgets saved before that, and manifests and application files made before
 * it, hold a flat list of {field, operator, value} that all hold; a manifest names a column by
 * its technical name. This turns either into groups by column id, against the columns of the
 * widget's source, and groups back into the portable shape of a manifest.
 */
class WidgetFilterConverter {
	public function __construct(
		private readonly ApplicationNodeRelationMapper $nodeRelMapper,
		private readonly ColumnMapper $columnMapper,
		private readonly ViewMapper $viewMapper,
	) {
	}

	/**
	 * Whether a filter setting still needs converting: a flat list of {field, ...}, or groups
	 * whose conditions name a column by technical name.
	 */
	public static function needsConversion(mixed $filter): bool {
		if (!is_array($filter) || $filter === []) {
			return false;
		}
		foreach ($filter as $item) {
			if (is_array($item) && array_key_exists('field', $item)) {
				return true;
			}
			if (is_array($item) && array_is_list($item)) {
				foreach ($item as $condition) {
					if (is_array($condition) && array_key_exists('column', $condition) && !array_key_exists('columnId', $condition)) {
						return true;
					}
				}
			}
		}
		return false;
	}

	/**
	 * The columns of a widget's source: every column of its table, or the columns its view shows.
	 *
	 * @return list<Column>
	 * @throws Exception
	 */
	public function columnsOf(int $nodeRelId): array {
		try {
			$relation = $this->nodeRelMapper->findById($nodeRelId);
		} catch (DoesNotExistException|MultipleObjectsReturnedException) {
			return [];
		}
		return $this->columnsOfNode($relation->getNodeType(), $relation->getNodeId());
	}

	/**
	 * The columns of a table, or the columns a view shows.
	 *
	 * @return list<Column>
	 * @throws Exception
	 */
	public function columnsOfNode(int $nodeType, int $nodeId): array {
		try {
			if ($nodeType === AppInfo::NODE_TYPE_VIEW) {
				return array_values($this->columnMapper->findAll(array_values(array_map('intval', $this->viewMapper->find($nodeId)->getColumnsArray()))));
			}
			return array_values($this->columnMapper->findAllByTable($nodeId));
		} catch (DoesNotExistException|MultipleObjectsReturnedException) {
			return [];
		}
	}

	/**
	 * The filter as groups by column id. A flat list becomes one group with the same conditions;
	 * a condition that names its column by technical name gets the column's id.
	 *
	 * @param Column[] $columns the columns of the widget's source
	 * @return list<list<array{columnId: int, operator: string, value: string}>>
	 * @throws BadRequestError when a condition names no column of the source, or its value is a list or an object
	 */
	public static function toGroups(mixed $filter, array $columns): array {
		if (!is_array($filter) || $filter === []) {
			return [];
		}
		$isFlat = array_key_exists('field', (array)($filter[array_key_first($filter)] ?? []));
		$groups = $isFlat ? [$filter] : $filter;
		$result = [];
		foreach ($groups as $group) {
			$conditions = [];
			foreach (is_array($group) ? $group : [] as $condition) {
				if (!is_array($condition)) {
					continue;
				}
				$column = null;
				if (isset($condition['columnId']) && is_int($condition['columnId'])) {
					$columnId = $condition['columnId'];
				} else {
					$name = (string)($condition['field'] ?? $condition['column'] ?? '');
					[$columnId, $column] = self::resolve($name, $columns);
				}
				$operator = (string)($condition['operator'] ?? '');
				if ($operator === '') {
					$column ??= self::byId($columnId, $columns);
					$operator = $column !== null && $column->getType() === Column::TYPE_SELECTION && $column->getSubtype() === 'multi' ? 'contains-item' : 'is-equal';
				}
				$value = $condition['value'] ?? '';
				if (!is_scalar($value)) {
					throw new BadRequestError('The filter on column ' . $columnId . ' compares with a list or an object, which a filter group cannot hold.');
				}
				$conditions[] = ['columnId' => $columnId, 'operator' => $operator, 'value' => (string)$value];
			}
			if ($conditions !== []) {
				$result[] = $conditions;
			}
		}
		return $result;
	}

	/**
	 * Groups by column id in the shape of a manifest: each condition names its column by
	 * technical name, or keeps the id of a meta column. A group with a condition on a column
	 * the manifest does not name is left out whole: without that condition it would match
	 * more rows than it does in the source.
	 *
	 * @param array<int, string> $technicalNames technical names by column id
	 * @return list<list<array{column?: string, columnId?: int, operator: string, value: mixed}>>
	 */
	public static function toPortable(mixed $groups, array $technicalNames): array {
		$result = [];
		foreach (is_array($groups) ? $groups : [] as $group) {
			$conditions = [];
			foreach (is_array($group) ? $group : [] as $condition) {
				if (!is_array($condition) || !is_int($condition['columnId'] ?? null)) {
					continue;
				}
				$columnId = $condition['columnId'];
				if (Column::isValidMetaTypeId($columnId)) {
					$conditions[] = ['columnId' => $columnId, 'operator' => $condition['operator'] ?? 'is-equal', 'value' => $condition['value'] ?? ''];
				} elseif (isset($technicalNames[$columnId])) {
					$conditions[] = ['column' => $technicalNames[$columnId], 'operator' => $condition['operator'] ?? 'is-equal', 'value' => $condition['value'] ?? ''];
				} else {
					$conditions = [];
					break;
				}
			}
			if ($conditions !== []) {
				$result[] = $conditions;
			}
		}
		return $result;
	}

	/**
	 * @param Column[] $columns
	 * @return array{0: int, 1: ?Column}
	 * @throws BadRequestError
	 */
	private static function resolve(string $name, array $columns): array {
		if (isset(RowQueryResolver::META_FIELDS[$name])) {
			return [RowQueryResolver::META_FIELDS[$name], null];
		}
		foreach ($columns as $column) {
			if ($column->getTechnicalName() === $name || (string)$column->getId() === $name) {
				return [$column->getId(), $column];
			}
		}
		throw new BadRequestError('The filter names ' . $name . ', which is not a column of the widget\'s table or view.');
	}

	/**
	 * @param Column[] $columns
	 */
	private static function byId(int $columnId, array $columns): ?Column {
		foreach ($columns as $column) {
			if ($column->getId() === $columnId) {
				return $column;
			}
		}
		return null;
	}
}
