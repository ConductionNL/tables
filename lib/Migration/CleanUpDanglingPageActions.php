<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Migration;

use OCA\Tables\AppInfo\Application;
use OCA\Tables\Db\PageMapper;
use OCA\Tables\Db\WidgetMapper;
use OCA\Tables\Helper\PageActions;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use OCP\Migration\IRepairStep;

/**
 * Removes what page and widget actions point at but is gone: pages, tables and views of
 * the application, and columns. Deletes clean up actions as they go; this fixes actions
 * stored before they did.
 */
class CleanUpDanglingPageActions implements IRepairStep {

	public function __construct(
		private readonly IDBConnection $dbc,
		private readonly PageMapper $pageMapper,
		private readonly WidgetMapper $widgetMapper,
	) {
	}

	public function getName(): string {
		return 'Remove page and widget actions whose page, table, view or column is gone';
	}

	public function run(IOutput $output): void {
		$pages = $this->pageMapper->findWithActions();
		$widgets = $this->widgetMapper->findWithActions();
		if ($pages === [] && $widgets === []) {
			return;
		}

		$contextByPage = [];
		$slugsByContext = [];
		$qb = $this->dbc->getQueryBuilder();
		$result = $qb->select('id', 'context_id', 'slug')->from('tables_contexts_page')->executeQuery();
		while ($row = $result->fetch()) {
			$contextByPage[(int)$row['id']] = (int)$row['context_id'];
			$slugsByContext[(int)$row['context_id']][] = (string)$row['slug'];
		}
		$result->closeCursor();

		$nodeRelsByContext = [];
		$qb = $this->dbc->getQueryBuilder();
		$result = $qb->select('id', 'context_id')->from('tables_contexts_rel_context_node')->executeQuery();
		while ($row = $result->fetch()) {
			$nodeRelsByContext[(int)$row['context_id']][] = (int)$row['id'];
		}
		$result->closeCursor();

		$referenced = [];
		foreach ([...$pages, ...$widgets] as $entity) {
			$referenced[] = PageActions::columnIds($entity->getActionsList() ?? []);
		}
		$columnIds = $this->existingColumnIds(array_values(array_unique(array_merge(...$referenced))));

		$fixed = 0;
		foreach ($pages as $page) {
			$contextId = (int)$page->getContextId();
			$actions = $page->getActionsList() ?? [];
			$left = PageActions::withoutDangling($actions, $slugsByContext[$contextId] ?? [], $nodeRelsByContext[$contextId] ?? [], $columnIds);
			if ($left !== $actions) {
				$page->setActionsList($left);
				$this->pageMapper->update($page);
				$fixed++;
			}
		}
		foreach ($widgets as $widget) {
			$contextId = $contextByPage[$widget->getPageId()] ?? null;
			$actions = $widget->getActionsList() ?? [];
			$left = $contextId === null
				? null
				: PageActions::withoutDangling($actions, $slugsByContext[$contextId] ?? [], $nodeRelsByContext[$contextId] ?? [], $columnIds);
			if ($left !== $actions) {
				$widget->setActionsList($left);
				$this->widgetMapper->update($widget);
				$fixed++;
			}
		}

		$output->info(sprintf('%d pages and widgets had actions to targets that are gone.', $fixed));
	}

	/**
	 * @param list<int> $columnIds
	 * @return list<int> those of the given columns that exist
	 */
	private function existingColumnIds(array $columnIds): array {
		if ($columnIds === []) {
			return [];
		}
		$qb = $this->dbc->getQueryBuilder();
		$qb->select('id')
			->from('tables_columns')
			->where($qb->expr()->in('id', $qb->createParameter('ids')));
		$existing = [];
		foreach (array_chunk($columnIds, Application::MAX_IN_PARAMETERS) as $chunk) {
			$qb->setParameter('ids', $chunk, IQueryBuilder::PARAM_INT_ARRAY);
			$result = $qb->executeQuery();
			while (($id = $result->fetchOne()) !== false) {
				$existing[] = (int)$id;
			}
			$result->closeCursor();
		}
		return $existing;
	}
}
