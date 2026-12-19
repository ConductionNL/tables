<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Service;

use OCA\Tables\Db\ContextMapper;
use OCA\Tables\Db\Page;
use OCA\Tables\Db\PageMapper;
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
 * Stores the actions of a page. Running an action goes through the routes it names (a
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
		if (!$this->permissions->canAccessContextById($contextId, $userId)) {
			throw new NotFoundError('Application ' . $contextId . ' does not exist');
		}
		if (!$this->permissions->canManageContextById($contextId, $userId)) {
			throw new PermissionError('Only managers of the application can change the actions of its pages');
		}
		return $this->atomic(function () use ($contextId, $pageId, $actions): array {
			if (!$this->contextMapper->lock($contextId)) {
				throw new NotFoundError('Application ' . $contextId . ' does not exist');
			}
			$page = $this->getPage($contextId, $pageId);
			$slugs = array_map(static fn (Page $p): string => (string)$p->getSlug(), $this->pageMapper->findByContextId($contextId));
			$nodeRelIds = array_map('intval', array_keys($this->contextMapper->findById($contextId, null, false)->getNodes() ?? []));
			$stored = PageActions::normalize($actions, $slugs, $nodeRelIds);
			$page->setActionsList($stored);
			$this->pageMapper->update($page);
			return $stored ?? [];
		}, $this->dbc);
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
