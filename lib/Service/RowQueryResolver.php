<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Service;

use DateTimeImmutable;
use DateTimeZone;
use OCA\Tables\Constants\FilterOperator;
use OCA\Tables\Db\Column;
use OCA\Tables\Db\RowSleeveMapper;
use OCA\Tables\Db\ViewMapper;
use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Errors\InternalError;
use OCA\Tables\Model\RowExtension;
use OCA\Tables\Model\RowListQuery;
use OCA\Tables\Vendor\Symfony\Component\Uid\Uuid;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\MultipleObjectsReturnedException;
use OCP\DB\Exception;
use Psr\Log\LoggerInterface;

/**
 * Resolves the field names of a rows listing against the columns a user can see in a
 * table or view, and builds the filter and sort that Row2Mapper understands.
 *
 * Filters are a list of OR groups, each a list of filters that must all match. The view
 * filter always applies: the request filters and one search condition are added to each
 * of its OR groups, so a request can never widen the view.
 *
 * A relation filter takes the row id of the target, or its uuid, which is looked up in
 * the table the relation points to (the table of the view, for a view). A uuid that is
 * no row there stands for a row that does not exist: is-equal matches no row, and
 * is-not-equal every row with a target, as for a row id that does not exist.
 *
 * @psalm-type ResolvedFilter = array{columnId: int, operator: string, value: string, literal?: true}
 * @psalm-type ResolvedSortRule = array{columnId: int, mode: 'ASC'|'DESC'}
 * @psalm-type RowListCriteria = array{columnIds: list<int>, filter: list<list<ResolvedFilter>>, sort: list<ResolvedSortRule>, matchesNothing: bool, extendColumnIds: list<int>}
 */
class RowQueryResolver {
	public const META_FIELDS = [
		'id' => Column::TYPE_META_ID,
		'createdBy' => Column::TYPE_META_CREATED_BY,
		'updatedBy' => Column::TYPE_META_UPDATED_BY,
		'createdAt' => Column::TYPE_META_CREATED_AT,
		'updatedAt' => Column::TYPE_META_UPDATED_AT,
	];
	private const RESERVED_FIELDS = ['uuid'];
	private const ARRAY_TYPE_PREFIX = Column::TYPE_ARRAY . '-';
	private const SUBTYPE_MULTI = 'multi';
	private const RELATION_TYPE_KEYS = ['relation', 'relation-multi'];
	// the operators that match a row by whether it holds a target, or lacks it
	private const TARGET_OPERATORS = [FilterOperator::IS_EQUAL, FilterOperator::CONTAINS, FilterOperator::CONTAINS_ITEM];
	private const MISSING_TARGET_OPERATORS = [FilterOperator::IS_NOT_EQUAL, FilterOperator::DOES_NOT_CONTAIN];

