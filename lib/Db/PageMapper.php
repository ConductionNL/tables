<?php

/**
 * SPDX-FileCopyrightText: 2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Db;

use OCA\Tables\AppInfo\Application as AppInfo;
use OCA\Tables\Model\FormConfig;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\MultipleObjectsReturnedException;
use OCP\AppFramework\Db\QBMapper;
use OCP\AppFramework\Db\TTransactional;
use OCP\DB\Exception;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/** @template-extends QBMapper<Page> */
class PageMapper extends QBMapper {
	use TTransactional;

	protected string $table = ApplicationTables::PAGE;

	public function __construct(IDBConnection $db) {
		parent::__construct($db, $this->table, Page::class);
	}

	/**
	 * Inserts a page under the default slug `page_<id>`.
	 *
	 * @throws Exception
	 */
	public function insertWithDefaultName(Page $page): Page {
		return $this->atomic(function () use ($page): Page {
			$page = $this->insert($page);
			$page->resetUpdatedFields();
			$page->setSlug(Page::DEFAULT_SLUG_PREFIX . $page->getId());
			return $this->update($page);
		}, $this->db);
	}

	/**
	 * @throws DoesNotExistException
	 * @throws MultipleObjectsReturnedException
	 * @throws Exception
	 */
	public function findById(int $pageId): Page {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->table)
			->where($qb->expr()->eq('id', $qb->createNamedParameter($pageId, IQueryBuilder::PARAM_INT)));

