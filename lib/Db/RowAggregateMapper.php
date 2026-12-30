<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Db;

use DateTimeImmutable;
use DateTimeZone;
use OCA\Tables\Constants\AggregateOrder;
use OCA\Tables\Errors\InternalError;
use OCA\Tables\Model\AggregateKey;
use OCA\Tables\Model\RowSearch;
use OCP\DB\Exception;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use Psr\Log\LoggerInterface;

/**
 * Aggregates the rows of a table in SQL: the rows a filter of the rows listing selects are
 * counted, and the values of columns counted, summed and compared, in total or per group.
 *
 * A column that holds several values per row (a usergroup, an array or a relation with
 * several targets) counts a row once per distinct value it holds, and once in the count
 * of the column.
 *
 * @psalm-type ColumnAggregate = array{count: int, sum: ?float, min: ?string, max: ?string}
 * @psalm-type AggregateGroup = array{key: list<?string>, rows: int, columns: array<int, ColumnAggregate>}
 */
class RowAggregateMapper {
	private const TEXT_STORAGE_TYPES = [Column::TYPE_TEXT, Column::TYPE_DATETIME, Column::TYPE_SELECTION, Column::TYPE_USERGROUP];
	private const META_TIME_COLUMNS = [
		Column::TYPE_META_CREATED_AT => 'created_at',
		Column::TYPE_META_UPDATED_AT => 'last_edit_at',
	];
	// the formats of the first characters of YYYY-MM-DD HH:MM, per platform
	private const META_TIME_FORMATS = [
		IDBConnection::PLATFORM_MYSQL => [4 => '%Y', 7 => '%Y-%m', 10 => '%Y-%m-%d', 13 => '%Y-%m-%d %H', 16 => '%Y-%m-%d %H:%i'],
		IDBConnection::PLATFORM_SQLITE => [4 => '%Y', 7 => '%Y-%m', 10 => '%Y-%m-%d', 13 => '%Y-%m-%d %H', 16 => '%Y-%m-%d %H:%M'],
		IDBConnection::PLATFORM_POSTGRES => [4 => 'YYYY', 7 => 'YYYY-MM', 10 => 'YYYY-MM-DD', 13 => 'YYYY-MM-DD HH24', 16 => 'YYYY-MM-DD HH24:MI'],
	];

	public function __construct(
		private readonly IDBConnection $db,
		private readonly Row2Mapper $row2Mapper,
		private readonly LoggerInterface $logger,
	) {
	}

	/**
	 * @param int[] $filterColumnIds the columns the filter may refer to
	 * @param array $filter OR groups of filters, as Row2Mapper takes them
	 * @param RowSearch|null $search the search the rows have to match as well as the filter
	 * @param Column[] $measureColumns the columns whose values are aggregated
	 * @return list<AggregateGroup> a single group with an empty key when no key is given
	 * @throws InternalError
	 */
	public function aggregate(
		int $tableId,
		array $filterColumnIds,
		array $filter,
		?RowSearch $search,
		string $userId,
		array $measureColumns,
		?AggregateKey $key = null,
		?AggregateOrder $order = null,
		?int $limit = null,
	): array {
		$qb = $this->db->getQueryBuilder();
		$measureColumns = array_values($measureColumns);
		// a sum needs each value of a row once; without sums the values are joined as stored, which
		// is faster, and the rows are counted distinct
		$joinsDistinctValues = array_filter($measureColumns, fn (Column $column): bool => $column->getStorageType() === Column::TYPE_NUMBER && !$this->hasSeveralValues($column)) !== [];
		$countsDistinctRows = $key?->column !== null && $this->hasSeveralValues($key->column) && !$joinsDistinctValues;
		$rowCount = $countsDistinctRows ? 'COUNT(DISTINCT ' . $qb->getColumnName('id', 'sleeves') . ')' : 'COUNT(*)';

		$qb->selectAlias($qb->createFunction($rowCount), 'row_count')
			->from('tables_row_sleeves', 'sleeves')
			->where($qb->expr()->eq('sleeves.table_id', $qb->createNamedParameter($tableId, IQueryBuilder::PARAM_INT)));
		$this->row2Mapper->addRowFilter($qb, $tableId, $filterColumnIds, $filter, $userId, $search);

		$keyExpressions = $key === null ? [] : $this->addKey($qb, $key, $joinsDistinctValues);
		foreach ($keyExpressions as $index => $expression) {
			$qb->selectAlias($qb->createFunction($expression), 'k' . $index);
			$qb->addGroupBy($qb->createFunction($expression));
		}
		foreach ($measureColumns as $index => $column) {
			$this->addMeasure($qb, $column, 'm' . $index, $countsDistinctRows);
		}
		if ($order !== null && $keyExpressions !== []) {
			$this->addOrder($qb, $keyExpressions, $order, $rowCount);
		}
		if ($limit !== null) {
			$qb->setMaxResults($limit);
		}

		try {
			$result = $qb->executeQuery();
			$groups = [];
			while ($row = $result->fetchAssociative()) {
				$groups[] = $this->parseGroup($row, count($keyExpressions), $measureColumns);
			}
			$result->closeCursor();
		} catch (Exception $e) {
			$this->logger->error($e->getMessage(), ['exception' => $e]);
			throw new InternalError(static::class . ' - ' . __FUNCTION__ . ': ' . $e->getMessage());
		}
		return $groups;
	}

