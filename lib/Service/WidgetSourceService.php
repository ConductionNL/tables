<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Service;

use OCA\Tables\AppInfo\Application as AppInfo;
use OCA\Tables\Db\ApplicationMapper;
use OCA\Tables\Db\ColumnMapper;
use OCA\Tables\Db\TableMapper;
use OCA\Tables\Db\ViewMapper;
use OCA\Tables\Errors\NotFoundError;
use OCA\Tables\Errors\PermissionError;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\MultipleObjectsReturnedException;
use OCP\DB\Exception;

/**
 * What the widget forms may pick from: the tables and views of an application the user
 * may read, and the columns of one of them.
 */
class WidgetSourceService {
	public function __construct(
		private readonly ApplicationMapper $applicationMapper,
		private readonly TableMapper $tableMapper,
		private readonly ViewMapper $viewMapper,
		private readonly ColumnMapper $columnMapper,
		private readonly PermissionsService $permissionsService,
	) {
	}

	/**
	 * A table or view the application still lists but that was deleted is left out.
	 *
	 * @return list<array{nodeRelId: int, type: 'table'|'view', id: int, title: string}>
	 * @throws PermissionError when the user may not manage the application
	 * @throws DoesNotExistException
	 * @throws MultipleObjectsReturnedException
	 * @throws Exception
	 */
	public function listSources(int $contextId, string $userId): array {
		$sources = [];
		foreach ($this->readableNodes($contextId, $userId) as $node) {
			$isView = $node['node_type'] === AppInfo::NODE_TYPE_VIEW;
			try {
				$title = $isView ? $this->viewMapper->find($node['node_id'])->getTitle() : $this->tableMapper->find($node['node_id'])->getTitle();
			} catch (DoesNotExistException) {
				continue;
			}
			$sources[] = ['nodeRelId' => $node['id'], 'type' => $isView ? 'view' : 'table', 'id' => $node['node_id'], 'title' => (string)$title];
		}
		return $sources;
	}

	/**
	 * @return list<array{id: int, title: string, type: string, subtype: string}>
	 * @throws NotFoundError when the source is not a readable node of the application
	 * @throws PermissionError when the user may not manage the application
	 * @throws DoesNotExistException
	 * @throws MultipleObjectsReturnedException
	 * @throws Exception
	 */
	public function listFields(int $contextId, int $nodeRelId, string $userId): array {
		foreach ($this->readableNodes($contextId, $userId) as $node) {
			if ($node['id'] !== $nodeRelId) {
				continue;
			}
			if ($node['node_type'] === AppInfo::NODE_TYPE_VIEW) {
				$view = $this->viewMapper->find($node['node_id']);
				$shown = $view->getColumnsArray();
				$byId = [];
				foreach ($this->columnMapper->findAllByTable($view->getTableId()) as $column) {
					$byId[$column->getId()] = $column;
				}
				$columns = array_values(array_filter(array_map(static fn (int $id) => $byId[$id] ?? null, $shown)));
			} else {
				$columns = $this->columnMapper->findAllByTable($node['node_id']);
			}
			return array_values(array_map(static fn ($column): array => [
				'id' => $column->getId(),
				'title' => (string)$column->getTitle(),
				'type' => (string)$column->getType(),
				'subtype' => (string)$column->getSubtype(),
			], $columns));
		}
		throw new NotFoundError('Source ' . $nodeRelId . ' is not part of application ' . $contextId);
	}

	/**
	 * @return list<array{id: int, node_id: int, node_type: int}>
	 * @throws PermissionError
	 * @throws DoesNotExistException
	 * @throws MultipleObjectsReturnedException
	 * @throws Exception
	 */
	private function readableNodes(int $contextId, string $userId): array {
		$context = $this->applicationMapper->findById($contextId, $userId);
		if (!$this->permissionsService->canManageContext($context, $userId)) {
			throw new PermissionError('User may not configure widgets of application ' . $contextId);
		}
		$nodes = [];
		foreach ($context->getNodes() ?? [] as $node) {
			$nodeType = (int)$node['node_type'];
			$nodeId = (int)$node['node_id'];
			$readable = match ($nodeType) {
				AppInfo::NODE_TYPE_TABLE => $this->permissionsService->canReadColumnsByTableId($nodeId, $userId),
				AppInfo::NODE_TYPE_VIEW => $this->permissionsService->canReadColumnsByViewId($nodeId, $userId),
				default => false,
			};
			if ($readable) {
				$nodes[] = ['id' => (int)$node['id'], 'node_id' => $nodeId, 'node_type' => $nodeType];
			}
		}
		return $nodes;
	}
}
