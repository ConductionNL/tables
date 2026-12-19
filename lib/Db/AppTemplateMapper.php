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

/** @template-extends QBMapper<AppTemplate> */
class AppTemplateMapper extends QBMapper {
	public const TABLE = 'tables_app_templates';

	public function __construct(IDBConnection $db) {
		parent::__construct($db, self::TABLE, AppTemplate::class);
	}

	/**
	 * The templates a user saved, newest first.
	 *
	 * @return list<AppTemplate>
	 * @throws Exception
	 */
	public function findByOwner(string $ownerId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('id', 'name', 'owner_id', 'created_at')
			->from(self::TABLE)
			->where($qb->expr()->eq('owner_id', $qb->createNamedParameter($ownerId)))
			->orderBy('created_at', 'DESC')
			->addOrderBy('id', 'DESC');
		return array_values($this->findEntities($qb));
	}

	/**
	 * A template of the owner, with its manifest.
	 *
	 * @throws DoesNotExistException when the user owns no template with that id
	 * @throws MultipleObjectsReturnedException
	 * @throws Exception
	 */
	public function findOwned(int $id, string $ownerId): AppTemplate {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from(self::TABLE)
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('owner_id', $qb->createNamedParameter($ownerId)));
		return $this->findEntity($qb);
	}

	/**
	 * @return int how many templates were removed
	 * @throws Exception
	 */
	public function deleteByOwner(string $ownerId): int {
		$qb = $this->db->getQueryBuilder();
		$qb->delete(self::TABLE)
			->where($qb->expr()->eq('owner_id', $qb->createNamedParameter($ownerId)));
		return $qb->executeStatement();
	}
}
