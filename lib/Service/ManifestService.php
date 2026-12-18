<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Service;

use OCA\Tables\AppInfo\Application;
use OCA\Tables\Db\Column;
use OCA\Tables\Db\ColumnMapper;
use OCA\Tables\Db\Context;
use OCA\Tables\Db\ContextMapper;
use OCA\Tables\Db\Table;
use OCA\Tables\Db\TableMapper;
use OCA\Tables\Db\View;
use OCA\Tables\Db\ViewMapper;
use OCA\Tables\Errors\InternalError;
use OCA\Tables\Errors\PermissionError;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\MultipleObjectsReturnedException;
use OCP\DB\Exception;

/**
 * Exports an application as a versioned manifest. The manifest names tables and
 * pages by slug and columns and views by technical name, never by database id, so it
 * can be kept in a repository and installed on another instance.
 */
class ManifestService {
	public const FORMAT = 'nextcloud-tables-application';
	public const FORMAT_VERSION = 1;
	public const SCHEMA_FILE = __DIR__ . '/../Manifest/application-manifest.v1.schema.json';

	private const SLUG_MAX_LENGTH = 64;

	/** Column fields that describe the column itself, by column type. */
	private const COLUMN_SETTINGS = [
		Column::TYPE_NUMBER => ['numberDefault', 'numberMin', 'numberMax', 'numberDecimals', 'numberPrefix', 'numberSuffix'],
		Column::TYPE_TEXT => ['textDefault', 'textAllowedPattern', 'textMaxLength', 'textUnique'],
		Column::TYPE_SELECTION => ['selectionOptions', 'selectionDefault'],
		Column::TYPE_DATETIME => ['datetimeDefault'],
		Column::TYPE_USERGROUP => ['usergroupDefault', 'usergroupMultipleItems', 'usergroupSelectUsers', 'usergroupSelectGroups', 'usergroupSelectTeams', 'showUserStatus'],
	];

	public function __construct(
		private ContextMapper $contextMapper,
		private TableMapper $tableMapper,
		private ViewMapper $viewMapper,
		private ColumnMapper $columnMapper,
		private PermissionsService $permissionsService,
		private ContextService $contextService,
		private MenuService $menuService,
		private ManifestValidator $validator,
	) {
	}

	/**
	 * The manifest of an application. Tables and views the user may not read are left
	 * out; a readable table owned by someone else is named under `dependencies` instead
	 * of carrying its structure, because an importer could not re-create it.
	 *
	 * @return array<string, mixed>
	 * @throws PermissionError when the user may not manage the application
	 * @throws InternalError when the export does not validate against the manifest schema
	 * @throws DoesNotExistException
	 * @throws MultipleObjectsReturnedException
	 * @throws Exception
	 */
	public function export(int $contextId, string $userId): array {
		$context = $this->contextMapper->findById($contextId, $userId);
		if (!$this->permissionsService->canManageContext($context, $userId)) {
			throw new PermissionError('User may not export application ' . $contextId);
		}

		$nodes = $context->getNodes() ?? [];
		[$tables, $views] = $this->readableNodes($nodes, $userId);

		$tableSlugs = self::uniqueSlugs(array_map(static fn (Table $table): string => (string)$table->getTitle(), $tables), 'table');
		$columnsByTable = [];
		$columnRefs = [];
		foreach ($tables as $tableId => $table) {
			$columns = $this->columnMapper->findAllByTable($tableId);
			$names = self::uniqueSlugs(array_map(static fn (Column $column): string => $column->getTechnicalName() ?: (string)$column->getTitle(), $columns), 'column', '_');
			foreach ($columns as $index => $column) {
				$columnRefs[$column->getId()] = ['table' => $tableSlugs[$tableId], 'column' => $names[$index]];
			}
			$columnsByTable[$tableId] = $columns;
		}

		$manifestTables = [];
		$dependencies = [];
		foreach ($tables as $tableId => $table) {
			if ($table->getOwnership() !== $userId) {
				$dependencies[] = ['slug' => $tableSlugs[$tableId], 'title' => (string)$table->getTitle()];
				continue;
			}
			$manifestTables[] = $this->exportTable($table, $tableSlugs[$tableId], $columnsByTable[$tableId], $columnRefs, $tableSlugs, $userId);
		}

		$nodeRefs = [];
		foreach ($nodes as $relId => $node) {
			$ref = $this->nodeRef($node, $tables, $views, $tableSlugs);
			if ($ref !== null) {
				$nodeRefs[$relId] = $ref;
			}
		}

		$manifest = [
			'format' => self::FORMAT,
			'formatVersion' => self::FORMAT_VERSION,
			'application' => [
				'slug' => self::slugify((string)$context->getName(), 'application'),
				'name' => (string)$context->getName(),
				'icon' => $context->getIcon(),
				'description' => (string)$context->getDescription(),
			],
			'tables' => $manifestTables,
			'dependencies' => $dependencies,
			'nodes' => array_values(array_map(static fn (int $relId): array => $nodeRefs[$relId] + ['permissions' => (int)$nodes[$relId]['permissions']], array_keys($nodeRefs))),
			'pages' => $this->exportPages($this->contextService->getPagesWithWidgets($context), $nodeRefs),
			'menu' => $this->exportMenu($context, $tables, $views, $tableSlugs),
			'links' => [],
		];

		$errors = $this->validator->validate($manifest, $this->schema());
		if ($errors !== []) {
			throw new InternalError('Exported manifest does not match its schema: ' . implode('; ', $errors));
		}
		return $manifest;
	}