	/**
	 * Joins what the key groups by and returns the SQL expressions of the key. A column of
	 * several values per row is joined as its distinct values per row when asked for.
	 *
	 * @return list<string>
	 */
	private function addKey(IQueryBuilder $qb, AggregateKey $key, bool $joinsDistinctValues): array {
		if ($key->column === null) {
			return [$this->addMetaTimeKey($qb, $key)];
		}

		$column = $key->column;
		$storageType = $column->getStorageType();
		$hasDistinctValues = $joinsDistinctValues && $this->hasSeveralValues($column);
		$default = $key->onlyWithValue ? null : $this->defaultLiteral($qb, $column);
		if ($hasDistinctValues) {
			$values = $this->db->getQueryBuilder();
			$values->selectDistinct('row_id')
				->from('tables_row_cells_' . $storageType)
				->where($values->expr()->eq('column_id', $qb->createNamedParameter($column->getId(), IQueryBuilder::PARAM_INT)));
			$values->addSelect('value');
			if ($column->getType() === Column::TYPE_USERGROUP) {
				$values->addSelect('value_type');
			}
			$valuePresent = $this->valuePresent($values->getColumnName('value'), $column);
			if ($valuePresent !== null) {
				$values->andWhere($valuePresent);
			}
			$join = $qb->createFunction('(' . $values->getSQL() . ')');
			$condition = $qb->expr()->eq('g.row_id', 'sleeves.id');
		} else {
			$join = 'tables_row_cells_' . $storageType;
			$condition = $qb->expr()->andX(
				$qb->expr()->eq('g.row_id', 'sleeves.id'),
				$qb->expr()->eq('g.column_id', $qb->createNamedParameter($column->getId(), IQueryBuilder::PARAM_INT)),
				...array_filter([$default === null ? $this->valuePresent($qb->getColumnName('value', 'g'), $column) : null]),
			);
		}
		if ($key->onlyWithValue) {
			$qb->innerJoin('sleeves', $join, 'g', $condition);
		} else {
			$qb->leftJoin('sleeves', $join, 'g', $condition);
		}

		$value = $qb->getColumnName('value', 'g');
		if ($key->from !== null) {
			$qb->andWhere($value . ' >= ' . $qb->createNamedParameter($key->from));
		}
		if ($key->to !== null) {
			$qb->andWhere($value . ' < ' . $qb->createNamedParameter($key->to));
		}

		$expressions = [match (true) {
			$default !== null => $this->valueOrDefault($value, $column, $default),
			$key->prefixLength !== null => 'SUBSTR(' . $value . ', 1, ' . $key->prefixLength . ')',
			default => $value,
		}];
		if ($column->getType() === Column::TYPE_USERGROUP) {
			$expressions[] = $qb->getColumnName('value_type', 'g');
		}
		return $expressions;
	}

	private function addMetaTimeKey(IQueryBuilder $qb, AggregateKey $key): string {
		$columnName = self::META_TIME_COLUMNS[$key->metaColumnId] ?? throw new \InvalidArgumentException('Rows have no time with the id ' . (string)$key->metaColumnId . '.');
		$utc = new DateTimeZone('UTC');
		$qb->andWhere($qb->expr()->isNotNull('sleeves.' . $columnName));
		if ($key->from !== null) {
			$qb->andWhere($qb->expr()->gte('sleeves.' . $columnName, $qb->createNamedParameter(new DateTimeImmutable($key->from, $utc), IQueryBuilder::PARAM_DATE)));
		}
		if ($key->to !== null) {
			$qb->andWhere($qb->expr()->lt('sleeves.' . $columnName, $qb->createNamedParameter(new DateTimeImmutable($key->to, $utc), IQueryBuilder::PARAM_DATE)));
		}
		return $this->formatMetaTime($qb->getColumnName($columnName, 'sleeves'), $key->prefixLength ?? 16);
	}

