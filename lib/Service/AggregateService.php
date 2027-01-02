<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Service;

use DateTimeImmutable;
use DateTimeZone;
use OCA\Tables\Constants\AggregateOrder;
use OCA\Tables\Db\Column;
use OCA\Tables\Db\Row2;
use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Errors\InternalError;
use OCA\Tables\Errors\NotFoundError;
use OCA\Tables\Errors\PermissionError;
use OCA\Tables\Helper\InstanceTimezone;
use OCA\Tables\Model\AggregateTarget;
use OCA\Tables\Model\RowListQuery;
use OCP\IUserManager;

/**
 * One number over the rows of a table or view that a user may read: how many rows match,
 * or the sum, average, lowest or highest value of one column over them, once or per group
 * of rows. It reads through AggregationService, so it selects the same rows as the rows
 * listing, and the view's own filter always applies.
 */
class AggregateService {
	public const COUNT = 'count';
	public const SUM = 'sum';
	public const AVG = 'avg';
	public const MIN = 'min';
	public const MAX = 'max';
	public const AGGREGATES = [self::COUNT, self::SUM, self::AVG, self::MIN, self::MAX];

	/** The most rows a value over two grouping fields reads. */
	public const MAX_ROWS = 10000;

	public const BUCKETS = ['day', 'week', 'month', 'year'];
	public const MAX_GROUP_BY = 2;
	/** The most groups a grouped value returns. */
	public const MAX_GROUPS = 500;

	public function __construct(
		private readonly AggregationService $aggregationService,
		private readonly RowService $rowService,
		private readonly RowQueryResolver $rowQueryResolver,
		private readonly IUserManager $userManager,
		private readonly RelationService $relationService,
		private readonly InstanceTimezone $instanceTimezone,
	) {
	}

	/**
	 * @param mixed $filter as the filter parameter of the rows listing
	 * @param string|null $field technical name or column id, required for every aggregate but count
	 * @param mixed $filterGroups as the filterGroups parameter of the rows listing
	 * @return array{aggregate: string, field: ?string, value: int|float|null, rows: int, format: ?array{prefix: string, suffix: string, decimals: ?int}}
	 * @throws BadRequestError
	 * @throws InternalError
	 * @throws NotFoundError
	 * @throws PermissionError
	 */
	public function value(?int $tableId, ?int $viewId, mixed $filter, ?string $search, string $userId, string $aggregate, ?string $field, mixed $filterGroups = null): array {
		if (!in_array($aggregate, self::AGGREGATES, true)) {
			throw new BadRequestError('aggregate must be one of: ' . implode(', ', self::AGGREGATES) . '.');
		}
		$field = $field === null || trim($field) === '' ? null : trim($field);
		if ($aggregate !== self::COUNT && $field === null) {
			throw new BadRequestError('The ' . $aggregate . ' aggregate needs a field.');
		}

		$target = $this->aggregationService->resolveTarget($tableId, $viewId, $filter, $search, $userId, $filterGroups);
		if ($aggregate === self::COUNT) {
			$rows = $this->aggregationService->value($target, [])['rows'];
			return ['aggregate' => $aggregate, 'field' => $field, 'value' => $rows, 'rows' => $rows, 'format' => null];
		}

		$column = self::findColumn($target, (string)$field);
		self::assertNumberColumn($aggregate, (string)$field, $column);
		$result = $this->aggregationService->value($target, [$column]);
		$measured = $result['columns'][$column->getId()] ?? ['count' => 0, 'sum' => null, 'min' => null, 'max' => null];
		return [
			'aggregate' => $aggregate,
			'field' => $field,
			'value' => self::pick($aggregate, $measured),
			'rows' => $result['rows'],
			'format' => self::format($column),
		];
	}

