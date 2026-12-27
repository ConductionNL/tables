<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Service;

use OCA\Tables\AppInfo\Application;
use OCA\Tables\Db\ContextMapper;
use OCA\Tables\Db\Page;
use OCA\Tables\Db\PageMapper;
use OCA\Tables\Db\ViewMapper;
use OCA\Tables\Db\WidgetMapper;
use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Errors\NotFoundError;
use OCA\Tables\Errors\PermissionError;
use OCA\Tables\Helper\PageActions;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\MultipleObjectsReturnedException;
use OCP\AppFramework\Db\TTransactional;
use OCP\DB\Exception;
use OCP\IDBConnection;

/**
 * Stores the actions of a page and of its widgets. Running an action goes through the routes it names (a
 * page, the rows routes), so their own checks apply; storing them is a write on the page.
 *
 * @psalm-import-type TablesPageAction from PageActions
 */
class PageActionService {
	use TTransactional;

	public function __construct(
		private readonly ContextMapper $contextMapper,
		private readonly PageMapper $pageMapper,
		private readonly PermissionsService $permissions,
		private readonly IDBConnection $dbc,
		private readonly ViewMapper $viewMapper,
		private readonly WidgetMapper $widgetMapper,
	) {
	}

	/**
	 * Replaces the actions of a page; null or an empty list removes them.
	 *
	 * @param mixed $actions the list from the request
	 * @return list<TablesPageAction> the stored actions
	 * @throws BadRequestError
	 * @throws NotFoundError
	 * @throws PermissionError
	 * @throws Exception
	 */
	public function setActions(int $contextId, int $pageId, mixed $actions, string $userId): array {
		$this->assertManager($contextId, $userId);
		return $this->atomic(function () use ($contextId, $pageId, $actions): array {
			$page = $this->lockedPage($contextId, $pageId);
			$stored = $this->normalize($contextId, $actions);
			$page->setActionsList($stored);
			$this->pageMapper->update($page);
			return $stored ?? [];
		}, $this->dbc);
	}

	/**
	 * Replaces the actions of a widget on a page; null or an empty list removes them. The
	 * kinds and checks are those of page actions.
	 *
	 * @param mixed $actions the list from the request
	 * @return list<TablesPageAction> the stored actions
	 * @throws BadRequestError
	 * @throws NotFoundError
	 * @throws PermissionError
	 * @throws Exception
	 */
	public function setWidgetActions(int $contextId, int $pageId, int $widgetId, mixed $actions, string $userId): array {
		$this->assertManager($contextId, $userId);
		return $this->atomic(function () use ($contextId, $pageId, $widgetId, $actions): array {
			$this->lockedPage($contextId, $pageId);
			try {
				$widget = $this->widgetMapper->findById($widgetId);
			} catch (DoesNotExistException|MultipleObjectsReturnedException $e) {
				throw new NotFoundError('Widget ' . $widgetId . ' does not exist', 0, $e);
			}
			if ($widget->getPageId() !== $pageId) {
				throw new NotFoundError('Widget ' . $widgetId . ' is not on page ' . $pageId);
			}
			$stored = $this->normalize($contextId, $actions);
			$widget->setActionsList($stored);
			$this->widgetMapper->update($widget);
			return $stored ?? [];
		}, $this->dbc);
	}

	/**
	 * @throws NotFoundError
	 * @throws PermissionError
	 */
	private function assertManager(int $contextId, string $userId): void {
		if (!$this->permissions->canAccessContextById($contextId, $userId)) {
			throw new NotFoundError('Application ' . $contextId . ' does not exist');
		}
		if (!$this->permissions->canManageContextById($contextId, $userId)) {
			throw new PermissionError('Only managers of the application can change the actions of its pages');
		}
	}

	/**
	 * Locks the application, so its pages and nodes stay as checked until the transaction ends.
	 *
	 * @throws NotFoundError
	 * @throws Exception
	 */
	private function lockedPage(int $contextId, int $pageId): Page {
		if (!$this->contextMapper->lock($contextId)) {
			throw new NotFoundError('Application ' . $contextId . ' does not exist');
		}
		return $this->getPage($contextId, $pageId);
	}

	/**
	 * @return list<TablesPageAction>|null
	 * @throws BadRequestError
	 * @throws Exception
	 */
	private function normalize(int $contextId, mixed $actions): ?array {
		$slugs = array_map(static fn (Page $p): string => (string)$p->getSlug(), $this->pageMapper->findByContextId($contextId));
		$nodes = $this->contextMapper->findById($contextId, null, false)->getNodes() ?? [];
		$stored = PageActions::normalize($actions, $slugs, array_map('intval', array_keys($nodes)));
		$this->refuseReadOnlyColumns($stored ?? [], $nodes);
		return $stored;
	}

	/**
	 * Refuses an action that writes to a column its view shows read-only: the rows route
	 * of the view leaves such a value out, so the action would change nothing.
	 *
	 * @param list<TablesPageAction> $actions
	 * @param array<array-key, mixed> $nodes the nodes of the application, keyed by node relation id
	 * @throws BadRequestError
	 * @throws Exception
	 */
	private function refuseReadOnlyColumns(array $actions, array $nodes): void {
		$readOnlyByView = [];
		foreach ($actions as $index => $action) {
			$node = $nodes[$action['settings']['nodeRelId'] ?? null] ?? null;
			if (!is_array($node) || (int)($node['node_type'] ?? -1) !== Application::NODE_TYPE_VIEW) {
				continue;
			}
			$viewId = (int)$node['node_id'];
			$readOnlyByView[$viewId] ??= $this->readOnlyColumnIds($viewId);
			$columnIds = $action['kind'] === PageActions::KIND_SET_VALUE
				? [$action['settings']['columnId'] ?? null]
				: array_column($action['settings']['values'] ?? [], 'columnId');
			if (array_intersect($columnIds, $readOnlyByView[$viewId]) !== []) {
				throw new BadRequestError('Action ' . $index . ' writes to a column that is read-only in its view.');
			}
		}
	}

	/**
	 * @return list<int>
	 * @throws BadRequestError
	 * @throws Exception
	 */
	private function readOnlyColumnIds(int $viewId): array {
		try {
			$view = $this->viewMapper->find($viewId);
		} catch (DoesNotExistException|MultipleObjectsReturnedException $e) {
			throw new BadRequestError('View ' . $viewId . ' does not exist', 0, $e);
		}
		$ids = [];
		foreach ($view->getColumnsSettingsArray() as $column) {
			if ($column->isReadonly()) {
				$ids[] = $column->getId();
			}
		}
		return $ids;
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
		return $page;
	}
}
