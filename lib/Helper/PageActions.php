<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Helper;

use OCA\Tables\Errors\BadRequestError;

/**
 * The actions of a page: buttons with a label, an optional icon, a kind and the settings of
 * that kind, stored as a JSON list. The list of kinds is open; a kind the server does not
 * run yet is refused, so nothing is stored that no client can run.
 *
 * @psalm-type TablesPageAction = array{id: string, label: string, icon: ?string, kind: string, settings: array<string, mixed>}
 */
final class PageActions {
	public const KIND_OPEN_PAGE = 'open_page';
	public const KIND_SET_VALUE = 'set_value';
	public const KIND_CREATE_ROW = 'create_row';

	/** Kinds the server accepts */
	public const KINDS = [self::KIND_OPEN_PAGE, self::KIND_SET_VALUE, self::KIND_CREATE_ROW];

	/** Most column values a create row action fills */
	public const MAX_VALUES = 50;

	public const MAX_ACTIONS = 20;
	public const MAX_LABEL_LENGTH = 100;
	public const MAX_ICON_LENGTH = 100;
	private const ID_PATTERN = '/^[a-z0-9][a-z0-9_-]{0,39}$/';

	private function __construct() {
	}

	/**
	 * Checks the actions of a request. Null or an empty list removes all actions.
	 *
	 * @param mixed $actions the list from the request
	 * @param list<string> $pageSlugs slugs of the pages of the application
	 * @param list<int> $nodeRelIds node relation ids of the tables and views of the application
	 * @return list<TablesPageAction>|null null for no actions
	 * @throws BadRequestError
	 */
	public static function normalize(mixed $actions, array $pageSlugs, array $nodeRelIds = []): ?array {
		if ($actions === null || $actions === []) {
			return null;
		}
		if (!is_array($actions) || !array_is_list($actions)) {
			throw new BadRequestError('Actions must be a list.');
		}
		if (count($actions) > self::MAX_ACTIONS) {
			throw new BadRequestError('A page holds at most ' . self::MAX_ACTIONS . ' actions.');
		}
		$result = [];
		$seenIds = [];
		foreach ($actions as $index => $action) {
			if (!is_array($action)) {
				throw new BadRequestError('Action ' . $index . ' must be an object.');
			}
			$id = $action['id'] ?? null;
			if (!is_string($id) || preg_match(self::ID_PATTERN, $id) !== 1) {
				throw new BadRequestError('Action ' . $index . ' needs an id of lower case letters, digits, - and _, at most 40.');
			}
			if (isset($seenIds[$id])) {
				throw new BadRequestError('Action ' . $index . ' has the id of another action.');
			}
			$seenIds[$id] = true;
			$label = is_string($action['label'] ?? null) ? trim($action['label']) : '';
			if ($label === '' || mb_strlen($label) > self::MAX_LABEL_LENGTH) {
				throw new BadRequestError('Action ' . $index . ' needs a label of at most ' . self::MAX_LABEL_LENGTH . ' characters.');
			}
			$icon = $action['icon'] ?? null;
			if ($icon !== null && (!is_string($icon) || mb_strlen($icon) > self::MAX_ICON_LENGTH)) {
				throw new BadRequestError('The icon of action ' . $index . ' must be a name of at most ' . self::MAX_ICON_LENGTH . ' characters.');
			}
			$kind = $action['kind'] ?? null;
			if (!is_string($kind) || !in_array($kind, self::KINDS, true)) {
				throw new BadRequestError('Action ' . $index . ' has an unknown kind; known: ' . implode(', ', self::KINDS) . '.');
			}
			$settings = $action['settings'] ?? [];
			if (!is_array($settings)) {
				throw new BadRequestError('The settings of action ' . $index . ' must be an object.');
			}
			$result[] = [
				'id' => $id,
				'label' => $label,
				'icon' => $icon === '' ? null : $icon,
				'kind' => $kind,
				'settings' => self::settings($index, $kind, $settings, $pageSlugs, $nodeRelIds),
			];
		}
		return $result;
	}

