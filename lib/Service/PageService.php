<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Service;

use OCA\Tables\AppInfo\Application as AppInfo;
use OCA\Tables\Db\ApplicationMapper;
use OCA\Tables\Db\Column;
use OCA\Tables\Db\ColumnMapper;
use OCA\Tables\Db\MenuItemMapper;
use OCA\Tables\Db\Page;
use OCA\Tables\Db\PageContentMapper;
use OCA\Tables\Db\PageMapper;
use OCA\Tables\Db\ViewMapper;
use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Errors\ConflictError;
use OCA\Tables\Errors\NotFoundError;
use OCA\Tables\Errors\PermissionError;
use OCA\Tables\Helper\GroupVisibility;
use OCA\Tables\Helper\IconHelper;
use OCA\Tables\Helper\TextHelper;
use OCA\Tables\Helper\UserHelper;
use OCA\Tables\Model\FormConfig;
use OCA\Tables\Model\RoadmapSettings;
use OCA\Tables\Model\WidgetInput;
use OCA\Tables\ResponseDefinitions;
use OCA\Tables\Validation\TechnicalNameValidator;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\MultipleObjectsReturnedException;
use OCP\AppFramework\Db\TTransactional;
use OCP\DB\Exception;
use OCP\IDBConnection;
use OCP\IGroupManager;

/**
 * The pages of an application and the widgets on them. The controller checks access to
 * the application before any call; this class checks that a page belongs to it.
 *
 * Every write first locks the application, so it runs after a delete of the application
 * or before it. A save then raises the version of its page, which also locks the page,
 * so saves and the delete of a page run one after the other.
 *
 * @psalm-import-type TablesPage from ResponseDefinitions
 * @psalm-import-type TablesWidget from ResponseDefinitions
 */
class PageService {
	use TTransactional;

	private const CHANGED_IN_BETWEEN = 'The page was changed by another save in the meantime. Load it again and retry.';

	public function __construct(
		private readonly ApplicationMapper $applicationMapper,
		private readonly PageMapper $pageMapper,
		private readonly PageContentMapper $pageContentMapper,
		private readonly WidgetService $widgetService,
		private readonly GridWidgetTypes $gridWidgetTypes,
		private readonly IDBConnection $dbc,
		private readonly MenuItemMapper $menuItemMapper,
		private readonly PermissionsService $permissions,
		private readonly UserHelper $userHelper,
		private readonly IGroupManager $groupManager,
		private readonly ColumnMapper $columnMapper,
		private readonly ShareService $shareService,
		private readonly PageFilterService $pageFilterService,
		private readonly ViewMapper $viewMapper,
	) {
	}

	/**
	 * @return TablesPage
	 * @throws NotFoundError
	 * @throws Exception
	 */
	public function find(int $contextId, int $pageId, ?string $userId = null): array {
		$page = $this->getPage($contextId, $pageId);
		$memberGroups = $this->assertVisible($page, $userId);
		return $this->response($page, $this->widgetService->findByPageIds([$pageId])[$pageId] ?? [], $memberGroups);
	}

	/**
	 * @return TablesPage
	 * @throws NotFoundError
	 * @throws Exception
	 */
	public function findBySlug(int $contextId, string $slug, ?string $userId = null): array {
		try {
			$page = $this->pageMapper->findBySlug($contextId, $slug);
		} catch (DoesNotExistException|MultipleObjectsReturnedException $e) {
			throw new NotFoundError('Application ' . $contextId . ' has no page ' . $slug, 0, $e);
		}
		$memberGroups = $this->assertVisible($page, $userId);
		return $this->response($page, $this->widgetService->findByPageIds([$page->getId()])[$page->getId()] ?? [], $memberGroups);
	}

	/**
	 * Limits a page to groups, or with null or an empty list shows it to everyone again.
	 * Every group must exist. The groups never grant access to the data on the page.
	 *
	 * @param mixed $groups list of group ids, or null
	 * @return TablesPage
	 * @throws BadRequestError
	 * @throws NotFoundError
	 * @throws PermissionError
	 * @throws Exception
	 */
	public function setGroups(int $contextId, int $pageId, mixed $groups, string $userId): array {
		$groups = $this->checkedGroups($contextId, $groups, $userId);
		$page = $this->getPage($contextId, $pageId);
		$page->resetUpdatedFields();
		$page->setGroupsList($groups);
		$this->atomic(function () use ($contextId, $page): void {
			$this->lockApplication($contextId);
			$this->pageMapper->update($page);
		}, $this->dbc);
		return $this->response($page, $this->widgetService->findByPageIds([$pageId])[$pageId] ?? []);
	}