	// the type a meta field holds, as a key of OPERATORS_BY_TYPE
	private const META_FIELD_TYPES = [
		Column::TYPE_META_ID => 'meta-id',
		Column::TYPE_META_CREATED_BY => 'meta-user',
		Column::TYPE_META_UPDATED_BY => 'meta-user',
		Column::TYPE_META_CREATED_AT => 'meta-datetime',
		Column::TYPE_META_UPDATED_AT => 'meta-datetime',
	];
	private const NUMBER_TYPES = ['number', 'number-stars', 'number-progress'];
	// row ids are stored in INTEGER columns
	private const MAX_ID = 2147483647;
	/**
	 * The format each date or time type stores its values in, and how to say it: date and
	 * time cells are text in exactly this format (DatetimeBusiness, DatetimeDateBusiness,
	 * DatetimeTimeBusiness); the meta fields are DATETIME columns, compared as dates.
	 *
	 * @var array<string, array{0: list<string>, 1: string}>
	 */
	private const STORED_FORMATS = [
		'datetime' => [['Y-m-d H:i'], 'a date and time as YYYY-MM-DD HH:MM'],
		'datetime-date' => [['Y-m-d'], 'a date as YYYY-MM-DD'],
		'datetime-time' => [['H:i'], 'a time as HH:MM'],
		'meta-datetime' => [['Y-m-d', 'Y-m-d H:i', 'Y-m-d H:i:s', 'Y-m-d\\TH:i', 'Y-m-d\\TH:i:s'], 'a date as YYYY-MM-DD, optionally followed by a space or T and a time as HH:MM or HH:MM:SS, which may end in Z or an offset such as +02:00'],
	];
	/**
	 * The formats of a meta date with a time, which may carry a UTC offset.
	 */
	private const META_DATETIME_FORMATS_WITH_TIME = ['Y-m-d H:i', 'Y-m-d H:i:s', 'Y-m-d\\TH:i', 'Y-m-d\\TH:i:s'];
	private const COMPARISONS = [
		FilterOperator::IS_EQUAL, FilterOperator::IS_NOT_EQUAL,
		FilterOperator::IS_GREATER_THAN, FilterOperator::IS_GREATER_THAN_OR_EQUAL,
		FilterOperator::IS_LESS_THAN, FilterOperator::IS_LESS_THAN_OR_EQUAL,
	];
	/**
	 * The operators per column type (type-subtype), as the view filter in the UI offers
	 * them (src/shared/components/ncTable/mixins/filter.js, goodFor), with three differences:
	 * contains and does-not-contain are left out on relations, whose values are integers
	 * that LIKE cannot compare, and on single selections, where they would match part of
	 * an option id (1 in 10 and 21); and contains-item is added on usergroup columns, as
	 * the operator a filter without one uses there. Long and rich text have no is-equal, so a
	 * filter without an operator on them is refused. A text column without a subtype is a
	 * line of text.
	 *
	 * An array column (array-{element type}) takes the operators of its element type and
	 * contains-item, the operator a filter without one uses there, and the value is checked as
	 * for the element type. A row matches when any element matches, except for the negative
	 * operators: does-not-contain and is-not-equal match a row when no element contains or
	 * equals the value. is-empty matches a row without elements.
	 *
	 * A relation with several targets (relation-multi) is filtered by one target, which
	 * is-equal, contains and contains-item (the operator a filter without one uses there)
	 * match when the row holds it, and is-not-equal and does-not-contain when the row lacks it,
	 * also when it holds no target at all.
	 *
	 * @var array<string, list<FilterOperator>>
	 */
	private const OPERATORS_BY_TYPE = [
		'text' => [FilterOperator::CONTAINS, FilterOperator::DOES_NOT_CONTAIN, FilterOperator::BEGINS_WITH, FilterOperator::ENDS_WITH, FilterOperator::IS_EQUAL, FilterOperator::IS_NOT_EQUAL, FilterOperator::IS_EMPTY, FilterOperator::IS_NOT_EMPTY],
		'text-line' => [FilterOperator::CONTAINS, FilterOperator::DOES_NOT_CONTAIN, FilterOperator::BEGINS_WITH, FilterOperator::ENDS_WITH, FilterOperator::IS_EQUAL, FilterOperator::IS_NOT_EQUAL, FilterOperator::IS_EMPTY, FilterOperator::IS_NOT_EMPTY],
		'text-link' => [FilterOperator::CONTAINS, FilterOperator::DOES_NOT_CONTAIN, FilterOperator::BEGINS_WITH, FilterOperator::ENDS_WITH, FilterOperator::IS_EQUAL, FilterOperator::IS_NOT_EQUAL, FilterOperator::IS_EMPTY, FilterOperator::IS_NOT_EMPTY],
		'text-long' => [FilterOperator::CONTAINS, FilterOperator::DOES_NOT_CONTAIN, FilterOperator::IS_EMPTY, FilterOperator::IS_NOT_EMPTY],
		'text-rich' => [FilterOperator::CONTAINS, FilterOperator::DOES_NOT_CONTAIN, FilterOperator::IS_EMPTY, FilterOperator::IS_NOT_EMPTY],
		'number' => [...self::COMPARISONS, FilterOperator::IS_EMPTY, FilterOperator::IS_NOT_EMPTY],
		'number-stars' => [...self::COMPARISONS, FilterOperator::IS_EMPTY, FilterOperator::IS_NOT_EMPTY],
		'number-progress' => [...self::COMPARISONS, FilterOperator::IS_EMPTY, FilterOperator::IS_NOT_EMPTY],
		'datetime' => [...self::COMPARISONS, FilterOperator::IS_EMPTY, FilterOperator::IS_NOT_EMPTY],
		'datetime-date' => [...self::COMPARISONS, FilterOperator::IS_EMPTY, FilterOperator::IS_NOT_EMPTY],
		'datetime-time' => [...self::COMPARISONS, FilterOperator::IS_EMPTY, FilterOperator::IS_NOT_EMPTY],
		'selection' => [FilterOperator::CONTAINS_ITEM, FilterOperator::IS_EQUAL, FilterOperator::IS_NOT_EQUAL, FilterOperator::IS_EMPTY, FilterOperator::IS_NOT_EMPTY],
		'selection-multi' => [FilterOperator::CONTAINS_ITEM, FilterOperator::CONTAINS, FilterOperator::DOES_NOT_CONTAIN, FilterOperator::IS_EQUAL, FilterOperator::IS_NOT_EQUAL, FilterOperator::IS_EMPTY, FilterOperator::IS_NOT_EMPTY],
		'selection-check' => [FilterOperator::IS_EQUAL, FilterOperator::IS_NOT_EQUAL, FilterOperator::IS_EMPTY],
		'usergroup' => [FilterOperator::CONTAINS_ITEM, FilterOperator::CONTAINS, FilterOperator::DOES_NOT_CONTAIN, FilterOperator::IS_EQUAL, FilterOperator::IS_NOT_EQUAL, FilterOperator::IS_EMPTY, FilterOperator::IS_NOT_EMPTY],
		'relation' => [FilterOperator::IS_EQUAL, FilterOperator::IS_NOT_EQUAL, FilterOperator::IS_EMPTY, FilterOperator::IS_NOT_EMPTY],
		'relation-multi' => [FilterOperator::CONTAINS_ITEM, FilterOperator::CONTAINS, FilterOperator::DOES_NOT_CONTAIN, FilterOperator::IS_EQUAL, FilterOperator::IS_NOT_EQUAL, FilterOperator::IS_EMPTY, FilterOperator::IS_NOT_EMPTY],
		'array-text-line' => [FilterOperator::CONTAINS_ITEM, FilterOperator::CONTAINS, FilterOperator::DOES_NOT_CONTAIN, FilterOperator::BEGINS_WITH, FilterOperator::ENDS_WITH, FilterOperator::IS_EQUAL, FilterOperator::IS_NOT_EQUAL, FilterOperator::IS_EMPTY, FilterOperator::IS_NOT_EMPTY],
		'array-number' => [FilterOperator::CONTAINS_ITEM, ...self::COMPARISONS, FilterOperator::IS_EMPTY, FilterOperator::IS_NOT_EMPTY],
		'array-datetime' => [FilterOperator::CONTAINS_ITEM, ...self::COMPARISONS, FilterOperator::IS_EMPTY, FilterOperator::IS_NOT_EMPTY],
		'array-datetime-date' => [FilterOperator::CONTAINS_ITEM, ...self::COMPARISONS, FilterOperator::IS_EMPTY, FilterOperator::IS_NOT_EMPTY],
		'array-datetime-time' => [FilterOperator::CONTAINS_ITEM, ...self::COMPARISONS, FilterOperator::IS_EMPTY, FilterOperator::IS_NOT_EMPTY],
		'meta-id' => [...self::COMPARISONS, FilterOperator::IS_EMPTY, FilterOperator::IS_NOT_EMPTY],
		'meta-user' => [FilterOperator::CONTAINS, FilterOperator::DOES_NOT_CONTAIN, FilterOperator::BEGINS_WITH, FilterOperator::ENDS_WITH, FilterOperator::IS_EQUAL, FilterOperator::IS_NOT_EQUAL, FilterOperator::IS_EMPTY, FilterOperator::IS_NOT_EMPTY],
		'meta-datetime' => [...self::COMPARISONS, FilterOperator::IS_EMPTY, FilterOperator::IS_NOT_EMPTY],
	];

