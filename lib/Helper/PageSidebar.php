<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Helper;

use OCA\Tables\Errors\BadRequestError;

/**
 * The sidebar of a detail page: which tabs it shows, in which order, and which columns a
 * tab reads. A tab that is not listed shows in the default order after the listed ones.
 *
 * @psalm-type TablesSidebarTab = array{tab: string, visible: bool, columnIds: list<int>}
 */
final class PageSidebar {
	public const TAB_FILES = 'files';
	public const TAB_RELATIONS = 'relations';
	public const TAB_ACTIVITY = 'activity';
	/** The tabs in their default order */
	public const TABS = [self::TAB_FILES, self::TAB_RELATIONS, self::TAB_ACTIVITY];
	/** The tabs that read columns of the table */
	private const COLUMN_TABS = [self::TAB_FILES, self::TAB_RELATIONS];
	public const MAX_COLUMNS_PER_TAB = 50;

	private function __construct() {
	}

	/**
	 * Checks the sidebar of a request. Null or an empty list is the default sidebar.
	 *
	 * @param mixed $tabs the list from the request
	 * @param list<int> $columnIds ids of the columns of the table the page shows
	 * @return list<TablesSidebarTab>|null null for the default sidebar
	 * @throws BadRequestError
	 */
	public static function normalize(mixed $tabs, array $columnIds): ?array {
		if ($tabs === null || $tabs === []) {
			return null;
		}
		if (!is_array($tabs) || !array_is_list($tabs)) {
			throw new BadRequestError('The sidebar must be a list of tabs.');
		}
		$result = [];
		$seen = [];
		foreach ($tabs as $index => $tab) {
			$name = is_array($tab) ? ($tab['tab'] ?? null) : null;
			if (!is_string($name) || !in_array($name, self::TABS, true)) {
				throw new BadRequestError('Sidebar tab ' . $index . ' must be one of: ' . implode(', ', self::TABS) . '.');
			}
			if (isset($seen[$name])) {
				throw new BadRequestError('The sidebar lists the ' . $name . ' tab twice.');
			}
			$seen[$name] = true;
			$visible = $tab['visible'] ?? true;
			if (!is_bool($visible)) {
				throw new BadRequestError('Sidebar tab ' . $index . ' is visible or not: true or false.');
			}
			$result[] = ['tab' => $name, 'visible' => $visible, 'columnIds' => self::tabColumns($index, $name, $tab['columnIds'] ?? [], $columnIds)];
		}
		return $result;
	}

	/**
	 * @param list<int> $columnIds
	 * @return list<int>
	 * @throws BadRequestError
	 */
	private static function tabColumns(int $index, string $name, mixed $requested, array $columnIds): array {
		if ($requested === null || $requested === []) {
			return [];
		}
		if (!in_array($name, self::COLUMN_TABS, true)) {
			throw new BadRequestError('The ' . $name . ' tab reads no columns.');
		}
		if (!is_array($requested) || !array_is_list($requested) || count($requested) > self::MAX_COLUMNS_PER_TAB) {
			throw new BadRequestError('Sidebar tab ' . $index . ' reads a list of at most ' . self::MAX_COLUMNS_PER_TAB . ' column ids.');
		}
		foreach ($requested as $columnId) {
			if (!is_int($columnId) || !in_array($columnId, $columnIds, true)) {
				throw new BadRequestError('Sidebar tab ' . $index . ' reads a column that is not in the table of this page.');
			}
		}
		return array_values(array_unique($requested));
	}

	/**
	 * The tabs in the order the page shows them: the listed ones first, then the others in
	 * their default order, visible.
	 *
	 * @param list<TablesSidebarTab>|null $tabs
	 * @return list<TablesSidebarTab>
	 */
	public static function effective(?array $tabs): array {
		$listed = [];
		foreach ($tabs ?? [] as $tab) {
			$listed[$tab['tab']] = $tab;
		}
		foreach (self::TABS as $name) {
			$listed[$name] ??= ['tab' => $name, 'visible' => true, 'columnIds' => []];
		}
		return array_values($listed);
	}

	/**
	 * The sidebar of an export, pointed at the columns of the import. A column that did not
	 * come along leaves its tab, as column ids are only unique per instance, and a tab none of
	 * whose columns came along is hidden.
	 *
	 * @param mixed $tabs the sidebar as exported
	 * @param array<int, int> $columnMap imported column ids by exported id
	 * @return list<TablesSidebarTab>|null null for the default sidebar
	 */
	public static function forImport(mixed $tabs, array $columnMap): ?array {
		if (!is_array($tabs) || !array_is_list($tabs)) {
			return null;
		}
		$imported = [];
		foreach ($tabs as $tab) {
			if (!is_array($tab)) {
				continue;
			}
			$columnIds = [];
			foreach (is_array($tab['columnIds'] ?? null) ? $tab['columnIds'] : [] as $columnId) {
				if (is_int($columnId) && isset($columnMap[$columnId])) {
					$columnIds[] = $columnMap[$columnId];
				}
			}
			$imported[] = self::withColumns($tab, $columnIds);
		}
		try {
			return self::normalize($imported, array_values($columnMap));
		} catch (BadRequestError) {
			return null;
		}
	}

	/**
	 * The sidebar without a deleted column. A tab that read only that column is hidden.
	 *
	 * @param list<TablesSidebarTab> $tabs
	 * @return list<TablesSidebarTab>
	 */
	public static function withoutColumn(array $tabs, int $columnId): array {
		return array_map(static fn (array $tab): array => self::withColumns($tab, array_values(array_filter($tab['columnIds'], static fn (int $id): bool => $id !== $columnId))), $tabs);
	}

	/**
	 * A tab with fewer columns. An empty list means every column, so a tab that loses the
	 * last column it was limited to is hidden instead.
	 *
	 * @param array<array-key, mixed> $tab
	 * @param list<int> $columnIds
	 * @return array<array-key, mixed>
	 */
	private static function withColumns(array $tab, array $columnIds): array {
		if ($columnIds === [] && is_array($tab['columnIds'] ?? null) && $tab['columnIds'] !== []) {
			$tab['visible'] = false;
		}
		$tab['columnIds'] = $columnIds;
		return $tab;
	}

	/**
	 * @return list<TablesSidebarTab>|null
	 */
	public static function decode(?string $stored): ?array {
		if ($stored === null || $stored === '') {
			return null;
		}
		try {
			$tabs = json_decode($stored, true, 8, JSON_THROW_ON_ERROR);
			return self::normalize($tabs, self::columnIdsOf($tabs));
		} catch (\JsonException|BadRequestError) {
			return null;
		}
	}

	/**
	 * @param list<TablesSidebarTab>|null $tabs
	 * @throws \JsonException
	 */
	public static function encode(?array $tabs): ?string {
		return $tabs === null || $tabs === [] ? null : json_encode($tabs, JSON_THROW_ON_ERROR);
	}

	/**
	 * @return list<int> the column ids a stored sidebar names
	 */
	private static function columnIdsOf(mixed $tabs): array {
		$ids = [];
		foreach (is_array($tabs) ? $tabs : [] as $tab) {
			foreach (is_array($tab) && is_array($tab['columnIds'] ?? null) ? $tab['columnIds'] : [] as $id) {
				if (is_int($id)) {
					$ids[] = $id;
				}
			}
		}
		return $ids;
	}
}
