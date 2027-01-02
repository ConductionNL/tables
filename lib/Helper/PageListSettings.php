<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Helper;

use OCA\Tables\Errors\BadRequestError;

/**
 * How a table or view page lists its rows: the columns it shows, the default sort, the
 * quick filters, and whether a row opens its detail page. Stored on the page, not on the
 * view, so one view can look different on two pages.
 *
 * @psalm-type TablesPageListSort = array{columnId: int, mode: 'ASC'|'DESC'}
 * @psalm-type TablesPageList = array{columns: list<int>, sort: list<TablesPageListSort>, quickFilters: list<int>, opensDetail: bool}
 */
final class PageListSettings {
	public const MAX_COLUMNS = 50;
	public const MAX_SORT_RULES = 3;
	public const MAX_QUICK_FILTERS = 10;
	private const KEYS = ['columns', 'sort', 'quickFilters', 'opensDetail'];

	private function __construct() {
	}

	/**
	 * Checks the list settings of a request. Null or an empty object is the view's own list.
	 *
	 * @param mixed $settings the settings from the request
	 * @param list<int> $columnIds ids of the columns the page's table or view shows
	 * @return TablesPageList|null null for the view's own list
	 * @throws BadRequestError
	 */
	public static function normalize(mixed $settings, array $columnIds): ?array {
		if ($settings === null || $settings === []) {
			return null;
		}
		if (!is_array($settings) || array_is_list($settings)) {
			throw new BadRequestError('The list settings must be an object.');
		}
		$unknown = array_diff(array_keys($settings), self::KEYS);
		if ($unknown !== []) {
			throw new BadRequestError('The list settings do not know: ' . implode(', ', $unknown) . '.');
		}
		$opensDetail = $settings['opensDetail'] ?? true;
		if (!is_bool($opensDetail)) {
			throw new BadRequestError('Whether a row opens its detail page is true or false.');
		}
		return [
			'columns' => self::columnList('columns', $settings['columns'] ?? [], self::MAX_COLUMNS, $columnIds),
			'sort' => self::sortRules($settings['sort'] ?? [], $columnIds),
			'quickFilters' => self::columnList('quickFilters', $settings['quickFilters'] ?? [], self::MAX_QUICK_FILTERS, $columnIds),
			'opensDetail' => $opensDetail,
		];
	}

	/**
	 * The settings without a deleted column.
	 *
	 * @param TablesPageList $settings
	 * @return TablesPageList
	 */
	public static function withoutColumn(array $settings, int $columnId): array {
		$keep = static fn (int $id): bool => $id !== $columnId;
		return [
			'columns' => array_values(array_filter($settings['columns'], $keep)),
			'sort' => array_values(array_filter($settings['sort'], static fn (array $rule): bool => $rule['columnId'] !== $columnId)),
			'quickFilters' => array_values(array_filter($settings['quickFilters'], $keep)),
			'opensDetail' => $settings['opensDetail'],
		];
	}

	/**
	 * Keeps only the given columns in the columns, sort and quick filters of the settings.
	 *
	 * @param array{columns: list<int>, sort: list<array{columnId: int, mode: string}>, quickFilters: list<int>, opensDetail: bool} $settings
	 * @param list<int> $columnIds
	 * @return array{columns: list<int>, sort: list<array{columnId: int, mode: string}>, quickFilters: list<int>, opensDetail: bool}
	 */
	public static function onlyColumns(array $settings, array $columnIds): array {
		$keep = static fn (int $id): bool => in_array($id, $columnIds, true);
		return [
			'columns' => array_values(array_filter($settings['columns'], $keep)),
			'sort' => array_values(array_filter($settings['sort'], static fn (array $rule): bool => $keep($rule['columnId']))),
			'quickFilters' => array_values(array_filter($settings['quickFilters'], $keep)),
			'opensDetail' => $settings['opensDetail'],
		];
	}

	/**
	 * The settings with their column ids swapped for the ids they map to, as after an import.
	 * A column without a new id is left out.
	 *
	 * @param TablesPageList $settings
	 * @param array<array-key, int> $newIds new column ids by old column id
	 * @return TablesPageList
	 */
	public static function withColumnsMapped(array $settings, array $newIds): array {
		$map = static fn (array $ids): array => array_values(array_unique(array_map(static fn (int $id): int => $newIds[$id], array_filter($ids, static fn (int $id): bool => isset($newIds[$id])))));
		$sort = [];
		foreach ($settings['sort'] as $rule) {
			if (isset($newIds[$rule['columnId']])) {
				$sort[] = ['columnId' => $newIds[$rule['columnId']], 'mode' => $rule['mode']];
			}
		}
		return [
			'columns' => $map($settings['columns']),
			'sort' => $sort,
			'quickFilters' => $map($settings['quickFilters']),
			'opensDetail' => $settings['opensDetail'],
		];
	}

