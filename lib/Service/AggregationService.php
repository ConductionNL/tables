<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Service;

use OCA\Tables\Constants\AggregateOrder;
use OCA\Tables\Constants\UsergroupType;
use OCA\Tables\Db\Column;
use OCA\Tables\Db\RowAggregateMapper;
use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Errors\InternalError;
use OCA\Tables\Errors\NotFoundError;
use OCA\Tables\Errors\PermissionError;
use OCA\Tables\Helper\CircleHelper;
use OCA\Tables\Helper\GroupHelper;
use OCA\Tables\Helper\UserHelper;
use OCA\Tables\Model\AggregateKey;
use OCA\Tables\Model\AggregateTarget;
use OCA\Tables\Model\RowListQuery;
use Psr\Log\LoggerInterface;

/**
 * Counts, sums and compares the values of the rows of a table or view in the database, in
 * total or per group of a column's values. The rows are those the rows listing returns for
 * the same filter and search.
 *
 * A row counts in the group of each value it holds, so on a column with several values per
 * row the groups can hold more rows than there are. A row without a value has the default of
 * a text line, selection or number column, as the filter of the rows listing reads it; without
 * a default it is in the group null.
 *
 * @psalm-import-type ColumnAggregate from RowAggregateMapper
 * @psalm-import-type AggregateGroup from RowAggregateMapper
 * @psalm-type AggregateValue = array{rows: int, columns: array<int, ColumnAggregate>}
 * @psalm-type GroupValue = array{key: ?string, label: ?string, type: ?string, rows: int, columns: array<int, ColumnAggregate>}
 */
class AggregationService {
	public const DEFAULT_GROUPS = 100;
	public const MAX_GROUPS = 1000;
	private const USERGROUP_TYPES = [UsergroupType::USER => 'user', UsergroupType::GROUP => 'group', UsergroupType::CIRCLE => 'team'];

	public function __construct(
		private readonly RowService $rowService,
		private readonly RowAggregateMapper $aggregateMapper,
		private readonly UserHelper $userHelper,
		private readonly GroupHelper $groupHelper,
		private readonly CircleHelper $circleHelper,
		private readonly LoggerInterface $logger,
	) {
	}

	/**
	 * The rows of the table or view that the rows listing returns for the filter and search,
	 * after checking that the user can read them.
	 *
	 * @param mixed $filter as the filter parameter of the rows listing
	 * @throws BadRequestError
	 * @throws InternalError
	 * @throws NotFoundError
	 * @throws PermissionError
	 */
	public function resolveTarget(?int $tableId, ?int $viewId, mixed $filter, ?string $search, string $userId): AggregateTarget {
		try {
			$query = RowListQuery::createFromRequest(null, null, null, null, $search, null, $filter);
		} catch (\InvalidArgumentException $e) {
			throw new BadRequestError($e->getMessage());
		}
		$listing = $this->rowService->resolveListing($query, $tableId, $viewId, $userId);
		$columns = [];
		foreach ($listing['columns'] as $column) {
			$columns[$column->getId()] = $column;
		}
		return new AggregateTarget(
			$listing['tableId'],
			$columns,
			$listing['criteria']['filter'],
			$listing['filterUserId'],
			$listing['criteria']['matchesNothing'],
			$userId,
			$listing['criteria']['search'],
		);
	}

	/**
	 * @param Column[] $measureColumns columns of the target
	 * @return AggregateValue
	 * @throws InternalError
	 * @throws \InvalidArgumentException for a column the user does not see in the target
	 */
	public function value(AggregateTarget $target, array $measureColumns): array {
		$measureColumns = $this->targetColumns($target, $measureColumns);
		if ($target->matchesNothing) {
			return ['rows' => 0, 'columns' => $this->emptyColumns($measureColumns)];
		}
		$group = $this->aggregate($target, $measureColumns)[0];
		return ['rows' => $group['rows'], 'columns' => $group['columns']];
	}

