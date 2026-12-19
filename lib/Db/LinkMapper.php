<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Db;

use OCA\Tables\AppInfo\Application;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\MultipleObjectsReturnedException;
use OCP\AppFramework\Db\QBMapper;
use OCP\DB\Exception;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/** @template-extends QBMapper<Link> */
class LinkMapper extends QBMapper {
	protected string $table = 'tables_links';

	/** Ids per delete statement: one IN list each for source and target. */
	public const DELETE_CHUNK = Application::MAX_IN_PARAMETERS;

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
	 * Removes every link that starts or ends at one of many objects of a type.
	 * The ids go to the database in chunks, so a large table stays within the
	 * IN list limit of every supported database.
	 *
	 * @param list<string> $ids
	 * @return int the number of links removed
	 * @throws Exception
	 */
	public function deleteForObjects(string $type, array $ids): int {
		$removed = 0;
		foreach (array_chunk($ids, self::DELETE_CHUNK) as $chunk) {
			$hashes = array_map(static fn (string $id): string => Link::objectHash($type, $id), $chunk);
			$qb = $this->db->getQueryBuilder();
			$qb->delete($this->table)
				->where($qb->expr()->in('source_hash', $qb->createNamedParameter($hashes, IQueryBuilder::PARAM_STR_ARRAY)))
				->orWhere($qb->expr()->in('target_hash', $qb->createNamedParameter($hashes, IQueryBuilder::PARAM_STR_ARRAY)));
			$removed += $qb->executeStatement();
		}
		return $removed;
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