	public function __construct(
		private readonly RowSleeveMapper $rowSleeveMapper,
		private readonly ViewMapper $viewMapper,
		private readonly LoggerInterface $logger,
	) {
	}

	/**
	 * @param Column[] $columns the columns the user can see, in display order
	 * @param array $viewFilter the filter of the view, or an empty array for a table
	 * @param list<ResolvedSortRule> $defaultSort the sort of the table or view
	 * @return RowListCriteria
	 * @throws BadRequestError
	 * @throws InternalError
	 */
	public function resolve(RowListQuery $query, array $columns, array $viewFilter, array $defaultSort): array {
		$columnsByName = $this->indexColumnsByName($columns);

		$requestFilters = [];
		$hasUnmatchableFilter = false;
		foreach ($query->filters as $filter) {
			$resolvedFilters = $this->resolveFilter($filter, $columnsByName);
			if ($resolvedFilters === null) {
				$hasUnmatchableFilter = true;
				continue;
			}
			array_push($requestFilters, ...$resolvedFilters);
		}
		$searchFilters = $query->search === null ? [null] : $this->buildSearchFilters($query->search, $columns);

		return [
			'columnIds' => $this->resolveFields($query->fields, $columns, $columnsByName),
			'filter' => $this->combineFilters($viewFilter, $requestFilters, $searchFilters),
			'sort' => $query->sort === [] ? $defaultSort : $this->resolveSort($query->sort, $columnsByName),
			'matchesNothing' => $searchFilters === [] || $hasUnmatchableFilter,
			'extendColumnIds' => $this->resolveExtension($query->extend, $columns),
		];
	}