	/**
	 * Stores the groups an import gives a page, without asking that they exist: a group
	 * this instance lacks keeps the page hidden from everyone who does not manage the
	 * application, which is safer than showing it to all. Callers check permissions and
	 * report the missing groups with {@see self::missingGroups()}.
	 *
	 * @param mixed $groups list of group ids, an empty list for managers only, or null for everyone
	 * @throws BadRequestError when the groups are not a list of group ids
	 * @throws NotFoundError
	 * @throws Exception
	 */
	public function importGroups(int $contextId, int $pageId, mixed $groups): void {
		$groups = GroupVisibility::imported($groups);
		$page = $this->getPage($contextId, $pageId);
		if ($page->getGroupsList() === $groups) {
			return;
		}
		$page->resetUpdatedFields();
		$page->setGroupsList($groups);
		$this->pageMapper->update($page);
	}

	/**
	 * @param list<string> $groupIds
	 * @return list<string> the groups of the list that do not exist on this instance, sorted
	 */
	public function missingGroups(array $groupIds): array {
		$missing = array_values(array_unique(array_filter($groupIds, fn (string $groupId): bool => !$this->groupManager->groupExists($groupId))));
		sort($missing);
		return $missing;
	}

	/**
	 * Limits a widget of a page to groups, or with null or an empty list shows it to
	 * everyone again. A member in none of the groups does not get the widget, nor the
	 * widgets inside it. The groups never grant access to the data the widget shows.
	 *
	 * @param mixed $groups list of group ids, or null
	 * @return TablesPage the page with its widgets
	 * @throws BadRequestError
	 * @throws NotFoundError
	 * @throws PermissionError
	 * @throws Exception
	 */
	public function setWidgetGroups(int $contextId, int $pageId, int $widgetId, mixed $groups, string $userId): array {
		$groups = $this->checkedGroups($contextId, $groups, $userId);
		$page = $this->getPage($contextId, $pageId);
		$this->atomic(function () use ($contextId, $pageId, $widgetId, $groups): void {
			$this->lockApplication($contextId);
			$this->widgetService->setGroups($pageId, $widgetId, $groups);
		}, $this->dbc);
		return $this->response($page, $this->widgetService->findByPageIds([$pageId])[$pageId] ?? []);
	}

	/**
	 * Takes a deleted group out of every page and widget limited to it, in one transaction.
	 * A page or widget whose last group goes stays hidden from members; its managers
	 * still see it and can choose its groups again.
	 *
	 * @throws Exception
	 */
	public function removeGroup(string $groupId): void {
		$this->atomic(function () use ($groupId): void {
			foreach ($this->pageMapper->findLimitedToGroup($groupId) as $page) {
				$groups = $page->getGroupsList();
				if ($groups === null || !in_array($groupId, $groups, true)) {
					continue;
				}
				$page->resetUpdatedFields();
				$page->setGroupsList(GroupVisibility::without($groups, $groupId));
				$this->pageMapper->update($page);
			}
			$this->widgetService->removeGroup($groupId);
		}, $this->dbc);
	}

	/**
	 * Checks a list of groups from a request and that the user manages the application.
	 *
	 * @return list<string>|null
	 * @throws BadRequestError
	 * @throws NotFoundError
	 * @throws PermissionError
	 */
	private function checkedGroups(int $contextId, mixed $groups, string $userId): ?array {
		$groups = GroupVisibility::normalize($groups);
		if (!$this->permissions->canAccessContextById($contextId, $userId)) {
			throw new NotFoundError('Application ' . $contextId . ' does not exist');
		}
		if (!$this->permissions->canManageContextById($contextId, $userId)) {
			throw new PermissionError('Only managers of the application can limit its pages and widgets to groups');
		}
		// only a manager of the application learns whether a group exists
		foreach ($groups ?? [] as $groupId) {
			if (!$this->groupManager->groupExists($groupId)) {
				throw new BadRequestError('Group ' . $groupId . ' does not exist');
			}
		}
		return $groups;
	}

	/**
	 * A page limited to groups is "not found" for a member in none of them, so its address
	 * does not tell that it exists. Managers see every page. Without a user (internal
	 * calls) nothing is filtered.
	 *
	 * @return array<array-key, string>|null the groups of a member who does not manage the application, null for a manager or an internal call
	 * @throws NotFoundError
	 */
	private function assertVisible(Page $page, ?string $userId): ?array {
		if ($userId === null || $this->permissions->canManageContextById($page->getContextId(), $userId)) {
			return null;
		}
		$userGroupIds = $this->userHelper->getGroupIdsForUser($userId) ?? [];
		if (!GroupVisibility::allows($page->getGroupsList(), $userGroupIds)) {
			throw new NotFoundError('Page ' . $page->getId() . ' does not exist');
		}
		return $userGroupIds;
	}

