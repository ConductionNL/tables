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
	public const KINDS = [self::KIND_OPEN_PAGE, self::KIND_SET_VALUE];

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
		$page = $settings['page'] ?? null;
		if (!is_string($page) || !in_array($page, $pageSlugs, true)) {
			throw new BadRequestError('Action ' . $index . ' must open a page of this application, named by its slug.');
		}
		return ['page' => $page];
	}

	/**
	 * The actions without those that open the given page.
	 *
	 * @param list<TablesPageAction> $actions
	 * @return list<TablesPageAction>|null null when none are left
	 */
	public static function withoutPage(array $actions, string $slug): ?array {
		$left = array_values(array_filter(
			$actions,
			static fn (array $action): bool => !($action['kind'] === self::KIND_OPEN_PAGE && ($action['settings']['page'] ?? null) === $slug),
		));
		return $left === [] ? null : $left;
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
