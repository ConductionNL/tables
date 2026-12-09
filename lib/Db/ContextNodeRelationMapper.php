<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Db;

use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\MultipleObjectsReturnedException;
use OCP\AppFramework\Db\QBMapper;
use OCP\DB\Exception;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/** @template-extends QBMapper<ContextNodeRelation> */
class ContextNodeRelationMapper extends QBMapper {
	protected string $table = 'tables_contexts_rel_context_node';

	public function __construct(IDBConnection $db) {
		parent::__construct($db, $this->table, ContextNodeRelation::class);
	}

	public function deleteAllByContextId(int $contextId): void {
		$qb = $this->db->getQueryBuilder();

		$qb->delete($this->tableName)
			->where($qb->expr()->eq('context_id', $qb->createNamedParameter($contextId, IQueryBuilder::PARAM_INT)));

		$qb->executeStatement();
	}

	public function getRelIdsForNode(int $nodeId, int $nodeType): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('id')->from($this->table)
			->where($qb->expr()->eq('node_id', $qb->createNamedParameter($nodeId)))
			->andWhere($qb->expr()->eq('node_type', $qb->createNamedParameter($nodeType)));
		$result = $qb->executeQuery();
		$nodeRelIds = [];
		while ($row = $result->fetchAssociative()) {
			$nodeRelIds[] = (int)$row['id'];
		}
		return $nodeRelIds;
	}

	public function deleteByNodeRelIds(array $nodeRelIds): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->table)
			->where($qb->expr()->in('id', $qb->createNamedParameter($nodeRelIds, IQueryBuilder::PARAM_INT_ARRAY), ':nodeRelIds'));
		$qb->executeStatement();
	}

	/**
	 * @throws MultipleObjectsReturnedException
	 * @throws DoesNotExistException
	 * @throws Exception
	 */
	public function findById(int $nodeRelId): ContextNodeRelation {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->tableName)
			->where($qb->expr()->eq('id', $qb->createNamedParameter($nodeRelId)));

		$row = $this->findOneQuery($qb);
		return $this->mapRowToEntity($row);
	}

	/**
	 * @return array<string, true> the slugs used in the application
	 * @throws Exception
	 */
	public function findSlugsByContextId(int $contextId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('slug')
			->from($this->tableName)
			->where($qb->expr()->eq('context_id', $qb->createNamedParameter($contextId, IQueryBuilder::PARAM_INT)));

		$result = $qb->executeQuery();
		$slugs = [];
		while ($row = $result->fetchAssociative()) {
			$slugs[(string)$row['slug']] = true;
		}
		$result->closeCursor();
		return $slugs;
	}

	/**
	 * @return ContextNodeRelation[] the places of the node in applications
	 * @throws Exception
	 */
	public function findAllByNode(int $nodeType, int $nodeId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->tableName)
			->where($qb->expr()->eq('node_type', $qb->createNamedParameter($nodeType, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('node_id', $qb->createNamedParameter($nodeId, IQueryBuilder::PARAM_INT)));

		return $this->findEntities($qb);
	}

	/**
	 * @return ContextNodeRelation[] the nodes of that type with the slug in applications with the slug, of any owner
	 * @throws Exception
	 */
	public function findAllByApplicationSlug(string $applicationSlug, string $nodeSlug, int $nodeType): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('r.*')
			->from($this->tableName, 'r')
			->innerJoin('r', 'tables_contexts_context', 'c', $qb->expr()->eq('c.id', 'r.context_id'))
			->where($qb->expr()->eq('c.slug', $qb->createNamedParameter($applicationSlug)))
			->andWhere($qb->expr()->eq('r.slug', $qb->createNamedParameter($nodeSlug)))
			->andWhere($qb->expr()->eq('r.node_type', $qb->createNamedParameter($nodeType, IQueryBuilder::PARAM_INT)));

		return $this->findEntities($qb);
	}
}