	/**
	 * Adds a grid page to an application. Without a slug the page is named
	 * `page_<id>`; a given slug that is taken is refused. The slug never changes.
	 *
	 * @return TablesPage
	 * @throws BadRequestError
	 * @throws NotFoundError
	 * @throws Exception
	 */
	public function createGridPage(int $contextId, string $title, ?string $slug, ?string $icon, ?string $description, string $pageType = Page::TYPE_GRID): array {
		if ($pageType !== Page::TYPE_GRID && $pageType !== Page::TYPE_SETTINGS) {
			throw new BadRequestError('A page added to an application is a grid page or a settings page.');
		}
		$page = new Page();
		$page->setContextId($contextId);
		$page->setPageType($pageType);
		$page->setTitle($this->validateTitle($title, $pageType));
		$page->setIcon(IconHelper::optional($icon, 'a page'));
		$page->setDescription(TextHelper::description($description, 'a page'));
		if ($slug !== null) {
			$page->setSlug($this->validateSlug($slug));
		}

		$page = $this->save(fn (): Page => $this->atomic(function () use ($contextId, $page): Page {
			$this->lockApplication($contextId);
			if ($page->getPageType() === Page::TYPE_SETTINGS && $this->pageMapper->countByType($contextId, Page::TYPE_SETTINGS) > 0) {
				throw new BadRequestError('An application has at most one settings page.');
			}
			return $page->getSlug() === null ? $this->pageMapper->insertWithDefaultName($page) : $this->pageMapper->insert($page);
		}, $this->dbc), $slug);

		return $this->response($page, []);
	}

	/**
	 * Adds a detail page to an application: a page that shows one row of the table
	 * behind `$nodeRelId`, a table node of this application. An application has at
	 * most one detail page per table, so opening a row is never ambiguous.
	 *
	 * @return TablesPage
	 * @throws BadRequestError when the node is not a table of this application, or the table already has a detail page
	 * @throws NotFoundError
	 * @throws Exception
	 */
	public function createDetailPage(int $contextId, string $title, int $nodeRelId, ?string $slug, ?string $icon, ?string $description): array {
		$page = new Page();
		$page->setContextId($contextId);
		$page->setPageType(Page::TYPE_DETAIL);
		$page->setTitle($this->validateTitle($title, Page::TYPE_DETAIL));
		$page->setIcon(IconHelper::optional($icon, 'a page'));
		$page->setDescription(TextHelper::description($description, 'a page'));
		$page->setNodeRelId($nodeRelId);
		if ($slug !== null) {
			$page->setSlug($this->validateSlug($slug));
		}

		$page = $this->save(fn (): Page => $this->atomic(function () use ($contextId, $nodeRelId, $page): Page {
			$this->lockApplication($contextId);
			$this->assertTableNodeOfApplication($contextId, $nodeRelId);
			if ($this->pageMapper->hasDetailPageForNodeRel($contextId, $nodeRelId)) {
				throw new BadRequestError('This table already has a detail page in the application.');
			}
			return $page->getSlug() === null ? $this->pageMapper->insertWithDefaultName($page) : $this->pageMapper->insert($page);
		}, $this->dbc), $slug);

		return $this->response($page, []);
	}

	/**
	 * Adds a features and roadmap page to an application. `$settings` holds the lists
	 * `features` and `roadmap`; they are checked and stored as JSON in a text column.
	 *
	 * @param mixed $settings the decoded settings of the page
	 * @return TablesPage
	 * @throws BadRequestError
	 * @throws NotFoundError
	 * @throws Exception
	 */
	public function createRoadmapPage(int $contextId, string $title, ?string $slug, ?string $icon, ?string $description, mixed $settings): array {
		$page = new Page();
		$page->setContextId($contextId);
		$page->setPageType(Page::TYPE_ROADMAP);
		$page->setTitle($this->validateTitle($title, Page::TYPE_ROADMAP));
		$page->setIcon(IconHelper::optional($icon, 'a page'));
		$page->setDescription(TextHelper::description($description, 'a page'));
		$page->setSettings(json_encode(RoadmapSettings::normalize($settings ?? []), JSON_THROW_ON_ERROR));
		if ($slug !== null) {
			$page->setSlug($this->validateSlug($slug));
		}

		$page = $this->save(fn (): Page => $this->atomic(function () use ($contextId, $page): Page {
			$this->lockApplication($contextId);
			return $page->getSlug() === null ? $this->pageMapper->insertWithDefaultName($page) : $this->pageMapper->insert($page);
		}, $this->dbc), $slug);

		return $this->response($page, []);
	}

