<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Service;

use OCA\Tables\AppInfo\Application as AppInfo;
use OCA\Tables\Db\Application;
use OCA\Tables\Db\ApplicationMapper;
use OCA\Tables\Db\ApplicationNodeRelation;
use OCA\Tables\Db\Column;
use OCA\Tables\Db\ColumnMapper;
use OCA\Tables\Db\Page;
use OCA\Tables\Db\PageMapper;
use OCA\Tables\Db\Row2;
use OCA\Tables\Db\RowSleeveMapper;
use OCA\Tables\Db\Table;
use OCA\Tables\Db\TableMapper;
use OCA\Tables\Db\View;
use OCA\Tables\Db\ViewMapper;
use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Errors\InternalError;
use OCA\Tables\Errors\PermissionError;
use OCA\Tables\Helper\GroupVisibility;
use OCA\Tables\Model\RoadmapSettings;
use OCA\Tables\Service\ColumnTypes\FileBusiness;
use OCA\Tables\Service\ColumnTypes\JsonSchemaCheck;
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

	/**
	 * Switches that are off when a column is made without them, so an export leaves them
	 * out when they are off, as a manifest written by hand does.
	 */
	private const OFF_WHEN_ABSENT = ['textUnique'];

	/**
	 * Settings a column type keeps in its custom settings, exported beside its other
	 * settings under the same key.
	 */
	public const CUSTOM_SETTINGS = [
		Column::TYPE_JSON => [JsonSchemaCheck::SETTINGS_KEY],
		Column::TYPE_FILE => [FileBusiness::SETTING_ACCEPTED_TYPES],
	];

	public function __construct(
		private ApplicationMapper $applicationMapper,
		private TableMapper $tableMapper,
		private ViewMapper $viewMapper,
		private ColumnMapper $columnMapper,
		private PermissionsService $permissionsService,
		private ApplicationService $applicationService,
		private MenuService $menuService,
		private ManifestValidator $validator,
		private RowService $rowService,
		private RowObjectSerializer $rowSerializer,
		private RowSleeveMapper $rowSleeveMapper,
		private ApplicationSettingsService $settingsService,
		private GridWidgetTypes $gridWidgetTypes,
		private PageMapper $pageMapper,
	) {
	}

	/**
	 * The manifest of an application. Tables and views the user may not read are left
	 * out; a readable table owned by someone else is named under `dependencies` instead
	 * of carrying its structure, because an importer could not re-create it. The rows of
	 * the tables named in `$rowsOf` go along under `rows`.
	 *
	 * @param list<string> $rowsOf slugs of the application's tables whose rows are included
	 * @return array<string, mixed>
	 * @throws BadRequestError when `$rowsOf` names a table the manifest does not carry
	 * @throws PermissionError when the user may not manage the application
	 * @throws InternalError when the export does not validate against the manifest schema
	 * @throws DoesNotExistException
	 * @throws MultipleObjectsReturnedException
	 * @throws Exception
	 */
	public function export(int $contextId, string $userId, array $rowsOf = []): array {
		return $this->exportWithIds($contextId, $userId, $rowsOf)['manifest'];
	}

	/**
	 * The manifest of an application, with the database id of each exported table by
	 * slug, of each column and view by table slug and technical name, and of each page
	 * by slug, for an import. `names` gives the name each column has in the object shape
	 * of the rows API, which differs from the manifest's for a column with an automatic name.
	 *
	 * @param list<string> $rowsOf slugs of the application's tables whose rows are included
	 * @return array{manifest: array<string, mixed>, ids: array{tables: array<string, int>, columns: array<string, array<string, int>>, names: array<string, array<string, string>>, views: array<string, array<string, int>>, pages: array<string, int>}}
	 * @throws PermissionError when the user may not manage the application
	 * @throws InternalError when the export does not validate against the manifest schema
	 * @throws DoesNotExistException
	 * @throws MultipleObjectsReturnedException
	 * @throws Exception
	 */
	public function exportWithIds(int $contextId, string $userId, array $rowsOf = []): array {
		$context = $this->applicationMapper->findById($contextId, $userId);
		if (!$this->permissionsService->canManageContext($context, $userId)) {
			throw new PermissionError('User may not export application ' . $contextId);
		}

		$nodes = $context->getNodes() ?? [];
		[$tables, $views, $viewOnlyTables] = $this->readableNodes($nodes, $userId);

		$tableSlugs = self::tableSlugs($nodes, $tables, $viewOnlyTables);
		$columnsByTable = [];
		$columnRefs = [];
		foreach ($tables as $tableId => $table) {
			$columns = self::inTableOrder($this->columnMapper->findAllByTable($tableId), $table);
			$names = self::uniqueSlugs(array_map(static fn (Column $column): string => self::givenName($column->getTechnicalName(), 'column_') ?? (string)$column->getTitle(), $columns), 'column', '_');
			foreach ($columns as $index => $column) {
				$columnRefs[$column->getId()] = ['table' => $tableSlugs[$tableId], 'column' => $names[$index]];
			}
			$columnsByTable[$tableId] = $columns;
		}

		$ids = ['tables' => array_flip($tableSlugs), 'columns' => [], 'names' => [], 'views' => [], 'pages' => []];
		foreach ($columnRefs as $columnId => $ref) {
			$ids['columns'][$ref['table']][$ref['column']] = $columnId;
		}
		foreach ($columnsByTable as $columns) {
			foreach ($columns as $column) {
				$ref = $columnRefs[$column->getId()];
				$ids['names'][$ref['table']][$ref['column']] = $column->objectShapeName();
			}
		}

		$manifestTables = [];
		$dependencies = [];
		foreach ($tables as $tableId => $table) {
			if ($table->getOwnership() !== $userId) {
				// a table the user reads only through a view is not named by its title
				$dependencies[] = ['slug' => $tableSlugs[$tableId], 'title' => isset($viewOnlyTables[$tableId]) ? $tableSlugs[$tableId] : (string)$table->getTitle()];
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
				'slug' => self::givenName($context->getSlug(), Application::DEFAULT_SLUG_PREFIX) ?? self::slugify((string)$context->getName(), 'application', '_'),
				'name' => (string)$context->getName(),
				'icon' => $context->getIcon(),
				'description' => (string)$context->getDescription(),
			] + $this->exportSettings($contextId),
			'tables' => $manifestTables,
			'dependencies' => $dependencies,
			'nodes' => array_values(array_map(static fn (int $relId): array => $nodeRefs[$relId] + ['permissions' => (int)$nodes[$relId]['permissions']], array_keys($nodeRefs))),
			'pages' => $this->exportPages($this->applicationService->getPagesWithWidgets($context), $pageSlugs, $nodeRefs, self::linkExporter($tableSlugs, $views, $pageSlugByName), $columnRefs, $this->pageMapper->findGroupsByContextId($contextId)),
			'menu' => $this->exportMenu($context, $tables, $views, $tableSlugs, $pageSlugByName),
			'links' => [],
		];

		if ($rowsOf !== []) {
			$manifest['rows'] = $this->exportRows($rowsOf, $ids['tables'], array_column($manifestTables, 'slug'), $columnRefs, $userId);
		}

		$errors = $this->validator->validate($manifest, $this->schema());
		if ($errors !== []) {
			throw new InternalError('Exported manifest does not match its schema: ' . implode('; ', $errors));
		}
		return ['manifest' => $manifest, 'ids' => $ids];
	}

	/**
	 * The columns in the order the table shows them: the ones its column order lists
	 * first, then the others in the order they were created.
	 *
	 * @param list<Column> $columns
	 * @return list<Column>
	 */
	private static function inTableOrder(array $columns, Table $table): array {
		$position = array_flip($table->getColumnOrderArray());
		usort($columns, static fn (Column $a, Column $b): int
			=> [isset($position[$a->getId()]) ? 0 : 1, $position[$a->getId()] ?? 0, $a->getId()]
			<=> [isset($position[$b->getId()]) ? 0 : 1, $position[$b->getId()] ?? 0, $b->getId()]);
		return $columns;
	}

	/**
	 * The settings of the application under `settings`, or nothing when it has none.
	 *
	 * @return array{settings?: array{schema: object, values: object}}
	 * @throws InternalError
	 */
	private function exportSettings(int $contextId): array {
		$settings = $this->settingsService->export($contextId);
		if ($settings['schema'] === [] && $settings['values'] === []) {
			return [];
		}
		return ['settings' => ['schema' => (object)$settings['schema'], 'values' => (object)$settings['values']]];
	}

	/**
	 * The rows of the named tables that the user may read, by table slug. A row is keyed
	 * by its uuid and its cells by column technical name in the object shape; empty cells
	 * are left out and a relation cell names its target row by uuid.
	 *
	 * @param list<string> $rowsOf
	 * @param array<string, int> $tableIds the id of each table of the application by slug
	 * @param list<string> $exported slugs of the tables the manifest carries
	 * @param array<int, array{table: string, column: string}> $columnRefs
	 * @return array<string, list<array{uuid: string, cells: array<string, mixed>}>>
	 * @throws BadRequestError
	 * @throws InternalError
	 * @throws PermissionError
	 * @throws Exception
	 */
	private function exportRows(array $rowsOf, array $tableIds, array $exported, array $columnRefs, string $userId): array {
		$unknown = array_diff($rowsOf, $exported);
		if ($unknown !== []) {
			throw new BadRequestError('Rows can only be exported for tables of the manifest, not: ' . implode(', ', $unknown));
		}
		$rowsBySlug = [];
		$targetIds = [];
		foreach (array_unique($rowsOf) as $slug) {
			$rows = $this->rowService->findAllByTable($tableIds[$slug], $userId);
			$rowsBySlug[$slug] = [$rows, $this->rowSerializer->serializeAll($rows)];
			foreach ($rows as $row) {
				foreach ($row->getColumnsByAlias() as $alias => $column) {
					$value = $row->getDataByAlias()[$alias]['value'] ?? null;
					if ($column->getType() === Column::TYPE_RELATION) {
						array_push($targetIds, ...RowObjectSerializer::targetRowIdsOf($value));
					}
				}
			}
		}
		$uuidOf = [];
		foreach (array_chunk(array_values(array_unique($targetIds)), AppInfo::MAX_IN_PARAMETERS) as $chunk) {
			foreach ($this->rowSleeveMapper->findMultiple($chunk) as $sleeve) {
				$uuidOf[$sleeve->getId()] = $sleeve->getUuid();
			}
		}

		$out = [];
		foreach ($rowsBySlug as $slug => [$rows, $objects]) {
			$out[$slug] = array_map(fn (Row2 $row, array $object): array => ['uuid' => (string)$row->getUuid(), 'cells' => $this->rowCells($row, $object, $columnRefs, $uuidOf)], $rows, $objects);
		}
		return $out;
	}

	/**
	 * @param array<string, mixed> $object the row in the object shape
	 * @param array<int, array{table: string, column: string}> $columnRefs
	 * @param array<int, ?string> $uuidOf the uuid of each relation target row by id
	 * @return array<string, mixed>
	 */
	private function rowCells(Row2 $row, array $object, array $columnRefs, array $uuidOf): array {
		$cells = [];
		foreach ($row->getColumnsByAlias() as $alias => $column) {
			$value = $object[$alias] ?? null;
			$name = $columnRefs[$column->getId()]['column'] ?? null;
			if ($value === null || $name === null) {
				continue;
			}
			$cells[$name] = match (true) {
				// a relation with more than one target goes along as the list of their uuids
				$column->getType() === Column::TYPE_RELATION && is_array($value) => array_values(array_filter(array_map(static fn (mixed $id): ?string => is_numeric($id) ? ($uuidOf[(int)$id] ?? null) : null, $value), 'is_string')) ?: null,
				$column->getType() === Column::TYPE_RELATION => $uuidOf[(int)$value] ?? null,
				self::isReference($column) => $row->getDataByAlias()[$alias]['value'] ?? null,
				default => $value,
			};
		}
		return array_filter($cells, static fn (mixed $value): bool => $value !== null);
	}

	/**
	 * A column whose cell stores the UID of a contact or calendar item, which the object
	 * shape reads as the item the exporter sees; the manifest carries the UID.
	 */
	private static function isReference(Column $column): bool {
		return $column->getType() === Column::TYPE_TEXT && in_array($column->getSubtype(), [Column::SUBTYPE_TEXT_CONTACT, Column::SUBTYPE_TEXT_CALENDAR], true);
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
	 * @return array{0: array<int, Table>, 1: array<int, View>, 2: array<int, string>} the tables, the views, and a neutral name for each table the user reads only through a view, by table id
	 */
	private function readableNodes(array $nodes, string $userId): array {
		$tables = [];
		$views = [];
		$viewOnly = [];
		foreach ($nodes as $node) {
			try {
				if ($node['node_type'] === AppInfo::NODE_TYPE_TABLE) {
					$table = $this->tableMapper->find($node['node_id']);
					if ($this->permissionsService->canReadTable($table, $userId)) {
						$tables[$table->getId()] = $table;
						unset($viewOnly[$table->getId()]);
					}
				} elseif ($node['node_type'] === AppInfo::NODE_TYPE_VIEW) {
					$view = $this->viewMapper->find($node['node_id']);
					if ($this->permissionsService->canReadColumnsByViewId($view->getId(), $userId)) {
						$views[$view->getId()] = $view;
						if (!isset($tables[$view->getTableId()])) {
							$table = $this->tableMapper->find($view->getTableId());
							$tables[$view->getTableId()] = $table;
							if (!$this->permissionsService->canReadTable($table, $userId)) {
								$viewOnly[$view->getTableId()] = self::viewName($view) . '_table';
							}
						}
					}
				}
			} catch (DoesNotExistException) {
				continue;
			}
		}
		ksort($tables);
		return [$tables, $views, $viewOnly];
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
			if ($serialized[$key] !== null && $serialized[$key] !== '' && $serialized[$key] !== [] && !($serialized[$key] === false && in_array($key, self::OFF_WHEN_ABSENT, true))) {
				$settings[$key] = $serialized[$key];
			}
		}
		$custom = $column->getCustomSettingsArray();
		foreach (self::CUSTOM_SETTINGS[$serialized['type']] ?? [] as $key) {
			if (isset($custom[$key]) && $custom[$key] !== []) {
				$settings[$key] = $custom[$key];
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
		if ($node['node_type'] === AppInfo::NODE_TYPE_TABLE && isset($tables[$node['node_id']])) {
			return ['type' => 'table', 'table' => $tableSlugs[$node['node_id']]];
		}
		if ($node['node_type'] === AppInfo::NODE_TYPE_VIEW && isset($views[$node['node_id']])) {
			$view = $views[$node['node_id']];
			return ['type' => 'view', 'table' => $tableSlugs[$view->getTableId()], 'view' => self::viewName($view)];
		}
		return null;
	}

	/**
	 * Pages by slug; a widget names its source by table slug (and view technical name)
	 * and its tabs widget by position in the page's widget list. A widget whose table or
	 * view is left out of the manifest is left out too. A detail or form page names the
	 * table it shows one row of under `source`, and a form page lists its steps under
	 * `form` with the columns by technical name. A list page names its table or view under
	 * `source` and its list settings under `listSettings`, with the columns by technical name,
	 * and a roadmap page its features and roadmap items under `settings`.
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
			$entry = [
				'slug' => $pageSlugs[$pageId],
				'type' => (string)$page['page_type'],
				'title' => $page['title'],
				'icon' => $page['icon'],
				'description' => $page['description'],
			];
			if (in_array($entry['type'], [Page::TYPE_DETAIL, Page::TYPE_FORM, Page::TYPE_LIST], true)) {
				$bound = $page['node_rel_id'] ?? null;
				$entry['source'] = $bound !== null && isset($nodeRefs[$bound]) ? array_diff_key($nodeRefs[$bound], ['type' => true]) : null;
			}
			if ($entry['type'] === Page::TYPE_ROADMAP) {
				$entry['settings'] = self::exportRoadmap($page['settings'] ?? null);
			}
			if ($entry['type'] === Page::TYPE_LIST) {
				$entry['listSettings'] = $entry['source'] === null ? null : self::exportListSettings($page['listSettings'] ?? null, $columnRefs);
			}
			if ($entry['type'] === Page::TYPE_DETAIL) {
				$entry['sidebar'] = self::exportSidebar($page['sidebar'] ?? null, $columnRefs);
			}
			if ($entry['type'] === Page::TYPE_FORM) {
				$entry['form'] = self::exportForm($page['form'] ?? null, $columnRefs);
			}
			$exported[] = $entry + [
				'widgets' => array_values(array_map(static function (array $widget) use ($nodeRefs, $positions, $exportLink, $columnRefs, $types): array {
					$source = $widget['source']['nodeRelId'] ?? null;
					$settings = GridWidgetTypes::mapLinks((array)$widget['settings'], $exportLink);
					$settings = GridWidgetTypes::mapColumns($settings, $types[$widget['type']]['settings'] ?? [], self::columnExporter($columnRefs, $source !== null ? $nodeRefs[$source]['table'] : null));
					// the filter of a stat or chart names its columns by technical name, as the manifest does
					if (in_array($widget['type'], GridWidgetTypes::AGGREGATE_TYPES, true) && is_array($settings['filter'] ?? null)) {
						$settings['filter'] = WidgetFilterConverter::toPortable($settings['filter'], array_map(static fn (array $ref): string => $ref['column'], $columnRefs));
					}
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
					if (($widget['groups'] ?? null) !== null) {
						$out['groups'] = $widget['groups'];
					}
					if (($widget['style'] ?? null) !== null) {
						$out['style'] = $widget['style'];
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
	 * The sidebar tabs of a detail page with their columns by technical name, or null for
	 * the default sidebar. A column left out of the manifest is left out of its tab.
	 *
	 * @param list<array{tab: string, visible: bool, columnIds: list<int>}>|null $tabs
	 * @param array<int, array{table: string, column: string}> $columnRefs
	 * @return list<array{tab: string, visible: bool, columns: list<string>}>|null
	 */
	private static function exportSidebar(?array $tabs, array $columnRefs): ?array {
		if ($tabs === null || $tabs === []) {
			return null;
		}
		return array_map(static fn (array $tab): array => [
			'tab' => $tab['tab'],
			'visible' => $tab['visible'],
			'columns' => array_values(array_filter(array_map(static fn (int $id): ?string => $columnRefs[$id]['column'] ?? null, $tab['columnIds']))),
		], $tabs);
	}

	/**
	 * The features and roadmap items of a roadmap page; a stored value that does not read
	 * as entries is exported as empty lists.
	 *
	 * @return array{features: list<array{title: string, description: string}>, roadmap: list<array{title: string, description: string, status: string}>}
	 */
	private static function exportRoadmap(mixed $settings): array {
		try {
			return RoadmapSettings::normalize($settings ?? []);
		} catch (BadRequestError) {
			return RoadmapSettings::normalize([]);
		}
	}

	/**
	 * The list settings of a list page with their columns by technical name, or null for
	 * the list of its table or view. A column left out of the manifest is left out.
	 *
	 * @param array{columns: list<int>, sort: list<array{columnId: int, mode: string}>, quickFilters: list<int>, opensDetail: bool}|null $settings
	 * @param array<int, array{table: string, column: string}> $columnRefs
	 * @return array{columns: list<string>, sort: list<array{column: string, mode: string}>, quickFilters: list<string>, opensDetail: bool}|null
	 */
	private static function exportListSettings(?array $settings, array $columnRefs): ?array {
		if ($settings === null) {
			return null;
		}
		$names = static fn (array $ids): array => array_values(array_filter(array_map(static fn (int $id): ?string => $columnRefs[$id]['column'] ?? null, $ids)));
		$sort = [];
		foreach ($settings['sort'] as $rule) {
			if (isset($columnRefs[$rule['columnId']])) {
				$sort[] = ['column' => $columnRefs[$rule['columnId']]['column'], 'mode' => $rule['mode']];
			}
		}
		return ['columns' => $names($settings['columns']), 'sort' => $sort, 'quickFilters' => $names($settings['quickFilters']), 'opensDetail' => $settings['opensDetail']];
	}

	/**
	 * The steps of a form page with their columns by technical name. A column that is left
	 * out of the manifest is left out of its step, and a step left without columns is
	 * dropped; a form with no step left is exported as null.
	 *
	 * @param array{steps: list<array{title: ?string, columns: list<int>}>, afterSubmit: string, confirmation: ?string}|null $form
	 * @param array<int, array{table: string, column: string}> $columnRefs
	 * @return array{steps: list<array{title: ?string, columns: list<string>}>, afterSubmit: string, confirmation: ?string}|null
	 */
	private static function exportForm(?array $form, array $columnRefs): ?array {
		if ($form === null) {
			return null;
		}
		$steps = [];
		foreach ($form['steps'] as $step) {
			$columns = array_values(array_filter(array_map(static fn (int $id): ?string => $columnRefs[$id]['column'] ?? null, $step['columns'])));
			if ($columns !== []) {
				$steps[] = ['title' => $step['title'], 'columns' => $columns];
			}
		}
		return $steps === [] ? null : ['steps' => $steps, 'afterSubmit' => $form['afterSubmit'], 'confirmation' => $form['confirmation']];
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
	 * import can remap them. A link whose page, table or view is not in the manifest, or
	 * that is broken already, is exported as broken without a target, so it opens nothing
	 * after the import and names nothing by its database id.
	 *
	 * @param array<int, string> $tableSlugs
	 * @param array<int, View> $views
	 * @param array<string, string> $pageSlugByName the exported slug of each page, by its stored slug
	 * @return \Closure(array): array
	 */
	public static function linkExporter(array $tableSlugs, array $views, array $pageSlugByName): \Closure {
		return static function (array $link) use ($tableSlugs, $views, $pageSlugByName): array {
			if (GridWidgetTypes::isBroken($link)) {
				return GridWidgetTypes::brokenWithoutTarget($link);
			}
			$target = match ($link['kind']) {
				'page' => $pageSlugByName[$link['target']] ?? null,
				'table' => $tableSlugs[(int)$link['target']] ?? null,
				'view' => isset($views[(int)$link['target']], $tableSlugs[$views[(int)$link['target']]->getTableId()])
					? $tableSlugs[$views[(int)$link['target']]->getTableId()] . '/' . self::viewName($views[(int)$link['target']])
					: null,
				default => $link['target'],
			};
			return $target === null ? GridWidgetTypes::brokenWithoutTarget($link) : ['kind' => $link['kind'], 'target' => $target];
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
	private function exportMenu(Application $context, array $tables, array $views, array $tableSlugs, array $pageSlugByName): array {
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
	 * someone gave one, otherwise one derived from its title that differs from those. A
	 * table the user reads only through a view is named after that view instead.
	 *
	 * @param array<int, array<string, mixed>> $nodes
	 * @param array<int, Table> $tables
	 * @param array<int, string> $viewOnlyTables the name of each table the user reads only through a view, by table id
	 * @return array<int, string>
	 */
	private static function tableSlugs(array $nodes, array $tables, array $viewOnlyTables = []): array {
		$given = [];
		foreach ($nodes as $node) {
			$slug = self::givenName(isset($node['slug']) ? (string)$node['slug'] : null, ApplicationNodeRelation::DEFAULT_TABLE_SLUG_PREFIX);
			if ($node['node_type'] === AppInfo::NODE_TYPE_TABLE && $slug !== null && isset($tables[$node['node_id']])) {
				$given[$node['node_id']] = $slug;
			}
		}
		$derived = self::uniqueSlugs(
			array_map(static fn (Table $table): string => $viewOnlyTables[$table->getId()] ?? (string)$table->getTitle(), array_diff_key($tables, $given)),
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