		return $this->findEntity($qb);
	}

	/**
	 * @throws DoesNotExistException
	 * @throws MultipleObjectsReturnedException
	 * @throws Exception
	 */
	public function findBySlug(int $contextId, string $slug): Page {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->table)
			->where($qb->expr()->eq('context_id', $qb->createNamedParameter($contextId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('slug', $qb->createNamedParameter($slug)));

		return $this->findEntity($qb);
	}

	/**
	 * Raises the version of a page, the first write of a save. It locks the page row until
	 * the transaction ends, so saves and the delete of one page run one after the other.
	 *
	 * @param ?int $expected the version the save was based on, or null to take any
	 * @return bool false when the page is gone or has another version
	 * @throws Exception
	 */
	public function raiseVersion(int $pageId, ?int $expected): bool {
		$qb = $this->db->getQueryBuilder();
		$qb->update($this->table)
			->set('version', $qb->func()->add('version', $qb->createNamedParameter(1, IQueryBuilder::PARAM_INT)))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($pageId, IQueryBuilder::PARAM_INT)));
		if ($expected !== null) {
			$qb->andWhere($qb->expr()->eq('version', $qb->createNamedParameter($expected, IQueryBuilder::PARAM_INT)));
		}
		return $qb->executeStatement() === 1;
	}

	/**
	 * @throws DoesNotExistException
	 * @throws Exception
	 */
	public function findVersion(int $pageId): int {
		$qb = $this->db->getQueryBuilder();
		$qb->select('version')
			->from($this->table)
			->where($qb->expr()->eq('id', $qb->createNamedParameter($pageId, IQueryBuilder::PARAM_INT)));
		$result = $qb->executeQuery();
		$version = $result->fetchOne();
		$result->closeCursor();
		if ($version === false) {
			throw new DoesNotExistException('Page ' . $pageId . ' does not exist');
		}
		return (int)$version;
	}

	/**
	 * @return int[]
	 */
	public function getPageIdsForContext(int $contextId): array {
		$qb = $this->db->getQueryBuilder();

		$qb->select('id')
			->from($this->table)
			->where($qb->expr()->eq('context_id', $qb->createNamedParameter($contextId, IQueryBuilder::PARAM_INT)));

		$result = $qb->executeQuery();
		$pageIds = [];
		while ($row = $result->fetchAssociative()
		) {
			$pageIds[] = (int)$row['id'];
		}
		return $pageIds;
	}

	/**
	 * Whether the application already has a detail page for one of its table nodes.
	 *
	 * @throws Exception
	 */
	public function hasDetailPageForNodeRel(int $contextId, int $nodeRelId): bool {
		$qb = $this->db->getQueryBuilder();
		$qb->select('id')
			->from($this->table)
			->where($qb->expr()->eq('context_id', $qb->createNamedParameter($contextId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('page_type', $qb->createNamedParameter(Page::TYPE_DETAIL)))
			->andWhere($qb->expr()->eq('node_rel_id', $qb->createNamedParameter($nodeRelId, IQueryBuilder::PARAM_INT)))
			->setMaxResults(1);
		$result = $qb->executeQuery();
		$found = $result->fetchOne() !== false;
		$result->closeCursor();
		return $found;
	}

	/**
	 * Unbinds every detail and form page from the given table nodes. The pages stay and show an
	 * empty state until a builder binds them again.
	 *
	 * @param int[] $nodeRelIds
	 * @throws Exception
	 */
	public function clearNodeRelIds(array $nodeRelIds): void {
		if ($nodeRelIds === []) {
			return;
		}
		$qb = $this->db->getQueryBuilder();
		$qb->update($this->table)
			->set('node_rel_id', $qb->createNamedParameter(null, IQueryBuilder::PARAM_NULL))
			->where($qb->expr()->in('node_rel_id', $qb->createParameter('nodeRelIds')));
		foreach (array_chunk($nodeRelIds, AppInfo::MAX_IN_PARAMETERS) as $chunk) {
			$qb->setParameter('nodeRelIds', $chunk, IQueryBuilder::PARAM_INT_ARRAY);
			$qb->executeStatement();
		}
	}

	/**
	 * @return list<Page> the pages that store a sidebar setting
	 * @throws Exception
	 */
	public function findWithSidebar(): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->table)
			->where($qb->expr()->isNotNull('sidebar'));
		return array_values($this->findEntities($qb));
	}

	/**
	 * Takes a column out of every form that lists it. A step left without columns goes,
	 * and a form left without any column is cleared, so its page shows an empty state
	 * until a builder fills it again. A stored form that no longer reads is left as it is.
	 *
	 * @throws Exception
	 */
	public function removeColumnFromForms(int $columnId): void {
		$qb = $this->db->getQueryBuilder();
		$qb->select('id', 'form_config')
			->from($this->table)
			->where($qb->expr()->eq('page_type', $qb->createNamedParameter(Page::TYPE_FORM)))
			->andWhere($qb->expr()->like('form_config', $qb->createNamedParameter('%' . $this->db->escapeLikeParameter((string)$columnId) . '%')));
		$result = $qb->executeQuery();
		$candidates = $result->fetchAll();
		$result->closeCursor();

		$update = $this->db->getQueryBuilder();
		$update->update($this->table)
			->set('form_config', $update->createParameter('form'))
			->where($update->expr()->eq('id', $update->createParameter('id')));
		foreach ($candidates as $candidate) {
			$form = FormConfig::decode((string)$candidate['form_config'], (int)$candidate['id']);
			if ($form === null || !in_array($columnId, $form->getColumnIds(), true)) {
				continue;
			}
			$remaining = $form->withoutColumns([$columnId]);
			$update->setParameter('form', $remaining?->toJson(), $remaining === null ? IQueryBuilder::PARAM_NULL : IQueryBuilder::PARAM_STR);
			$update->setParameter('id', (int)$candidate['id'], IQueryBuilder::PARAM_INT);
			$update->executeStatement();
		}
	}

	/**
	 * List pages that have list settings of their own; with a column id, only those whose
	 * stored settings may name that column.
	 *
	 * @return list<Page>
	 * @throws Exception
	 */
	public function findListPagesWithSettings(?int $mentioningColumnId = null): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->table)
			->where($qb->expr()->eq('page_type', $qb->createNamedParameter(Page::TYPE_LIST)))
			->andWhere($qb->expr()->isNotNull('list_settings'));
		if ($mentioningColumnId !== null) {
			// a cheap first cut on the stored JSON; the caller checks the settings themselves
			$qb->andWhere($qb->expr()->like('list_settings', $qb->createNamedParameter('%' . $this->db->escapeLikeParameter((string)$mentioningColumnId) . '%')));
		}

		return $this->findEntities($qb);
	}

	public function deleteByPageId(int $pageId): int {
		$qb = $this->db->getQueryBuilder();

		$qb->delete($this->table)
			->where($qb->expr()->eq('id', $qb->createNamedParameter($pageId, IQueryBuilder::PARAM_INT)));

		return $qb->executeStatement();
	}

	/**
	 * The pages, of any application, whose groups may name a group. The JSON list is
	 * matched as text, so callers check the decoded list.
	 *
	 * @return list<Page>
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
	 * The pages of an application that are limited to groups.
	 *
	 * @return list<Page>
	 * @throws Exception
	 */
	public function findLimitedByContextId(int $contextId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->table)
			->where($qb->expr()->eq('context_id', $qb->createNamedParameter($contextId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->isNotNull('visible_groups'));
		return $this->findEntities($qb);
	}

	/**
	 * The stored groups of the pages of an application that are limited to groups.
	 *
	 * @return array<int, string> stored JSON list by page id
	 * @throws Exception
	 */
	public function findGroupsByContextId(int $contextId): array {
		return $this->findGroupsByContextIds([$contextId])[$contextId] ?? [];
	}

	/**
	 * The stored groups of the limited pages of several applications, in one query per
	 * {@see AppInfo::MAX_IN_PARAMETERS} applications.
	 *
	 * @param list<int> $contextIds
	 * @return array<int, array<int, string>> stored JSON list by page id, by application id; applications without limited pages are left out
	 * @throws Exception
	 */
	public function findGroupsByContextIds(array $contextIds): array {
		$groups = [];
		foreach (array_chunk($contextIds, AppInfo::MAX_IN_PARAMETERS) as $chunk) {
			$qb = $this->db->getQueryBuilder();
			$qb->select('id', 'context_id', 'visible_groups')
				->from($this->table)
				->where($qb->expr()->in('context_id', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)))
				->andWhere($qb->expr()->isNotNull('visible_groups'));
			$result = $qb->executeQuery();
			while ($row = $result->fetch()) {
				$groups[(int)$row['context_id']][(int)$row['id']] = (string)$row['visible_groups'];
			}
			$result->closeCursor();
		}
		return $groups;
	}

	/**
	 * @throws Exception
	 */
	public function countByType(int $contextId, string $pageType): int {
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('id'))
			->from($this->table)
			->where($qb->expr()->eq('context_id', $qb->createNamedParameter($contextId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('page_type', $qb->createNamedParameter($pageType)));
		$result = $qb->executeQuery();
		$count = (int)$result->fetchOne();
		$result->closeCursor();
		return $count;
	}
}