	/**
	 * The groups of the values of a column, with the group null for rows without a value
	 * unless only values are wanted.
	 *
	 * @param Column[] $measureColumns columns of the target
	 * @return list<GroupValue>
	 * @throws BadRequestError
	 * @throws InternalError
	 * @throws \InvalidArgumentException for a column the user does not see in the target
	 */
	public function grouped(AggregateTarget $target, Column $groupColumn, array $measureColumns, AggregateOrder $order, int $limit, bool $onlyValues = false): array {
		$groupColumn = $target->column($groupColumn->getId());
		$measureColumns = $this->targetColumns($target, $measureColumns);
		if ($limit < 1 || $limit > self::MAX_GROUPS) {
			throw new BadRequestError(sprintf('limit must be between 1 and %d.', self::MAX_GROUPS));
		}
		if ($target->matchesNothing) {
			return [];
		}

		if ($groupColumn->getType() === Column::TYPE_SELECTION) {
			$groups = $this->selectionGroups($target, $groupColumn, $measureColumns, $order);
		} else {
			// one more, in case the group null is left out
			$found = $this->aggregate($target, $measureColumns, AggregateKey::ofColumn($groupColumn), $order, $limit + 1);
			$groups = $this->labelGroups($groupColumn, $found, $target->userId);
		}
		if ($onlyValues) {
			$groups = array_values(array_filter($groups, static fn (array $group): bool => $group['key'] !== null));
		}
		return array_slice($groups, 0, $limit);
	}

	/**
	 * The columns as the target has them, so that only columns the user sees are read.
	 *
	 * @param Column[] $columns
	 * @return list<Column>
	 * @throws \InvalidArgumentException for a column the user does not see in the target
	 */
	private function targetColumns(AggregateTarget $target, array $columns): array {
		return array_values(array_map(static fn (Column $column): Column => $target->column($column->getId()), $columns));
	}

	/**
	 * @param Column[] $measureColumns
	 * @return list<AggregateGroup>
	 * @throws InternalError
	 */
	private function aggregate(AggregateTarget $target, array $measureColumns, ?AggregateKey $key = null, ?AggregateOrder $order = null, ?int $limit = null): array {
		return $this->aggregateMapper->aggregate(
			$target->tableId,
			array_keys($target->columns),
			$target->filter,
			$target->search,
			$target->filterUserId,
			$measureColumns,
			$key,
			$order,
			$limit,
		);
	}

	/**
	 * Selections are grouped per option, in the order of the options: a selection of
	 * several options is stored as a list, whose combinations are counted in the database
	 * and added up per option here.
	 *
	 * @param Column[] $measureColumns
	 * @return list<GroupValue>
	 * @throws InternalError
	 */
	private function selectionGroups(AggregateTarget $target, Column $groupColumn, array $measureColumns, AggregateOrder $order): array {
		$labels = [];
		$positions = [];
		foreach ($groupColumn->getSelectionOptionsArray() ?? [] as $position => $option) {
			$labels[(string)$option['id']] = (string)$option['label'];
			$positions[(string)$option['id']] = $position;
		}

		$groups = [];
		$keys = [];
		foreach ($this->aggregate($target, $measureColumns, AggregateKey::ofColumn($groupColumn)) as $found) {
			$partial = ['rows' => $found['rows'], 'columns' => $found['columns']];
			foreach ($this->selectionKeys($groupColumn, $found['key'][0]) as $key) {
				$index = $key ?? '';
				$groups[$index] = isset($groups[$index]) ? $this->mergePartials($groups[$index], $partial, $measureColumns) : $partial;
				$keys[$index] = $key;
			}
		}

		$result = [];
		foreach ($groups as $index => $group) {
			$key = $keys[$index];
			$result[] = [
				'key' => $key,
				'label' => $key === null ? null : ($labels[$key] ?? null),
				'type' => null,
				'rows' => $group['rows'],
				'columns' => $group['columns'],
			];
		}
		$position = static fn (?string $key): int => $key === null ? PHP_INT_MAX : ($positions[$key] ?? PHP_INT_MAX - 1);
		usort($result, static function (array $a, array $b) use ($order, $position): int {
			if (($a['key'] === null) !== ($b['key'] === null)) {
				return $a['key'] === null ? 1 : -1;
			}
			$byValue = $position($a['key']) <=> $position($b['key']) ?: strcmp((string)$a['key'], (string)$b['key']);
			if ($order->isByCount()) {
				$byCount = $a['rows'] <=> $b['rows'];
				return ($order->isDescending() ? -$byCount : $byCount) ?: $byValue;
			}
			return $order->isDescending() ? -$byValue : $byValue;
		});
		return $result;
	}