	/**
	 * The relation columns to extend, named as in the object shape: by technical name, or
	 * as column_{id} for a column without one.
	 *
	 * @param Column[] $columns the columns the user can see
	 * @return list<int>
	 * @throws BadRequestError
	 */
	public function resolveExtension(RowExtension $extension, array $columns): array {
		$columnsByName = [];
		foreach ($columns as $column) {
			$columnsByName[RowObjectInputConverter::nameOf($column)] = $column;
		}

		$columnIds = [];
		foreach ($extension->fields as $field) {
			$column = $columnsByName[$field] ?? null;
			if ($column === null) {
				throw new BadRequestError(sprintf('%s is not a column of this table or view.', $field));
			}
			if ($column->getType() !== Column::TYPE_RELATION) {
				throw new BadRequestError(sprintf('%s is not a relation, only relations can be extended.', $field));
			}
			$columnIds[] = $column->getId();
		}
		return $columnIds;
	}

	/**
	 * @param Column[] $columns
	 * @return array<array-key, Column>
	 */
	private function indexColumnsByName(array $columns): array {
		$columnsByName = [];
		foreach ($columns as $column) {
			$columnsByName[$column->getId()] = $column;
			$technicalName = $column->getTechnicalName();
			if ($technicalName !== null && $technicalName !== '' && !isset(self::META_FIELDS[$technicalName])) {
				$columnsByName[$technicalName] = $column;
			}
		}
		return $columnsByName;
	}

	/**
	 * Meta fields take precedence over technical names; a column whose technical name is a
	 * meta field name stays reachable by its column id.
	 *
	 * @param array<array-key, Column> $columnsByName
	 * @throws BadRequestError
	 */
	private function resolveColumnId(string $field, array $columnsByName): int {
		if (isset(self::META_FIELDS[$field])) {
			return self::META_FIELDS[$field];
		}
		if (in_array($field, self::RESERVED_FIELDS, true)) {
			throw new BadRequestError(sprintf('%s cannot be used to filter or sort yet.', $field));
		}
		if (!isset($columnsByName[$field])) {
			throw new BadRequestError(sprintf('%s is not a column of this table or view.', $field));
		}
		return $columnsByName[$field]->getId();
	}

	/**
	 * @param list<string>|null $fields
	 * @param Column[] $columns
	 * @param array<array-key, Column> $columnsByName
	 * @return list<int>
	 * @throws BadRequestError
	 */
	private function resolveFields(?array $fields, array $columns, array $columnsByName): array {
		$allColumnIds = array_values(array_map(static fn (Column $column): int => $column->getId(), $columns));
		if ($fields === null) {
			return $allColumnIds;
		}

		$wantedColumnIds = [];
		foreach ($fields as $field) {
			$columnId = $this->resolveColumnId($field, $columnsByName);
			// the metadata of a row is always returned
			if ($columnId > 0) {
				$wantedColumnIds[] = $columnId;
			}
		}
		return array_values(array_intersect($allColumnIds, $wantedColumnIds));
	}

