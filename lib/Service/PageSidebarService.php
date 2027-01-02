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
use OCA\Tables\Db\Page;
use OCA\Tables\Db\PageMapper;
use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Errors\NotFoundError;
use OCA\Tables\Errors\PermissionError;
use OCA\Tables\Helper\PageSidebar;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\MultipleObjectsReturnedException;
use OCP\DB\Exception;

/**
 * Saves which sidebar tabs a detail page shows, in which order, and which columns of its
 * table a tab reads.
 */
class PageSidebarService {
	public function __construct(
		private readonly PageMapper $pageMapper,
		private readonly ApplicationMapper $applicationMapper,
		private readonly ColumnMapper $columnMapper,
		private readonly PermissionsService $permissionsService,
	) {
	}

	/**
	 * @param mixed $tabs the tabs as {@see PageSidebar::normalize()} takes them; null or an empty list restores the default sidebar
	 * @return list<array{tab: string, visible: bool, columnIds: list<int>}> the sidebar as the page shows it now
	 * @throws PermissionError when the user may not manage the application
	 * @throws NotFoundError when the page is not a detail page of the application
	 * @throws BadRequestError when the tabs do not fit the page's table
	 * @throws Exception
	 * @throws \JsonException
	 */
	public function save(int $contextId, int $pageId, mixed $tabs, string $userId): array {
		if (!$this->permissionsService->canManageContextById($contextId, $userId)) {
			throw new PermissionError('User ' . $userId . ' may not change the pages of application ' . $contextId);
		}
		$page = $this->detailPage($contextId, $pageId);
		$stored = PageSidebar::normalize($tabs, $this->columnIdsOf($contextId, $page));
		$page->setSidebarList($stored);
		$this->pageMapper->update($page);
		return PageSidebar::effective($stored);
	}

	/**
	 * @throws NotFoundError
	 * @throws Exception
	 */
	private function detailPage(int $contextId, int $pageId): Page {
		try {
			$page = $this->pageMapper->findById($pageId);
		} catch (DoesNotExistException|MultipleObjectsReturnedException $e) {
			throw new NotFoundError('Page ' . $pageId . ' does not exist', 0, $e);
		}
		if ($page->getContextId() !== $contextId || $page->getPageType() !== Page::TYPE_DETAIL) {
			throw new NotFoundError('Page ' . $pageId . ' is not a detail page of application ' . $contextId);
		}
		return $page;
	}

	/**
	 * @return list<int> the columns of the table the detail page shows, none once that table left the application
	 * @throws Exception
	 */
	private function columnIdsOf(int $contextId, Page $page): array {
		$nodes = $this->applicationMapper->findById($contextId, null, false)->getNodes() ?? [];
		$node = $page->getNodeRelId() !== null ? ($nodes[$page->getNodeRelId()] ?? null) : null;
		if ($node === null || (int)$node['node_type'] !== AppInfo::NODE_TYPE_TABLE) {
			return [];
		}
		return array_map(static fn (Column $column): int => $column->getId(), $this->columnMapper->findAllByTable((int)$node['node_id']));
	}
}
