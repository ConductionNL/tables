<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Db;

use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\MultipleObjectsReturnedException;
use OCP\AppFramework\Db\QBMapper;
use OCP\DB\Exception;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/** @template-extends QBMapper<MenuItem> */
class MenuItemMapper extends QBMapper {
	private const DB_CHUNK_SIZE = 1_000;

	protected string $table = 'tables_applications_menu_item';

	public function __construct(IDBConnection $db) {
		parent::__construct($db, $this->table, MenuItem::class);
	}

	/**
	 * @throws DoesNotExistException
	 * @throws MultipleObjectsReturnedException
	 * @throws Exception
	 */
	public function findById(int $itemId): MenuItem {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->table)
			->where($qb->expr()->eq('id', $qb->createNamedParameter($itemId, IQueryBuilder::PARAM_INT)));
		return $this->findEntity($qb);
	}

	/**
	 * @return list<MenuItem> in menu order
	 * @throws Exception
	 */
	public function findByContextId(int $contextId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->table)
			->where($qb->expr()->eq('context_id', $qb->createNamedParameter($contextId, IQueryBuilder::PARAM_INT)))
			->orderBy('order', 'ASC')
			->addOrderBy('id', 'ASC');
		return $this->findEntities($qb);
	}

	/**
	 * The stored groups of the pages of an application that are limited to groups, so a
	 * menu item can follow the page it opens.
	 *
	 * @return array<int, string> stored JSON list by page id
	 * @throws Exception
	 */
	public function findPageGroups(int $contextId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('id', 'visible_groups')
			->from('tables_applications_page')
			->where($qb->expr()->eq('context_id', $qb->createNamedParameter($contextId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->isNotNull('visible_groups'));
		$groups = [];
		$result = $qb->executeQuery();
		while ($row = $result->fetch()) {
			$groups[(int)$row['id']] = (string)$row['visible_groups'];
		}
		$result->closeCursor();
		return $groups;
	}

	/**
	 * The items, of any application, whose groups may name a group. The JSON list is
	 * matched as text, so callers check the decoded list.
	 *
	 * @return list<MenuItem>
	 * @throws Exception
	 */
	public function findLimitedToGroup(string $groupId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->table)
			->where($qb->expr()->like('visible_groups', $qb->createNamedParameter('%' . $this->db->escapeLikeParameter(json_encode($groupId, JSON_THROW_ON_ERROR)) . '%')));
		return $this->findEntities($qb);
	}

	/**
	 * Moves the items of a group of an application to the top level.
	 *
	 * @throws Exception
	 */
	public function clearParent(int $contextId, int $parentId): void {
		$qb = $this->db->getQueryBuilder();
		$qb->update($this->table)
			->set('parent_id', $qb->createNamedParameter(null, IQueryBuilder::PARAM_NULL))
			->where($qb->expr()->eq('context_id', $qb->createNamedParameter($contextId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('parent_id', $qb->createNamedParameter($parentId, IQueryBuilder::PARAM_INT)));
		$qb->executeStatement();
	}

	/**
	 * Saves the position and group of items with one prepared statement.
	 *
	 * @param array<int, array{order: int, parentId: ?int}> $positions by item id
	 * @throws Exception
	 */
	public function updatePositions(array $positions): void {
		if ($positions === []) {
			return;
		}
		$qb = $this->db->getQueryBuilder();
		$qb->update($this->table)
			->set('order', $qb->createParameter('order'))
			->set('parent_id', $qb->createParameter('parentId'))
			->where($qb->expr()->eq('id', $qb->createParameter('id')));
		foreach ($positions as $id => $position) {
			$qb->setParameter('order', $position['order'], IQueryBuilder::PARAM_INT);
			$qb->setParameter('parentId', $position['parentId'], $position['parentId'] === null ? IQueryBuilder::PARAM_NULL : IQueryBuilder::PARAM_INT);
			$qb->setParameter('id', $id, IQueryBuilder::PARAM_INT);
			$qb->executeStatement();
		}
	}

	/**
	 * @throws Exception
	 */
	public function deleteByContextId(int $contextId): void {
		$this->deleteWhereIn('context_id', [$contextId]);
	}

	/**
	 * @param int[] $pageIds
	 * @throws Exception
	 */
	public function deleteByPageIds(array $pageIds): void {
		$this->deleteWhereIn('page_id', $pageIds);
	}

	/**
	 * @param int[] $nodeRelIds
	 * @throws Exception
	 */
	public function deleteByNodeRelIds(array $nodeRelIds): void {
		$this->deleteWhereIn('node_rel_id', $nodeRelIds);
	}

	/**
	 * @param int[] $values
	 * @throws Exception
	 */
	private function deleteWhereIn(string $column, array $values): void {
		if ($values === []) {
			return;
		}
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->table)
			->where($qb->expr()->in($column, $qb->createParameter('values')));
		foreach (array_chunk($values, self::DB_CHUNK_SIZE) as $chunk) {
			$qb->setParameter('values', $chunk, IQueryBuilder::PARAM_INT_ARRAY);
			$qb->executeStatement();
		}
	}
}