	/**
	 * @param list<array{field: string, mode: 'ASC'|'DESC'}> $sort
	 * @param array<array-key, Column> $columnsByName
	 * @return list<ResolvedSortRule>
	 * @throws BadRequestError
	 */
	private function resolveSort(array $sort, array $columnsByName): array {
		return array_map(
			fn (array $sortRule): array => [
				'columnId' => $this->resolveSortColumnId($sortRule['field'], $columnsByName),
				'mode' => $sortRule['mode'],
			],
			$sort,
		);
	}

	/**
	 * The elements of an array cell, and the targets of a relation with several, give no
	 * single value to sort by.
	 *
	 * @param array<array-key, Column> $columnsByName
	 * @throws BadRequestError
	 */
	private function resolveSortColumnId(string $field, array $columnsByName): int {
		$columnId = $this->resolveColumnId($field, $columnsByName);
		if ($columnId > 0 && $columnsByName[$columnId]->holdsList()) {
			throw new BadRequestError(sprintf('%s holds a list and cannot be sorted by.', $field));
		}
		return $columnId;
	}

	/**
	 * @param array{field: string, operator: ?FilterOperator, value: string} $filter
	 * @param array<array-key, Column> $columnsByName
	 * @return list<ResolvedFilter>|null null for a filter that matches no row, an empty list for one that matches every row
	 * @throws BadRequestError
	 * @throws InternalError
	 */
	private function resolveFilter(array $filter, array $columnsByName): ?array {
		$columnId = $this->resolveColumnId($filter['field'], $columnsByName);
		$column = $columnId > 0 ? $columnsByName[$columnId] : null;
		$operator = $filter['operator'] ?? $this->defaultOperator($column);
		$typeKey = $column === null ? (self::META_FIELD_TYPES[$columnId] ?? '') : $this->columnTypeKey($column);
		$value = $typeKey === 'meta-datetime' ? $this->metaDatetimeInUtc($filter['value']) : $filter['value'];

		$isTargetUuid = $column !== null && in_array($typeKey, self::RELATION_TYPE_KEYS, true)
			&& in_array($operator, [...self::TARGET_OPERATORS, ...self::MISSING_TARGET_OPERATORS], true) && Uuid::isValid($value);
		if (!$isTargetUuid) {
			$this->assertFilterFitsField($filter['field'], $typeKey, $operator, $value);
			return [['columnId' => $columnId, 'operator' => $operator->value, 'value' => $value, 'literal' => true]];
		}
		$this->assertFilterFitsField($filter['field'], $typeKey, $operator, '0');

		$targetRowId = $this->findTargetRowId($column, $value);
		if ($targetRowId !== null) {
			return [['columnId' => $columnId, 'operator' => $operator->value, 'value' => (string)$targetRowId, 'literal' => true]];
		}
		if (!in_array($operator, self::MISSING_TARGET_OPERATORS, true)) {
			return null;
		}
		// no row holds a target that does not exist: every row lacks it, while a relation with
		// one target is unequal to it when it has a target
		return $typeKey === 'relation'
			? [['columnId' => $columnId, 'operator' => FilterOperator::IS_NOT_EMPTY->value, 'value' => '', 'literal' => true]]
			: [];
	}

	/**
	 * The id of the row with the uuid in the table the relation points to, null when there is none.
	 *
	 * @throws InternalError
	 */
	private function findTargetRowId(Column $relationColumn, string $uuid): ?int {
		$targetTableId = $this->findTargetTableId($relationColumn);
		if ($targetTableId === null) {
			return null;
		}
		try {
			return $this->rowSleeveMapper->findIdByUuid(strtolower($uuid), $targetTableId);
		} catch (Exception $e) {
			$this->logger->error($e->getMessage(), ['exception' => $e]);
			throw new InternalError(static::class . ' - ' . __FUNCTION__ . ': ' . $e->getMessage());
		}
	}

