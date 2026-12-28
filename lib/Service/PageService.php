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
use OCA\Tables\Db\ContextMapper;
use OCA\Tables\Db\MenuItemMapper;
use OCA\Tables\Db\Page;
use OCA\Tables\Db\PageContentMapper;
use OCA\Tables\Db\PageMapper;
use OCA\Tables\Db\ShareMapper;
use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Errors\ConflictError;
use OCA\Tables\Errors\NotFoundError;
use OCA\Tables\Helper\IconHelper;
use OCA\Tables\Helper\TextHelper;
use OCA\Tables\Model\FormConfig;
use OCA\Tables\Model\WidgetInput;
use OCA\Tables\ResponseDefinitions;
use OCA\Tables\Validation\TechnicalNameValidator;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\MultipleObjectsReturnedException;
use OCP\AppFramework\Db\TTransactional;
use OCP\DB\Exception;
use OCP\IDBConnection;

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
		private readonly ContextMapper $contextMapper,
		private readonly PageMapper $pageMapper,
		private readonly PageContentMapper $pageContentMapper,
		private readonly WidgetService $widgetService,
		private readonly GridWidgetTypes $gridWidgetTypes,
		private readonly IDBConnection $dbc,
		private readonly MenuItemMapper $menuItemMapper,
		private readonly ColumnMapper $columnMapper,
		private readonly ShareMapper $shareMapper,
	) {
	}

	/**
	 * @return TablesPage
	 * @throws NotFoundError
	 * @throws Exception
	 */
	public function find(int $contextId, int $pageId): array {
		$page = $this->getPage($contextId, $pageId);
		return $this->response($page, $this->widgetService->findByPageIds([$pageId])[$pageId] ?? []);
	}

	/**
	 * @return TablesPage
	 * @throws NotFoundError
	 * @throws Exception
	 */
	public function findBySlug(int $contextId, string $slug): array {
		try {
			$page = $this->pageMapper->findBySlug($contextId, $slug);
		} catch (DoesNotExistException|MultipleObjectsReturnedException $e) {
			throw new NotFoundError('Application ' . $contextId . ' has no page ' . $slug, 0, $e);
		}
		return $this->response($page, $this->widgetService->findByPageIds([$page->getId()])[$page->getId()] ?? []);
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
	public function createGridPage(int $contextId, string $title, ?string $slug, ?string $icon, ?string $description): array {
		$page = new Page();
		$page->setContextId($contextId);
		$page->setPageType(Page::TYPE_GRID);
		$page->setTitle($this->validateTitle($title, Page::TYPE_GRID));
		$page->setIcon(IconHelper::optional($icon, 'a page'));
		$page->setDescription(TextHelper::description($description, 'a page'));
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
	 * @throws BadRequestError
	 * @throws Exception
	 */
	private function assertColumnsOfTable(FormConfig $form, int $tableId): void {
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
		$nodes = $this->contextMapper->findById($contextId, null, false)->getNodes() ?? [];
		$node = $nodes[$nodeRelId] ?? null;
		if ($node === null || (int)$node['node_type'] !== Application::NODE_TYPE_TABLE) {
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
	 * A save with widgets names the version of the page it was based on, and is refused
	 * when another save raised it since. `$nodeRelId` binds a detail page to another table
	 * of the application, or binds it again after its table was taken out.
	 *
	 * @param list<mixed>|null $widgets
	 * @return TablesPage
	 * @throws BadRequestError
	 * @throws ConflictError
	 * @throws NotFoundError
	 * @throws Exception
	 */
	public function update(int $contextId, int $pageId, ?string $title, ?string $slug, ?string $icon, ?string $description, ?array $widgets, ?int $version, ?int $nodeRelId = null, ?FormConfig $form = null): array {
		$page = $this->getPage($contextId, $pageId);
		$isForm = $page->getPageType() === Page::TYPE_FORM;
		if ($nodeRelId !== null && $page->getPageType() !== Page::TYPE_DETAIL && !$isForm) {
			throw new BadRequestError('Only a detail or form page is bound to a table.');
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
		if ($widgets !== null) {
			if ($version === null) {
				throw new BadRequestError('A save of the widgets of a page names the version of the page it is based on.');
			}
			$inputs = $this->readWidgets($widgets, $contextId, $page->getPageType());
		}

		$stored = $this->save(fn (): ?array => $this->atomic(function () use ($page, $contextId, $pageId, $version, $inputs, $nodeRelId, $form, $isForm): ?array {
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
				$this->assertTableNodeOfApplication($contextId, $nodeRelId);
				if ($this->pageMapper->hasDetailPageForNodeRel($contextId, $nodeRelId)) {
					throw new BadRequestError('This table already has a detail page in the application.');
				}
				$page->setNodeRelId($nodeRelId);
			}
			if (!$this->pageMapper->raiseVersion($pageId, $version)) {
				$this->getPage($page->getContextId(), $pageId);
				throw new ConflictError(self::CHANGED_IN_BETWEEN);
			}
			$this->pageMapper->update($page);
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

		$widgets = $this->atomic(function () use ($contextId, $pageId): array {
			$this->lockApplication($contextId);
			if (!$this->pageMapper->raiseVersion($pageId, null)) {
				throw new NotFoundError('Page ' . $pageId . ' does not belong to application ' . $contextId);
			}
			$widgets = $this->widgetService->findByPageIds([$pageId])[$pageId] ?? [];
			$this->widgetService->deleteByPageIds([$pageId]);
			$this->menuItemMapper->deleteByPageIds([$pageId]);
			$this->pageContentMapper->deleteByPageId($pageId);
			$this->pageMapper->deleteByPageId($pageId);
			$this->widgetService->clearPageReferences($contextId, [$pageId]);
			$this->shareMapper->deleteByNode($pageId, PublicFormService::SHARE_NODE_TYPE);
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
		if (!in_array($page->getPageType(), [Page::TYPE_GRID, Page::TYPE_STARTPAGE, Page::TYPE_DETAIL, Page::TYPE_FORM], true)) {
			throw new NotFoundError('Page ' . $pageId . ' is not a grid, start, detail or form page');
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
		if (!$this->contextMapper->lock($contextId)) {
			throw new NotFoundError('Application ' . $contextId . ' does not exist');
		}
	}

	/**
	 * @param list<TablesWidget> $widgets
	 * @return TablesPage
	 */
	private function response(Page $page, array $widgets): array {
		return $page->jsonSerialize() + ['widgets' => $widgets];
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
		$nodes = $this->contextMapper->findById($contextId, null, false)->getNodes() ?? [];
		$inputs = [];
		$seenIds = [];
		foreach (array_values($widgets) as $index => $widget) {
			$input = $this->gridWidgetTypes->readWidget($index, $widget);
			if ($input->id !== null && isset($seenIds[$input->id])) {
				throw new BadRequestError('Widget ' . $index . ' has the id of another widget in the list.');
			}
			if ($input->id !== null) {
				$seenIds[$input->id] = true;
			}
			if ($input->type === GridWidgetTypes::TYPE_ROW && $pageType !== Page::TYPE_DETAIL) {
				throw new BadRequestError('Widget ' . $index . ' shows the open row and only fits on a detail page.');
			}
			if ($input->nodeRelId !== null && !isset($nodes[$input->nodeRelId])) {
				throw new BadRequestError('The source of widget ' . $index . ' must be {nodeRelId} of a table or view of this application.');
			}
			$inputs[] = $input;
		}
		$inputs = GridWidgetTypes::resolveParents($inputs);
		GridWidgetTypes::validateParents($inputs);
		return $inputs;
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
