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

/** @template-extends QBMapper<Link> */
class LinkMapper extends QBMapper {
	protected string $table = 'tables_links';

	public function __construct(IDBConnection $db) {
		parent::__construct($db, $this->table, Link::class);
	}

	/**
	 * @throws DoesNotExistException
	 * @throws MultipleObjectsReturnedException
	 * @throws Exception
	 */
	public function find(int $id): Link {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->table)
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
		return $this->findEntity($qb);
	}

	/**
	 * The links that start at an object, oldest first.
	 *
	 * @return Link[]
	 * @throws Exception
	 */
	public function findBySource(string $type, string $id): array {
		return $this->findByEnd('source_hash', Link::objectHash($type, $id));
	}

	/**
	 * The links that point at an object, oldest first.
	 *
	 * @return Link[]
	 * @throws Exception
	 */
	public function findByTarget(string $type, string $id): array {
		return $this->findByEnd('target_hash', Link::objectHash($type, $id));
	}

	/**
	 * Removes every link that starts or ends at an object.
	 *
	 * @return int the number of links removed
	 * @throws Exception
	 */
	public function deleteForObject(string $type, string $id): int {
		$hash = Link::objectHash($type, $id);
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->table)
			->where($qb->expr()->eq('source_hash', $qb->createNamedParameter($hash)))
			->orWhere($qb->expr()->eq('target_hash', $qb->createNamedParameter($hash)));
		return $qb->executeStatement();
	}

	/**
	 * @return Link[]
	 * @throws Exception
	 */
	private function findByEnd(string $column, string $hash): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->table)
			->where($qb->expr()->eq($column, $qb->createNamedParameter($hash)))
			->orderBy('id', 'ASC');
		return $this->findEntities($qb);
	}
}
