<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Service;

use OCA\Tables\AppInfo\Application;
use OCA\Tables\Db\ApplicationMapper;
use OCA\Tables\Db\ColumnMapper;
use OCA\Tables\Db\Page;
use OCA\Tables\Db\PageMapper;
use OCA\Tables\Db\ViewMapper;
use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Errors\NotFoundError;
use OCA\Tables\Errors\PermissionError;
use OCA\Tables\Helper\PageListSettings;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\MultipleObjectsReturnedException;
use OCP\AppFramework\Db\TTransactional;
use OCP\DB\Exception;
use OCP\IDBConnection;

/**
 * The list settings of a list page: which columns it shows, its sort, its quick filters
 * and whether a row opens its detail page. Every column named must be one the page's
 * table or view shows.
 *
 * @psalm-import-type TablesPage from \OCA\Tables\ResponseDefinitions
 */
class PageListService {
	use TTransactional;

	public function __construct(
		private readonly ApplicationMapper $applicationMapper,
		private readonly PageMapper $pageMapper,
		private readonly ColumnMapper $columnMapper,
		private readonly ViewMapper $viewMapper,
		private readonly PermissionsService $permissionsService,
		private readonly IDBConnection $dbc,
	) {
	}

	/**
	 * Replaces the list settings of a list page; null or an empty object returns it to
	 * the list of its table or view.
	 *
	 * @return TablesPage
	 * @throws PermissionError when the user may not manage the application
	 * @throws NotFoundError when the page is not in the application
	 * @throws BadRequestError when the page is not a list page or the settings are invalid
	 * @throws Exception
	 */
	public function setListSettings(int $contextId, int $pageId, mixed $settings, ?string $userId): array {
		if (!$this->permissionsService->canManageContextById($contextId, $userId)) {
			throw new PermissionError('PermissionError: can not change the list of page ' . $pageId);
		}

		$page = $this->atomic(function () use ($contextId, $pageId, $settings): Page {
			if (!$this->applicationMapper->lock($contextId)) {
				throw new NotFoundError('Application ' . $contextId . ' does not exist');
			}
			$page = $this->findListPage($contextId, $pageId);
			$columnIds = $this->shownColumnIds($contextId, (int)$page->getNodeRelId());
			$page->setListSettingsList(PageListSettings::normalize($settings, $columnIds));
			return $this->pageMapper->update($page);
		}, $this->dbc);

		return $page->jsonSerialize() + ['widgets' => []];
	}

	/**
	 * Takes a deleted column out of the columns, sort and quick filters of every list page
	 * that names it.
	 *
	 * @throws Exception
	 */
	public function removeColumn(int $columnId): void {
		foreach ($this->pageMapper->findListPagesWithSettings($columnId) as $page) {
			$settings = $page->getListSettingsList();
			if ($settings === null) {
				continue;
			}
			$trimmed = PageListSettings::withoutColumn($settings, $columnId);
			if ($trimmed !== $settings) {
				$page->setListSettingsList($trimmed);
				$this->pageMapper->update($page);
			}
		}
	}

	/**
	 * Rewrites the stored list settings of every list page so they name only columns its
	 * table or view still shows, and clears settings that can no longer be read. A page
	 * whose table or view left the application is left as it is.
	 *
	 * @return int the number of pages rewritten
	 * @throws Exception
	 */
	public function repairStoredSettings(): int {
		$repaired = 0;
		foreach ($this->pageMapper->findListPagesWithSettings() as $page) {
			$settings = $page->getListSettingsList();
			if ($settings === null) {
				$page->setListSettingsList(null);
				$this->pageMapper->update($page);
				$repaired++;
				continue;
			}
			$nodeRelId = $page->getNodeRelId();
			if ($nodeRelId === null) {
				continue;
			}
			try {
				$columnIds = $this->shownColumnIds((int)$page->getContextId(), (int)$nodeRelId);
			} catch (BadRequestError|DoesNotExistException|MultipleObjectsReturnedException) {
				continue;
			}
			$trimmed = PageListSettings::onlyColumns($settings, $columnIds);
			if ($trimmed !== $settings) {
				$page->setListSettingsList($trimmed);
				$this->pageMapper->update($page);
				$repaired++;
			}
		}
		return $repaired;
	}

	/**
	 * @throws NotFoundError
	 * @throws BadRequestError
	 * @throws Exception
	 */
	private function findListPage(int $contextId, int $pageId): Page {
		try {
			$page = $this->pageMapper->findById($pageId);
		} catch (DoesNotExistException|MultipleObjectsReturnedException $e) {
			throw new NotFoundError('Page ' . $pageId . ' does not exist', 0, $e);
		}
		if ($page->getContextId() !== $contextId) {
			throw new NotFoundError('Page ' . $pageId . ' does not belong to application ' . $contextId);
		}
		if ($page->getPageType() !== Page::TYPE_LIST || $page->getNodeRelId() === null) {
			throw new BadRequestError('Only a list page bound to a table or view has list settings.');
		}
		return $page;
	}

	/**
	 * @return list<int>
	 * @throws BadRequestError when the node is no longer a table or view of the application
	 * @throws Exception
	 */
	private function shownColumnIds(int $contextId, int $nodeRelId): array {
		$nodes = $this->applicationMapper->findById($contextId, null, false)->getNodes() ?? [];
		$node = $nodes[$nodeRelId] ?? null;
		$type = $node === null ? null : (int)$node['node_type'];
		if ($type === Application::NODE_TYPE_TABLE) {
			return array_map(intval(...), $this->columnMapper->findAllIdsByTable((int)$node['node_id']));
		}
		if ($type === Application::NODE_TYPE_VIEW) {
			try {
				return array_values($this->viewMapper->find((int)$node['node_id'])->getColumnIds());
			} catch (DoesNotExistException|MultipleObjectsReturnedException $e) {
				throw new BadRequestError('The view of this list page no longer exists.', 0, $e);
			}
		}
		throw new BadRequestError('The table or view of this list page is no longer in the application.');
	}
}
