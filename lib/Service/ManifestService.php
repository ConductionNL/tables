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
use OCA\Tables\Db\ContextNodeRelation;
use OCA\Tables\Db\Page;
use OCA\Tables\Db\PageMapper;
use OCA\Tables\Db\Table;
use OCA\Tables\Db\TableMapper;
use OCA\Tables\Db\View;
use OCA\Tables\Db\ViewMapper;
use OCA\Tables\Errors\InternalError;
use OCA\Tables\Helper\GroupVisibility;
use OCA\Tables\Errors\PermissionError;
use OCA\Tables\Validation\TechnicalNameValidator;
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
		private GridWidgetTypes $gridWidgetTypes,
		private PageMapper $pageMapper,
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
		return $this->exportWithIds($contextId, $userId)['manifest'];
	}

	/**
	 * The manifest of an application, with the database id of each exported table by
	 * slug, of each column and view by table slug and technical name, and of each page
	 * by slug, for an import.
	 *
	 * @return array{manifest: array<string, mixed>, ids: array{tables: array<string, int>, columns: array<string, array<string, int>>, views: array<string, array<string, int>>, pages: array<string, int>}}
	 * @throws PermissionError when the user may not manage the application
	 * @throws InternalError when the export does not validate against the manifest schema
	 * @throws DoesNotExistException
	 * @throws MultipleObjectsReturnedException
	 * @throws Exception
	 */
	public function exportWithIds(int $contextId, string $userId): array {
		$context = $this->contextMapper->findById($contextId, $userId);
		if (!$this->permissionsService->canManageContext($context, $userId)) {
			throw new PermissionError('User may not export application ' . $contextId);
		}

		$nodes = $context->getNodes() ?? [];
		[$tables, $views] = $this->readableNodes($nodes, $userId);

		$tableSlugs = self::tableSlugs($nodes, $tables);
		$columnsByTable = [];
		$columnRefs = [];
		foreach ($tables as $tableId => $table) {
			$columns = $this->columnMapper->findAllByTable($tableId);
			$names = self::uniqueSlugs(array_map(static fn (Column $column): string => self::givenName($column->getTechnicalName(), 'column_') ?? (string)$column->getTitle(), $columns), 'column', '_');
			foreach ($columns as $index => $column) {
				$columnRefs[$column->getId()] = ['table' => $tableSlugs[$tableId], 'column' => $names[$index]];
			}
			$columnsByTable[$tableId] = $columns;
		}

		$ids = ['tables' => array_flip($tableSlugs), 'columns' => [], 'views' => [], 'pages' => []];
		foreach ($columnRefs as $columnId => $ref) {
			$ids['columns'][$ref['table']][$ref['column']] = $columnId;
		}

		$manifestTables = [];
		$dependencies = [];
		foreach ($tables as $tableId => $table) {
			if ($table->getOwnership() !== $userId) {
				$dependencies[] = ['slug' => $tableSlugs[$tableId], 'title' => (string)$table->getTitle()];
				continue;
			}
			$exported = $this->exportTable($table, $tableSlugs[$tableId], $columnsByTable[$tableId], $columnRefs, $tableSlugs, $userId);
			$ids['views'][$tableSlugs[$tableId]] = $exported['viewIds'];
			unset($exported['viewIds']);
			$manifestTables[] = $exported;
		}

		$nodeRefs = [];
		foreach ($nodes as $relId => $node) {
			$ref = $this->nodeRef($node, $tables, $views, $tableSlugs);
			if ($ref !== null) {
				$nodeRefs[$relId] = $ref;
			}
		}

		$pages = $context->getPages() ?? [];
		$pageSlugs = [];
		foreach ($pages as $pageId => $page) {
			$pageSlugs[$pageId] = self::givenName((string)$page['slug'], Page::DEFAULT_SLUG_PREFIX);
		}
		$derived = self::uniqueSlugs(array_map(static fn (array $page): string => (string)($page['title'] ?? ''), array_filter($pages, static fn (int $pageId): bool => $pageSlugs[$pageId] === null, ARRAY_FILTER_USE_KEY)), 'page', '_', array_filter($pageSlugs));
		$pageSlugs = array_map(static fn (?string $slug): string => (string)$slug, array_replace($pageSlugs, $derived));
		$ids['pages'] = array_flip($pageSlugs);
		$pageSlugByName = [];
		foreach ($pages as $pageId => $page) {
			$pageSlugByName[(string)$page['slug']] = $pageSlugs[$pageId];
		}

		$manifest = [
			'format' => self::FORMAT,
			'formatVersion' => self::FORMAT_VERSION,
			'application' => [
				'slug' => self::givenName($context->getSlug(), Context::DEFAULT_SLUG_PREFIX) ?? self::slugify((string)$context->getName(), 'application', '_'),
				'name' => (string)$context->getName(),
				'icon' => $context->getIcon(),
				'description' => (string)$context->getDescription(),
			],
			'tables' => $manifestTables,
			'dependencies' => $dependencies,
			'nodes' => array_values(array_map(static fn (int $relId): array => $nodeRefs[$relId] + ['permissions' => (int)$nodes[$relId]['permissions']], array_keys($nodeRefs))),
			'pages' => $this->exportPages($this->contextService->getPagesWithWidgets($context), $pageSlugs, $nodeRefs, self::linkExporter($tableSlugs, $views, $pageSlugByName), $columnRefs, $this->pageMapper->findGroupsByContextId($contextId)),
			'menu' => $this->exportMenu($context, $tables, $views, $tableSlugs, $pageSlugByName),
			'links' => [],
		];

		$errors = $this->validator->validate($manifest, $this->schema());
		if ($errors !== []) {
			throw new InternalError('Exported manifest does not match its schema: ' . implode('; ', $errors));
		}
		return ['manifest' => $manifest, 'ids' => $ids];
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
		$viewNames = array_map(self::viewName(...), $views);

		return [
			'slug' => $slug,
			'title' => (string)$table->getTitle(),
			'emoji' => $table->getEmoji(),
			'description' => (string)$table->getDescription(),
			'columns' => array_map(fn (Column $column): array => $this->exportColumn($column, $columnRefs, $tableSlugs), $columns),
			'views' => array_map(fn (View $view, int $index): array => $this->exportView($view, $viewNames[$index], $columnRefs), $views, array_keys($views)),
			'viewIds' => array_combine($viewNames, array_map(static fn (View $view): int => $view->getId(), $views)),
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
				if (isset($tableSlugs[$view->getTableId()])) {
					$target = ['table' => $tableSlugs[$view->getTableId()], 'view' => self::viewName($view)];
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
			return ['type' => 'view', 'table' => $tableSlugs[$view->getTableId()], 'view' => self::viewName($view)];
		}
		return null;
	}

	/**
	 * Pages by slug; a widget names its source by table slug (and view technical name)
	 * and its tabs widget by position in the page's widget list. A widget whose table or
	 * view is left out of the manifest is left out too.
	 *
	 * @param array<int, array<string, mixed>> $pages
	 * @param array<int, string> $pageSlugs the exported slug of each page, by page id
	 * @param array<array-key, array{type: string, table: string, view?: string}> $nodeRefs
	 * @param \Closure(array): array $exportLink turns a link setting into its manifest form
	 * @param array<int, array{table: string, column: string}> $columnRefs the table slug and technical name of each column, by id
	 * @param array<int, string> $pageGroups the stored groups of each page limited to groups, by page id
	 * @return list<array<string, mixed>>
	 */
	private function exportPages(array $pages, array $pageSlugs, array $nodeRefs, \Closure $exportLink, array $columnRefs, array $pageGroups): array {
		$types = $this->gridWidgetTypes->all();
		$exported = [];
		foreach ($pages as $pageId => $page) {
			$widgets = array_values(array_filter(
				$page['widgets'] ?? [],
				static fn (array $widget): bool => !isset($widget['source']['nodeRelId']) || isset($nodeRefs[$widget['source']['nodeRelId']]),
			));
			$positions = [];
			foreach ($widgets as $index => $widget) {
				$positions[$widget['id']] = $index;
			}
			$exported[] = [
				'slug' => $pageSlugs[$pageId],
				'type' => (string)$page['page_type'],
				'title' => $page['title'],
				'icon' => $page['icon'],
				'description' => $page['description'],
				'widgets' => array_values(array_map(static function (array $widget) use ($nodeRefs, $positions, $exportLink, $columnRefs, $types): array {
					$source = $widget['source']['nodeRelId'] ?? null;
					$settings = GridWidgetTypes::mapLinks((array)$widget['settings'], $exportLink);
					$settings = GridWidgetTypes::mapColumns($settings, $types[$widget['type']]['settings'] ?? [], self::columnExporter($columnRefs, $source !== null ? $nodeRefs[$source]['table'] : null));
					$out = [
						'type' => $widget['type'],
						'title' => $widget['title'],
						'icon' => $widget['icon'],
						'description' => $widget['description'],
						'layout' => ['x' => $widget['gridX'], 'y' => $widget['gridY'], 'width' => $widget['gridWidth'], 'height' => $widget['gridHeight']],
						'settings' => (object)$settings,
						'source' => $source !== null ? array_diff_key($nodeRefs[$source], ['type' => true]) : null,
					];
					if ($widget['parentId'] !== null) {
						$out['parent'] = ['widget' => $positions[$widget['parentId']] ?? null, 'tab' => $widget['parentTab']];
					}
					return $out;
				}, $widgets)),
			];
			$groups = GroupVisibility::decode($pageGroups[$pageId] ?? null);
			if ($groups !== null) {
				$exported[array_key_last($exported)]['groups'] = $groups;
			}
		}
		return $exported;
	}

	/**
	 * A function that turns a column setting into its manifest form: the technical name of
	 * a column of the widget's own source table. A column of another table, or one that is
	 * gone, is exported as null: a column id is only unique per instance, so after an
	 * import it could name a column of an unrelated table.
	 *
	 * @param array<int, array{table: string, column: string}> $columnRefs
	 * @param ?string $sourceTable the slug of the table the widget shows, or of its view's table
	 * @return \Closure(mixed): ?string
	 */
	public static function columnExporter(array $columnRefs, ?string $sourceTable): \Closure {
		return static function (mixed $columnId) use ($columnRefs, $sourceTable): ?string {
			$ref = is_int($columnId) || is_string($columnId) && ctype_digit($columnId) ? ($columnRefs[(int)$columnId] ?? null) : null;
			return $ref !== null && $ref['table'] === $sourceTable ? $ref['column'] : null;
		};
	}

	/**
	 * A function that turns a link setting into its manifest form: a page by its exported
	 * slug, a table by its slug and a view by `<table slug>/<view technical name>`, so the
	 * import can remap them. A link whose page, table or view is not in the manifest is
	 * exported as broken, with its stored target, so it opens nothing after the import.
	 *
	 * @param array<int, string> $tableSlugs
	 * @param array<int, View> $views
	 * @param array<string, string> $pageSlugByName the exported slug of each page, by its stored slug
	 * @return \Closure(array): array
	 */
	public static function linkExporter(array $tableSlugs, array $views, array $pageSlugByName): \Closure {
		return static function (array $link) use ($tableSlugs, $views, $pageSlugByName): array {
			if (GridWidgetTypes::isBroken($link)) {
				return $link;
			}
			$target = match ($link['kind']) {
				'page' => $pageSlugByName[$link['target']] ?? null,
				'table' => $tableSlugs[(int)$link['target']] ?? null,
				'view' => isset($views[(int)$link['target']], $tableSlugs[$views[(int)$link['target']]->getTableId()])
					? $tableSlugs[$views[(int)$link['target']]->getTableId()] . '/' . self::viewName($views[(int)$link['target']])
					: null,
				default => $link['target'],
			};
			return $target === null ? GridWidgetTypes::broken($link) : ['kind' => $link['kind'], 'target' => $target];
		};
	}

	/**
	 * The menu as the scheme export gives it, with table and view targets turned from
	 * uuid into slug and technical name. Items whose target is left out are dropped.
	 *
	 * @param array<int, Table> $tables
	 * @param array<int, View> $views
	 * @param array<int, string> $tableSlugs
	 * @param array<string, string> $pageSlugByName the exported slug of each page, by its stored slug
	 * @return list<array<string, mixed>>
	 */
	private function exportMenu(Context $context, array $tables, array $views, array $tableSlugs, array $pageSlugByName): array {
		$tableByUuid = [];
		foreach ($tables as $id => $table) {
			$tableByUuid[(string)$table->getUuid()] = $tableSlugs[$id];
		}
		$viewByUuid = [];
		foreach ($views as $view) {
			$viewByUuid[(string)$view->getUuid()] = ['table' => $tableSlugs[$view->getTableId()], 'view' => self::viewName($view)];
		}

		$menu = [];
		$positions = [];
		foreach ($this->menuService->export($context) as $index => $item) {
			$target = $item['target'];
			if (isset($target['page'])) {
				$target = isset($pageSlugByName[$target['page']]) ? ['page' => $pageSlugByName[$target['page']]] : null;
			} elseif (isset($target['table'])) {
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
			] + (isset($item['groups']) ? ['groups' => $item['groups']] : []);
		}
		return $menu;
	}

	/**
	 * The technical name a view is exported under. The name of a view must be unique
	 * within its table; one view is resolved the same way from every place that names it.
	 */
	private static function viewName(View $view): string {
		return self::slugify(self::givenName($view->getTechnicalName(), 'view_') ?? (string)$view->getTitle(), 'view', '_');
	}

	/**
	 * The slug of each table: the slug its table node has in the application when
	 * someone gave one, otherwise one derived from its title that differs from those.
	 *
	 * @param array<int, array<string, mixed>> $nodes
	 * @param array<int, Table> $tables
	 * @return array<int, string>
	 */
	private static function tableSlugs(array $nodes, array $tables): array {
		$given = [];
		foreach ($nodes as $node) {
			$slug = self::givenName(isset($node['slug']) ? (string)$node['slug'] : null, ContextNodeRelation::DEFAULT_TABLE_SLUG_PREFIX);
			if ($node['node_type'] === Application::NODE_TYPE_TABLE && $slug !== null && isset($tables[$node['node_id']])) {
				$given[$node['node_id']] = $slug;
			}
		}
		$derived = self::uniqueSlugs(
			array_map(static fn (Table $table): string => (string)$table->getTitle(), array_diff_key($tables, $given)),
			'table', '_', array_values($given),
		);
		return array_replace(array_map(static fn (Table $table): string => '', $tables), $given, $derived);
	}

	/**
	 * A name someone gave, or null for none or an automatic `<prefix><id>` name, which
	 * carries the database id and so cannot travel to another instance.
	 */
	private static function givenName(?string $name, string $prefix): ?string {
		return $name === null || $name === '' || TechnicalNameValidator::isDefaultName($name, $prefix) ? null : $name;
	}

	/**
	 * A slug for each title, unique within the list, by the same keys.
	 *
	 * @param array<array-key, string> $titles
	 * @param array<array-key, string> $reserved slugs already taken
	 * @return array<array-key, string>
	 */
	public static function uniqueSlugs(array $titles, string $fallback, string $separator = '-', array $reserved = []): array {
		$taken = array_fill_keys($reserved, true);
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