	/**
	 * Adds a form page to an application: a page that creates a row of the table behind
	 * `$nodeRelId`, a table node of this application, from the columns `$form` lists. The
	 * row itself is created through the row routes of that table, which check the right to
	 * create rows there.
	 *
	 * @return TablesPage
	 * @throws BadRequestError when the node is not a table of this application, or the form lists a column of another table
	 * @throws NotFoundError
	 * @throws Exception
	 */
	public function createFormPage(int $contextId, string $title, int $nodeRelId, FormConfig $form, ?string $slug, ?string $icon, ?string $description): array {
		$page = new Page();
		$page->setContextId($contextId);
		$page->setPageType(Page::TYPE_FORM);
		$page->setTitle($this->validateTitle($title, Page::TYPE_FORM));
		$page->setIcon(IconHelper::optional($icon, 'a page'));
		$page->setDescription(TextHelper::description($description, 'a page'));
		$page->setNodeRelId($nodeRelId);
		$page->setFormConfig($form->toJson());
		if ($slug !== null) {
			$page->setSlug($this->validateSlug($slug));
		}

		$page = $this->save(fn (): Page => $this->atomic(function () use ($contextId, $nodeRelId, $form, $page): Page {
			$this->lockApplication($contextId);
			$tableId = $this->assertTableNodeOfApplication($contextId, $nodeRelId);
			$this->assertColumnsOfTable($form, $tableId);
			return $page->getSlug() === null ? $this->pageMapper->insertWithDefaultName($page) : $this->pageMapper->insert($page);
		}, $this->dbc), $slug);

		return $this->response($page, []);
	}

	/**
	 * A page that lists the rows of one table or view of the application.
	 *
	 * @return array<string, mixed> the page with its (no) widgets
	 * @throws BadRequestError when the node is not a table or view of the application
	 * @throws Exception
	 */
	public function createListPage(int $contextId, string $title, int $nodeRelId, ?string $slug, ?string $icon, ?string $description): array {
		$page = new Page();
		$page->setContextId($contextId);
		$page->setPageType(Page::TYPE_LIST);
		$page->setTitle($this->validateTitle($title, Page::TYPE_LIST));
		$page->setIcon(IconHelper::optional($icon, 'a page'));
		$page->setDescription(TextHelper::description($description, 'a page'));
		$page->setNodeRelId($nodeRelId);
		if ($slug !== null) {
			$page->setSlug($this->validateSlug($slug));
		}

		$page = $this->save(fn (): Page => $this->atomic(function () use ($contextId, $nodeRelId, $page): Page {
			$this->lockApplication($contextId);
			$this->assertTableOrViewNodeOfApplication($contextId, $nodeRelId);
			return $page->getSlug() === null ? $this->pageMapper->insertWithDefaultName($page) : $this->pageMapper->insert($page);
		}, $this->dbc), $slug);

		return $this->response($page, []);
	}

	/**
	 * Binds a detail page to another table, or a list page to another table or view. The
	 * list settings of a list page name columns of its old node, so they are dropped.
	 *
	 * @throws BadRequestError
	 * @throws Exception
	 */
	private function bindToNode(Page $page, int $contextId, int $nodeRelId): void {
		if ($page->getPageType() === Page::TYPE_LIST) {
			$this->assertTableOrViewNodeOfApplication($contextId, $nodeRelId);
			$page->setListSettingsList(null);
		} else {
			$this->assertTableNodeOfApplication($contextId, $nodeRelId);
			if ($this->pageMapper->hasDetailPageForNodeRel($contextId, $nodeRelId)) {
				throw new BadRequestError('This table already has a detail page in the application.');
			}
		}
		$page->setNodeRelId($nodeRelId);
	}

	/**
	 * @throws BadRequestError
	 * @throws Exception
	 */
	private function assertTableOrViewNodeOfApplication(int $contextId, int $nodeRelId): void {
		$nodes = $this->applicationMapper->findById($contextId, null, false)->getNodes() ?? [];
		$type = isset($nodes[$nodeRelId]) ? (int)$nodes[$nodeRelId]['node_type'] : null;
		if ($type !== AppInfo::NODE_TYPE_TABLE && $type !== AppInfo::NODE_TYPE_VIEW) {
			throw new BadRequestError('Node relation ' . $nodeRelId . ' is not a table or view of application ' . $contextId . '.');
		}
	}

	/**
	 * Refuses a form that lists a column of another table, or leaves out a mandatory column
	 * of its table, naming the mandatory columns: no one could submit it.
	 *
	 * @throws BadRequestError
	 * @throws Exception
	 */
	public function assertColumnsOfTable(FormConfig $form, int $tableId): void {
		$columns = $this->columnMapper->findAllByTable($tableId);
		$tableColumnIds = array_map(static fn (Column $column): int => $column->getId(), $columns);
		$foreign = array_diff($form->getColumnIds(), $tableColumnIds);
		if ($foreign !== []) {
			throw new BadRequestError('The form lists columns that are not columns of its table: ' . implode(', ', $foreign) . '.');
		}
		$missing = array_filter($columns, static fn (Column $column): bool => (bool)$column->getMandatory() && !in_array($column->getId(), $form->getColumnIds(), true));
		if ($missing !== []) {
			throw new BadRequestError('The form leaves out mandatory columns, so it could never be submitted: ' . implode(', ', array_map(static fn (Column $column): string => $column->getTitle(), $missing)) . '.');
		}
	}

