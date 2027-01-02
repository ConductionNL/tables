<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Migration;

use Closure;
use OCA\Tables\Db\MenuItem;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\Migration\Attributes\DataCleansing;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;
use Override;

/**
 * Gives every application whose menu is still the single start page item one menu item
 * per table or view, in the order of its start page. An application without any menu item
 * gets the item that opens its start page first, and a start page when it has none. A menu
 * never gets more items than it holds; the nodes past that are left out with a warning.
 */
#[DataCleansing(table: 'tables_applications_menu_item',
	description: 'one menu item per node for applications whose menu only opens the start page',
	notes: ['the items follow the start page order; applications with any other menu item are left as they are', 'an application without menu items gets a start page when it has none, and the item that opens it'])
]
class Version3000Date20261228000000 extends SimpleMigrationStep {
	private const APPLICATION_TABLE = 'tables_applications_application';
	private const MENU_TABLE = 'tables_applications_menu_item';
	private const PAGE_TABLE = 'tables_applications_page';
	private const CONTENT_TABLE = 'tables_applications_page_content';
	private const RELATION_TABLE = 'tables_applications_rel_application_node';
	private const DB_CHUNK_SIZE = 1_000;

	public function __construct(
		private readonly IDBConnection $db,
	) {
	}

	#[Override]
	public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
		$this->giveApplicationsWithoutAMenuTheirStartPageItem($output);
		$nodesByApplication = $this->nodesInStartPageOrder($this->applicationsWithOnlyTheStartPageItem());
		if ($nodesByApplication === []) {
			return;
		}
		foreach ($nodesByApplication as $contextId => $relationIds) {
			// the start page item takes one place of the menu
			$room = MenuItem::MAX_ITEMS_PER_APPLICATION - 1;
			if (count($relationIds) > $room) {
				$output->warning(sprintf('Application %d has %d tables and views; its menu holds the first %d of them.', $contextId, count($relationIds), $room));
				$nodesByApplication[$contextId] = array_slice($relationIds, 0, $room);
			}
		}

		$insert = $this->db->getQueryBuilder();
		$insert->insert(self::MENU_TABLE)
			->values([
				'context_id' => $insert->createParameter('contextId'),
				'order' => $insert->createParameter('order'),
				'node_rel_id' => $insert->createParameter('nodeRelId'),
			]);

