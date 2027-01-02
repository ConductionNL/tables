<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Migration;

use OCA\Tables\AppInfo\Application;
use OCA\Tables\Db\ApplicationTables;
use OCA\Tables\Service\GridWidgetTypes;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IAppConfig;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use OCP\Migration\IRepairStep;

/**
 * Marks every link setting whose page, table or view is no longer part of the application
 * of the widget's page as broken. Saving and deleting keep links inside their application;
 * this step marks the links left behind by data written before those checks existed, once.
 */
class MarkLinksOutsideTheirApplicationBroken implements IRepairStep {
	private const DONE_KEY = 'links_outside_their_application_marked_broken';

	public function __construct(
		private readonly IDBConnection $dbc,
		private readonly IAppConfig $appConfig,
	) {
	}

	public function getName(): string {
		return 'Mark links to pages, tables and views outside their application as broken';
	}

	public function run(IOutput $output): void {
		if ($this->appConfig->getValueBool('tables', self::DONE_KEY)) {
			return;
		}
		$qb = $this->dbc->getQueryBuilder();
		$qb->select('w.id', 'w.settings', 'p.context_id')
			->from(ApplicationTables::WIDGET, 'w')
			->innerJoin('w', ApplicationTables::PAGE, 'p', $qb->expr()->eq('w.page_id', 'p.id'))
			->where($qb->expr()->like('w.settings', $qb->createNamedParameter('%"kind"%')));
		$update = $this->dbc->getQueryBuilder();
		$update->update(ApplicationTables::WIDGET)
			->set('settings', $update->createParameter('settings'))
			->where($update->expr()->eq('id', $update->createParameter('id')));
		$result = $qb->executeQuery();
		$marked = 0;
		$targets = [];
		while ($row = $result->fetch()) {
			$settings = json_decode((string)$row['settings'], true);
			if (!is_array($settings)) {
				continue;
			}
			$contextId = (int)$row['context_id'];
			$allowed = $targets[$contextId] ??= $this->targetsOf($contextId);
			$hasMarked = false;
			$kept = GridWidgetTypes::mapLinks($settings, static function (array $link) use ($allowed, &$hasMarked): array {
				if (!isset($allowed[$link['kind']]) || GridWidgetTypes::isBroken($link) || in_array($link['target'], $allowed[$link['kind']], true)) {
					return $link;
				}
				$hasMarked = true;
				return GridWidgetTypes::broken($link);
			});
			if ($hasMarked) {
				$update->setParameter('settings', json_encode($kept, JSON_THROW_ON_ERROR));
				$update->setParameter('id', (int)$row['id'], IQueryBuilder::PARAM_INT);
				$update->executeStatement();
				$marked++;
			}
		}
		$result->closeCursor();

		$this->appConfig->setValueBool('tables', self::DONE_KEY, true);
		$output->info(sprintf('%d widgets had a link outside their application marked as broken.', $marked));
	}

	/**
	 * @return array{page: list<string>, table: list<string>, view: list<string>} what a link in this application may name
	 */
	private function targetsOf(int $contextId): array {
		$pages = $this->dbc->getQueryBuilder();
		$pages->select('slug')
			->from(ApplicationTables::PAGE)
			->where($pages->expr()->eq('context_id', $pages->createNamedParameter($contextId, IQueryBuilder::PARAM_INT)))
			->andWhere($pages->expr()->isNotNull('slug'));
		$slugs = array_map('strval', $pages->executeQuery()->fetchAll(\PDO::FETCH_COLUMN));

		$nodes = $this->dbc->getQueryBuilder();
		$nodes->select('node_id', 'node_type')
			->from(ApplicationTables::NODE_RELATION)
			->where($nodes->expr()->eq('context_id', $nodes->createNamedParameter($contextId, IQueryBuilder::PARAM_INT)));
		$result = $nodes->executeQuery();
		$tables = [];
		$views = [];
		while ($node = $result->fetch()) {
			if ((int)$node['node_type'] === Application::NODE_TYPE_TABLE) {
				$tables[] = (string)$node['node_id'];
			} elseif ((int)$node['node_type'] === Application::NODE_TYPE_VIEW) {
				$views[] = (string)$node['node_id'];
			}
		}
		$result->closeCursor();

		return ['page' => $slugs, 'table' => $tables, 'view' => $views];
	}
}
