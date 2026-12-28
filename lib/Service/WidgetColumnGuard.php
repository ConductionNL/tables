<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Service;

use OCA\Tables\AppInfo\Application;
use OCA\Tables\Db\ColumnMapper;
use OCA\Tables\Db\ContextNodeRelationMapper;
use OCA\Tables\Db\ViewMapper;
use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Model\WidgetInput;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\MultipleObjectsReturnedException;
use OCP\DB\Exception;

/**
 * Checks that every `column` setting of a widget names a column of the widget's source:
 * a column of its table, or a column its view shows.
 */
class WidgetColumnGuard {
	public function __construct(
		private readonly GridWidgetTypes $types,
		private readonly ContextNodeRelationMapper $nodeRelMapper,
		private readonly ColumnMapper $columnMapper,
		private readonly ViewMapper $viewMapper,
	) {
	}

	/**
	 * @param list<WidgetInput> $widgets
	 * @throws BadRequestError when a column setting names a column outside the source, or
	 *                         the widget has no source
	 * @throws Exception
	 */
	public function assertColumnsOfSources(array $widgets): void {
		$columnsBySource = [];
		foreach ($widgets as $index => $widget) {
			foreach ($this->types->columnSettings($widget->type) as $name) {
				$columnId = $widget->settings[$name] ?? null;
				if (!is_int($columnId)) {
					continue;
				}
				if ($widget->nodeRelId === null) {
					throw new BadRequestError('Widget ' . $index . ' names column ' . $columnId . ' in ' . $name . ' but has no source.');
				}
				$columnsBySource[$widget->nodeRelId] ??= $this->columnIdsOf($widget->nodeRelId);
				if (!in_array($columnId, $columnsBySource[$widget->nodeRelId], true)) {
					throw new BadRequestError('Widget ' . $index . ' names column ' . $columnId . ' in ' . $name . ', which is not a column of its source.');
				}
			}
		}
	}

	/**
	 * @return list<int>
	 * @throws Exception
	 */
	private function columnIdsOf(int $nodeRelId): array {
		try {
			$relation = $this->nodeRelMapper->findById($nodeRelId);
			if ($relation->getNodeType() === Application::NODE_TYPE_VIEW) {
				return array_values(array_map('intval', $this->viewMapper->find($relation->getNodeId())->getColumnsArray()));
			}
			return array_values(array_map('intval', $this->columnMapper->findAllIdsByTable($relation->getNodeId())));
		} catch (DoesNotExistException|MultipleObjectsReturnedException) {
			return [];
		}
	}
}