	/**
	 * @throws InternalError
	 */
	private function findTargetTableId(Column $relationColumn): ?int {
		$settings = $relationColumn->getCustomSettingsArray();
		$targetId = $settings[Column::RELATION_TARGET_ID] ?? null;
		if (!is_numeric($targetId)) {
			return null;
		}
		$relationType = $settings[Column::RELATION_TYPE] ?? null;
		if ($relationType === Column::RELATION_TYPE_TABLE) {
			return (int)$targetId;
		}
		if ($relationType !== Column::RELATION_TYPE_VIEW) {
			return null;
		}
		try {
			return $this->viewMapper->find((int)$targetId)->getTableId();
		} catch (DoesNotExistException) {
			return null;
		} catch (MultipleObjectsReturnedException|Exception $e) {
			$this->logger->error($e->getMessage(), ['exception' => $e]);
			throw new InternalError(static::class . ' - ' . __FUNCTION__ . ': ' . $e->getMessage());
		}
	}

	/**
	 * The meta fields are stored in UTC, so a time with Z or an offset is converted to UTC and
	 * written without it. Any other value is returned unchanged.
	 */
	private function metaDatetimeInUtc(string $value): string {
		if (preg_match('/^(.+?)(Z|[+-](?:(?:0\d|1[0-3]):[0-5]\d|14:00))\z/', $value, $matches) !== 1) {
			return $value;
		}
		$offset = new DateTimeZone($matches[2] === 'Z' ? '+00:00' : $matches[2]);
		foreach (self::META_DATETIME_FORMATS_WITH_TIME as $format) {
			$parsed = DateTimeImmutable::createFromFormat('!' . $format, $matches[1], $offset);
			if ($parsed !== false && $parsed->format($format) === $matches[1]) {
				return $parsed->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
			}
		}
		return $value;
	}

	/**
	 * Without an operator a filter checks for equality, or on columns that hold several
	 * values, whether the value is one of them.
	 */
	private function defaultOperator(?Column $column): FilterOperator {
		if ($column !== null && $this->holdsMultipleValues($column)) {
			return FilterOperator::CONTAINS_ITEM;
		}
		return FilterOperator::IS_EQUAL;
	}

	private function holdsMultipleValues(Column $column): bool {
		return $column->getType() === Column::TYPE_USERGROUP
			|| $column->holdsList()
			|| ($column->getType() === Column::TYPE_SELECTION && $column->getSubtype() === self::SUBTYPE_MULTI);
	}

	/**
	 * Whether the value is written exactly as the column stores its values: the cells of
	 * date and time columns are text, compared as written, so any other spelling of the
	 * same moment would match the wrong rows.
	 *
	 * @param list<string> $formats
	 */
	private function hasStoredFormat(string $value, array $formats): bool {
		foreach ($formats as $format) {
			$parsed = DateTimeImmutable::createFromFormat('!' . $format, $value, new DateTimeZone('UTC'));
			if ($parsed !== false && $parsed->format($format) === $value) {
				return true;
			}
		}
		return false;
	}

	private function columnTypeKey(Column $column): string {
		if ($column->isMultiRelation()) {
			return 'relation-multi';
		}
		$subtype = (string)$column->getSubtype();
		return $column->getType() . ($subtype === '' ? '' : '-' . $subtype);
	}