		$this->db->beginTransaction();
		try {
			foreach ($nodesByApplication as $contextId => $relationIds) {
				$insert->setParameter('contextId', $contextId, IQueryBuilder::PARAM_INT);
				foreach ($relationIds as $index => $relationId) {
					$insert->setParameter('order', $index + 1, IQueryBuilder::PARAM_INT);
					$insert->setParameter('nodeRelId', $relationId, IQueryBuilder::PARAM_INT);
					$insert->executeStatement();
				}
			}
			$this->db->commit();
		} catch (\Throwable $e) {
			$this->db->rollBack();
			throw $e;
		}
		$output->info(sprintf('%d applications got a menu item for each of their nodes.', count($nodesByApplication)));
	}

	/**
	 * Gives every application without a menu item the item that opens its start page, and a
	 * start page showing its tables and views when it has none.
	 */
	private function giveApplicationsWithoutAMenuTheirStartPageItem(IOutput $output): void {
		$qb = $this->db->getQueryBuilder();
		$qb->select('a.id')
			->from(self::APPLICATION_TABLE, 'a')
			->leftJoin('a', self::MENU_TABLE, 'm', $qb->expr()->eq('m.context_id', 'a.id'))
			->where($qb->expr()->isNull('m.id'));
		$result = $qb->executeQuery();
		$contextIds = array_map('intval', $result->fetchFirstColumn());
		$result->closeCursor();
		if ($contextIds === []) {
			return;
		}

		$this->db->beginTransaction();
		try {
			foreach ($contextIds as $contextId) {
				$startPageId = $this->startPageOf($contextId) ?? $this->insertStartPage($contextId);
				$insert = $this->db->getQueryBuilder();
				$insert->insert(self::MENU_TABLE)
					->values([
						'context_id' => $insert->createNamedParameter($contextId, IQueryBuilder::PARAM_INT),
						'order' => $insert->createNamedParameter(0, IQueryBuilder::PARAM_INT),
						'page_id' => $insert->createNamedParameter($startPageId, IQueryBuilder::PARAM_INT),
					])
					->executeStatement();
			}
			$this->db->commit();
		} catch (\Throwable $e) {
			$this->db->rollBack();
			throw $e;
		}
		$output->info(sprintf('%d applications without a menu got the item that opens their start page.', count($contextIds)));
	}

	private function startPageOf(int $contextId): ?int {
		$qb = $this->db->getQueryBuilder();
		$qb->select('id')
			->from(self::PAGE_TABLE)
			->where($qb->expr()->eq('context_id', $qb->createNamedParameter($contextId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('page_type', $qb->createNamedParameter('startpage')))
			->orderBy('id')
			->setMaxResults(1);
		$result = $qb->executeQuery();
		$id = $result->fetchOne();
		$result->closeCursor();
		return $id === false ? null : (int)$id;
	}

	/**
	 * A start page for an application that has none, named `dashboard` unless a page of the
	 * application has that name, showing its tables and views in their order.
	 */
	private function insertStartPage(int $contextId): int {
		$qb = $this->db->getQueryBuilder();
		$qb->select('slug')
			->from(self::PAGE_TABLE)
			->where($qb->expr()->eq('context_id', $qb->createNamedParameter($contextId, IQueryBuilder::PARAM_INT)));
		$result = $qb->executeQuery();
		$taken = array_flip(array_filter($result->fetchFirstColumn(), 'is_string'));
		$result->closeCursor();
		$slug = 'dashboard';
		for ($suffix = 2; isset($taken[$slug]); $suffix++) {
			$slug = 'dashboard_' . $suffix;
		}

		$insert = $this->db->getQueryBuilder();
		$insert->insert(self::PAGE_TABLE)
			->values([
				'context_id' => $insert->createNamedParameter($contextId, IQueryBuilder::PARAM_INT),
				'page_type' => $insert->createNamedParameter('startpage'),
				'slug' => $insert->createNamedParameter($slug),
			])
			->executeStatement();
		$pageId = $insert->getLastInsertId();

		$qb = $this->db->getQueryBuilder();
		$qb->select('id')
			->from(self::RELATION_TABLE)
			->where($qb->expr()->eq('context_id', $qb->createNamedParameter($contextId, IQueryBuilder::PARAM_INT)))
			->orderBy('id');
		$result = $qb->executeQuery();
		$relationIds = array_map('intval', $result->fetchFirstColumn());
		$result->closeCursor();
		$content = $this->db->getQueryBuilder();
		$content->insert(self::CONTENT_TABLE)
			->values([
				'page_id' => $content->createNamedParameter($pageId, IQueryBuilder::PARAM_INT),
				'node_rel_id' => $content->createParameter('nodeRelId'),
				'order' => $content->createParameter('order'),
			]);
		foreach ($relationIds as $index => $relationId) {
			$content->setParameter('nodeRelId', $relationId, IQueryBuilder::PARAM_INT);
			$content->setParameter('order', 10 * ($index + 1), IQueryBuilder::PARAM_INT);
			$content->executeStatement();
		}
		return $pageId;
	}

	/**
	 * Applications whose menu is exactly one item without a title that opens a start page.
	 *
	 * @return list<int>
	 */
	private function applicationsWithOnlyTheStartPageItem(): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('m.context_id', 'm.title', 'm.page_id', 'p.page_type')
			->from(self::MENU_TABLE, 'm')
			->leftJoin('m', self::PAGE_TABLE, 'p', $qb->expr()->eq('p.id', 'm.page_id'));
		$result = $qb->executeQuery();

		$itemCount = [];
		$onlyStartPage = [];
		while ($row = $result->fetchAssociative()) {
			$contextId = (int)$row['context_id'];
			$itemCount[$contextId] = ($itemCount[$contextId] ?? 0) + 1;
			$onlyStartPage[$contextId] = $row['title'] === null && $row['page_type'] === 'startpage';
		}
		$result->closeCursor();

		return array_keys(array_filter(
			$onlyStartPage,
			static fn (bool $isStartPage, int $contextId): bool => $isStartPage && $itemCount[$contextId] === 1,
			ARRAY_FILTER_USE_BOTH,
		));
	}

	/**
	 * The node relations of the given applications, each list in the order its
	 * start page shows them; a node the start page does not show comes last.
	 *
	 * @param list<int> $contextIds
	 * @return array<int, list<int>> relation ids by application
	 */
	private function nodesInStartPageOrder(array $contextIds): array {
		if ($contextIds === []) {
			return [];
		}

		$qb = $this->db->getQueryBuilder();
		$qb->select('r.id', 'r.context_id')
			->selectAlias($qb->func()->min('c.order'), 'position')
			->from(self::RELATION_TABLE, 'r')
			->leftJoin('r', self::PAGE_TABLE, 'p', $qb->expr()->andX(
				$qb->expr()->eq('p.context_id', 'r.context_id'),
				$qb->expr()->eq('p.page_type', $qb->createNamedParameter('startpage')),
			))
			->leftJoin('p', self::CONTENT_TABLE, 'c', $qb->expr()->andX(
				$qb->expr()->eq('c.page_id', 'p.id'),
				$qb->expr()->eq('c.node_rel_id', 'r.id'),
			))
			->where($qb->expr()->in('r.context_id', $qb->createParameter('contextIds')))
			->groupBy('r.id', 'r.context_id');

		$rows = [];
		foreach (array_chunk($contextIds, self::DB_CHUNK_SIZE) as $chunk) {
			$qb->setParameter('contextIds', $chunk, IQueryBuilder::PARAM_INT_ARRAY);
			$result = $qb->executeQuery();
			$rows[] = $result->fetchAllAssociative();
			$result->closeCursor();
		}

		$nodes = [];
		foreach (array_merge(...$rows) as $row) {
			$nodes[(int)$row['context_id']][] = [
				'id' => (int)$row['id'],
				'position' => $row['position'] === null ? PHP_INT_MAX : (int)$row['position'],
			];
		}
		ksort($nodes);

		return array_map(static function (array $relations): array {
			usort($relations, static fn (array $a, array $b): int => [$a['position'], $a['id']] <=> [$b['position'], $b['id']]);
			return array_column($relations, 'id');
		}, $nodes);
	}
}
