<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Service;

use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Errors\InternalError;
use OCA\Tables\Errors\PermissionError;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\MultipleObjectsReturnedException;
use OCP\DB\Exception;

/**
 * Plans the import of a manifest into an existing application: what an import would
 * create, change or keep, matched by slug (columns and views by technical name).
 * The plan compares the manifest with the application as the manifest export gives
 * it, so both sides name every item the same way.
 */
class ManifestImportService {
	public const CREATE = 'create';
	public const CHANGE = 'change';
	public const KEEP = 'keep';
	/** On the instance but not in the manifest: left alone unless the import deletes. */
	public const ABSENT = 'absent';
	/** In the manifest but cannot be applied; the reason says why. */
	public const REFUSE = 'refuse';

	private const TABLE_FIELDS = ['title', 'emoji', 'description'];
	private const COLUMN_FIELDS = ['title', 'subtype', 'mandatory', 'description', 'settings', 'relation'];
	private const VIEW_FIELDS = ['title', 'emoji', 'description', 'columns', 'filter', 'sort'];
	private const PAGE_FIELDS = ['type', 'title', 'icon', 'description', 'widgets'];

	public function __construct(
		private ManifestService $manifestService,
		private ManifestValidator $validator,
	) {
	}

	/**
	 * The dry run of importing a manifest into an application.
	 *
	 * @param array<string, mixed> $manifest
	 * @return array{tables: list<array<string, mixed>>, pages: list<array<string, mixed>>, menu: list<array<string, mixed>>, relations: list<array<string, mixed>>}
	 * @throws BadRequestError when the manifest does not match the manifest schema
	 * @throws PermissionError when the user may not manage the application
	 * @throws InternalError
	 * @throws DoesNotExistException
	 * @throws MultipleObjectsReturnedException
	 * @throws Exception
	 */
	public function preview(int $contextId, array $manifest, string $userId): array {
		$errors = $this->validator->validate($manifest, $this->manifestService->schema());
		if ($errors !== []) {
			throw new BadRequestError('The manifest does not match its schema: ' . implode('; ', array_slice($errors, 0, 10)));
		}
		$current = json_decode(json_encode($this->manifestService->export($contextId, $userId), JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
		$manifest = json_decode(json_encode($manifest, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);

		return [
			'tables' => $this->planTables($current['tables'], $manifest['tables'], array_column($current['dependencies'], 'slug')),
			'pages' => self::planList($current['pages'], $manifest['pages'], 'slug', self::PAGE_FIELDS),
			'menu' => self::planMenu($current['menu'], $manifest['menu']),
			'relations' => self::missingRelationTargets($manifest, array_merge(array_column($current['tables'], 'slug'), array_column($current['dependencies'], 'slug'))),
		];
	}

	/**
	 * @param list<array<string, mixed>> $current
	 * @param list<array<string, mixed>> $incoming
	 * @param list<string> $dependencies slugs of tables the application uses but the user does not own
	 * @return list<array<string, mixed>>
	 */
	private function planTables(array $current, array $incoming, array $dependencies): array {
		$plan = [];
		$currentBySlug = array_column($current, null, 'slug');
		foreach ($incoming as $table) {
			$slug = $table['slug'];
			if (in_array($slug, $dependencies, true)) {
				$plan[] = ['slug' => $slug, 'action' => self::REFUSE, 'reason' => 'owned by someone else'];
				continue;
			}
			$existing = $currentBySlug[$slug] ?? null;
			$columns = $this->planColumns($existing['columns'] ?? [], $table['columns']);
			$views = self::planList($existing['views'] ?? [], $table['views'], 'technicalName', self::VIEW_FIELDS);
			$action = $existing === null ? self::CREATE : self::action($existing, $table, self::TABLE_FIELDS);
			if ($action === self::KEEP && array_filter([...$columns, ...$views], static fn (array $item): bool => $item['action'] !== self::KEEP && $item['action'] !== self::ABSENT) !== []) {
				$action = self::CHANGE;
			}
			$plan[] = ['slug' => $slug, 'action' => $action, 'changed' => $existing === null ? [] : self::changedFields($existing, $table, self::TABLE_FIELDS), 'columns' => $columns, 'views' => $views];
			unset($currentBySlug[$slug]);
		}
		foreach ($currentBySlug as $slug => $table) {
			$plan[] = ['slug' => $slug, 'action' => self::ABSENT, 'changed' => [], 'columns' => [], 'views' => []];
		}
		return $plan;
	}

	/**
	 * Columns by technical name. A column whose type differs is refused: changing the
	 * type could lose the data in its cells.
	 *
	 * @param list<array<string, mixed>> $current
	 * @param list<array<string, mixed>> $incoming
	 * @return list<array<string, mixed>>
	 */
	private function planColumns(array $current, array $incoming): array {
		$currentByName = array_column($current, null, 'technicalName');
		$plan = [];
		foreach ($incoming as $column) {
			$name = $column['technicalName'];
			$existing = $currentByName[$name] ?? null;
			unset($currentByName[$name]);
			if ($existing !== null && $existing['type'] !== $column['type']) {
				$plan[] = ['technicalName' => $name, 'action' => self::REFUSE, 'reason' => 'type ' . $existing['type'] . ' cannot become ' . $column['type']];
				continue;
			}
			$plan[] = [
				'technicalName' => $name,
				'action' => $existing === null ? self::CREATE : self::action($existing, $column, self::COLUMN_FIELDS),
				'changed' => $existing === null ? [] : self::changedFields($existing, $column, self::COLUMN_FIELDS),
			];
		}
		foreach (array_keys($currentByName) as $name) {
			$plan[] = ['technicalName' => (string)$name, 'action' => self::ABSENT, 'changed' => []];
		}
		return $plan;
	}

	/**
	 * @param list<array<string, mixed>> $current
	 * @param list<array<string, mixed>> $incoming
	 * @param list<string> $fields
	 * @return list<array<string, mixed>>
	 */
	private static function planList(array $current, array $incoming, string $key, array $fields): array {
		$currentByKey = array_column($current, null, $key);
		$plan = [];
		foreach ($incoming as $item) {
			$existing = $currentByKey[$item[$key]] ?? null;
			unset($currentByKey[$item[$key]]);
			$plan[] = [
				$key => $item[$key],
				'action' => $existing === null ? self::CREATE : self::action($existing, $item, $fields),
				'changed' => $existing === null ? [] : self::changedFields($existing, $item, $fields),
			];
		}
		foreach (array_keys($currentByKey) as $name) {
			$plan[] = [$key => (string)$name, 'action' => self::ABSENT, 'changed' => []];
		}
		return $plan;
	}

	/**
	 * Menu items by their target: one item per page, table or view, or link.
	 *
	 * @param list<array<string, mixed>> $current
	 * @param list<array<string, mixed>> $incoming
	 * @return list<array<string, mixed>>
	 */
	private static function planMenu(array $current, array $incoming): array {
		$keyed = static function (array $menu): array {
			$byKey = [];
			foreach ($menu as $item) {
				$target = $item['target'];
				ksort($target);
				$byKey[json_encode($target, JSON_THROW_ON_ERROR)] = $item;
			}
			return $byKey;
		};
		$currentByKey = $keyed($current);
		$plan = [];
		foreach ($keyed($incoming) as $key => $item) {
			$existing = $currentByKey[$key] ?? null;
			unset($currentByKey[$key]);
			$plan[] = [
				'target' => $item['target'],
				'action' => $existing === null ? self::CREATE : self::action($existing, $item, ['title', 'icon', 'description']),
				'changed' => $existing === null ? [] : self::changedFields($existing, $item, ['title', 'icon', 'description']),
			];
		}
		foreach ($currentByKey as $item) {
			$plan[] = ['target' => $item['target'], 'action' => self::ABSENT, 'changed' => []];
		}
		return $plan;
	}

	/**
	 * Relation columns whose target table is neither in the manifest nor already used by
	 * the application.
	 *
	 * @param array<string, mixed> $manifest
	 * @param list<string> $known slugs of the tables the application already has
	 * @return list<array{table: string, column: string, target: string}>
	 */
	private static function missingRelationTargets(array $manifest, array $known): array {
		$known = array_merge($known, array_column($manifest['tables'], 'slug'), array_column($manifest['dependencies'], 'slug'));
		$missing = [];
		foreach ($manifest['tables'] as $table) {
			foreach ($table['columns'] as $column) {
				$target = $column['relation']['target']['table'] ?? null;
				if ($target !== null && !in_array($target, $known, true)) {
					$missing[] = ['table' => $table['slug'], 'column' => $column['technicalName'], 'target' => $target];
				}
			}
		}
		return $missing;
	}

	/**
	 * @param array<string, mixed> $existing
	 * @param array<string, mixed> $incoming
	 * @param list<string> $fields
	 */
	private static function action(array $existing, array $incoming, array $fields): string {
		return self::changedFields($existing, $incoming, $fields) === [] ? self::KEEP : self::CHANGE;
	}

	/**
	 * @param array<string, mixed> $existing
	 * @param array<string, mixed> $incoming
	 * @param list<string> $fields
	 * @return list<string>
	 */
	private static function changedFields(array $existing, array $incoming, array $fields): array {
		return array_values(array_filter($fields, static fn (string $field): bool => ($existing[$field] ?? null) != ($incoming[$field] ?? null)));
	}
}