	/**
	 * The options a stored selection holds: the option id, the list of option ids of a
	 * selection of several options, or true or false for a checkbox.
	 *
	 * @return list<?string>
	 */
	private function selectionKeys(Column $column, ?string $stored): array {
		if ($stored === null) {
			return [null];
		}
		if ($column->getSubtype() === Column::SUBTYPE_SELECTION_CHECK) {
			return [json_decode($stored) === 'true' ? 'true' : 'false'];
		}
		if ($column->getSubtype() !== 'multi') {
			return [$stored];
		}
		$optionIds = json_decode($stored, true);
		if (!is_array($optionIds) || $optionIds === []) {
			return [null];
		}
		return array_values(array_unique(array_map(static fn (mixed $optionId): string => (string)$optionId, $optionIds)));
	}

	/**
	 * The groups with the names of the users, groups and teams of a usergroup column, as the
	 * user who reads them sees them.
	 *
	 * @param list<AggregateGroup> $found
	 * @return list<GroupValue>
	 */
	private function labelGroups(Column $groupColumn, array $found, string $userId): array {
		$groups = [];
		foreach ($found as $group) {
			$key = $group['key'][0];
			$label = null;
			$type = null;
			if ($key !== null && $groupColumn->getType() === Column::TYPE_USERGROUP) {
				$typeId = (int)$group['key'][1];
				$type = self::USERGROUP_TYPES[$typeId] ?? null;
				$label = match ($typeId) {
					UsergroupType::USER => $this->userHelper->getUserDisplayName($key),
					UsergroupType::GROUP => $this->groupHelper->getGroupDisplayName($key),
					UsergroupType::CIRCLE => $this->circleHelper->getCircleDisplayName($key, $userId),
					default => $key,
				};
			}
			$groups[] = ['key' => $key, 'label' => $label, 'type' => $type, 'rows' => $group['rows'], 'columns' => $group['columns']];
		}
		return $groups;
	}

	/**
	 * Adds up the counts and sums of two parts of a group, and keeps the lowest minimum and
	 * the highest maximum.
	 *
	 * @param AggregateValue $group
	 * @param AggregateValue $part
	 * @param Column[] $measureColumns
	 * @return AggregateValue
	 */
	private function mergePartials(array $group, array $part, array $measureColumns): array {
		$group['rows'] += $part['rows'];
		foreach ($measureColumns as $column) {
			$columnId = $column->getId();
			$isNumber = $column->getStorageType() === Column::TYPE_NUMBER;
			$into = $group['columns'][$columnId];
			$add = $part['columns'][$columnId];
			$group['columns'][$columnId] = [
				'count' => $into['count'] + $add['count'],
				'sum' => $into['sum'] === null && $add['sum'] === null ? null : (float)$into['sum'] + (float)$add['sum'],
				'min' => $this->extreme($into['min'], $add['min'], $isNumber, -1),
				'max' => $this->extreme($into['max'], $add['max'], $isNumber, 1),
			];
		}
		return $group;
	}

	/**
	 * The lower (-1) or higher (1) of two stored values, compared as numbers or as text.
	 */
	private function extreme(?string $a, ?string $b, bool $isNumber, int $direction): ?string {
		if ($a === null || $b === null) {
			return $a ?? $b;
		}
		$comparison = $isNumber ? (float)$a <=> (float)$b : strcmp($a, $b);
		return $comparison * $direction >= 0 ? $a : $b;
	}

	/**
	 * @param Column[] $measureColumns
	 * @return array<int, ColumnAggregate>
	 */
	private function emptyColumns(array $measureColumns): array {
		$columns = [];
		foreach ($measureColumns as $column) {
			$columns[$column->getId()] = ['count' => 0, 'sum' => null, 'min' => null, 'max' => null];
		}
		return $columns;
	}
}