	/**
	 * The value per group of rows: rows grouped by one or two fields, the first of which may be
	 * a date put in buckets of a day, week, month or year for a timeseries. A group is keyed by
	 * the values as stored; an empty cell is a group of its own with a null key. Each key comes
	 * with a label to show: the option label of a selection, the display name of a user or group,
	 * the bucket or the value itself otherwise.
	 *
	 * One field of the table, or a date with a bucket, is grouped by AggregationService. Two
	 * fields, or a meta field such as createdBy, are grouped over the rows read through the
	 * rows listing, because AggregationService has no group over two keys yet.
	 *
	 * @param mixed $filter as the filter parameter of the rows listing
	 * @param list<string> $groupBy technical names, column ids or meta fields
	 * @param mixed $filterGroups as the filterGroups parameter of the rows listing
	 * @return array{aggregate: string, field: ?string, groupBy: list<string>, bucket: ?string, groups: list<array{keys: list<?string>, labels: list<?string>, value: int|float|null}>, rows: int}
	 * @throws BadRequestError
	 * @throws InternalError
	 * @throws NotFoundError
	 * @throws PermissionError
	 */
	public function grouped(?int $tableId, ?int $viewId, mixed $filter, ?string $search, string $userId, string $aggregate, ?string $field, array $groupBy, ?string $bucket, mixed $filterGroups = null): array {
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

		$target = $this->aggregationService->resolveTarget($tableId, $viewId, $filter, $search, $userId, $filterGroups);
		$columns = array_values($target->columns);
		$groupIds = array_map(fn (string $name): int => $this->rowQueryResolver->resolveField($name, $columns), $groupBy);
		$measured = $field === null ? null : self::findColumn($target, $field);
		if ($measured !== null && $aggregate !== self::COUNT) {
			self::assertNumberColumn($aggregate, (string)$field, $measured);
		}
		$result = ['aggregate' => $aggregate, 'field' => $field, 'groupBy' => $groupBy, 'bucket' => $bucket];

		if (count($groupIds) === 1) {
			$groupId = $groupIds[0];
			if ($bucket !== null && ($groupId === Column::TYPE_META_CREATED_AT || $groupId === Column::TYPE_META_UPDATED_AT
				|| (isset($target->columns[$groupId]) && $target->columns[$groupId]->getType() === Column::TYPE_DATETIME))) {
				return $result + $this->timeseriesGroups($target, $groupId, $bucket, $aggregate, $measured);
			}
			if ($bucket === null && isset($target->columns[$groupId])) {
				return $result + $this->columnGroups($target, $target->columns[$groupId], $aggregate, $measured);
			}
		}

		try {
			$query = RowListQuery::createFromRequest(null, null, null, null, $search, null, $filter, null, $filterGroups);
		} catch (\InvalidArgumentException $e) {
			throw new BadRequestError($e->getMessage());
		}
		return $result + $this->rowGroups($query, $tableId, $viewId, $userId, $target, $groupIds, $groupBy, $bucket, $aggregate, $field, $measured);
	}

	/**
	 * @return array{groups: list<array{keys: list<?string>, labels: list<?string>, value: int|float|null}>, rows: int}
	 * @throws BadRequestError
	 * @throws InternalError
	 */
	private function columnGroups(AggregateTarget $target, Column $groupColumn, string $aggregate, ?Column $measured): array {
		$measureColumns = $measured === null ? [] : [$measured];
		$found = $this->aggregationService->grouped($target, $groupColumn, $measureColumns, AggregateOrder::VALUE_ASC, self::MAX_GROUPS);
		$groups = [];
		$rows = 0;
		foreach ($found as $group) {
			$rows += $group['rows'];
			$groups[] = [
				'keys' => [$group['key']],
				'labels' => [$group['key'] === null ? null : ($group['label'] ?? $group['key'])],
				'value' => self::groupValue($aggregate, $group['rows'], $group['columns'], $measured),
			];
		}
		return ['groups' => $groups, 'rows' => $rows];
	}

	/**
	 * The periods from the first to the last one with rows, empty periods between them
	 * included, counted in the user's timezone. A key is the bucket as 2026-12-18, 2026-W51,
	 * 2026-12 or 2026.
	 *
	 * @return array{groups: list<array{keys: list<?string>, labels: list<?string>, value: int|float|null}>, rows: int}
	 * @throws BadRequestError
	 * @throws InternalError
	 */
	private function timeseriesGroups(AggregateTarget $target, int $groupId, string $bucket, string $aggregate, ?Column $measured): array {
		$measureColumns = $measured === null ? [] : [$measured];
		$time = $groupId < 0 ? $groupId : $target->columns[$groupId];
		$timezone = $this->aggregationService->timezoneFor($target->userId, null);
		/** @var 'DAY'|'WEEK'|'MONTH'|'YEAR' $interval */
		$interval = strtoupper($bucket);
		$found = $this->aggregationService->timeseries($target, $time, $interval, $timezone, null, null, $measureColumns);
		if (count($found) > self::MAX_GROUPS) {
			throw new BadRequestError('A grouped value returns at most ' . self::MAX_GROUPS . ' groups.');
		}
		$groups = [];
		$rows = 0;
		foreach ($found as $period) {
			$rows += $period['rows'];
			$key = self::bucket($period['start'], $bucket);
			$groups[] = [
				'keys' => [$key],
				'labels' => [$key],
				'value' => self::groupValue($aggregate, $period['rows'], $period['columns'], $measured),
			];
		}
		return ['groups' => $groups, 'rows' => $rows];
	}

	/**
	 * @param array<int, array{count: int, sum: ?float, min: ?string, max: ?string}> $columns
	 */
	private static function groupValue(string $aggregate, int $rows, array $columns, ?Column $measured): int|float|null {
		if ($aggregate === self::COUNT || $measured === null) {
			return $rows;
		}
		return self::pick($aggregate, $columns[$measured->getId()] ?? ['count' => 0, 'sum' => null, 'min' => null, 'max' => null]);
	}

