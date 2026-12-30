<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Service;

use OCA\Tables\Db\Column;
use OCA\Tables\Db\Row2;
use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Errors\InternalError;
use OCA\Tables\Errors\NotFoundError;
use OCA\Tables\Errors\PermissionError;
use OCA\Tables\Model\RowListQuery;
use OCP\IUserManager;

/**
 * One number over the rows of a table or view that a user may read: how many rows match,
 * or the sum, average, lowest or highest value of one column over them. The view's own
 * filter always applies, so a view source never counts rows outside it.
 */
class AggregateService {
	public const COUNT = 'count';
	public const SUM = 'sum';
	public const AVG = 'avg';
	public const MIN = 'min';
	public const MAX = 'max';
	public const AGGREGATES = [self::COUNT, self::SUM, self::AVG, self::MIN, self::MAX];

	/** The most rows a value over a column reads. */
	public const MAX_ROWS = 10000;

	public const BUCKETS = ['day', 'week', 'month', 'year'];
	public const MAX_GROUP_BY = 2;
	/** The most groups a grouped value returns. */
	public const MAX_GROUPS = 500;

	public function __construct(
		private readonly RowService $rowService,
		private readonly ColumnService $columnService,
		private readonly RowQueryResolver $rowQueryResolver,
		private readonly IUserManager $userManager,
		private readonly RelationService $relationService,
	) {
	}

	/**
	 * The value per group of rows: rows grouped by one or two fields, the first of which may be
	 * a date put in buckets of a day, week, month or year for a timeseries. A group is keyed by
	 * the values as stored; an empty cell is a group of its own with a null key. Each key comes
	 * with a label to show: the option label of a selection, the display name of a user or group,
	 * the bucket or the value itself otherwise.
	 *
	 * @param list<string> $groupBy technical names, column ids or meta fields
	 * @return array{aggregate: string, field: ?string, groupBy: list<string>, bucket: ?string, groups: list<array{keys: list<?string>, labels: list<?string>, value: int|float|null}>, rows: int}
	 * @throws BadRequestError
	 * @throws InternalError
	 * @throws NotFoundError
	 * @throws PermissionError
	 */
	public function grouped(RowListQuery $query, ?int $tableId, ?int $viewId, string $userId, string $aggregate, ?string $field, array $groupBy, ?string $bucket): array {
		if (!in_array($aggregate, self::AGGREGATES, true)) {
			throw new BadRequestError('aggregate must be one of: ' . implode(', ', self::AGGREGATES) . '.');
		}
		$field = $field === null || trim($field) === '' ? null : trim($field);
		if ($aggregate !== self::COUNT && $field === null) {
			throw new BadRequestError('The ' . $aggregate . ' aggregate needs a field.');
		}
		$groupBy = array_values(array_filter(array_map('trim', $groupBy), static fn (string $name): bool => $name !== ''));
		if ($groupBy === [] || count($groupBy) > self::MAX_GROUP_BY) {
			throw new BadRequestError('groupBy names one or ' . self::MAX_GROUP_BY . ' fields.');
		}
		if ($bucket !== null && !in_array($bucket, self::BUCKETS, true)) {
			throw new BadRequestError('bucket must be one of: ' . implode(', ', self::BUCKETS) . '.');
		}

		$columns = $viewId !== null ? $this->columnService->findAllByView($viewId, $userId) : $this->columnService->findAllByTable((int)$tableId, $userId);
		$groupIds = array_map(fn (string $name): int => $this->rowQueryResolver->resolveField($name, $columns), $groupBy);
		$columnsById = [];
		foreach ($columns as $column) {
			$columnsById[$column->getId()] = $column;
		}
		$fieldId = $field === null ? null : $this->rowQueryResolver->resolveField($field, $columns);
		if ($fieldId !== null && $aggregate !== self::COUNT) {
			self::assertNumberField($aggregate, $field, $fieldId, $columnsById);
		}
		$fields = array_values(array_filter([...$groupBy, $field], static fn (?string $name): bool => $name !== null));

		/** @var array<string, array{keys: list<?string>, labels: list<?string>, values: list<float>, count: int}> $groups */
		$groups = [];
		$offset = 0;
		do {
			$found = $this->rowService->findPage($this->page($query, $fields, RowListQuery::MAX_LIMIT, $offset), $tableId, $viewId, $userId);
			if ($found['total'] > self::MAX_ROWS) {
				throw new BadRequestError('A grouped ' . $aggregate . ' reads at most ' . self::MAX_ROWS . ' rows; narrow the filter.');
			}
			foreach ($found['rows'] as $row) {
				$cells = [];
				foreach ($row->getData() ?? [] as $cell) {
					$cells[$cell['columnId']] = $cell['value'] ?? null;
				}
				$keys = [];
				$values = [];
				foreach ($groupIds as $position => $columnId) {
					$value = self::fieldValue($row, $columnId, $cells);
					$key = self::stringKey($value);
					$isBucket = $position === 0 && $bucket !== null && $key !== null;
					$keys[] = $isBucket ? self::bucket($key, $bucket) : $key;
					$values[] = $isBucket ? null : $value;
				}
				$hash = json_encode($keys);
				if (!isset($groups[$hash])) {
					if (count($groups) >= self::MAX_GROUPS) {
						throw new BadRequestError('A grouped value returns at most ' . self::MAX_GROUPS . ' groups.');
					}
					$labels = [];
					foreach ($keys as $position => $key) {
						$labels[] = $key === null || $values[$position] === null ? $key : $this->label($groupIds[$position], $columnsById[$groupIds[$position]] ?? null, $values[$position], $key);
					}
					$groups[$hash] = ['keys' => $keys, 'labels' => $labels, 'values' => [], 'count' => 0];
				}
				$groups[$hash]['count']++;
				$value = $fieldId === null ? null : ($cells[$fieldId] ?? null);
				if (is_int($value) || is_float($value) || (is_string($value) && is_numeric($value))) {
					$groups[$hash]['values'][] = (float)$value;
				}
			}
			$offset += RowListQuery::MAX_LIMIT;
		} while ($offset < $found['total']);

		ksort($groups);
		return [
			'aggregate' => $aggregate,
			'field' => $field,
			'groupBy' => $groupBy,
			'bucket' => $bucket,
			'groups' => array_values(array_map(static fn (array $group): array => [
				'keys' => $group['keys'],
				'labels' => $group['labels'],
				'value' => $aggregate === self::COUNT ? $group['count'] : self::reduce($aggregate, $group['values']),
			], $groups)),
			'rows' => $found['total'],
		];
	}