	/**
	 * The operators the view filter offers for the field's type, and a value that type can hold.
	 *
	 * @throws BadRequestError
	 */
	private function assertFilterFitsField(string $field, string $typeKey, FilterOperator $operator, string $value): void {
		if (!in_array($operator, self::OPERATORS_BY_TYPE[$typeKey] ?? [], true)) {
			throw new BadRequestError(sprintf('%s does not support the %s operator.', $field, $operator->value));
		}
		if (in_array($operator, [FilterOperator::IS_EMPTY, FilterOperator::IS_NOT_EMPTY], true)) {
			return;
		}
		// the value of a filter on an array column is compared with its elements
		if (str_starts_with($typeKey, self::ARRAY_TYPE_PREFIX)) {
			$typeKey = substr($typeKey, strlen(self::ARRAY_TYPE_PREFIX));
		}
		if (in_array($typeKey, self::NUMBER_TYPES, true) && preg_match('/^-?\d{1,15}(\.\d+)?\z/', $value) !== 1) {
			throw new BadRequestError(sprintf('%s can only be filtered by a number, written with digits and an optional decimal point.', $field));
		}
		if (in_array($typeKey, self::RELATION_TYPE_KEYS, true) && !$this->isRowId($value)) {
			throw new BadRequestError(sprintf('%s can only be filtered by a row id or the uuid of a row.', $field));
		}
		if ($typeKey === 'meta-id' && !$this->isRowId($value)) {
			throw new BadRequestError(sprintf('%s can only be filtered by a row id.', $field));
		}
		$storedFormat = self::STORED_FORMATS[$typeKey] ?? null;
		if ($storedFormat !== null && !$this->hasStoredFormat($value, $storedFormat[0])) {
			throw new BadRequestError(sprintf('%s can only be filtered by %s.', $field, $storedFormat[1]));
		}
		if (in_array($typeKey, ['selection', 'selection-multi'], true) && preg_match('/^(0|[1-9]\d{0,9})\z/', $value) !== 1) {
			throw new BadRequestError(sprintf('%s can only be filtered by the id of one of its options.', $field));
		}
		if ($typeKey === 'selection-check' && !in_array($value, ['true', 'false'], true)) {
			throw new BadRequestError(sprintf('%s can only be filtered by true or false.', $field));
		}
	}

	private function isRowId(string $value): bool {
		return preg_match('/^\d{1,10}\z/', $value) === 1 && (int)$value <= self::MAX_ID;
	}

	/**
	 * One condition per searchable column, of which a row has to match at least one.
	 * An empty list means no column can match the search.
	 *
	 * @param Column[] $columns
	 * @return list<ResolvedFilter>
	 */
	private function buildSearchFilters(string $search, array $columns): array {
		$searchFilters = [];
		foreach ($columns as $column) {
			if ($column->getType() === Column::TYPE_TEXT || $this->columnTypeKey($column) === 'array-text-line') {
				$searchFilters[] = ['columnId' => $column->getId(), 'operator' => FilterOperator::CONTAINS->value, 'value' => $search, 'literal' => true];
				continue;
			}
			if ($column->getType() === Column::TYPE_SELECTION && $column->getSubtype() !== Column::SUBTYPE_SELECTION_CHECK) {
				array_push($searchFilters, ...$this->buildSelectionSearchFilters($search, $column));
			}
		}
		return $searchFilters;
	}

	/**
	 * Selection cells store option ids, so the search looks up the options whose label
	 * matches and filters on their ids.
	 *
	 * @return list<ResolvedFilter>
	 */
	private function buildSelectionSearchFilters(string $search, Column $column): array {
		$operator = $column->getSubtype() === self::SUBTYPE_MULTI ? FilterOperator::CONTAINS : FilterOperator::IS_EQUAL;
		$searchFilters = [];
		foreach ($column->getSelectionOptionsArray() ?? [] as $option) {
			if (mb_stripos((string)$option['label'], $search) !== false) {
				$searchFilters[] = ['columnId' => $column->getId(), 'operator' => $operator->value, 'value' => (string)$option['id'], 'literal' => true];
			}
		}
		return $searchFilters;
	}

	/**
	 * @param array $viewFilter
	 * @param list<ResolvedFilter> $requestFilters
	 * @param list<ResolvedFilter|null> $searchFilters null stands for no search
	 * @return list<list<ResolvedFilter>>
	 */
	private function combineFilters(array $viewFilter, array $requestFilters, array $searchFilters): array {
		$viewGroups = $viewFilter === [] ? [[]] : array_values($viewFilter);

		$combinedGroups = [];
		foreach ($viewGroups as $viewGroup) {
			foreach ($searchFilters as $searchFilter) {
				$group = [...array_values($viewGroup), ...$requestFilters];
				if ($searchFilter !== null) {
					$group[] = $searchFilter;
				}
				if ($group !== []) {
					$combinedGroups[] = $group;
				}
			}
		}
		return $combinedGroups;
	}
}