	/**
	 * Joins the values of a column per row and selects their count, distinct per row when
	 * the key joins the rows once per value it holds, and for numbers their
	 * sum, and for numbers and dates their minimum and maximum, as {alias}_count and so on.
	 */
	private function addMeasure(IQueryBuilder $qb, Column $column, string $alias, bool $countsDistinctRows): void {
		$storageType = $column->getStorageType();
		$columnParameter = $qb->createNamedParameter($column->getId(), IQueryBuilder::PARAM_INT);
		$rowId = ($countsDistinctRows ? 'DISTINCT ' : '') . $qb->getColumnName('row_id', $alias);
		if ($this->hasSeveralValues($column)) {
			$rows = $this->db->getQueryBuilder();
			$rows->selectDistinct('row_id')
				->from('tables_row_cells_' . $storageType)
				->where($rows->expr()->eq('column_id', $columnParameter));
			$valuePresent = $this->valuePresent($rows->getColumnName('value'), $column);
			if ($valuePresent !== null) {
				$rows->andWhere($valuePresent);
			}
			$qb->leftJoin('sleeves', $qb->createFunction('(' . $rows->getSQL() . ')'), $alias, $qb->expr()->eq($alias . '.row_id', 'sleeves.id'));
			$qb->selectAlias($qb->createFunction('COUNT(' . $rowId . ')'), $alias . '_count');
			return;
		}

		$value = $qb->getColumnName('value', $alias);
		$default = $this->defaultLiteral($qb, $column);
		if ($default !== null) {
			$qb->leftJoin('sleeves', 'tables_row_cells_' . $storageType, $alias, $qb->expr()->andX(
				$qb->expr()->eq($alias . '.row_id', 'sleeves.id'),
				$qb->expr()->eq($alias . '.column_id', $columnParameter),
			));
			$value = $this->valueOrDefault($value, $column, $default);
			$count = $countsDistinctRows
				? 'COUNT(DISTINCT CASE WHEN ' . $value . ' IS NOT NULL THEN ' . $qb->getColumnName('id', 'sleeves') . ' END)'
				: 'COUNT(' . $value . ')';
		} else {
			$qb->leftJoin('sleeves', 'tables_row_cells_' . $storageType, $alias, $qb->expr()->andX(
				$qb->expr()->eq($alias . '.row_id', 'sleeves.id'),
				$qb->expr()->eq($alias . '.column_id', $columnParameter),
				$qb->expr()->isNotNull($alias . '.value'),
				...array_filter([$this->valuePresent($value, $column)]),
			));
			$count = 'COUNT(' . $rowId . ')';
		}
		$qb->selectAlias($qb->createFunction($count), $alias . '_count');
		if ($storageType === Column::TYPE_NUMBER) {
			$qb->selectAlias($qb->createFunction('SUM(' . $value . ')'), $alias . '_sum');
		}
		if ($storageType === Column::TYPE_NUMBER || $storageType === Column::TYPE_DATETIME) {
			$qb->selectAlias($qb->createFunction('MIN(' . $value . ')'), $alias . '_min');
			$qb->selectAlias($qb->createFunction('MAX(' . $value . ')'), $alias . '_max');
		}
	}

	/**
	 * Groups without a value last, then by the number of rows or by value.
	 *
	 * @param list<string> $keyExpressions
	 */
	private function addOrder(IQueryBuilder $qb, array $keyExpressions, AggregateOrder $order, string $rowCount): void {
		$direction = $order->isDescending() ? 'DESC' : 'ASC';
		$qb->orderBy($qb->createFunction('CASE WHEN ' . $keyExpressions[0] . ' IS NULL THEN 1 ELSE 0 END'), 'ASC');
		if ($order->isByCount()) {
			$qb->addOrderBy($qb->createFunction($rowCount), $direction);
		}
		foreach ($keyExpressions as $expression) {
			$qb->addOrderBy($qb->createFunction($expression), $order->isByCount() ? 'ASC' : $direction);
		}
	}

	/**
	 * @param array<string, mixed> $row
	 * @param list<Column> $measureColumns
	 * @return AggregateGroup
	 */
	private function parseGroup(array $row, int $keyLength, array $measureColumns): array {
		$key = [];
		for ($index = 0; $index < $keyLength; $index++) {
			$key[] = $row['k' . $index] === null ? null : (string)$row['k' . $index];
		}
		$columns = [];
		foreach ($measureColumns as $index => $column) {
			$alias = 'm' . $index;
			$columns[$column->getId()] = [
				'count' => (int)$row[$alias . '_count'],
				'sum' => isset($row[$alias . '_sum']) ? (float)$row[$alias . '_sum'] : null,
				'min' => isset($row[$alias . '_min']) ? (string)$row[$alias . '_min'] : null,
				'max' => isset($row[$alias . '_max']) ? (string)$row[$alias . '_max'] : null,
			];
		}
		return ['key' => $key, 'rows' => (int)$row['row_count'], 'columns' => $columns];
	}