	/**
	 * @param array<int, mixed> $cells
	 */
	private static function fieldValue(Row2 $row, int $columnId, array $cells): mixed {
		return match ($columnId) {
			Column::TYPE_META_ID => $row->getId(),
			Column::TYPE_META_CREATED_BY => $row->getCreatedBy(),
			Column::TYPE_META_UPDATED_BY => $row->getLastEditBy(),
			Column::TYPE_META_CREATED_AT => $row->getCreatedAt(),
			Column::TYPE_META_UPDATED_AT => $row->getLastEditAt(),
			default => $cells[$columnId] ?? null,
		};
	}

	/**
	 * What a group key reads as: the option labels of a selection, the display names of a
	 * usergroup cell or of the user who created or last edited the row, the key otherwise.
	 */
	private function label(int $columnId, ?Column $column, mixed $value, string $key): string {
		if ($columnId === Column::TYPE_META_CREATED_BY || $columnId === Column::TYPE_META_UPDATED_BY) {
			return $this->userManager->getDisplayName($key) ?? $key;
		}
		if ($column === null) {
			return $key;
		}
		if ($column->getType() === Column::TYPE_SELECTION && $column->getSubtype() !== Column::SUBTYPE_SELECTION_CHECK) {
			$optionLabels = [];
			foreach ($column->getSelectionOptionsCollection() as $option) {
				$optionLabels[$option->key()] = $option->label();
			}
			$ids = is_array($value) ? $value : [$value];
			$labels = array_map(static fn (mixed $id): string => is_numeric($id) ? ($optionLabels[(int)$id] ?? (string)$id) : (is_scalar($id) ? (string)$id : ''), $ids);
			return implode(', ', $labels);
		}
		if ($column->getType() === Column::TYPE_RELATION) {
			// a relation cell holds the id of the row it points at; show that row's label
			$targets = $this->relationService->getRelationData($column);
			$ids = is_array($value) ? $value : [$value];
			$labels = array_map(static fn (mixed $id): string => is_numeric($id) ? ($targets[(int)$id]['label'] ?? (string)$id) : (is_scalar($id) ? (string)$id : ''), $ids);
			return implode(', ', $labels);
		}
		if ($column->getType() === Column::TYPE_USERGROUP && is_array($value)) {
			$names = [];
			foreach ($value as $entry) {
				if (is_array($entry) && isset($entry['id'])) {
					$names[] = (string)($entry['displayName'] ?? $entry['id']);
				}
			}
			return $names === [] ? $key : implode(', ', $names);
		}
		return $key;
	}

	private static function stringKey(mixed $value): ?string {
		if ($value === null || $value === '' || $value === []) {
			return null;
		}
		if (is_scalar($value)) {
			return is_bool($value) ? ($value ? 'true' : 'false') : (string)$value;
		}
		return json_encode($value) ?: null;
	}

	/**
	 * The bucket a date falls in: 2026-12-18 for a day, 2026-W51 for a week, 2026-12 for a
	 * month and 2026 for a year. A value that is no date stays as it is.
	 */
	public static function bucket(string $date, string $bucket): string {
		$time = strtotime($date);
		if ($time === false) {
			return $date;
		}
		return match ($bucket) {
			'day' => gmdate('Y-m-d', $time),
			'week' => gmdate('o-\\WW', $time),
			'month' => gmdate('Y-m', $time),
			default => gmdate('Y', $time),
		};
	}