	/**
	 * @return int the id of the table behind the node
	 * @throws BadRequestError
	 * @throws Exception
	 */
	public function assertTableNodeOfApplication(int $contextId, int $nodeRelId): int {
		$nodes = $this->applicationMapper->findById($contextId, null, false)->getNodes() ?? [];
		$node = $nodes[$nodeRelId] ?? null;
		if ($node === null || (int)$node['node_type'] !== AppInfo::NODE_TYPE_TABLE) {
			throw new BadRequestError('Node relation ' . $nodeRelId . ' is not a table of application ' . $contextId . '.');
		}
		return (int)$node['node_id'];
	}

	/**
	 * Changes the fields of a page and, when widgets are given, makes its widgets match
	 * them in one transaction. A null argument keeps the current value; an empty icon
	 * or description removes it, and so does an empty title of the start page. A
	 * widget's `source` is `{nodeRelId}` of a table or view of this application, or null.
	 * A slug other than the one of the page is refused.
	 *
	 * A save with widgets or settings names the version of the page it was based on, and
	 * is refused when another save raised it since. `$nodeRelId` binds a detail page to
	 * another table of the application, or binds it again after its table was taken out.
	 * Only a roadmap page has settings: its lists `features` and `roadmap`, replaced as a
	 * whole.
	 *
	 * A widget with `groups` is limited to those groups in the same transaction; null or
	 * an empty list shows it to everyone, and every group must exist. A widget without
	 * `groups` keeps its groups. An import (`$imported`) keeps groups this instance lacks
	 * and an empty list, so those widgets stay hidden from members, and gives each widget
	 * that did not change the id of the widget it matches, so that widget keeps its groups
	 * and style.
	 *
	 * @param list<mixed>|null $widgets
	 * @param array<array-key, mixed>|null $settings
	 * @return TablesPage
	 * @throws BadRequestError
	 * @throws ConflictError
	 * @throws NotFoundError
	 * @throws Exception
	 */
	public function update(int $contextId, int $pageId, ?string $title, ?string $slug, ?string $icon, ?string $description, ?array $widgets, ?int $version, ?int $nodeRelId = null, ?FormConfig $form = null, ?array $settings = null, bool $imported = false): array {
		$page = $this->getPage($contextId, $pageId);
		$isForm = $page->getPageType() === Page::TYPE_FORM;
		if ($nodeRelId !== null && !in_array($page->getPageType(), [Page::TYPE_DETAIL, Page::TYPE_FORM, Page::TYPE_LIST], true)) {
			throw new BadRequestError('Only a detail, form or list page is bound to a table.');
		}
		if ($form !== null && !$isForm) {
			throw new BadRequestError('Only a form page has a form.');
		}
		if ($isForm && $widgets !== null) {
			throw new BadRequestError('A form page has no widgets.');
		}
		if ($isForm && $nodeRelId !== null && $nodeRelId !== $page->getNodeRelId() && $form === null) {
			throw new BadRequestError('Binding a form page to another table needs a form with columns of that table.');
		}
		$page->resetUpdatedFields();
		if ($title !== null) {
			$page->setTitle($this->validateTitle($title, $page->getPageType()));
		}
		if ($slug !== null && $slug !== $page->getSlug()) {
			throw new BadRequestError('The slug of a page cannot be changed.');
		}
		if ($icon !== null) {
			$page->setIcon(IconHelper::optional($icon, 'a page'));
		}
		if ($description !== null) {
			$page->setDescription(TextHelper::description($description, 'a page'));
		}

		$inputs = null;
		if ($widgets !== null && $page->getPageType() === Page::TYPE_SETTINGS) {
			throw new BadRequestError('The settings page shows the settings of the application and holds no widgets.');
		}
		if ($widgets !== null) {
			if ($version === null) {
				throw new BadRequestError('A save of the widgets of a page names the version of the page it is based on.');
			}
			$inputs = $this->readWidgets($widgets, $contextId, $page->getPageType());
			if (!$imported) {
				$inputs = $this->requestedGroups($inputs);
			}
		}
		if ($settings !== null) {
			if ($page->getPageType() !== Page::TYPE_ROADMAP) {
				throw new BadRequestError('Only a roadmap page has settings.');
			}
			if ($version === null) {
				throw new BadRequestError('A save of the settings of a page names the version of the page it is based on.');
			}
			$page->setSettings(json_encode(RoadmapSettings::normalize($settings), JSON_THROW_ON_ERROR));
		}

		$stored = $this->save(fn (): ?array => $this->atomic(function () use ($page, $contextId, $pageId, $version, $inputs, $nodeRelId, $form, $isForm, $imported): ?array {
			$this->lockApplication($contextId);
			if ($isForm && ($form !== null || $nodeRelId !== null)) {
				$boundNodeRelId = $nodeRelId ?? $page->getNodeRelId();
				if ($boundNodeRelId === null) {
					throw new BadRequestError('A form page whose table was taken out needs a table again before its form changes.');
				}
				$tableId = $this->assertTableNodeOfApplication($contextId, $boundNodeRelId);
				if ($form !== null) {
					$this->assertColumnsOfTable($form, $tableId);
					$page->setFormConfig($form->toJson());
				}
				$page->setNodeRelId($boundNodeRelId);
			} elseif ($nodeRelId !== null && $nodeRelId !== $page->getNodeRelId()) {
				$this->bindToNode($page, $contextId, $nodeRelId);
			}
			if (!$this->pageMapper->raiseVersion($pageId, $version)) {
				$this->getPage($page->getContextId(), $pageId);
				throw new ConflictError(self::CHANGED_IN_BETWEEN);
			}
			$this->pageMapper->update($page);
			if ($inputs !== null && $imported) {
				$inputs = $this->widgetService->keepUnchangedWidgets($pageId, $inputs);
			}
			$stored = $inputs === null ? null : $this->widgetService->syncPage($pageId, $inputs);
			$page->setVersion($this->pageMapper->findVersion($pageId));
			return $stored;
		}, $this->dbc), null);

		return $this->response($page, $stored ?? $this->widgetService->findByPageIds([$pageId])[$pageId] ?? []);
	}