	/**
	 * @param array<array-key, mixed> $settings
	 * @param list<string> $pageSlugs
	 * @param list<int> $nodeRelIds
	 * @return array<string, mixed>
	 * @throws BadRequestError
	 */
	private static function settings(int $index, string $kind, array $settings, array $pageSlugs, array $nodeRelIds): array {
		if ($kind === self::KIND_SET_VALUE) {
			$nodeRelId = $settings['nodeRelId'] ?? null;
			if (!is_int($nodeRelId) || !in_array($nodeRelId, $nodeRelIds, true)) {
				throw new BadRequestError('Action ' . $index . ' must set a value in a table or view of this application, named by its {nodeRelId}.');
			}
			$columnId = $settings['columnId'] ?? null;
			if (!is_int($columnId) || $columnId <= 0) {
				throw new BadRequestError('Action ' . $index . ' needs the id of the column to set.');
			}
			$value = $settings['value'] ?? null;
			if ($value !== null && !is_scalar($value)) {
				throw new BadRequestError('Action ' . $index . ' sets a single value: text, a number, true or false, or null.');
			}
			return ['nodeRelId' => $nodeRelId, 'columnId' => $columnId, 'value' => $value];
		}
		if ($kind === self::KIND_CREATE_ROW) {
			return self::createRowSettings($index, $settings, $pageSlugs, $nodeRelIds);
		}
		$page = $settings['page'] ?? null;
		if (!is_string($page) || !in_array($page, $pageSlugs, true)) {
			throw new BadRequestError('Action ' . $index . ' must open a page of this application, named by its slug.');
		}
		return ['page' => $page];
	}

	/**
	 * A create row action names the table or view to add to, the values to fill in and,
	 * optionally, the page that opens on the new row.
	 *
	 * @param array<array-key, mixed> $settings
	 * @param list<string> $pageSlugs
	 * @param list<int> $nodeRelIds
	 * @return array{nodeRelId: int, values: list<array{columnId: int, value: scalar|null}>, page: ?string}
	 * @throws BadRequestError
	 */
	private static function createRowSettings(int $index, array $settings, array $pageSlugs, array $nodeRelIds): array {
		$nodeRelId = $settings['nodeRelId'] ?? null;
		if (!is_int($nodeRelId) || !in_array($nodeRelId, $nodeRelIds, true)) {
			throw new BadRequestError('Action ' . $index . ' must add a row to a table or view of this application, named by its {nodeRelId}.');
		}
		$values = $settings['values'] ?? [];
		if (!is_array($values) || !array_is_list($values) || count($values) > self::MAX_VALUES) {
			throw new BadRequestError('The values of action ' . $index . ' must be a list of at most ' . self::MAX_VALUES . ' {columnId, value} pairs.');
		}
		$seenColumns = [];
		$cleanValues = [];
		foreach ($values as $value) {
			$columnId = is_array($value) ? ($value['columnId'] ?? null) : null;
			if (!is_int($columnId) || $columnId <= 0 || isset($seenColumns[$columnId])) {
				throw new BadRequestError('Each value of action ' . $index . ' needs the id of a column, once.');
			}
			$seenColumns[$columnId] = true;
			$cell = $value['value'] ?? null;
			if ($cell !== null && !is_scalar($cell)) {
				throw new BadRequestError('Action ' . $index . ' fills a column with a single value: text, a number, true or false, or null.');
			}
			$cleanValues[] = ['columnId' => $columnId, 'value' => $cell];
		}
		$page = $settings['page'] ?? null;
		if ($page === '') {
			$page = null;
		}
		if ($page !== null && (!is_string($page) || !in_array($page, $pageSlugs, true))) {
			throw new BadRequestError('Action ' . $index . ' may open the new row on a page of this application only, named by its slug.');
		}
		return ['nodeRelId' => $nodeRelId, 'values' => $cleanValues, 'page' => $page];
	}

	/**
	 * The actions without those that open the given page.
	 *
	 * @param list<TablesPageAction> $actions
	 * @return list<TablesPageAction>|null null when none are left
	 */
	public static function withoutPage(array $actions, string $slug): ?array {
		$left = [];
		foreach ($actions as $action) {
			if (($action['settings']['page'] ?? null) === $slug) {
				if ($action['kind'] === self::KIND_OPEN_PAGE) {
					continue;
				}
				// A create row action still adds its row; it no longer opens a page
				$action['settings']['page'] = null;
			}
			$left[] = $action;
		}
		return $left === [] ? null : $left;
	}