	/**
	 * The manifest JSON Schema shipped with the app.
	 *
	 * @return array<string, mixed>
	 */
	public function schema(): array {
		return json_decode((string)file_get_contents(self::SCHEMA_FILE), true, 512, JSON_THROW_ON_ERROR);
	}

	/**
	 * The tables and views of the application the user may read, by id. A view also
	 * brings its table, so its columns can be named.
	 *
	 * @param array<array-key, array{id: int, node_id: int, node_type: int, permissions: int}> $nodes
	 * @return array{0: array<int, Table>, 1: array<int, View>}
	 */
	private function readableNodes(array $nodes, string $userId): array {
		$tables = [];
		$views = [];
		foreach ($nodes as $node) {
			try {
				if ($node['node_type'] === Application::NODE_TYPE_TABLE) {
					$table = $this->tableMapper->find($node['node_id']);
					if ($this->permissionsService->canReadTable($table, $userId)) {
						$tables[$table->getId()] = $table;
					}
				} elseif ($node['node_type'] === Application::NODE_TYPE_VIEW) {
					$view = $this->viewMapper->find($node['node_id']);
					if ($this->permissionsService->canReadColumnsByViewId($view->getId(), $userId)) {
						$views[$view->getId()] = $view;
						$tables[$view->getTableId()] ??= $this->tableMapper->find($view->getTableId());
					}
				}
			} catch (DoesNotExistException) {
				continue;
			}
		}
		ksort($tables);
		return [$tables, $views];
	}

	/**
	 * @param list<Column> $columns
	 * @param array<int, array{table: string, column: string}> $columnRefs
	 * @param array<int, string> $tableSlugs
	 * @return array<string, mixed>
	 */
	private function exportTable(Table $table, string $slug, array $columns, array $columnRefs, array $tableSlugs, string $userId): array {
		$views = array_values(array_filter(
			$this->viewMapper->findAll($table->getId()),
			fn (View $view): bool => $this->permissionsService->canReadColumnsByViewId($view->getId(), $userId),
		));
		$viewNames = self::uniqueSlugs(array_map(static fn (View $view): string => $view->getTechnicalName() ?: (string)$view->getTitle(), $views), 'view', '_');

		return [
			'slug' => $slug,
			'title' => (string)$table->getTitle(),
			'emoji' => $table->getEmoji(),
			'description' => (string)$table->getDescription(),
			'columns' => array_map(fn (Column $column): array => $this->exportColumn($column, $columnRefs, $tableSlugs), $columns),
			'views' => array_map(fn (View $view, int $index): array => $this->exportView($view, $viewNames[$index], $columnRefs), $views, array_keys($views)),
		];
	}

	/**
	 * @param array<int, array{table: string, column: string}> $columnRefs
	 * @param array<int, string> $tableSlugs
	 * @return array<string, mixed>
	 */
	private function exportColumn(Column $column, array $columnRefs, array $tableSlugs): array {
		$serialized = $column->jsonSerialize();
		$settings = [];
		foreach (self::COLUMN_SETTINGS[$serialized['type']] ?? [] as $key) {
			if ($serialized[$key] !== null && $serialized[$key] !== '' && $serialized[$key] !== []) {
				$settings[$key] = $serialized[$key];
			}
		}
		$exported = [
			'technicalName' => $columnRefs[$column->getId()]['column'],
			'title' => $serialized['title'],
			'type' => $serialized['type'],
			'subtype' => $serialized['subtype'],
			'mandatory' => (bool)$serialized['mandatory'],
			'description' => (string)$serialized['description'],
			'settings' => (object)$settings,
		];
		if ($serialized['type'] === Column::TYPE_RELATION) {
			$exported['relation'] = $this->exportRelation($column->getCustomSettingsArray(), $columnRefs, $tableSlugs);
		}
		return $exported;
	}