	/**
	 * The list settings of a manifest, which name their columns by technical name, with
	 * each name turned into the id `$columnMap` gives it. A column the map lacks is left
	 * out; settings that are not an object read as the view's own list.
	 *
	 * @param mixed $settings `columns` and `quickFilters` as lists of names, `sort` as rules of `column` and `mode`, and `opensDetail`
	 * @param array<string, int> $columnMap the id of each column the page shows, by technical name
	 * @return TablesPageList|null
	 */
	public static function forImport(mixed $settings, array $columnMap): ?array {
		if (!is_array($settings) || array_is_list($settings)) {
			return null;
		}
		$ids = static function (mixed $names) use ($columnMap): array {
			$ids = [];
			foreach (is_array($names) ? $names : [] as $name) {
				if (is_string($name) && isset($columnMap[$name])) {
					$ids[] = $columnMap[$name];
				}
			}
			return $ids;
		};
		$sort = [];
		foreach (is_array($settings['sort'] ?? null) ? $settings['sort'] : [] as $rule) {
			$name = is_array($rule) ? ($rule['column'] ?? null) : null;
			if (is_string($name) && isset($columnMap[$name])) {
				$sort[] = ['columnId' => $columnMap[$name], 'mode' => $rule['mode'] ?? 'ASC'];
			}
		}
		try {
			return self::normalize([
				'columns' => array_slice(array_values(array_unique($ids($settings['columns'] ?? []))), 0, self::MAX_COLUMNS),
				'sort' => array_slice($sort, 0, self::MAX_SORT_RULES),
				'quickFilters' => array_slice(array_values(array_unique($ids($settings['quickFilters'] ?? []))), 0, self::MAX_QUICK_FILTERS),
				'opensDetail' => $settings['opensDetail'] ?? true,
			], array_values($columnMap));
		} catch (BadRequestError) {
			return null;
		}
	}

	/**
	 * The technical names the list settings of a manifest name that `$columnMap` lacks, in
	 * the order they first appear.
	 *
	 * @param array<string, int> $columnMap the id of each column the page shows, by technical name
	 * @return list<string>
	 */
	public static function unknownColumns(mixed $settings, array $columnMap): array {
		if (!is_array($settings)) {
			return [];
		}
		$names = [
			...(is_array($settings['columns'] ?? null) ? $settings['columns'] : []),
			...array_map(static fn (mixed $rule): mixed => is_array($rule) ? ($rule['column'] ?? null) : null, is_array($settings['sort'] ?? null) ? $settings['sort'] : []),
			...(is_array($settings['quickFilters'] ?? null) ? $settings['quickFilters'] : []),
		];
		return array_values(array_unique(array_filter($names, static fn (mixed $name): bool => is_string($name) && !isset($columnMap[$name]))));
	}

	/**
	 * @param TablesPageList|null $settings
	 * @throws \JsonException
	 */
	public static function encode(?array $settings): ?string {
		return $settings === null ? null : json_encode($settings, JSON_THROW_ON_ERROR);
	}

	/**
	 * The stored settings; a broken stored value reads as the view's own list.
	 *
	 * @return TablesPageList|null
	 */
	public static function decode(?string $stored): ?array {
		if ($stored === null || $stored === '') {
			return null;
		}
		try {
			$decoded = json_decode($stored, true, 8, JSON_THROW_ON_ERROR);
		} catch (\JsonException) {
			return null;
		}
		$columnIds = [];
		foreach (['columns', 'quickFilters'] as $key) {
			foreach (is_array($decoded[$key] ?? null) ? $decoded[$key] : [] as $id) {
				if (is_int($id)) {
					$columnIds[] = $id;
				}
			}
		}
		foreach (is_array($decoded['sort'] ?? null) ? $decoded['sort'] : [] as $rule) {
			if (is_array($rule) && is_int($rule['columnId'] ?? null)) {
				$columnIds[] = $rule['columnId'];
			}
		}
		try {
			return self::normalize($decoded, $columnIds);
		} catch (BadRequestError) {
			return null;
		}
	}

	/**
	 * @param list<int> $columnIds
	 * @return list<int>
	 * @throws BadRequestError
	 */
	private static function columnList(string $key, mixed $requested, int $max, array $columnIds): array {
		if (!is_array($requested) || !array_is_list($requested) || count($requested) > $max) {
			throw new BadRequestError('The ' . $key . ' of the list are a list of at most ' . $max . ' column ids.');
		}
		foreach ($requested as $columnId) {
			if (!is_int($columnId) || !in_array($columnId, $columnIds, true)) {
				throw new BadRequestError('The ' . $key . ' of the list name a column the page does not show.');
			}
		}
		return array_values(array_unique($requested));
	}

	/**
	 * @param list<int> $columnIds
	 * @return list<TablesPageListSort>
	 * @throws BadRequestError
	 */
	private static function sortRules(mixed $requested, array $columnIds): array {
		if (!is_array($requested) || !array_is_list($requested) || count($requested) > self::MAX_SORT_RULES) {
			throw new BadRequestError('The sort of the list is a list of at most ' . self::MAX_SORT_RULES . ' rules.');
		}
		$rules = [];
		$seen = [];
		foreach ($requested as $index => $rule) {
			$columnId = is_array($rule) ? ($rule['columnId'] ?? null) : null;
			$mode = is_array($rule) ? ($rule['mode'] ?? 'ASC') : null;
			if (!is_int($columnId) || !in_array($columnId, $columnIds, true)) {
				throw new BadRequestError('Sort rule ' . $index . ' names a column the page does not show.');
			}
			if ($mode !== 'ASC' && $mode !== 'DESC') {
				throw new BadRequestError('Sort rule ' . $index . ' sorts ASC or DESC.');
			}
			if (isset($seen[$columnId])) {
				throw new BadRequestError('The sort of the list names column ' . $columnId . ' twice.');
			}
			$seen[$columnId] = true;
			$rules[] = ['columnId' => $columnId, 'mode' => $mode];
		}
		return $rules;
	}
}
