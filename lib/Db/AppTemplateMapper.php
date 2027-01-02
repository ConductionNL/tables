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

	protected string $table = self::TABLE;

	public function __construct(IDBConnection $db) {
		parent::__construct($db, $this->table, AppTemplate::class);
	}

	/**
	 * The templates a user may use: the ones they saved and the instance-wide ones,
	 * newest first.
	 *
	 * @return list<AppTemplate>
	 * @throws Exception
	 */
	public function findUsable(string $userId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('id', 'name', 'owner_id', 'created_at', 'instance_wide')
			->from(self::TABLE)
			->where($qb->expr()->orX(
				$qb->expr()->eq('owner_id', $qb->createNamedParameter($userId)),
				$qb->expr()->eq('instance_wide', $qb->createNamedParameter(true, IQueryBuilder::PARAM_BOOL)),
			))
			->orderBy('created_at', 'DESC')
			->addOrderBy('id', 'DESC');
		return array_values($this->findEntities($qb));
	}

	/**
	 * Every template of the instance, newest first, without manifests.
	 *
	 * @return list<AppTemplate>
	 * @throws Exception
	 */
	public function findAllListed(): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('id', 'name', 'owner_id', 'created_at', 'instance_wide')
			->from(self::TABLE)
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
	 * A template the user may use, with its manifest.
	 *
	 * @throws DoesNotExistException when the user saved no template with that id and it is not instance-wide
	 * @throws MultipleObjectsReturnedException
	 * @throws Exception
	 */
	public function findUsableById(int $id, string $userId): AppTemplate {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from(self::TABLE)
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->orX(
				$qb->expr()->eq('owner_id', $qb->createNamedParameter($userId)),
				$qb->expr()->eq('instance_wide', $qb->createNamedParameter(true, IQueryBuilder::PARAM_BOOL)),
			));
		return $this->findEntity($qb);
	}

	/**
	 * Any template, whoever saved it.
	 *
	 * @throws DoesNotExistException
	 * @throws MultipleObjectsReturnedException
	 * @throws Exception
	 */
	public function findById(int $id): AppTemplate {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from(self::TABLE)
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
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
