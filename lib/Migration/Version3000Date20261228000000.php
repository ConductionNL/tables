<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Migration;

use Closure;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\Migration\Attributes\DataCleansing;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;
use Override;

/**
 * Gives every application whose menu is still the single start page item
 * one menu item per table or view, in the order of its start page.
 */
#[DataCleansing(table: 'tables_applications_menu_item',
	description: 'one menu item per node for applications whose menu only opens the start page',
	notes: ['the items follow the start page order; applications with any other menu item are left as they are'])
]
class Version3000Date20261228000000 extends SimpleMigrationStep {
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
		$nodesByApplication = $this->nodesInStartPageOrder($this->applicationsWithOnlyTheStartPageItem());
		if ($nodesByApplication === []) {
			return;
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