	/**
	 * The actions without the set value and create row actions that write to one of the
	 * given tables or views: without their node they have nothing left to write to.
	 *
	 * @param list<TablesPageAction> $actions
	 * @param list<int> $nodeRelIds node relation ids leaving the application
	 * @return list<TablesPageAction>|null null when none are left
	 */
	public static function withoutNodeRels(array $actions, array $nodeRelIds): ?array {
		$left = array_values(array_filter(
			$actions,
			static fn (array $action): bool => !in_array($action['settings']['nodeRelId'] ?? null, $nodeRelIds, true),
		));
		return $left === [] ? null : $left;
	}

	/**
	 * The actions without a deleted column: a set value action on it goes, a create row
	 * action keeps its other values.
	 *
	 * @param list<TablesPageAction> $actions
	 * @return list<TablesPageAction>|null null when none are left
	 */
	public static function withoutColumn(array $actions, int $columnId): ?array {
		$left = [];
		foreach ($actions as $action) {
			if ($action['kind'] === self::KIND_SET_VALUE && ($action['settings']['columnId'] ?? null) === $columnId) {
				continue;
			}
			if ($action['kind'] === self::KIND_CREATE_ROW && is_array($action['settings']['values'] ?? null)) {
				$action['settings']['values'] = array_values(array_filter(
					$action['settings']['values'],
					static fn (mixed $value): bool => !is_array($value) || ($value['columnId'] ?? null) !== $columnId,
				));
			}
			$left[] = $action;
		}
		return $left === [] ? null : $left;
	}

	/**
	 * The actions without what points at a page, table, view or column that is gone: an
	 * open page action to a missing page and a set value action on a missing node or
	 * column go; a create row action on a missing node goes, one opening a missing page
	 * no longer opens it and one filling a missing column keeps its other values.
	 *
	 * @param list<TablesPageAction> $actions
	 * @param list<string> $pageSlugs the pages of the application
	 * @param list<int> $nodeRelIds the tables and views of the application
	 * @param list<int> $columnIds the columns that exist among those the actions name
	 * @return list<TablesPageAction>|null null when none are left
	 */
	public static function withoutDangling(array $actions, array $pageSlugs, array $nodeRelIds, array $columnIds): ?array {
		$left = [];
		foreach ($actions as $action) {
			$settings = $action['settings'];
			if ($action['kind'] !== self::KIND_OPEN_PAGE && !in_array($settings['nodeRelId'] ?? null, $nodeRelIds, true)) {
				continue;
			}
			$page = $settings['page'] ?? null;
			if ($page !== null && !in_array($page, $pageSlugs, true)) {
				if ($action['kind'] === self::KIND_OPEN_PAGE) {
					continue;
				}
				$action['settings']['page'] = null;
			}
			if ($action['kind'] === self::KIND_SET_VALUE && !in_array($settings['columnId'] ?? null, $columnIds, true)) {
				continue;
			}
			if ($action['kind'] === self::KIND_CREATE_ROW && is_array($settings['values'] ?? null)) {
				$action['settings']['values'] = array_values(array_filter(
					$settings['values'],
					static fn (mixed $value): bool => is_array($value) && in_array($value['columnId'] ?? null, $columnIds, true),
				));
			}
			$left[] = $action;
		}
		return $left === [] ? null : $left;
	}

	/**
	 * The actions of an export, pointed at the pages, tables and views of the import. An open
	 * page action comes along when its page did. A set value or create row action comes along
	 * only when its table or view and every column it writes did, as column ids are only
	 * unique per instance and an unmapped one could name a column of an unrelated table. A
	 * create row action whose page did not come along still adds its row.
	 *
	 * @param mixed $actions the actions as exported
	 * @param array<string, string> $slugMap imported slugs by exported slug
	 * @param array<int, int> $nodeRelMap imported node relation ids by exported id
	 * @param array<int, int> $columnMap imported column ids by exported id
	 * @return list<array<string, mixed>> the actions to store, for {@see self::normalize()}
	 */
	public static function forImport(mixed $actions, array $slugMap, array $nodeRelMap = [], array $columnMap = []): array {
		if (!is_array($actions)) {
			return [];
		}
		$imported = [];
		foreach ($actions as $action) {
			if (!is_array($action) || !is_array($action['settings'] ?? null)) {
				continue;
			}
			$settings = match ($action['kind'] ?? null) {
				self::KIND_OPEN_PAGE => self::importedOpenPage($action['settings'], $slugMap),
				self::KIND_SET_VALUE => self::importedSetValue($action['settings'], $nodeRelMap, $columnMap),
				self::KIND_CREATE_ROW => self::importedCreateRow($action['settings'], $slugMap, $nodeRelMap, $columnMap),
				default => null,
			};
			if ($settings !== null) {
				$action['settings'] = $settings;
				$imported[] = $action;
			}
		}
		return $imported;
	}

