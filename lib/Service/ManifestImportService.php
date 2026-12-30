<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Service;

use OCA\Tables\AppInfo\Application;
use OCA\Tables\Db\Column;
use OCA\Tables\Db\Context;
use OCA\Tables\Db\ContextNodeRelation;
use OCA\Tables\Db\Page;
use OCA\Tables\Dto\Column as ColumnDto;
use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Errors\InternalError;
use OCA\Tables\Errors\PermissionError;
use OCA\Tables\Model\ViewUpdateInput;
use OCA\Tables\Validation\TechnicalNameValidator;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\MultipleObjectsReturnedException;
use OCP\DB\Exception;
use OCP\IDBConnection;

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
	private const PAGE_FIELDS = ['type', 'title', 'icon', 'description', 'widgets', 'groups'];

	public function __construct(
		private ManifestService $manifestService,
		private ManifestValidator $validator,
		private TableService $tableService,
		private ColumnService $columnService,
		private ContextService $contextService,
		private IDBConnection $db,
		private ViewService $viewService,
		private PageService $pageService,
		private MenuService $menuService,
		private GridWidgetTypes $gridWidgetTypes,
	) {
	}

	/**
	 * The dry run of importing a manifest into an application. With `$delete`, `absent`
	 * items would be deleted, and `breaks` lists the relation columns of the application
	 * that point at a table or view the import would delete.
	 *
	 * @param array<string, mixed> $manifest
	 * @return array{tables: list<array<string, mixed>>, pages: list<array<string, mixed>>, menu: list<array<string, mixed>>, relations: list<array<string, mixed>>, breaks?: list<array{table: string, column: string, target: string}>}
	 * @throws BadRequestError when the manifest does not match the manifest schema
	 * @throws PermissionError when the user may not manage the application
	 * @throws InternalError
	 * @throws DoesNotExistException
	 * @throws MultipleObjectsReturnedException
	 * @throws Exception
	 */
	public function preview(int $contextId, array $manifest, string $userId, bool $delete = false): array {
		return $this->plan($contextId, $manifest, $userId, $delete)['plan'];
	}

	/**
	 * Previews importing a manifest as a new application: everything is created. The new
	 * application's start page takes the manifest's start page, which therefore has to
	 * carry the slug every application's start page has. A new application holds none of
	 * the manifest's dependencies, so a relation to one is a missing target.
	 *
	 * @param array<string, mixed> $manifest
	 * @return array{tables: list<array<string, mixed>>, pages: list<array<string, mixed>>, menu: list<array<string, mixed>>, relations: list<array<string, mixed>>}
	 * @throws BadRequestError when the manifest does not match the manifest schema
	 * @throws InternalError
	 */
	public function previewNew(array $manifest): array {
		$manifest = $this->validated($manifest);
		$startPage = ['slug' => Page::START_PAGE_SLUG, 'type' => Page::TYPE_STARTPAGE, 'title' => null, 'icon' => null, 'description' => null, 'widgets' => []];
		$plan = $this->planAgainst(['tables' => [], 'dependencies' => [], 'pages' => [$startPage], 'menu' => []], $manifest);
		$plan['relations'] = self::missingRelationTargets(['dependencies' => []] + $manifest, []);
		$types = array_column($manifest['pages'], 'type', 'slug');
		$pages = [];
		foreach ($plan['pages'] as $page) {
			if ($page['action'] === self::ABSENT) {
				continue;
			}
			if (($types[$page['slug']] ?? null) === Page::TYPE_STARTPAGE && $page['slug'] !== Page::START_PAGE_SLUG) {
				$page = ['slug' => $page['slug'], 'action' => self::REFUSE, 'changed' => [], 'reason' => 'the start page of a new application is ' . Page::START_PAGE_SLUG];
			}
			$pages[] = $page;
		}
		$plan['pages'] = $pages;
		return $plan;
	}

	/**
	 * Imports a manifest as a new application owned by the user, named after the
	 * manifest's application. A manifest the preview refuses an item of creates nothing;
	 * when the import itself fails, the new application is deleted again.
	 *
	 * @param array<string, mixed> $manifest
	 * @return array{context: int, plan: array<string, mixed>, tables: array<string, int>, menuSkipped: list<array{index: int, title: ?string, reason: string}>, missingGroups: list<string>}
	 * @throws BadRequestError when the manifest is invalid or the plan refuses an item
	 * @throws InternalError
	 * @throws Exception
	 */
	public function importNew(array $manifest, string $userId): array {
		$plan = $this->previewNew($manifest);
		$refused = array_values(array_filter($plan['pages'], static fn (array $page): bool => $page['action'] === self::REFUSE));
		if ($refused !== []) {
			throw new BadRequestError('The import refuses page ' . $refused[0]['slug'] . ': ' . $refused[0]['reason']);
		}
		if ($plan['relations'] !== []) {
			throw new BadRequestError('Relation targets are missing: ' . implode(', ', array_column($plan['relations'], 'target')));
		}
		$application = $manifest['application'];
		$context = $this->contextService->create((string)$application['name'], (string)($application['icon'] ?? 'apps'), (string)($application['description'] ?? ''), [], $userId, Application::OWNER_TYPE_USER, $this->contextService->importableApplicationSlug($application['slug'] ?? null));
		try {
			return ['context' => $context->getId()] + $this->import($context->getId(), $manifest, $userId);
		} catch (\Throwable $e) {
			$this->contextService->delete($context->getId(), $userId);
			throw $e;
		}
	}

	/**
	 * Imports a manifest into an application: creates the tables, columns, views and pages
	 * that are missing and updates the ones that changed, in one transaction, keeping the
	 * ids of existing items. The menu takes the manifest's items in its order, followed by
	 * the items the manifest does not have. Nothing is deleted unless `$delete` is given: then
	 * the `absent` tables, columns, views, pages and menu items go in the same transaction,
	 * with the widgets, menu items and nodes that depend on them. A plan with a refused item
	 * is not applied.
	 *
	 * @param array<string, mixed> $manifest
	 * @return array{plan: array<string, mixed>, tables: array<string, int>, menuSkipped: list<array{index: int, title: ?string, reason: string}>, missingGroups: list<string>}
	 *                                                                                                                                                                          the plan that was applied, the id of every table of the manifest by slug and the menu items that could not be imported
	 * @throws BadRequestError when the manifest is invalid or the plan refuses an item
	 * @throws PermissionError when the user may not manage the application
	 * @throws InternalError
	 * @throws DoesNotExistException
	 * @throws MultipleObjectsReturnedException
	 * @throws Exception
	 */
	public function import(int $contextId, array $manifest, string $userId, bool $delete = false): array {
		['plan' => $plan, 'ids' => $ids, 'manifest' => $manifest, 'currentMenu' => $currentMenu] = $this->plan($contextId, $manifest, $userId, $delete);
		$refused = [];
		foreach ($plan['tables'] as $table) {
			if ($table['action'] === self::REFUSE) {
				$refused[] = $table['slug'] . ': ' . $table['reason'];
			}
			foreach ($table['columns'] ?? [] as $column) {
				if ($column['action'] === self::REFUSE) {
					$refused[] = $table['slug'] . '.' . $column['technicalName'] . ': ' . $column['reason'];
				}
			}
		}
		if ($refused !== []) {
			throw new BadRequestError('The import refuses: ' . implode('; ', $refused));
		}
		if ($plan['relations'] !== []) {
			throw new BadRequestError('Relation targets are missing: ' . implode(', ', array_column($plan['relations'], 'target')));
		}

		$planBySlug = array_column($plan['tables'], null, 'slug');
		$permissions = [];
		foreach ($manifest['nodes'] as $node) {
			if ($node['type'] === 'table') {
				$permissions[$node['table']] = $node['permissions'];
			}
		}

		$this->db->beginTransaction();
		try {
			$tableIds = $ids['tables'];
			foreach ($manifest['tables'] as $table) {
				$action = $planBySlug[$table['slug']]['action'];
				if ($action === self::CREATE) {
					$created = $this->tableService->create($table['title'], 'custom', $table['emoji'], $table['description'], $userId);
					$tableIds[$table['slug']] = $created->getId();
					$this->contextService->addNodeToContextAndStartpage($contextId, $created->getId(), Application::NODE_TYPE_TABLE, $permissions[$table['slug']] ?? Application::PERMISSION_READ, 100, $userId, self::storableSlug($table['slug']));
				} elseif ($action === self::CHANGE && $planBySlug[$table['slug']]['changed'] !== []) {
					$this->tableService->update($tableIds[$table['slug']], $table['title'], $table['emoji'], $table['description'], null, $userId);
				}
			}
			$columnIds = $ids['columns'];
			$viewIds = $ids['views'];
			// Relations after the other columns, so their target tables exist; a relation to a
			// view the import creates waits for that view.
			$deferred = $this->importColumns($manifest['tables'], $planBySlug, $ids['columns'], $tableIds, $columnIds, $viewIds, $userId, false);
			array_push($deferred, ...$this->importColumns($manifest['tables'], $planBySlug, $ids['columns'], $tableIds, $columnIds, $viewIds, $userId, true));
			foreach ($manifest['tables'] as $table) {
				$viewPlan = array_column($planBySlug[$table['slug']]['views'], null, 'technicalName');
				foreach ($table['views'] as $view) {
					$action = $viewPlan[$view['technicalName']]['action'];
					if ($action === self::KEEP) {
						continue;
					}
					$viewId = $action === self::CREATE
						? $this->viewService->create($view['title'], $view['emoji'], $this->tableService->find($tableIds[$table['slug']], true, $userId), $userId, $view['technicalName'])->getId()
						: $ids['views'][$table['slug']][$view['technicalName']];
					$viewIds[$table['slug']][$view['technicalName']] = $viewId;
					$this->viewService->update($viewId, ViewUpdateInput::fromInputArray(self::viewData($view, $columnIds[$table['slug']] ?? [])), $userId);
				}
			}
			if ($deferred !== []) {
				$this->importDeferredViewRelations($manifest['tables'], $planBySlug, $deferred, $ids['columns'], $tableIds, $columnIds, $viewIds, $userId);
			}
			$nodeRelIdOf = $this->nodeRelIdResolver($contextId, $manifest['nodes'], $tableIds, $viewIds, $userId);
			$pageIds = $this->importPages($contextId, $manifest['pages'], $plan['pages'], $ids['pages'] ?? [], $nodeRelIdOf, self::linkImporter($nodeRelIdOf, $tableIds, $viewIds), $columnIds);
			$menuSkipped = $this->importMenu($contextId, $manifest['menu'], $plan['menu'], $delete ? [] : $currentMenu, $pageIds, $nodeRelIdOf, $userId, $delete);
			if ($delete) {
				$this->deleteAbsent($contextId, $plan, $ids, $userId);
			}
			$this->db->commit();
		} catch (\Throwable $e) {
			$this->db->rollBack();
			throw $e;
		}
		return ['plan' => $plan, 'tables' => $tableIds, 'menuSkipped' => $menuSkipped, 'missingGroups' => $this->missingGroups($manifest)];
	}

	/**
	 * Creates or updates the columns of one phase: the plain columns, or the relation
	 * columns. A relation to a view that does not exist yet is left out and returned as
	 * table slug and technical name.
	 *
	 * @param list<array<string, mixed>> $tables the manifest's tables
	 * @param array<string, array<string, mixed>> $planBySlug
	 * @param array<string, array<string, int>> $existingColumnIds
	 * @param array<string, int> $tableIds
	 * @param array<string, array<string, int>> $columnIds updated with the created columns
	 * @param array<string, array<string, int>> $viewIds
	 * @return list<array{table: string, column: string}>
	 * @throws Exception
	 */
	private function importColumns(array $tables, array $planBySlug, array $existingColumnIds, array $tableIds, array &$columnIds, array $viewIds, string $userId, bool $relations): array {
		$deferred = [];
		foreach ($tables as $table) {
			$columnPlan = array_column($planBySlug[$table['slug']]['columns'], null, 'technicalName');
			foreach ($table['columns'] as $column) {
				if (($column['type'] === Column::TYPE_RELATION) !== $relations || $columnPlan[$column['technicalName']]['action'] === self::KEEP) {
					continue;
				}
				$target = $column['relation']['target'] ?? null;
				if (isset($target['view']) && !isset($viewIds[$target['table']][$target['view']])) {
					$deferred[] = ['table' => $table['slug'], 'column' => $column['technicalName']];
					continue;
				}
				$this->saveColumn($table['slug'], $column, $columnPlan[$column['technicalName']]['action'], $existingColumnIds, $tableIds, $columnIds, $viewIds, $userId);
			}
		}
		return $deferred;
	}

	/**
	 * Saves the relation columns whose target view the import has just created, then saves
	 * again every view of the manifest that shows one of them, now that the column exists.
	 *
	 * @param list<array<string, mixed>> $tables the manifest's tables
	 * @param array<string, array<string, mixed>> $planBySlug
	 * @param list<array{table: string, column: string}> $deferred
	 * @param array<string, array<string, int>> $existingColumnIds
	 * @param array<string, int> $tableIds
	 * @param array<string, array<string, int>> $columnIds
	 * @param array<string, array<string, int>> $viewIds
	 * @throws Exception
	 */
	private function importDeferredViewRelations(array $tables, array $planBySlug, array $deferred, array $existingColumnIds, array $tableIds, array &$columnIds, array $viewIds, string $userId): void {
		$tablesBySlug = array_column($tables, null, 'slug');
		foreach ($deferred as ['table' => $slug, 'column' => $name]) {
			$column = array_column($tablesBySlug[$slug]['columns'], null, 'technicalName')[$name];
			$action = array_column($planBySlug[$slug]['columns'], 'action', 'technicalName')[$name];
			$this->saveColumn($slug, $column, $action, $existingColumnIds, $tableIds, $columnIds, $viewIds, $userId);
		}
		$deferredBySlug = [];
		foreach ($deferred as ['table' => $slug, 'column' => $name]) {
			$deferredBySlug[$slug][] = $name;
		}
		foreach ($deferredBySlug as $slug => $names) {
			foreach ($tablesBySlug[$slug]['views'] as $view) {
				if (array_intersect($names, $view['columns']) !== []) {
					$this->viewService->update($viewIds[$slug][$view['technicalName']], ViewUpdateInput::fromInputArray(self::viewData($view, $columnIds[$slug] ?? [])), $userId);
				}
			}
		}
	}

	/**
	 * @param array<string, mixed> $column
	 * @param array<string, array<string, int>> $existingColumnIds
	 * @param array<string, int> $tableIds
	 * @param array<string, array<string, int>> $columnIds
	 * @param array<string, array<string, int>> $viewIds
	 * @throws Exception
	 */
	private function saveColumn(string $tableSlug, array $column, string $action, array $existingColumnIds, array $tableIds, array &$columnIds, array $viewIds, string $userId): void {
		$dto = ColumnDto::createFromArray(self::columnData($column, $tableIds, $columnIds, $viewIds));
		if ($action === self::CREATE) {
			$columnIds[$tableSlug][$column['technicalName']] = $this->columnService->create($userId, $tableIds[$tableSlug], null, $dto)->getId();
			return;
		}
		$this->columnService->update($existingColumnIds[$tableSlug][$column['technicalName']], $userId, $dto);
	}

	/**
	 * Deletes what the plan lists as `absent`: views and columns of the tables that stay,
	 * then the tables, then the pages. Deleting a table or view also removes its widget
	 * sources, page contents, menu items and node in the application.
	 *
	 * @param array<string, mixed> $plan
	 * @param array<string, mixed> $ids the ids of the application's items by slug and technical name
	 * @throws Exception
	 */
	private function deleteAbsent(int $contextId, array $plan, array $ids, string $userId): void {
		foreach ($plan['tables'] as $table) {
			if ($table['action'] === self::ABSENT) {
				continue;
			}
			foreach ($table['views'] ?? [] as $view) {
				if ($view['action'] === self::ABSENT) {
					$this->viewService->delete($ids['views'][$table['slug']][$view['technicalName']], $userId);
				}
			}
			foreach ($table['columns'] ?? [] as $column) {
				if ($column['action'] === self::ABSENT) {
					$this->columnService->delete($ids['columns'][$table['slug']][$column['technicalName']], false, $userId);
				}
			}
		}
		foreach ($plan['tables'] as $table) {
			if ($table['action'] === self::ABSENT) {
				$this->tableService->delete($ids['tables'][$table['slug']], $userId);
			}
		}
		foreach ($plan['pages'] as $page) {
			if ($page['action'] === self::ABSENT) {
				$this->pageService->delete($contextId, $ids['pages'][$page['slug']]);
			}
		}
	}

	/**
	 * Saves the menu of the manifest when the plan creates or changes an item: the
	 * manifest's items in their order, then the items of the application the manifest does
	 * not have, at the top level. A target is a page by slug, a table by slug or a view by
	 * table slug and technical name; a table or view the application does not carry yet is
	 * added to it. Returns the items the menu could not take, with the reason.
	 *
	 * @param list<array<string, mixed>> $menu the manifest's menu
	 * @param list<array<string, mixed>> $menuPlan
	 * @param list<array<string, mixed>> $current the application's menu as the manifest export gives it
	 * @param array<string, int> $pageIds the id of each page by slug
	 * @param \Closure(array<string, mixed>): int $nodeRelIdOf
	 * @return list<array{index: int, title: ?string, reason: string}>
	 * @throws BadRequestError
	 * @throws Exception
	 */
	private function importMenu(int $contextId, array $menu, array $menuPlan, array $current, array $pageIds, \Closure $nodeRelIdOf, string $userId, bool $delete = false): array {
		$actions = array_column($menuPlan, 'action');
		if (!in_array(self::CREATE, $actions, true) && !in_array(self::CHANGE, $actions, true) && !($delete && in_array(self::ABSENT, $actions, true))) {
			return [];
		}
		$targetKey = static function (array $target): string {
			ksort($target);
			return json_encode($target, JSON_THROW_ON_ERROR);
		};
		$incomingTargets = array_map(static fn (array $item): string => $targetKey($item['target']), $menu);
		$items = array_values($menu);
		foreach ($current as $item) {
			if (!in_array($targetKey($item['target']), $incomingTargets, true)) {
				$items[] = ['parent' => null] + $item;
			}
		}
		$exported = array_map(static function (array $item): array {
			$target = $item['target'];
			if (isset($target['view'])) {
				$target = ['view' => $target['table'] . '/' . $target['view']];
			}
			return ['parent' => $item['parent'] ?? null, 'title' => $item['title'] ?? null, 'icon' => $item['icon'] ?? null, 'description' => $item['description'] ?? null, 'target' => $target];
		}, $items);
		$nodeRelIdOfKind = static function (string $kind, string $name) use ($nodeRelIdOf): int {
			if ($kind === 'table') {
				return $nodeRelIdOf(['table' => $name]);
			}
			[$table, $view] = explode('/', $name, 2) + [1 => ''];
			return $nodeRelIdOf(['table' => $table, 'view' => $view]);
		};
		$pageIdOf = static fn (string $slug): ?int => $pageIds[$slug] ?? null;
		return $this->menuService->import($this->contextService->findById($contextId, $userId), $exported, $nodeRelIdOfKind, $pageIdOf);
	}

	/**
	 * The groups that pages and menu items of the manifest are limited to and that this
	 * instance lacks. Those pages and items are imported hidden from everyone who does not
	 * manage the application, so the import names the groups to create.
	 *
	 * @param array<string, mixed> $manifest
	 * @return list<string>
	 */
	private function missingGroups(array $manifest): array {
		$groups = [];
		foreach ([...$manifest['pages'] ?? [], ...$manifest['menu'] ?? []] as $entry) {
			if (is_array($entry) && is_array($entry['groups'] ?? null)) {
				array_push($groups, ...array_filter($entry['groups'], 'is_string'));
			}
		}
		return $groups === [] ? [] : $this->pageService->missingGroups($groups);
	}

	/**
	 * Creates the pages of the manifest that are missing and updates the ones that changed,
	 * making their widgets match the manifest. A page is matched by slug; only grid pages
	 * can be created, since every application already has its start page. Every missing
	 * page is created before any widget is saved, so a link may name a page that comes
	 * later in the manifest.
	 *
	 * @param list<array<string, mixed>> $pages
	 * @param list<array<string, mixed>> $pagePlan
	 * @param array<string, int> $pageIds the id of each existing page by slug
	 * @param \Closure(array<string, mixed>): int $nodeRelIdOf
	 * @param \Closure(array): array $importLink turns a link of the manifest into a stored link
	 * @param array<string, array<string, int>> $columnIds the id of each column by table slug and technical name
	 * @return array<string, int> the id of each page by slug, created ones included
	 * @throws BadRequestError
	 * @throws Exception
	 */
	private function importPages(int $contextId, array $pages, array $pagePlan, array $pageIds, \Closure $nodeRelIdOf, \Closure $importLink, array $columnIds): array {
		$types = $this->gridWidgetTypes->all();
		$actions = array_column($pagePlan, 'action', 'slug');
		$stored = [];
		foreach ($pages as $page) {
			$action = $actions[$page['slug']] ?? self::KEEP;
			if ($action === self::CREATE) {
				if ($page['type'] !== Page::TYPE_GRID) {
					throw new BadRequestError('Page ' . $page['slug'] . ' cannot be created: an application has one start page.');
				}
				$stored[$page['slug']] = $this->pageService->createGridPage($contextId, (string)$page['title'], $page['slug'], $page['icon'], $page['description']);
				$pageIds[$page['slug']] = $stored[$page['slug']]['id'];
			}
		}
		foreach ($pages as $page) {
			if (($actions[$page['slug']] ?? self::KEEP) === self::KEEP) {
				continue;
			}
			$current = $stored[$page['slug']] ?? $this->pageService->find($contextId, $pageIds[$page['slug']]);
			$widgets = $this->gridWidgetTypes->withoutFileWidgets(array_map(static fn (array $widget): array => self::widgetData($widget, $nodeRelIdOf, $importLink, GridWidgetTypes::mapColumns((array)$widget['settings'], $types[$widget['type']]['settings'] ?? [], self::columnImporter($columnIds, $widget['source']['table'] ?? null))), $page['widgets']));
			$this->pageService->update($contextId, $current['id'], $page['title'] ?? '', null, $page['icon'] ?? '', $page['description'] ?? '', $widgets, $current['version']);
			$this->pageService->importGroups($contextId, $current['id'], $page['groups'] ?? null);
		}
		return $pageIds;
	}

	/**
	 * A function that turns a column setting of the manifest, the technical name of a column
	 * of the widget's source table, into that column's id on this instance.
	 *
	 * @param array<string, array<string, int>> $columnIds
	 * @param ?string $sourceTable the slug of the widget's source table
	 * @return \Closure(mixed): int
	 * @throws BadRequestError when the source table has no column by that name
	 */
	public static function columnImporter(array $columnIds, ?string $sourceTable): \Closure {
		return static function (mixed $name) use ($columnIds, $sourceTable): int {
			$id = is_string($name) && $sourceTable !== null ? ($columnIds[$sourceTable][$name] ?? null) : null;
			if ($id === null) {
				throw new BadRequestError('A widget names column ' . (is_scalar($name) ? (string)$name : '?') . ', which its table ' . ($sourceTable ?? '(none)') . ' does not have in the manifest.');
			}
			return $id;
		};
	}

	/**
	 * A function that turns a link of the manifest into the link the page API stores: a
	 * table by slug or a view by `<table slug>/<view technical name>` becomes the id of that
	 * table or view, which is added to the application when it is not there yet. A page
	 * keeps its slug, an address its URL and a broken link stays broken.
	 *
	 * @param \Closure(array<string, mixed>): int $nodeRelIdOf
	 * @param array<string, int> $tableIds
	 * @param array<string, array<string, int>> $viewIds
	 * @return \Closure(array{kind: string, target: string, broken?: true}): array{kind: string, target: string, broken?: true}
	 */
	public static function linkImporter(\Closure $nodeRelIdOf, array $tableIds, array $viewIds): \Closure {
		return static function (array $link) use ($nodeRelIdOf, $tableIds, $viewIds): array {
			if (GridWidgetTypes::isBroken($link) || !in_array($link['kind'], ['table', 'view'], true)) {
				return $link;
			}
			[$table, $view] = array_pad(explode('/', $link['target'], 2), 2, null);
			$source = $view === null ? ['table' => $table] : ['table' => $table, 'view' => $view];
			if ($link['kind'] === 'view' && $view === null) {
				throw new BadRequestError('A link names view ' . $link['target'] . ' without its table.');
			}
			// adds the table or view to the application, and refuses one the manifest does not carry
			$nodeRelIdOf($source);
			$id = $view === null ? $tableIds[$table] : $viewIds[$table][$view];
			return ['kind' => $link['kind'], 'target' => (string)$id];
		};
	}

	/**
	 * A widget of the manifest as the page API takes it: its source turned from a table
	 * slug (and view technical name) into the node relation of the application, and its
	 * tabs widget named by position.
	 *
	 * @param array<string, mixed> $widget
	 * @param \Closure(array<string, mixed>): int $nodeRelIdOf
	 * @param \Closure(array): array $importLink
	 * @param array<string, mixed> $settings the widget's settings with its columns turned into ids
	 * @return array<string, mixed>
	 */
	private static function widgetData(array $widget, \Closure $nodeRelIdOf, \Closure $importLink, array $settings): array {
		$data = [
			'type' => $widget['type'],
			'title' => $widget['title'],
			'icon' => $widget['icon'],
			'description' => $widget['description'],
			'gridX' => $widget['layout']['x'],
			'gridY' => $widget['layout']['y'],
			'gridWidth' => $widget['layout']['width'],
			'gridHeight' => $widget['layout']['height'],
			'settings' => GridWidgetTypes::mapLinks($settings, $importLink),
			'source' => $widget['source'] === null ? null : ['nodeRelId' => $nodeRelIdOf($widget['source'])],
		];
		if (isset($widget['parent'])) {
			$data['parentIndex'] = $widget['parent']['widget'];
			$data['parentTab'] = $widget['parent']['tab'];
		}
		return $data;
	}

	/**
	 * A function that gives the node relation of the application for a widget source
	 * (`{table}` or `{table, view}`), adding the table or view to the application and its
	 * start page when it is not there yet, with the permissions the manifest gives that
	 * node. The application only lists nodes that sit on a page.
	 *
	 * @param list<array<string, mixed>> $nodes the manifest's nodes
	 * @param array<string, int> $tableIds
	 * @param array<string, array<string, int>> $viewIds
	 * @return \Closure(array<string, mixed>): int
	 * @throws Exception
	 */
	private function nodeRelIdResolver(int $contextId, array $nodes, array $tableIds, array $viewIds, string $userId): \Closure {
		$relIds = [];
		foreach ($this->contextService->findById($contextId, $userId)->getNodes() ?? [] as $relId => $node) {
			$relIds[$node['node_type'] . ':' . $node['node_id']] = (int)$relId;
		}
		$permissions = [];
		foreach ($nodes as $node) {
			$permissions[$node['table'] . '/' . ($node['view'] ?? '')] = $node['permissions'];
		}
		return function (array $source) use (&$relIds, $permissions, $tableIds, $viewIds, $contextId, $userId): int {
			$view = $source['view'] ?? null;
			[$type, $nodeId] = $view === null
				? [Application::NODE_TYPE_TABLE, $tableIds[$source['table']] ?? null]
				: [Application::NODE_TYPE_VIEW, $viewIds[$source['table']][$view] ?? null];
			if ($nodeId === null) {
				throw new BadRequestError('A widget shows ' . $source['table'] . ($view === null ? '' : '/' . $view) . ', which is not in the manifest.');
			}
			$key = $type . ':' . $nodeId;
			if (!isset($relIds[$key])) {
				[$relation] = $this->contextService->addNodeToContextAndStartpage($contextId, $nodeId, $type, $permissions[$source['table'] . '/' . ($view ?? '')] ?? Application::PERMISSION_READ, 100, $userId);
				$relIds[$key] = $relation->getId();
			}
			return $relIds[$key];
		};
	}

	/**
	 * A manifest slug the application or its node can keep, or null when it does not
	 * have the stored form, so that the automatic slug is used instead.
	 */
	private static function storableSlug(mixed $slug): ?string {
		return is_string($slug) && TechnicalNameValidator::isValid($slug) && !Context::isDefaultSlug($slug) && !ContextNodeRelation::isDefaultSlug($slug) ? $slug : null;
	}

	/**
	 * The view as the view API takes it, with its columns, filter and sort turned back
	 * from technical names into column ids. A rule on a column that is not there is dropped.
	 *
	 * @param array<string, mixed> $view
	 * @param array<string, int> $columnIds the column ids of the view's table by technical name
	 * @return array<string, mixed>
	 */
	private static function viewData(array $view, array $columnIds): array {
		$id = static fn (string $name): ?int => str_starts_with($name, 'meta:') ? (int)substr($name, 5) : ($columnIds[$name] ?? null);
		$columns = array_values(array_filter(array_map($id, $view['columns']), static fn (?int $columnId): bool => $columnId !== null));
		$rule = static function (array $rule) use ($id): ?array {
			$columnId = $id($rule['column']);
			unset($rule['column']);
			return $columnId === null ? null : ['columnId' => $columnId] + $rule;
		};
		return [
			'title' => $view['title'],
			'description' => $view['description'],
			'emoji' => $view['emoji'],
			'columnSettings' => array_map(static fn (int $columnId, int $order): array => ['columnId' => $columnId, 'order' => $order], $columns, array_keys($columns)),
			'filter' => array_values(array_filter(array_map(static fn (array $group): array => array_values(array_filter(array_map($rule, $group))), $view['filter']))),
			'sort' => array_values(array_filter(array_map($rule, $view['sort']))),
		];
	}

	/**
	 * The column as the column API takes it; a relation's target table or view and its label
	 * column are turned back from slug and technical name into ids.
	 *
	 * @param array<string, mixed> $column
	 * @param array<string, int> $tableIds
	 * @param array<string, array<string, int>> $columnIds
	 * @param array<string, array<string, int>> $viewIds
	 * @return array<string, mixed>
	 */
	private static function columnData(array $column, array $tableIds, array $columnIds, array $viewIds = []): array {
		$data = ['title' => $column['title'], 'technicalName' => $column['technicalName'], 'type' => $column['type'], 'subtype' => $column['subtype'], 'mandatory' => $column['mandatory'], 'description' => $column['description']] + (array)$column['settings'];
		$relation = $column['relation'] ?? null;
		if (is_array($relation) && isset($relation['target']['table'])) {
			$target = $relation['target']['table'];
			$view = $relation['target']['view'] ?? null;
			$data['customSettings'] = [
				Column::RELATION_TYPE => $view === null ? Column::RELATION_TYPE_TABLE : Column::RELATION_TYPE_VIEW,
				Column::RELATION_TARGET_ID => $view === null ? $tableIds[$target] : $viewIds[$target][$view],
				Column::RELATION_LABEL_COLUMN => $relation['labelColumn'] !== null ? ($columnIds[$target][$relation['labelColumn']] ?? null) : null,
			];
		}
		return $data;
	}

	/**
	 * @param array<string, mixed> $manifest
	 * @return array{plan: array{tables: list<array<string, mixed>>, pages: list<array<string, mixed>>, menu: list<array<string, mixed>>, relations: list<array<string, mixed>>, breaks?: list<array{table: string, column: string, target: string}>}, ids: array{tables: array<string, int>, columns: array<string, array<string, int>>, views: array<string, array<string, int>>, pages: array<string, int>}, manifest: array<string, mixed>, currentMenu: list<array<string, mixed>>}
	 */
	private function plan(int $contextId, array $manifest, string $userId, bool $delete = false): array {
		$manifest = $this->validated($manifest);
		['manifest' => $current, 'ids' => $ids] = $this->manifestService->exportWithIds($contextId, $userId);
		$current = json_decode(json_encode($current, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
		$plan = $this->planAgainst($current, $manifest);
		if ($delete) {
			$plan['breaks'] = self::brokenRelations($current['tables'], $plan['tables']);
		}

		return ['ids' => $ids, 'manifest' => $manifest, 'currentMenu' => $current['menu'], 'plan' => $plan];
	}

	/**
	 * Relation columns of the application that stay but point at a table or view the plan
	 * deletes.
	 *
	 * @param list<array<string, mixed>> $current the application's tables as the export gives them
	 * @param list<array<string, mixed>> $tablePlan
	 * @return list<array{table: string, column: string, target: string}>
	 */
	private static function brokenRelations(array $current, array $tablePlan): array {
		$deleted = [];
		$deletedColumns = [];
		foreach ($tablePlan as $table) {
			if ($table['action'] === self::ABSENT) {
				$deleted[] = $table['slug'];
				continue;
			}
			foreach ($table['views'] ?? [] as $view) {
				if ($view['action'] === self::ABSENT) {
					$deleted[] = $table['slug'] . '/' . $view['technicalName'];
				}
			}
			foreach ($table['columns'] ?? [] as $column) {
				if ($column['action'] === self::ABSENT) {
					$deletedColumns[] = $table['slug'] . '.' . $column['technicalName'];
				}
			}
		}
		$breaks = [];
		foreach ($current as $table) {
			if (in_array($table['slug'], $deleted, true)) {
				continue;
			}
			foreach ($table['columns'] as $column) {
				$target = $column['relation']['target'] ?? null;
				if ($target === null || in_array($table['slug'] . '.' . $column['technicalName'], $deletedColumns, true)) {
					continue;
				}
				$name = isset($target['view']) ? $target['table'] . '/' . $target['view'] : $target['table'];
				if (in_array($target['table'], $deleted, true) || in_array($name, $deleted, true)) {
					$breaks[] = ['table' => $table['slug'], 'column' => $column['technicalName'], 'target' => $name];
				}
			}
		}
		return $breaks;
	}

	/**
	 * The manifest as a plain array, after checking it against the manifest schema.
	 *
	 * @param array<string, mixed> $manifest
	 * @return array<string, mixed>
	 * @throws BadRequestError
	 */
	private function validated(array $manifest): array {
		$errors = $this->validator->validate($manifest, $this->manifestService->schema());
		if ($errors !== []) {
			throw new BadRequestError('The manifest does not match its schema: ' . implode('; ', array_slice($errors, 0, 10)));
		}
		return self::withStoredTableSlugs(json_decode(json_encode($manifest, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR));
	}

	/**
	 * The manifest with its table slugs in the form an application stores them, hyphens
	 * written as underscores, wherever a table is named, so that a manifest written with
	 * hyphens matches the tables an earlier import of it created. A manifest that names
	 * two tables the same way in that form is left as it is.
	 *
	 * @param array<string, mixed> $manifest
	 * @return array<string, mixed>
	 */
	private static function withStoredTableSlugs(array $manifest): array {
		$slugs = array_merge(array_column($manifest['tables'], 'slug'), array_column($manifest['dependencies'], 'slug'));
		$stored = array_map(static fn (string $slug): string => str_replace('-', '_', $slug), $slugs);
		if ($stored === $slugs || count(array_unique($stored)) !== count(array_unique($slugs))) {
			return $manifest;
		}
		$rename = static fn (mixed $slug): mixed => is_string($slug) ? str_replace('-', '_', $slug) : $slug;
		$renameSource = static function (mixed $source) use ($rename): mixed {
			if (is_array($source) && isset($source['table'])) {
				$source['table'] = $rename($source['table']);
			}
			return $source;
		};
		foreach ($manifest['tables'] as $t => $table) {
			$manifest['tables'][$t]['slug'] = $rename($table['slug']);
			foreach ($table['columns'] as $c => $column) {
				if (isset($column['relation']['target'])) {
					$manifest['tables'][$t]['columns'][$c]['relation']['target'] = $renameSource($column['relation']['target']);
				}
			}
		}
		foreach ($manifest['dependencies'] as $d => $dependency) {
			$manifest['dependencies'][$d]['slug'] = $rename($dependency['slug']);
		}
		foreach ($manifest['nodes'] as $n => $node) {
			$manifest['nodes'][$n] = $renameSource($node);
		}
		foreach ($manifest['pages'] as $p => $page) {
			if (array_key_exists('source', $page)) {
				$manifest['pages'][$p]['source'] = $renameSource($page['source']);
			}
			foreach ($page['widgets'] as $w => $widget) {
				$manifest['pages'][$p]['widgets'][$w]['source'] = $renameSource($widget['source']);
			}
		}
		foreach ($manifest['menu'] as $m => $item) {
			$manifest['menu'][$m]['target'] = $renameSource($item['target']);
		}
		if (isset($manifest['rows'])) {
			$manifest['rows'] = array_combine(array_map($rename, array_keys($manifest['rows'])), array_values($manifest['rows']));
		}
		return $manifest;
	}

	/**
	 * @param array<string, mixed> $current the application as the manifest export gives it
	 * @param array<string, mixed> $manifest
	 * @return array{tables: list<array<string, mixed>>, pages: list<array<string, mixed>>, menu: list<array<string, mixed>>, relations: list<array<string, mixed>>}
	 */
	private function planAgainst(array $current, array $manifest): array {
		return [
			'tables' => $this->planTables($current['tables'], $manifest['tables'], array_column($current['dependencies'], 'slug')),
			'pages' => self::planList($current['pages'], $manifest['pages'], 'slug', self::PAGE_FIELDS),
			'menu' => self::planMenu($current['menu'], $manifest['menu']),
			'relations' => self::missingRelationTargets($manifest, array_merge(array_column($current['tables'], 'slug'), array_column($current['dependencies'], 'slug')), array_map(static fn (array $table): array => array_column($table['views'], 'technicalName'), array_column($current['tables'], null, 'slug'))),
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
	 * Menu items by their target: one item per page, table or view, or link. Besides title,
	 * icon and description, an item changes when its parent's target differs or when it
	 * moves among the items both menus share, so a reorder in the manifest is applied while
	 * items only one side has do not shift the others.
	 *
	 * @param list<array<string, mixed>> $current
	 * @param list<array<string, mixed>> $incoming
	 * @return list<array<string, mixed>>
	 */
	private static function planMenu(array $current, array $incoming): array {
		$currentByKey = self::menuByTarget($current);
		$incomingByKey = self::menuByTarget($incoming);
		$shared = array_values(array_intersect(array_keys($incomingByKey), array_keys($currentByKey)));
		$currentShared = array_values(array_intersect(array_keys($currentByKey), $shared));
		$plan = [];
		foreach ($incomingByKey as $key => $item) {
			$existing = $currentByKey[$key] ?? null;
			unset($currentByKey[$key]);
			if ($existing === null) {
				$plan[] = ['target' => $item['target'], 'action' => self::CREATE, 'changed' => []];
				continue;
			}
			$changed = self::changedFields($existing, $item, ['title', 'icon', 'description', 'parent']);
			if (array_search($key, $shared, true) !== array_search($key, $currentShared, true)) {
				$changed[] = 'position';
			}
			$plan[] = ['target' => $item['target'], 'action' => $changed === [] ? self::KEEP : self::CHANGE, 'changed' => $changed];
		}
		foreach ($currentByKey as $item) {
			$plan[] = ['target' => $item['target'], 'action' => self::ABSENT, 'changed' => []];
		}
		return $plan;
	}

	/**
	 * Menu items keyed by their target, with `parent` given as the parent item's target
	 * instead of its position.
	 *
	 * @param list<array<string, mixed>> $menu
	 * @return array<string, array<string, mixed>>
	 */
	private static function menuByTarget(array $menu): array {
		$keys = array_map(static function (array $item): string {
			$target = $item['target'];
			ksort($target);
			return json_encode($target, JSON_THROW_ON_ERROR);
		}, array_values($menu));
		$byKey = [];
		foreach (array_values($menu) as $index => $item) {
			$parent = $item['parent'] ?? null;
			$item['parent'] = is_int($parent) ? ($keys[$parent] ?? null) : null;
			$byKey[$keys[$index]] = $item;
		}
		return $byKey;
	}

	/**
	 * Relation columns whose target table is neither in the manifest nor already used by
	 * the application, or whose target view is in neither.
	 *
	 * @param array<string, mixed> $manifest
	 * @param list<string> $known slugs of the tables the application already has
	 * @param array<string, list<string>> $knownViews technical names of the application's views by table slug
	 * @return list<array{table: string, column: string, target: string}>
	 */
	private static function missingRelationTargets(array $manifest, array $known, array $knownViews = []): array {
		$known = array_merge($known, array_column($manifest['tables'], 'slug'), array_column($manifest['dependencies'], 'slug'));
		foreach ($manifest['tables'] as $table) {
			$knownViews[$table['slug']] = array_merge($knownViews[$table['slug']] ?? [], array_column($table['views'], 'technicalName'));
		}
		$missing = [];
		foreach ($manifest['tables'] as $table) {
			foreach ($table['columns'] as $column) {
				$target = $column['relation']['target']['table'] ?? null;
				$view = $column['relation']['target']['view'] ?? null;
				if ($target !== null && !in_array($target, $known, true)) {
					$missing[] = ['table' => $table['slug'], 'column' => $column['technicalName'], 'target' => $target];
				} elseif ($target !== null && $view !== null && !in_array($view, $knownViews[$target] ?? [], true)) {
					$missing[] = ['table' => $table['slug'], 'column' => $column['technicalName'], 'target' => $target . '/' . $view];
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
		return array_values(array_filter($fields, static fn (string $field): bool => $field === 'settings'
			? self::setSettings($existing[$field] ?? null) != self::setSettings($incoming[$field] ?? null)
			: ($existing[$field] ?? null) != ($incoming[$field] ?? null)));
	}

	/**
	 * The settings of a column that are set, as a column stores them: a setting that is
	 * false, or a default the column stores as the text null, is the same as one that is
	 * left out, and the uuid a stored selection option gets is not compared.
	 *
	 * @return array<array-key, mixed>
	 */
	private static function setSettings(mixed $settings): array {
		$set = array_filter((array)$settings, static fn (mixed $value): bool => $value !== false && $value !== null && $value !== 'null');
		if (is_array($set['selectionOptions'] ?? null)) {
			$set['selectionOptions'] = array_map(static fn (mixed $option): mixed => is_array($option) ? array_diff_key($option, ['uuid' => true]) : $option, $set['selectionOptions']);
		}
		return $set;
	}
}
