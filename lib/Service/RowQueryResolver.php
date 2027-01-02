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
use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Model\RowExtension;
use OCA\Tables\Model\RowListQuery;
use OCA\Tables\Model\RowSearch;

/**
 * Resolves the field names of a rows listing against the columns a user can see in a
 * table or view, and builds the filter and sort that Row2Mapper understands.
 *
 * Filters are a list of OR groups, each a list of filters that must all match. The view
 * filter always applies: the request filters are added to each of its OR groups, so a
 * request can never widen the view. The search is kept apart from the filter, as a
 * RowSearch that a row has to match as well.
 *
 * @psalm-type ResolvedFilter = array{columnId: int, operator: string, value: string, literal?: true}
 * @psalm-type ResolvedSortRule = array{columnId: int, mode: 'ASC'|'DESC'}
 * @psalm-type RowListCriteria = array{columnIds: list<int>, filter: list<list<ResolvedFilter>>, search: ?RowSearch, sort: list<ResolvedSortRule>, matchesNothing: bool, extendColumnIds: list<int>}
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

	// the type a meta field holds, as a key of OPERATORS_BY_TYPE
	private const META_FIELD_TYPES = [
		Column::TYPE_META_ID => 'meta-id',
		Column::TYPE_META_CREATED_BY => 'meta-user',
		Column::TYPE_META_UPDATED_BY => 'meta-user',
		Column::TYPE_META_CREATED_AT => 'meta-datetime',
		Column::TYPE_META_UPDATED_AT => 'meta-datetime',
	];
	private const NUMBER_TYPES = ['number', 'number-stars', 'number-progress'];
	// row ids, stored in INTEGER columns
	private const ID_TYPES = ['relation', 'relation-multi', 'meta-id'];
	private const MAX_ID = 2147483647;
	/**
	 * The format each date or time type stores its values in, and how to say it: date and
	 * time cells are text in exactly this format (DatetimeBusiness, DatetimeDateBusiness,
	 * DatetimeTimeBusiness); the meta fields are DATETIME columns, compared as dates.
	 *
	 * @var array<string, array{0: list<string>, 1: string}>
	 */
	private const STORED_FORMATS = [
		'datetime' => [['Y-m-d H:i', 'Y-m-d\\TH:i', 'Y-m-d\\TH:i:s'], 'a date and time as YYYY-MM-DD HH:MM, or in ISO 8601 without an offset as YYYY-MM-DDTHH:MM or YYYY-MM-DDTHH:MM:SS'],
		'datetime-date' => [['Y-m-d'], 'a date as YYYY-MM-DD'],
		'datetime-time' => [['H:i'], 'a time as HH:MM'],
		'meta-datetime' => [['Y-m-d', 'Y-m-d H:i', 'Y-m-d H:i:s', 'Y-m-d\\TH:i', 'Y-m-d\\TH:i:s'], 'a date as YYYY-MM-DD, optionally followed by a space or T and a time as HH:MM or HH:MM:SS, with optional fractions of a second, which may end in Z or an offset such as +02:00'],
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
	 * the operator a filter without one uses there. Tag columns compare whole tags by id:
	 * contains, contains-item and is-equal match rows that have the tag, does-not-contain
	 * and is-not-equal rows that lack it. Long and rich text have no is-equal, so a filter
	 * without an operator on them is refused. A text column without a subtype is a line
	 * of text.
	 *
	 * An array column (array-{element type}) takes the operators of its element type and
	 * contains-item, the operator a filter without one uses there, and the value is checked as
	 * for the element type. A row matches when any element matches, except for the negative
	 * operators: does-not-contain and is-not-equal match a row when no element contains or
	 * equals the value. is-empty matches a row without elements.
	 *
	 * A relation with several targets (relation-multi) is filtered by one target, which
	 * is-equal, contains and contains-item (the operator a filter without one uses there)
	 * match when the row holds it. It has no operator that matches rows lacking a target.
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
		'tag' => [FilterOperator::CONTAINS_ITEM, FilterOperator::CONTAINS, FilterOperator::DOES_NOT_CONTAIN, FilterOperator::IS_EQUAL, FilterOperator::IS_NOT_EQUAL, FilterOperator::IS_EMPTY, FilterOperator::IS_NOT_EMPTY],
		'file' => [FilterOperator::IS_EMPTY, FilterOperator::IS_NOT_EMPTY],
		'relation' => [FilterOperator::IS_EQUAL, FilterOperator::IS_NOT_EQUAL, FilterOperator::IS_EMPTY, FilterOperator::IS_NOT_EMPTY],
		'relation-multi' => [FilterOperator::CONTAINS_ITEM, FilterOperator::CONTAINS, FilterOperator::IS_EQUAL, FilterOperator::IS_EMPTY, FilterOperator::IS_NOT_EMPTY],
		'array-text-line' => [FilterOperator::CONTAINS_ITEM, FilterOperator::CONTAINS, FilterOperator::DOES_NOT_CONTAIN, FilterOperator::BEGINS_WITH, FilterOperator::ENDS_WITH, FilterOperator::IS_EQUAL, FilterOperator::IS_NOT_EQUAL, FilterOperator::IS_EMPTY, FilterOperator::IS_NOT_EMPTY],
		'array-number' => [FilterOperator::CONTAINS_ITEM, ...self::COMPARISONS, FilterOperator::IS_EMPTY, FilterOperator::IS_NOT_EMPTY],
		'array-datetime' => [FilterOperator::CONTAINS_ITEM, ...self::COMPARISONS, FilterOperator::IS_EMPTY, FilterOperator::IS_NOT_EMPTY],
		'array-datetime-date' => [FilterOperator::CONTAINS_ITEM, ...self::COMPARISONS, FilterOperator::IS_EMPTY, FilterOperator::IS_NOT_EMPTY],
		'array-datetime-time' => [FilterOperator::CONTAINS_ITEM, ...self::COMPARISONS, FilterOperator::IS_EMPTY, FilterOperator::IS_NOT_EMPTY],
		'meta-id' => [...self::COMPARISONS, FilterOperator::IS_EMPTY, FilterOperator::IS_NOT_EMPTY],
		'meta-user' => [FilterOperator::CONTAINS, FilterOperator::DOES_NOT_CONTAIN, FilterOperator::BEGINS_WITH, FilterOperator::ENDS_WITH, FilterOperator::IS_EQUAL, FilterOperator::IS_NOT_EQUAL, FilterOperator::IS_EMPTY, FilterOperator::IS_NOT_EMPTY],
		'meta-datetime' => [...self::COMPARISONS, FilterOperator::IS_EMPTY, FilterOperator::IS_NOT_EMPTY],
	];

	/**
	 * @param Column[] $columns the columns the user can see, in display order
	 * @param array $viewFilter the filter of the view, or an empty array for a table
	 * @param list<ResolvedSortRule> $defaultSort the sort of the table or view
	 * @param non-empty-list<string>|null $searchTokens the search as tokens of the search index, when
	 *                                                  the table can be searched through it
	 * @param bool $searchNeedsPhrase whether the tokens leave out words of the search, so a row
	 *                                also has to hold the whole search in one cell
	 * @return RowListCriteria
	 * @throws BadRequestError
	 */
	public function resolve(RowListQuery $query, array $columns, array $viewFilter, array $defaultSort, ?array $searchTokens = null, bool $searchNeedsPhrase = false): array {
		$columnsByName = $this->indexColumnsByName($columns);

		$requestFilters = array_map(
			fn (array $filter): array => $this->resolveFilter($filter, $columnsByName),
			$query->filters,
		);
		foreach ($query->filterGroups as $group) {
			foreach ($group as $condition) {
				$this->assertConditionFits($condition['columnId'], $condition['operator'], $columnsByName);
			}
		}
		$search = null;
		if ($query->search !== null) {
			$search = $searchTokens !== null
				? $this->buildIndexSearch($searchTokens, $columns, $searchNeedsPhrase ? $query->search : null)
				: $this->buildSearchWithoutIndex($query->search, $columns);
		}

		$columnIds = $this->resolveFields($query->fields, $columns, $columnsByName);

		return [
			'columnIds' => $columnIds,
			'filter' => $this->combineFilters($viewFilter, $requestFilters, $query->filterGroups),
			'search' => $search,
			'sort' => $query->sort === [] ? $defaultSort : $this->resolveSort($query->sort, $columnsByName),
			'matchesNothing' => $query->search !== null && $search === null,
			'extendColumnIds' => $this->resolveExtension($query->extend, $columns, $columnIds),
		];
	}

	/**
	 * The relation columns to extend, named as in the object shape: by technical name, or
	 * as column_{id} for a column without one.
	 *
	 * @param Column[] $columns the columns the user can see
	 * @param list<int>|null $returnedColumnIds the ids of the columns that are returned, null for all of them:
	 *                                          a relation that is not returned cannot be extended
	 * @return list<int>
	 * @throws BadRequestError
	 */
	public function resolveExtension(RowExtension $extension, array $columns, ?array $returnedColumnIds = null): array {
		$columnsByName = [];
		foreach ($columns as $column) {
			$columnsByName[$column->objectShapeName()] = $column;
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
			if ($returnedColumnIds !== null && !in_array($column->getId(), $returnedColumnIds, true)) {
				throw new BadRequestError(sprintf('%s is not among the fields, only a returned relation can be extended.', $field));
			}
			$columnIds[] = $column->getId();
		}
		return $columnIds;
	}

	/**
	 * A search through the index, in the searchable columns of the table or view. When the
	 * tokens leave out words, the index narrows the rows down and the phrase keeps those words:
	 * it has to be in a text cell or selection label, except for rows whose user and group
	 * cells hold every token, as the phrase cannot be compared with display names.
	 *
	 * @param non-empty-list<string> $searchTokens
	 * @param Column[] $columns
	 * @param string|null $phrase the search, when its tokens leave out words
	 * @return RowSearch|null null when no column can be searched
	 */
	private function buildIndexSearch(array $searchTokens, array $columns, ?string $phrase): ?RowSearch {
		$searchable = array_filter($columns, SearchIndexService::isSearchable(...));
		$columnIds = array_values(array_map(static fn (Column $column): int => $column->getId(), $searchable));
		if ($columnIds === []) {
			return null;
		}
		if ($phrase === null) {
			return new RowSearch($searchTokens, $columnIds);
		}
		$phraseFilters = $this->buildSearchFilters($phrase, $columns);
		$exemptColumnIds = array_values(array_map(
			static fn (Column $column): int => $column->getId(),
			array_filter($searchable, static fn (Column $column): bool => $column->getType() === Column::TYPE_USERGROUP),
		));
		if ($phraseFilters === [] && $exemptColumnIds === []) {
			return null;
		}
		return new RowSearch($searchTokens, $columnIds, $phraseFilters, $exemptColumnIds);
	}

	/**
	 * A search of a table without a search index: a row has to match one of the search
	 * filters, at most one per searchable column.
	 *
	 * @param Column[] $columns
	 * @return RowSearch|null null when no column can match the search
	 */
	private function buildSearchWithoutIndex(string $search, array $columns): ?RowSearch {
		$searchFilters = $this->buildSearchFilters($search, $columns);
		return $searchFilters === [] ? null : RowSearch::withoutIndex($searchFilters);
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
	 * The column id a field names among the columns of a table or view, to group rows by: a
	 * meta field, a technical name or a column id. A json column cannot be grouped by.
	 *
	 * @param Column[] $columns
	 * @throws BadRequestError
	 */
	public function resolveField(string $field, array $columns): int {
		$columnsByName = $this->indexColumnsByName($columns);
		$column = $columnsByName[$field] ?? null;
		if ($column instanceof Column && $column->getType() === Column::TYPE_JSON) {
			throw new BadRequestError(sprintf('%s holds JSON values, which cannot be grouped by.', $field));
		}
		return $this->resolveColumnId($field, $columnsByName);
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
		$sortRules = [];
		foreach ($sort as $sortRule) {
			$columnId = $this->resolveSortColumnId($sortRule['field'], $columnsByName);
			if (isset($sortRules[$columnId])) {
				throw new BadRequestError(sprintf('sort names the field %s more than once.', $sortRule['field']));
			}
			$sortRules[$columnId] = ['columnId' => $columnId, 'mode' => $sortRule['mode']];
		}
		return array_values($sortRules);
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
		$column = $columnsByName[$field] ?? null;
		if ($column instanceof Column && $column->getType() === Column::TYPE_JSON) {
			throw new BadRequestError(sprintf('%s holds JSON values, which cannot be sorted on.', $field));
		}
		if ($columnId > 0 && $columnsByName[$columnId]->holdsList()) {
			throw new BadRequestError(sprintf('%s holds a list and cannot be sorted by.', $field));
		}
		return $columnId;
	}

	/**
	 * @param array{field: string, operator: ?FilterOperator, value: string} $filter
	 * @param array<array-key, Column> $columnsByName
	 * @return ResolvedFilter
	 * @throws BadRequestError
	 */
	private function resolveFilter(array $filter, array $columnsByName): array {
		$columnId = $this->resolveColumnId($filter['field'], $columnsByName);
		$column = $columnId > 0 ? $columnsByName[$columnId] : null;
		$operator = $filter['operator'] ?? $this->defaultOperator($column);
		$typeKey = $column === null ? (self::META_FIELD_TYPES[$columnId] ?? '') : $this->columnTypeKey($column);
		$value = $typeKey === 'meta-datetime' ? $this->metaDatetimeInUtc($this->withoutFractions($filter['value'])) : $filter['value'];

		$this->assertFilterFitsField($filter['field'], $typeKey, $operator, $value);
		if ($typeKey === 'datetime') {
			$value = $this->datetimeAsStored($value);
		}

		return ['columnId' => $columnId, 'operator' => $operator->value, 'value' => $value, 'literal' => true];
	}

	/**
	 * The meta fields are stored in whole seconds, so fractions of a second, as most ISO 8601
	 * writers add them, are dropped.
	 */
	private function withoutFractions(string $value): string {
		return preg_replace('/^(\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}:\d{2})\.\d+(?=Z|[+-]|\z)/', '$1', $value) ?? $value;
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
	 * A datetime cell is text as YYYY-MM-DD HH:MM, so an ISO 8601 value is written that way:
	 * a space instead of the T, and without the seconds when they are zero.
	 */
	private function datetimeAsStored(string $value): string {
		$stored = str_replace('T', ' ', $value);
		return strlen($stored) === 19 && str_ends_with($stored, ':00') ? substr($stored, 0, 16) : $stored;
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
			|| $column->getType() === Column::TYPE_TAG
			|| $column->holdsList()
			|| ($column->getType() === Column::TYPE_SELECTION && $column->getSubtype() === Column::SUBTYPE_MULTI);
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
		/** @var list<FilterOperator> $allowedOperators */
		$allowedOperators = self::OPERATORS_BY_TYPE[$typeKey] ?? [];
		if (!in_array($operator, $allowedOperators, true)) {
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
		if (in_array($typeKey, self::ID_TYPES, true)
			&& (preg_match('/^\d{1,10}\z/', $value) !== 1 || (int)$value > self::MAX_ID)) {
			throw new BadRequestError(sprintf('%s can only be filtered by a row id.', $field));
		}
		$storedFormat = self::STORED_FORMATS[$typeKey] ?? null;
		if ($storedFormat !== null && !$this->hasStoredFormat($value, $storedFormat[0])) {
			throw new BadRequestError(sprintf('%s can only be filtered by %s.', $field, $storedFormat[1]));
		}
		if (in_array($typeKey, ['selection', 'selection-multi'], true) && preg_match('/^(0|[1-9]\d{0,9})\z/', $value) !== 1) {
			throw new BadRequestError(sprintf('%s can only be filtered by the id of one of its options.', $field));
		}
		if ($typeKey === 'tag' && (preg_match('/^[1-9]\d{0,9}\z/', $value) !== 1 || (int)$value > self::MAX_ID)) {
			throw new BadRequestError(sprintf('%s is filtered by tag id, %s is not one.', $field, $value));
		}
		if ($typeKey === 'selection-check' && !in_array($value, ['true', 'false'], true)) {
			throw new BadRequestError(sprintf('%s can only be filtered by true or false.', $field));
		}
	}

	/**
	 * At most one condition per searchable column, of which a row has to match at least one.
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
				$selectionSearchFilter = $this->buildSelectionSearchFilter($search, $column);
				if ($selectionSearchFilter !== null) {
					$searchFilters[] = $selectionSearchFilter;
				}
			}
		}
		return $searchFilters;
	}

	/**
	 * Selection cells store option ids, so the search looks up the options whose label
	 * matches and filters on any of their ids, or returns null when none matches.
	 *
	 * @return ResolvedFilter|null
	 */
	private function buildSelectionSearchFilter(string $search, Column $column): ?array {
		$optionIds = [];
		foreach ($column->getSelectionOptionsArray() ?? [] as $option) {
			if (mb_stripos((string)$option['label'], $search) !== false) {
				$optionIds[] = (string)$option['id'];
			}
		}
		if ($optionIds === []) {
			return null;
		}
		return ['columnId' => $column->getId(), 'operator' => FilterOperator::CONTAINS_ITEM->value, 'value' => json_encode($optionIds, JSON_THROW_ON_ERROR), 'literal' => true];
	}

	/**
	 * @param array $viewFilter empty groups are left out; a view without groups has no filter
	 * @param list<ResolvedFilter> $requestFilters
	 * @return list<list<ResolvedFilter>>
	 */
	private function combineFilters(array $viewFilter, array $requestFilters, array $filterGroups = []): array {
		// an empty group adds no condition, as when the view filter is read (FilterSet);
		// combined with the request filters it would match rows outside the view
		$viewGroups = array_values(array_filter($viewFilter, static fn ($viewGroup): bool => $viewGroup !== []));
		if ($viewGroups === []) {
			$viewGroups = [[]];
		}
		// the given groups narrow the view: a row is in one view group and in one given group
		$givenGroups = array_values(array_filter($filterGroups, static fn (array $group): bool => $group !== []));
		if ($givenGroups === []) {
			$givenGroups = [[]];
		}

		$combinedGroups = [];
		foreach ($viewGroups as $viewGroup) {
			foreach ($givenGroups as $givenGroup) {
				$group = [...array_values($viewGroup), ...$givenGroup, ...$requestFilters];
				if ($group !== []) {
					$combinedGroups[] = $group;
				}
			}
		}
		return $combinedGroups;
	}

	/**
	 * Checks a condition of a filter group: its column is a column of the table or view, or
	 * a meta field, and its operator fits the column's type.
	 *
	 * @param array<array-key, Column> $columnsByName
	 * @throws BadRequestError
	 */
	private function assertConditionFits(int $columnId, string $operator, array $columnsByName): void {
		$column = $columnsByName[$columnId] ?? null;
		if ($column === null && !isset(self::META_FIELD_TYPES[$columnId])) {
			throw new BadRequestError(sprintf('Column %d of the filter groups is not a column of this table or view.', $columnId));
		}
		$typeKey = $column === null ? self::META_FIELD_TYPES[$columnId] : $this->columnTypeKey($column);
		$filterOperator = FilterOperator::tryFrom($operator);
		/** @var list<FilterOperator> $allowedOperators */
		$allowedOperators = self::OPERATORS_BY_TYPE[$typeKey] ?? [];
		if ($filterOperator === null || !in_array($filterOperator, $allowedOperators, true)) {
			throw new BadRequestError(sprintf('%s does not support the %s operator.', $column?->getTitle() ?? (string)$columnId, $operator));
		}
	}

	/**
	 * Checks the conditions of filter groups against the columns of a table or view, as the
	 * rows listing would, so a widget filter is refused when it is saved rather than when it is read.
	 *
	 * @param list<list<array{columnId: int, operator: string, value: mixed}>> $filterGroups
	 * @param Column[] $columns
	 * @throws BadRequestError
	 */
	public function assertFilterGroupsFit(array $filterGroups, array $columns): void {
		$columnsByName = $this->indexColumnsByName($columns);
		foreach ($filterGroups as $group) {
			foreach ($group as $condition) {
				$this->assertConditionFits((int)$condition['columnId'], (string)$condition['operator'], $columnsByName);
			}
		}
	}
}