	/**
	 * @param RowListQuery $query filters and search as for the rows listing; its fields, sort and page are ignored
	 * @param string|null $field technical name or column id, required for every aggregate but count
	 * @return array{aggregate: string, field: ?string, value: int|float|null, rows: int, format: ?array{prefix: string, suffix: string, decimals: ?int}}
	 * @throws BadRequestError
	 * @throws InternalError
	 * @throws NotFoundError
	 * @throws PermissionError
	 */
	public function value(RowListQuery $query, ?int $tableId, ?int $viewId, string $userId, string $aggregate, ?string $field): array {
		if (!in_array($aggregate, self::AGGREGATES, true)) {
			throw new BadRequestError('aggregate must be one of: ' . implode(', ', self::AGGREGATES) . '.');
		}
		$field = $field === null || trim($field) === '' ? null : trim($field);
		if ($aggregate === self::COUNT) {
			$found = $this->rowService->findPage($this->page($query, [], 1, 0), $tableId, $viewId, $userId);
			return ['aggregate' => $aggregate, 'field' => $field, 'value' => $found['total'], 'rows' => $found['total'], 'format' => null];
		}
		if ($field === null) {
			throw new BadRequestError('The ' . $aggregate . ' aggregate needs a field.');
		}
		$columns = $viewId !== null ? $this->columnService->findAllByView($viewId, $userId) : $this->columnService->findAllByTable((int)$tableId, $userId);
		$columnsById = [];
		foreach ($columns as $column) {
			$columnsById[$column->getId()] = $column;
		}
		$fieldId = $this->rowQueryResolver->resolveField($field, $columns);
		self::assertNumberField($aggregate, $field, $fieldId, $columnsById);

		$values = [];
		$offset = 0;
		do {
			$found = $this->rowService->findPage($this->page($query, [$field], RowListQuery::MAX_LIMIT, $offset), $tableId, $viewId, $userId);
			if ($found['total'] > self::MAX_ROWS) {
				throw new BadRequestError('A ' . $aggregate . ' reads at most ' . self::MAX_ROWS . ' rows; narrow the filter.');
			}
			foreach ($found['rows'] as $row) {
				foreach ($row->getData() ?? [] as $cell) {
					if (is_int($cell['value'] ?? null) || is_float($cell['value'] ?? null) || (is_string($cell['value'] ?? null) && is_numeric($cell['value']))) {
						$values[] = (float)$cell['value'];
					}
				}
			}
			$offset += RowListQuery::MAX_LIMIT;
		} while ($offset < $found['total']);

		return [
			'aggregate' => $aggregate,
			'field' => $field,
			'value' => self::reduce($aggregate, $values),
			'rows' => $found['total'],
			'format' => isset($columnsById[$fieldId]) ? self::format($columnsById[$fieldId]) : null,
		];
	}

	/**
	 * Every calculation but count reads numbers: the field is a number column or the row id.
	 *
	 * @param array<int, Column> $columnsById
	 * @throws BadRequestError
	 */
	private static function assertNumberField(string $aggregate, string $field, int $fieldId, array $columnsById): void {
		if ($fieldId === Column::TYPE_META_ID || ($columnsById[$fieldId] ?? null)?->getType() === Column::TYPE_NUMBER) {
			return;
		}
		throw new BadRequestError('The ' . $aggregate . ' aggregate needs a number column; ' . $field . ' is not one.');
	}

	/**
	 * The prefix, suffix and decimals a number column shows its values with; null for any other column.
	 *
	 * @return ?array{prefix: string, suffix: string, decimals: ?int}
	 */
	public static function format(Column $column): ?array {
		if ($column->getType() !== Column::TYPE_NUMBER) {
			return null;
		}
		return [
			'prefix' => (string)$column->getNumberPrefix(),
			'suffix' => (string)$column->getNumberSuffix(),
			'decimals' => $column->getNumberDecimals(),
		];
	}

	/**
	 * @param list<float> $values
	 */
	public static function reduce(string $aggregate, array $values): int|float|null {
		if ($aggregate === self::COUNT) {
			return count($values);
		}
		if ($values === []) {
			return $aggregate === self::SUM ? 0 : null;
		}
		return match ($aggregate) {
			self::SUM => array_sum($values),
			self::AVG => array_sum($values) / count($values),
			self::MIN => min($values),
			self::MAX => max($values),
			default => null,
		};
	}

	/**
	 * @param list<string> $fields
	 */
	private function page(RowListQuery $query, array $fields, int $limit, int $offset): RowListQuery {
		return new RowListQuery($limit, $offset, [], $query->search, $fields, $query->filters, filterGroups: $query->filterGroups);
	}
}