	/**
	 * Deletes a page with its widgets and the menu items opening it. The start page cannot
	 * be deleted.
	 *
	 * @return TablesPage the deleted page
	 * @throws BadRequestError
	 * @throws NotFoundError
	 * @throws Exception
	 */
	public function delete(int $contextId, int $pageId): array {
		$page = $this->getPage($contextId, $pageId);
		if ($page->getPageType() === Page::TYPE_STARTPAGE) {
			throw new BadRequestError('The start page of an application cannot be deleted.');
		}

		$widgets = $this->atomic(function () use ($contextId, $pageId, $page): array {
			$this->lockApplication($contextId);
			if (!$this->pageMapper->raiseVersion($pageId, null)) {
				throw new NotFoundError('Page ' . $pageId . ' does not belong to application ' . $contextId);
			}
			$widgets = $this->widgetService->findByPageIds([$pageId])[$pageId] ?? [];
			$this->widgetService->deleteByPageIds([$pageId]);
			$this->menuItemMapper->deleteByPageIds([$pageId]);
			$this->pageContentMapper->deleteByPageId($pageId);
			$this->pageMapper->deleteByPageId($pageId);
			$slug = $page->getSlug();
			if ($slug !== null) {
				$this->widgetService->markLinksBroken($this->pageMapper->getPageIdsForContext($contextId), 'page', $slug);
			}
			$this->shareService->deleteAllForPages([$pageId]);
			$this->pageFilterService->deleteForPages([$pageId]);
			return $widgets;
		}, $this->dbc);

		return $this->response($page, $widgets);
	}

	/**
	 * @throws NotFoundError
	 * @throws Exception
	 */
	private function getPage(int $contextId, int $pageId): Page {
		try {
			$page = $this->pageMapper->findById($pageId);
		} catch (DoesNotExistException|MultipleObjectsReturnedException $e) {
			throw new NotFoundError('Page ' . $pageId . ' does not exist', 0, $e);
		}
		if ($page->getContextId() !== $contextId) {
			throw new NotFoundError('Page ' . $pageId . ' does not belong to application ' . $contextId);
		}
		if (!in_array($page->getPageType(), [Page::TYPE_GRID, Page::TYPE_STARTPAGE, Page::TYPE_SETTINGS, Page::TYPE_DETAIL, Page::TYPE_FORM, Page::TYPE_LIST, Page::TYPE_ROADMAP], true)) {
			throw new NotFoundError('Page ' . $pageId . ' is not a page type of an application');
		}
		return $page;
	}

	/**
	 * Locks the application row until the transaction ends, the first statement of every
	 * write, so writers take application, page and relations in the same order.
	 *
	 * @throws NotFoundError
	 * @throws Exception
	 */
	private function lockApplication(int $contextId): void {
		if (!$this->applicationMapper->lock($contextId)) {
			throw new NotFoundError('Application ' . $contextId . ' does not exist');
		}
	}

	/**
	 * @param list<TablesWidget> $widgets
	 * @return TablesPage
	 */
	private function response(Page $page, array $widgets, ?array $memberGroups = null): array {
		if ($memberGroups !== null) {
			$widgets = WidgetService::forMember($widgets, $memberGroups);
			return $page->jsonSerialize() + ['widgets' => $this->withoutLinksToHiddenPages($page->getContextId(), $widgets, $memberGroups)];
		}
		return $page->jsonSerialize() + ['widgets' => $widgets, 'groups' => $page->getGroupsList()];
	}