	/**
	 * A stored value as the filter of the rows listing reads it: the default of the column
	 * for a row without a value, and null for an empty value.
	 */
	private function valueOrDefault(string $value, Column $column, string $default): string {
		$valuePresent = $this->valuePresent($value, $column);
		return 'CASE WHEN ' . $value . ' IS NULL THEN ' . $default
			. ($valuePresent === null ? ' ELSE ' : ' WHEN ' . $valuePresent . ' THEN ') . $value
			. ' END';
	}

	/**
	 * The default of a column as an SQL literal in the form the column stores its values,
	 * null without a default. Only text lines, selections and numbers have defaults that the
	 * filter of the rows listing reads as values.
	 */
	private function defaultLiteral(IQueryBuilder $qb, Column $column): ?string {
		if ($column->holdsList()) {
			return null;
		}
		if ($column->getType() === Column::TYPE_NUMBER) {
			$default = $column->getNumberDefault();
			return $default === null ? null : var_export((float)$default, true);
		}
		$default = match ($column->getType()) {
			Column::TYPE_TEXT => in_array((string)$column->getSubtype(), ['', Column::SUBTYPE_TEXT_LINE], true) ? (string)$column->getTextDefault() : '',
			Column::TYPE_SELECTION => $this->storedSelectionDefault($column),
			default => '',
		};
		return $default === '' ? null : (string)$qb->expr()->literal($default);
	}

	/**
	 * The default of a selection as its cells store it: an option id, a JSON list of option
	 * ids, or "true" or "false" in JSON for a checkbox. The default is saved as JSON of what
	 * the client sent, which may itself be JSON.
	 */
	private function storedSelectionDefault(Column $column): string {
		$default = json_decode((string)$column->getSelectionDefault(), true);
		if (is_string($default)) {
			$default = json_decode($default, true) ?? $default;
		}
		if ($column->getSubtype() === Column::SUBTYPE_SELECTION_CHECK) {
			return match ($default) {
				true, 'true' => '"true"',
				false, 'false' => '"false"',
				default => '',
			};
		}
		if ($column->getSubtype() === 'multi') {
			$optionIds = is_array($default) ? array_values(array_filter($default, is_numeric(...))) : [];
			return $optionIds === [] ? '' : (string)json_encode(array_map(intval(...), $optionIds));
		}
		return is_int($default) || (is_string($default) && ctype_digit($default)) ? (string)$default : '';
	}

	private function hasSeveralValues(Column $column): bool {
		return $column->holdsList() || $column->getType() === Column::TYPE_USERGROUP;
	}

	/**
	 * The condition that a stored text is a value: not empty, and for a selection of
	 * several options not an empty list.
	 */
	private function valuePresent(string $value, Column $column): ?string {
		if (!in_array($column->getStorageType(), self::TEXT_STORAGE_TYPES, true)) {
			return null;
		}
		$isMultiSelection = $column->getType() === Column::TYPE_SELECTION && $column->getSubtype() === 'multi';
		return $isMultiSelection ? $value . ' <> \'\' AND ' . $value . ' <> \'[]\'' : $value . ' <> \'\'';
	}

	/**
	 * The first characters of a time in the form YYYY-MM-DD HH:MM.
	 */
	private function formatMetaTime(string $column, int $length): string {
		$platform = $this->db->getDatabaseProvider();
		if ($platform === IDBConnection::PLATFORM_MARIADB) {
			$platform = IDBConnection::PLATFORM_MYSQL;
		}
		$formats = self::META_TIME_FORMATS[$platform] ?? self::META_TIME_FORMATS[IDBConnection::PLATFORM_POSTGRES];
		$format = $formats[$length] ?? throw new \InvalidArgumentException('A time is not cut to ' . $length . ' characters.');
		return match ($platform) {
			IDBConnection::PLATFORM_MYSQL => 'DATE_FORMAT(' . $column . ', \'' . $format . '\')',
			IDBConnection::PLATFORM_SQLITE => 'STRFTIME(\'' . $format . '\', ' . $column . ')',
			default => 'TO_CHAR(' . $column . ', \'' . $format . '\')',
		};
	}

}