	/**
	 * A relation names its target table by slug, a target view by its table's slug and
	 * its technical name, and its label column by technical name.
	 *
	 * @param array<string, mixed> $custom
	 * @param array<int, array{table: string, column: string}> $columnRefs
	 * @param array<int, string> $tableSlugs
	 * @return array<string, mixed>
	 */
	private function exportRelation(array $custom, array $columnRefs, array $tableSlugs): array {
		$type = $custom[Column::RELATION_TYPE] ?? Column::RELATION_TYPE_TABLE;
		$targetId = (int)($custom[Column::RELATION_TARGET_ID] ?? 0);
		$target = null;
		if ($type === Column::RELATION_TYPE_TABLE && isset($tableSlugs[$targetId])) {
			$target = ['table' => $tableSlugs[$targetId]];
		} elseif ($type === Column::RELATION_TYPE_VIEW) {
			try {
				$view = $this->viewMapper->find($targetId);
				if (isset($tableSlugs[$view->getTableId()]) && $view->getTechnicalName()) {
					$target = ['table' => $tableSlugs[$view->getTableId()], 'view' => $view->getTechnicalName()];
				}
			} catch (DoesNotExistException|MultipleObjectsReturnedException) {
			}
		}
		$label = $columnRefs[(int)($custom[Column::RELATION_LABEL_COLUMN] ?? 0)]['column'] ?? null;
		return [
			'type' => $type === Column::RELATION_TYPE_VIEW ? 'view' : 'table',
			'target' => $target,
			'labelColumn' => $label,
		];
	}

	/**
	 * @param array<int, array{table: string, column: string}> $columnRefs
	 * @return array<string, mixed>
	 */
	private function exportView(View $view, string $technicalName, array $columnRefs): array {
		$column = static fn (int $id): ?string => $id < 0 ? 'meta:' . $id : ($columnRefs[$id]['column'] ?? null);
		$filter = array_map(static fn (array $group): array => array_values(array_filter(array_map(
			static function (array $rule) use ($column): ?array {
				$name = $column((int)($rule['columnId'] ?? 0));
				if ($name === null) {
					return null;
				}
				unset($rule['columnId']);
				return ['column' => $name] + $rule;
			},
			$group,
		))), $view->getFilterArray());
		$sort = array_values(array_filter(array_map(static function (array $rule) use ($column): ?array {
			$name = $column((int)($rule['columnId'] ?? 0));
			return $name === null ? null : ['column' => $name, 'mode' => $rule['mode'] ?? 'ASC'];
		}, $view->getSortArray())));

		return [
			'technicalName' => $technicalName,
			'title' => (string)$view->getTitle(),
			'emoji' => $view->getEmoji(),
			'description' => (string)$view->getDescription(),
			'columns' => array_values(array_filter(array_map($column, $view->getColumnIds()))),
			'filter' => $filter,
			'sort' => $sort,
		];
	}

	/**
	 * @param array{id: int, node_id: int, node_type: int, permissions: int} $node
	 * @param array<int, Table> $tables
	 * @param array<int, View> $views
	 * @param array<int, string> $tableSlugs
	 * @return ?array{type: string, table: string, view?: string}
	 */
	private function nodeRef(array $node, array $tables, array $views, array $tableSlugs): ?array {
		if ($node['node_type'] === Application::NODE_TYPE_TABLE && isset($tables[$node['node_id']])) {
			return ['type' => 'table', 'table' => $tableSlugs[$node['node_id']]];
		}
		if ($node['node_type'] === Application::NODE_TYPE_VIEW && isset($views[$node['node_id']])) {
			$view = $views[$node['node_id']];
			return ['type' => 'view', 'table' => $tableSlugs[$view->getTableId()], 'view' => (string)($view->getTechnicalName() ?: self::slugify((string)$view->getTitle(), 'view', '_'))];
		}
		return null;
	}