	/**
	 * @param array<array-key, mixed> $settings
	 * @param array<string, string> $slugMap
	 * @return array{page: string}|null
	 */
	private static function importedOpenPage(array $settings, array $slugMap): ?array {
		$slug = $settings['page'] ?? null;
		return is_string($slug) && isset($slugMap[$slug]) ? ['page' => $slugMap[$slug]] : null;
	}

	/**
	 * @param array<array-key, mixed> $settings
	 * @param array<int, int> $nodeRelMap
	 * @param array<int, int> $columnMap
	 * @return array<array-key, mixed>|null
	 */
	private static function importedSetValue(array $settings, array $nodeRelMap, array $columnMap): ?array {
		$nodeRelId = $settings['nodeRelId'] ?? null;
		$columnId = $settings['columnId'] ?? null;
		if (!is_int($nodeRelId) || !isset($nodeRelMap[$nodeRelId]) || !is_int($columnId) || !isset($columnMap[$columnId])) {
			return null;
		}
		return ['nodeRelId' => $nodeRelMap[$nodeRelId], 'columnId' => $columnMap[$columnId]] + $settings;
	}

	/**
	 * @param array<array-key, mixed> $settings
	 * @param array<string, string> $slugMap
	 * @param array<int, int> $nodeRelMap
	 * @param array<int, int> $columnMap
	 * @return array<array-key, mixed>|null
	 */
	private static function importedCreateRow(array $settings, array $slugMap, array $nodeRelMap, array $columnMap): ?array {
		$nodeRelId = $settings['nodeRelId'] ?? null;
		if (!is_int($nodeRelId) || !isset($nodeRelMap[$nodeRelId])) {
			return null;
		}
		$values = [];
		foreach (is_array($settings['values'] ?? null) ? $settings['values'] : [] as $value) {
			$columnId = is_array($value) ? ($value['columnId'] ?? null) : null;
			if (!is_int($columnId) || !isset($columnMap[$columnId])) {
				return null;
			}
			$values[] = ['columnId' => $columnMap[$columnId]] + $value;
		}
		$page = $settings['page'] ?? null;
		return [
			'nodeRelId' => $nodeRelMap[$nodeRelId],
			'values' => $values,
			'page' => is_string($page) ? ($slugMap[$page] ?? null) : null,
		];
	}

	/**
	 * The ids of the columns the actions write to.
	 *
	 * @param list<TablesPageAction> $actions
	 * @return list<int>
	 */
	public static function columnIds(array $actions): array {
		$ids = [];
		foreach ($actions as $action) {
			$settings = $action['settings'];
			if ($action['kind'] === self::KIND_SET_VALUE && is_int($settings['columnId'] ?? null)) {
				$ids[] = $settings['columnId'];
			}
			if ($action['kind'] === self::KIND_CREATE_ROW && is_array($settings['values'] ?? null)) {
				foreach ($settings['values'] as $value) {
					if (is_array($value) && is_int($value['columnId'] ?? null)) {
						$ids[] = $value['columnId'];
					}
				}
			}
		}
		return array_values(array_unique($ids));
	}

	/**
	 * @return list<TablesPageAction>|null
	 */
	public static function decode(?string $stored): ?array {
		if ($stored === null || $stored === '') {
			return null;
		}
		$decoded = json_decode($stored, true);
		if (!is_array($decoded) || !array_is_list($decoded) || $decoded === []) {
			return null;
		}
		/** @var list<TablesPageAction> $decoded */
		return $decoded;
	}

	/**
	 * @param list<TablesPageAction>|null $actions
	 */
	public static function encode(?array $actions): ?string {
		return $actions === null || $actions === [] ? null : json_encode($actions, JSON_THROW_ON_ERROR);
	}
}
