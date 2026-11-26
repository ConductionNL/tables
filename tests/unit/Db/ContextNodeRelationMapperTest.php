<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Db;

use OCA\Tables\AppInfo\Application;
use OCA\Tables\Db\ContextNodeRelation;
use OCA\Tables\Db\ContextNodeRelationMapper;
use OCA\Tables\Tests\Unit\Database\DatabaseTestCase;
use OCP\DB\QueryBuilder\IQueryBuilder;

/**
 * Finds the places of nodes in applications on the real database.
 */
class ContextNodeRelationMapperTest extends DatabaseTestCase {
	private const NODE_ID = 990001;

	private ContextNodeRelationMapper $mapper;
	/** @var list<int> */
	private array $contextIds = [];

	protected function setUp(): void {
		parent::setUp();
		$this->mapper = new ContextNodeRelationMapper($this->connectionAdapter);
	}

	protected function tearDown(): void {
		$qb = $this->connectionAdapter->getQueryBuilder();
		$qb->delete('tables_contexts_rel_context_node')
			->where($qb->expr()->in('context_id', $qb->createNamedParameter($this->contextIds, IQueryBuilder::PARAM_INT_ARRAY)))
			->executeStatement();
		$qb = $this->connectionAdapter->getQueryBuilder();
		$qb->delete('tables_contexts_context')
			->where($qb->expr()->in('id', $qb->createNamedParameter($this->contextIds, IQueryBuilder::PARAM_INT_ARRAY)))
			->executeStatement();
		parent::tearDown();
	}

	public function testFindsTheApplicationsANodeIsIn(): void {
		$crm = $this->application('rel-test-crm', 'alice');
		$hr = $this->application('rel-test-hr', 'alice');
		$this->node($crm, Application::NODE_TYPE_TABLE, self::NODE_ID, 'people');
		$this->node($hr, Application::NODE_TYPE_TABLE, self::NODE_ID, 'staff');
		$this->node($hr, Application::NODE_TYPE_VIEW, self::NODE_ID, 'top-staff');

		$found = $this->mapper->findAllByNode(Application::NODE_TYPE_TABLE, self::NODE_ID);

		$this->assertEqualsCanonicalizing([[$crm, 'people'], [$hr, 'staff']], array_map(
			static fn (ContextNodeRelation $relation): array => [$relation->getContextId(), $relation->getSlug()],
			$found,
		));
	}

	public function testFindsANodeByTheSlugsOfItsApplicationAndItself(): void {
		$alices = $this->application('rel-test-crm', 'alice');
		$bobs = $this->application('rel-test-crm', 'bob');
		$other = $this->application('rel-test-sales', 'alice');
		$this->node($alices, Application::NODE_TYPE_TABLE, self::NODE_ID, 'people');
		$this->node($bobs, Application::NODE_TYPE_TABLE, self::NODE_ID + 1, 'people');
		$this->node($bobs, Application::NODE_TYPE_VIEW, self::NODE_ID + 2, 'people-view');
		$this->node($other, Application::NODE_TYPE_TABLE, self::NODE_ID + 3, 'people');

		$found = $this->mapper->findAllByApplicationSlug('rel-test-crm', 'people', Application::NODE_TYPE_TABLE);

		$this->assertEqualsCanonicalizing([self::NODE_ID, self::NODE_ID + 1], array_map(static fn (ContextNodeRelation $relation): int => $relation->getNodeId(), $found));
		$this->assertSame([], $this->mapper->findAllByApplicationSlug('rel-test-crm', 'people', Application::NODE_TYPE_VIEW));
	}

	private function application(string $slug, string $owner): int {
		$qb = $this->connectionAdapter->getQueryBuilder();
		$qb->insert('tables_contexts_context')
			->values([
				'name' => $qb->createNamedParameter($slug),
				'slug' => $qb->createNamedParameter($slug),
				'icon' => $qb->createNamedParameter('icon'),
				'description' => $qb->createNamedParameter(''),
				'owner_id' => $qb->createNamedParameter($owner),
				'owner_type' => $qb->createNamedParameter(Application::OWNER_TYPE_USER, IQueryBuilder::PARAM_INT),
			])
			->executeStatement();
		$id = $qb->getLastInsertId();
		$this->contextIds[] = $id;
		return $id;
	}

	private function node(int $contextId, int $nodeType, int $nodeId, string $slug): void {
		$relation = new ContextNodeRelation();
		$relation->setContextId($contextId);
		$relation->setNodeType($nodeType);
		$relation->setNodeId($nodeId);
		$relation->setPermissions(Application::PERMISSION_READ);
		$relation->setSlug($slug);
		$this->mapper->insert($relation);
	}
}