	/**
	 * The widgets without their links to a page the member may not see, so the slug of a
	 * page limited to other groups does not reach them: a link widget is left out, a
	 * list of links loses that item, and a tile loses its link.
	 *
	 * @param list<TablesWidget> $widgets
	 * @param array<array-key, string> $memberGroups
	 * @return list<TablesWidget>
	 * @throws Exception
	 */
	private function withoutLinksToHiddenPages(int $contextId, array $widgets, array $memberGroups): array {
		$hidden = [];
		foreach ($this->pageMapper->findLimitedByContextId($contextId) as $limited) {
			$slug = $limited->getSlug();
			if ($slug !== null && !GroupVisibility::allows($limited->getGroupsList(), $memberGroups)) {
				$hidden[$slug] = true;
			}
		}
		if ($hidden === []) {
			return $widgets;
		}
		$kept = [];
		foreach ($widgets as $widget) {
			$settings = GridWidgetTypes::mapLinks($widget['settings'], static fn (array $link): array => $link['kind'] === 'page' && isset($hidden[$link['target']]) ? [] : $link);
			if ($widget['type'] === GridWidgetTypes::TYPE_LINK && ($settings['link'] ?? []) === []) {
				continue;
			}
			$widget['settings'] = $settings;
			$kept[] = $widget;
		}
		return $kept;
	}

	/**
	 * The groups of widgets as a request gives them: an empty list shows the widget to
	 * everyone, and every group must exist.
	 *
	 * @param list<WidgetInput> $inputs
	 * @return list<WidgetInput>
	 * @throws BadRequestError
	 */
	private function requestedGroups(array $inputs): array {
		foreach ($inputs as $index => $input) {
			if (!$input->hasGroups) {
				continue;
			}
			foreach ($input->groups ?? [] as $groupId) {
				if (!$this->groupManager->groupExists($groupId)) {
					throw new BadRequestError('Group ' . $groupId . ' does not exist');
				}
			}
			if ($input->groups === []) {
				$inputs[$index] = $input->withGroups(null);
			}
		}
		return $inputs;
	}

	/**
	 * @param list<mixed> $widgets
	 * @return list<WidgetInput>
	 * @throws BadRequestError
	 * @throws NotFoundError
	 * @throws Exception
	 */
	private function readWidgets(array $widgets, int $contextId, string $pageType): array {
		if (count($widgets) > GridWidgetTypes::MAX_WIDGETS_PER_PAGE) {
			throw new BadRequestError('A page holds at most ' . GridWidgetTypes::MAX_WIDGETS_PER_PAGE . ' widgets.');
		}
		$nodes = $this->applicationMapper->findById($contextId, null, false)->getNodes() ?? [];
		$inputs = [];
		$seenIds = [];
		foreach (array_values($widgets) as $index => $widget) {
			$input = $this->gridWidgetTypes->readWidget($index, $widget, $nodes);
			if ($input->id !== null && isset($seenIds[$input->id])) {
				throw new BadRequestError('Widget ' . $index . ' has the id of another widget in the list.');
			}
			if ($input->id !== null) {
				$seenIds[$input->id] = true;
			}
			if ($input->type === GridWidgetTypes::TYPE_ROW && $pageType !== Page::TYPE_DETAIL) {
				throw new BadRequestError('Widget ' . $index . ' shows the open row and only fits on a detail page.');
			}
			$this->validateColumns($index, $input, $nodes);
			$inputs[] = $input->withSettings($this->validateLinks($index, $input->settings, $contextId, $nodes));
		}
		$inputs = GridWidgetTypes::resolveParents($inputs);
		GridWidgetTypes::validateParents($inputs);
		return $inputs;
	}

	/**
	 * Refuses a column setting that does not name a column of the widget's source, or names
	 * one of another type than the setting asks for: a stages widget needs a selection column.
	 *
	 * @param array<array-key, array<string, mixed>> $nodes
	 * @throws BadRequestError
	 * @throws Exception
	 */
	private function validateColumns(int $index, WidgetInput $input, array $nodes): void {
		foreach ($this->gridWidgetTypes->get($input->type)['settings'] as $name => $property) {
			$columnId = $input->settings[$name] ?? null;
			if ($property['type'] !== 'column' || !is_int($columnId)) {
				continue;
			}
			$node = $input->nodeRelId !== null ? ($nodes[$input->nodeRelId] ?? null) : null;
			if ($node === null) {
				throw new BadRequestError('Widget ' . $index . ' needs a source to take its ' . $name . ' from.');
			}
			try {
				$tableId = (int)$node['node_type'] === AppInfo::NODE_TYPE_TABLE
					? (int)$node['node_id']
					: $this->viewMapper->find((int)$node['node_id'])->getTableId();
				$column = $this->columnMapper->find($columnId);
			} catch (DoesNotExistException|MultipleObjectsReturnedException) {
				throw new BadRequestError('Widget setting ' . $input->type . '.' . $name . ' is not a column of the source of widget ' . $index . '.');
			}
			if ($column->getTableId() !== $tableId) {
				throw new BadRequestError('Widget setting ' . $input->type . '.' . $name . ' is not a column of the source of widget ' . $index . '.');
			}
			$columnType = $property['columnType'] ?? null;
			if ($columnType !== null && $column->getType() !== $columnType) {
				throw new BadRequestError('Widget setting ' . $input->type . '.' . $name . ' must be a ' . $columnType . ' column.');
			}
		}
	}