	/**
	 * Groups over two fields, or over a meta field, from the rows themselves.
	 *
	 * @param list<int> $groupIds
	 * @param list<string> $groupBy
	 * @return array{groups: list<array{keys: list<?string>, labels: list<?string>, value: int|float|null}>, rows: int}
	 * @throws BadRequestError
	 * @throws InternalError
	 * @throws NotFoundError
	 * @throws PermissionError
	 */
	private function rowGroups(RowListQuery $query, ?int $tableId, ?int $viewId, string $userId, AggregateTarget $target, array $groupIds, array $groupBy, ?string $bucket, string $aggregate, ?string $field, ?Column $measured): array {
		$columnsById = $target->columns;
		$fieldId = $measured?->getId();
		$fields = array_values(array_filter([...$groupBy, $field], static fn (?string $name): bool => $name !== null));

		/** @var array<string, array{keys: list<?string>, labels: list<?string>, values: list<float>, count: int}> $groups */
		$groups = [];
		$offset = 0;
		// a bucket is the period in the user's timezone, as a timeseries counts it
		$zones = $bucket === null ? [] : $this->bucketZones($groupIds[0], $columnsById[$groupIds[0]] ?? null, $userId);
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
					$keys[] = $isBucket ? self::bucket($key, $bucket, ...$zones) : $key;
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

		uasort($groups, static fn (array $a, array $b): int => self::compareKeys($a['keys'], $b['keys']));
		return [
			'groups' => array_values(array_map(static fn (array $group): array => [
				'keys' => $group['keys'],
				'labels' => $group['labels'],
				'value' => $aggregate === self::COUNT ? $group['count'] : self::reduce($aggregate, $group['values']),
			], $groups)),
			'rows' => $found['total'],
		];
	}

	/**
	 * The timezone a date field is stored in and the one its buckets are counted in: none for a
	 * date without a time, the instance's for a date and time column, UTC for createdAt and
	 * updatedAt, each counted in the user's timezone.
	 *
	 * @return list<DateTimeZone> empty, or the stored and the user's timezone
	 * @throws BadRequestError
	 */
	private function bucketZones(int $columnId, ?Column $column, string $userId): array {
		if ($column !== null && $column->getSubtype() === Column::SUBTYPE_DATETIME_DATE) {
			return [];
		}
		$stored = $columnId < 0 ? new DateTimeZone('UTC') : $this->instanceTimezone->get();
		return [$stored, $this->aggregationService->timezoneFor($userId, null)];
	}

	/**
	 * Orders groups by their keys, field by field: numbers by value, text naturally, and a
	 * group without a value last, as the grouping over one column orders them.
	 *
	 * @param list<?string> $a
	 * @param list<?string> $b
	 */
	private static function compareKeys(array $a, array $b): int {
		foreach ($a as $position => $left) {
			$right = $b[$position] ?? null;
			if ($left === $right) {
				continue;
			}
			if ($left === null || $right === null) {
				return $left === null ? 1 : -1;
			}
			$order = is_numeric($left) && is_numeric($right) ? ((float)$left <=> (float)$right) : strnatcasecmp($left, $right);
			if ($order !== 0) {
				return $order;
			}
		}
		return 0;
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
	 * month and 2026 for a year. A value that is no date stays as it is. With a stored and a
	 * local timezone the date is read in the first and bucketed in the second.
	 */
	public static function bucket(string $date, string $bucket, ?DateTimeZone $stored = null, ?DateTimeZone $local = null): string {
		$utc = new DateTimeZone('UTC');
		try {
			$time = new DateTimeImmutable($date, $stored ?? $utc);
		} catch (\Exception) {
			return $date;
		}
		return $time->setTimezone($local ?? $stored ?? $utc)->format(match ($bucket) {
			'day' => 'Y-m-d',
			'week' => 'o-\\WW',
			'month' => 'Y-m',
			default => 'Y',
		});
	}

	/**
	 * The prefix, suffix and decimals a number column shows its values with, so a value computed over it reads the same.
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
	 * @param array{count: int, sum: ?float, min: ?string, max: ?string} $measured
	 */
	public static function pick(string $aggregate, array $measured): int|float|null {
		return match ($aggregate) {
			self::SUM => $measured['sum'] ?? 0,
			self::AVG => $measured['count'] > 0 && $measured['sum'] !== null ? $measured['sum'] / $measured['count'] : null,
			self::MIN => self::number($measured['min']),
			self::MAX => self::number($measured['max']),
			default => null,
		};
	}

	private static function number(?string $value): int|float|null {
		return $value !== null && is_numeric($value) ? $value + 0 : null;
	}

	/**
	 * Every calculation but count reads numbers, so its field is a number column.
	 *
	 * @throws BadRequestError
	 */
	private static function assertNumberColumn(string $aggregate, string $field, Column $column): void {
		if ($column->getType() !== Column::TYPE_NUMBER) {
			throw new BadRequestError('The ' . $aggregate . ' aggregate needs a number column; ' . $field . ' is not one.');
		}
	}

	/**
	 * @throws BadRequestError
	 */
	private static function findColumn(AggregateTarget $target, string $field): Column {
		foreach ($target->columns as $column) {
			if ($column->getTechnicalName() === $field || (ctype_digit($field) && $column->getId() === (int)$field)) {
				return $column;
			}
		}
		throw new BadRequestError('The field ' . $field . ' is not a column of this table or view.');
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