	/**
	 * Pages by slug; a widget names its source by table slug (and view technical name)
	 * and its tabs widget by position in the page's widget list. A widget whose table or
	 * view is left out of the manifest is left out too.
	 *
	 * @param array<int, array<string, mixed>> $pages
	 * @param array<array-key, array{type: string, table: string, view?: string}> $nodeRefs
	 * @return list<array<string, mixed>>
	 */
	private function exportPages(array $pages, array $nodeRefs): array {
		$exported = [];
		foreach ($pages as $page) {
			$widgets = array_values(array_filter(
				$page['widgets'] ?? [],
				static fn (array $widget): bool => !isset($widget['source']['nodeRelId']) || isset($nodeRefs[$widget['source']['nodeRelId']]),
			));
			$positions = [];
			foreach ($widgets as $index => $widget) {
				$positions[$widget['id']] = $index;
			}
			$exported[] = [
				'slug' => (string)$page['slug'],
				'type' => (string)$page['page_type'],
				'title' => $page['title'],
				'icon' => $page['icon'],
				'description' => $page['description'],
				'widgets' => array_values(array_map(static function (array $widget) use ($nodeRefs, $positions): array {
					$source = $widget['source']['nodeRelId'] ?? null;
					$out = [
						'type' => $widget['type'],
						'title' => $widget['title'],
						'icon' => $widget['icon'],
						'description' => $widget['description'],
						'layout' => ['x' => $widget['gridX'], 'y' => $widget['gridY'], 'width' => $widget['gridWidth'], 'height' => $widget['gridHeight']],
						'settings' => (object)(array)$widget['settings'],
						'source' => $source !== null ? array_diff_key($nodeRefs[$source], ['type' => true]) : null,
					];
					if ($widget['parentId'] !== null) {
						$out['parent'] = ['widget' => $positions[$widget['parentId']] ?? null, 'tab' => $widget['parentTab']];
					}
					return $out;
				}, $widgets)),
			];
		}
		return $exported;
	}

	/**
	 * The menu as the scheme export gives it, with table and view targets turned from
	 * uuid into slug and technical name. Items whose target is left out are dropped.
	 *
	 * @param array<int, Table> $tables
	 * @param array<int, View> $views
	 * @param array<int, string> $tableSlugs
	 * @return list<array<string, mixed>>
	 */
	private function exportMenu(Context $context, array $tables, array $views, array $tableSlugs): array {
		$tableByUuid = [];
		foreach ($tables as $id => $table) {
			$tableByUuid[(string)$table->getUuid()] = $tableSlugs[$id];
		}
		$viewByUuid = [];
		foreach ($views as $view) {
			$viewByUuid[(string)$view->getUuid()] = ['table' => $tableSlugs[$view->getTableId()], 'view' => (string)$view->getTechnicalName()];
		}

		$menu = [];
		$positions = [];
		foreach ($this->menuService->export($context) as $index => $item) {
			$target = $item['target'];
			if (isset($target['table'])) {
				$target = isset($tableByUuid[$target['table']]) ? ['table' => $tableByUuid[$target['table']]] : null;
			} elseif (isset($target['view'])) {
				$target = $viewByUuid[$target['view']] ?? null;
			}
			if ($target === null) {
				continue;
			}
			$positions[$index] = count($menu);
			$menu[] = [
				'parent' => $item['parent'] === null ? null : ($positions[$item['parent']] ?? null),
				'title' => $item['title'],
				'icon' => $item['icon'],
				'description' => $item['description'],
				'target' => $target,
			];
		}
		return $menu;
	}

	/**
	 * A slug for each title, unique within the list, by the same keys.
	 *
	 * @param array<array-key, string> $titles
	 * @return array<array-key, string>
	 */
	public static function uniqueSlugs(array $titles, string $fallback, string $separator = '-'): array {
		$taken = [];
		$slugs = [];
		foreach ($titles as $key => $title) {
			$base = self::slugify($title, $fallback, $separator);
			$slug = $base;
			for ($n = 2; isset($taken[$slug]); $n++) {
				$slug = substr($base, 0, self::SLUG_MAX_LENGTH - strlen((string)$n) - 1) . $separator . $n;
			}
			$taken[$slug] = true;
			$slugs[$key] = $slug;
		}
		return $slugs;
	}

	public static function slugify(string $title, string $fallback, string $separator = '-'): string {
		$ascii = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $title);
		$slug = strtolower((string)preg_replace('/[^A-Za-z0-9]+/', $separator, $ascii === false ? $title : $ascii));
		$slug = trim(substr($slug, 0, self::SLUG_MAX_LENGTH), $separator);
		if ($slug === '' || !preg_match('/^[a-z]/', $slug)) {
			$slug = $fallback . ($slug === '' ? '' : $separator . $slug);
		}
		return substr($slug, 0, self::SLUG_MAX_LENGTH);
	}
}