	/**
	 * Refuses a link whose page, table or view is not part of the application. A link
	 * marked as broken is kept as it is, so a page whose link target was deleted can still
	 * be saved; a broken link to a page that exists again is repaired.
	 *
	 * @param array<string, mixed> $settings
	 * @param array<array-key, array<string, mixed>> $nodes
	 * @return array<string, mixed> the settings, with repaired links
	 * @throws BadRequestError
	 * @throws Exception
	 */
	private function validateLinks(int $index, array $settings, int $contextId, array $nodes): array {
		/** @var array<string, mixed> */
		return GridWidgetTypes::mapLinks($settings, function (array $link) use ($index, $contextId, $nodes): array {
			$isPart = match ($link['kind']) {
				'page' => $this->hasPage($contextId, $link['target']),
				'table' => $this->hasNode($nodes, AppInfo::NODE_TYPE_TABLE, (int)$link['target']),
				'view' => $this->hasNode($nodes, AppInfo::NODE_TYPE_VIEW, (int)$link['target']),
				default => true,
			};
			if (GridWidgetTypes::isBroken($link)) {
				// ids of tables and views are per instance, so only a page slug is trusted again
				return $isPart && $link['kind'] === 'page' ? ['kind' => $link['kind'], 'target' => $link['target']] : $link;
			}
			if (!$isPart) {
				throw new BadRequestError('Widget ' . $index . ' links to a ' . $link['kind'] . ' that is not part of this application.');
			}
			return $link;
		});
	}

	/**
	 * @param array<array-key, array<string, mixed>> $nodes
	 */
	private function hasNode(array $nodes, int $nodeType, int $nodeId): bool {
		foreach ($nodes as $node) {
			if (($node['node_type'] ?? null) === $nodeType && ($node['node_id'] ?? null) === $nodeId) {
				return true;
			}
		}
		return false;
	}

	/**
	 * @throws Exception
	 */
	private function hasPage(int $contextId, string $slug): bool {
		try {
			$this->pageMapper->findBySlug($contextId, $slug);
			return true;
		} catch (DoesNotExistException|MultipleObjectsReturnedException) {
			return false;
		}
	}

	/**
	 * Runs a save. A unique index refusing a new slug means the name was
	 * taken. A widget the save lists that is not on the page, or a source that is not
	 * part of the application, is refused: the version check already ruled out a list
	 * built from another state of the page.
	 *
	 * @template T
	 * @param callable(): T $save
	 * @return T
	 * @throws BadRequestError
	 * @throws ConflictError
	 * @throws Exception
	 */
	private function save(callable $save, ?string $newSlug): mixed {
		try {
			return $save();
		} catch (\InvalidArgumentException $e) {
			throw new BadRequestError($e->getMessage(), 0, $e);
		} catch (Exception $e) {
			if ($newSlug === null || $e->getReason() !== Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
				throw $e;
			}
			throw new BadRequestError('The slug ' . $newSlug . ' is already used by a page of this application.', 0, $e);
		}
	}

	/**
	 * A grid page needs a title, as its tab shows nothing else; the start page may have
	 * none, and an empty title gives it back its default name.
	 *
	 * @throws BadRequestError
	 */
	private function validateTitle(string $title, string $pageType): ?string {
		try {
			$title = TextHelper::optional($title, TextHelper::TITLE_MAX_LENGTH);
		} catch (\InvalidArgumentException) {
			$title = '';
		}
		if ($title === '' || ($title === null && $pageType !== Page::TYPE_STARTPAGE)) {
			throw new BadRequestError('A page title needs 1 to ' . TextHelper::TITLE_MAX_LENGTH . ' characters.');
		}
		return $title;
	}

	/**
	 * @throws BadRequestError
	 */
	private function validateSlug(string $slug): string {
		if (!TechnicalNameValidator::isValid($slug)) {
			throw new BadRequestError('A slug has 1 to ' . TechnicalNameValidator::MAX_LENGTH . ' lower case letters, digits and underscores and starts with a letter.');
		}
		if (Page::isDefaultSlug($slug)) {
			throw new BadRequestError('The slug ' . $slug . ' is reserved for automatic names.');
		}
		return $slug;
	}

}
