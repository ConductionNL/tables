<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Migration;

use OC\DB\SchemaWrapper;
use OC\Migration\NullOutput;
use OCA\Tables\AppInfo\Application;
use OCA\Tables\Db\ApplicationNodeRelation;
use OCA\Tables\Db\MenuItem;
use OCA\Tables\Migration\Version3000Date20261228000000;
use OCA\Tables\Tests\Unit\Database\DatabaseTestCase;
use OCP\DB\QueryBuilder\IQueryBuilder;

/**
 * The upgrade runs against the database.
 */
class Version3000Date20261228000000Test extends DatabaseTestCase {
	private const OLD_APPLICATION = 991201;
	private const BUILT_MENU = 991202;
	private const NO_NODES = 991203;
	private const MANY_NODES = 991204;
	private const TITLED_ITEM = 991205;
	private const NODE_ITEM = 991206;
	private const DELETED_PAGE = 991207;
	private const FIRST_OF_MANY = 992000;
	private const CONTEXTS = [self::OLD_APPLICATION, self::BUILT_MENU, self::NO_NODES, self::MANY_NODES, self::TITLED_ITEM, self::NODE_ITEM, self::DELETED_PAGE];
	/** @var list<int> applications a test inserted */
	private array $applications = [];
	/** @var list<int> menus a test inserted without an application row */
	private array $menus = [];

	protected function tearDown(): void {
		$contexts = [...self::CONTEXTS, ...$this->applications, ...$this->menus];
		$pageIds = $this->ids('tables_applications_page', 'context_id', $contexts);
		$qb = $this->connectionAdapter->getQueryBuilder();
		$qb->delete('tables_applications_page_content')
			->where($qb->expr()->in('page_id', $qb->createNamedParameter($pageIds, IQueryBuilder::PARAM_INT_ARRAY)))
			->executeStatement();
		foreach (['tables_applications_page', 'tables_applications_menu_item', 'tables_applications_rel_application_node'] as $table) {
			$qb = $this->connectionAdapter->getQueryBuilder();
			$qb->delete($table)
				->where($qb->expr()->in('context_id', $qb->createNamedParameter($contexts, IQueryBuilder::PARAM_INT_ARRAY)))
				->executeStatement();
		}
		$qb = $this->connectionAdapter->getQueryBuilder();
		$qb->delete('tables_applications_application')
			->where($qb->expr()->in('id', $qb->createNamedParameter($this->applications ?: [0], IQueryBuilder::PARAM_INT_ARRAY)))
			->executeStatement();
		parent::tearDown();
	}

	public function testAnOldApplicationGetsItsNodesInStartPageOrderAndASecondRunChangesNothing(): void {
		$startPage = $this->insertPage(self::OLD_APPLICATION, 'startpage');
		$table = $this->insertRelation(self::OLD_APPLICATION, 0, 11);
		$view = $this->insertRelation(self::OLD_APPLICATION, 1, 12);
		$hidden = $this->insertRelation(self::OLD_APPLICATION, 0, 13);
		$this->insertContent($startPage, $view, 0);
		$this->insertContent($startPage, $table, 1);
		$this->insertMenuItem(self::OLD_APPLICATION, null, $startPage);

		$builtPage = $this->insertPage(self::BUILT_MENU, 'startpage');
		$this->insertRelation(self::BUILT_MENU, 0, 21);
		$this->insertMenuItem(self::BUILT_MENU, null, $builtPage);
		$this->insertMenuItem(self::BUILT_MENU, 'Links', null);

		$emptyPage = $this->insertPage(self::NO_NODES, 'startpage');
		$this->insertMenuItem(self::NO_NODES, null, $emptyPage);

		$migration = new Version3000Date20261228000000($this->connectionAdapter);
		$migration->postSchemaChange(new NullOutput(), fn () => new SchemaWrapper($this->connection), []);

		$expected = [
			[self::OLD_APPLICATION, 0, $startPage, null, null],
			[self::OLD_APPLICATION, 1, null, $view, null],
			[self::OLD_APPLICATION, 2, null, $table, null],
			[self::OLD_APPLICATION, 3, null, $hidden, null],
			[self::BUILT_MENU, 0, $builtPage, null, null],
			[self::BUILT_MENU, 0, null, null, 'Links'],
			[self::NO_NODES, 0, $emptyPage, null, null],
		];
		$this->assertSame($expected, $this->menuItems());

		$migration->postSchemaChange(new NullOutput(), fn () => new SchemaWrapper($this->connection), []);
		$this->assertSame($expected, $this->menuItems());
	}

	public function testTheMenuNeverGetsMoreItemsThanAMenuHolds(): void {
		$startPage = $this->insertPage(self::MANY_NODES, 'startpage');
		foreach (range(1, MenuItem::MAX_ITEMS_PER_APPLICATION + 5) as $nodeId) {
			$this->insertRelation(self::MANY_NODES, 0, 5000 + $nodeId);
		}
		$this->insertMenuItem(self::MANY_NODES, null, $startPage);

		(new Version3000Date20261228000000($this->connectionAdapter))->postSchemaChange(new NullOutput(), fn () => new SchemaWrapper($this->connection), []);

		$items = array_filter($this->menuItems([self::MANY_NODES]), static fn (array $item): bool => $item[0] === self::MANY_NODES);
		$this->assertCount(MenuItem::MAX_ITEMS_PER_APPLICATION, $items);
	}

	public function testAnApplicationWithoutAMenuGetsAStartPageAndAnItemForEachNode(): void {
		$withoutPage = $this->insertApplication('migration-no-menu-1');
		$first = $this->insertRelation($withoutPage, 0, 31);
		$second = $this->insertRelation($withoutPage, 1, 32);
		$withPage = $this->insertApplication('migration-no-menu-2');
		$startPage = $this->insertPage($withPage, 'startpage');
		$node = $this->insertRelation($withPage, 0, 41);

		$migration = new Version3000Date20261228000000($this->connectionAdapter);
		$migration->postSchemaChange(new NullOutput(), fn () => new SchemaWrapper($this->connection), []);

		$newStartPages = $this->ids('tables_applications_page', 'context_id', [$withoutPage]);
		$this->assertCount(1, $newStartPages);
		$expected = [
			[$withoutPage, 0, $newStartPages[0], null, null],
			[$withoutPage, 1, null, $first, null],
			[$withoutPage, 2, null, $second, null],
			[$withPage, 0, $startPage, null, null],
			[$withPage, 1, null, $node, null],
		];
		$this->assertSame($expected, $this->menuItems([$withoutPage, $withPage]));

		$migration->postSchemaChange(new NullOutput(), fn () => new SchemaWrapper($this->connection), []);
		$this->assertSame($expected, $this->menuItems([$withoutPage, $withPage]));
	}

	public function testOnlyASingleUntitledItemThatOpensAStartPageIsRewritten(): void {
		$titledPage = $this->insertPage(self::TITLED_ITEM, 'startpage');
		$this->insertRelation(self::TITLED_ITEM, 0, 51);
		$this->insertMenuItem(self::TITLED_ITEM, 'Home', $titledPage);
		$nodeRelation = $this->insertRelation(self::NODE_ITEM, 0, 52);
		$this->insertMenuItem(self::NODE_ITEM, null, null, $nodeRelation);
		$this->insertRelation(self::DELETED_PAGE, 0, 53);
		$this->insertMenuItem(self::DELETED_PAGE, null, 99999991);
		$before = $this->menuItems([self::TITLED_ITEM, self::NODE_ITEM, self::DELETED_PAGE]);

		(new Version3000Date20261228000000($this->connectionAdapter))->postSchemaChange(new NullOutput(), fn () => new SchemaWrapper($this->connection), []);

		$this->assertSame($before, $this->menuItems([self::TITLED_ITEM, self::NODE_ITEM, self::DELETED_PAGE]), 'a titled item, a node item and an item of a deleted page are left as they are');
	}

	public function testApplicationsBeyondTheFirstChunkAreRewrittenToo(): void {
		$this->menus = range(self::FIRST_OF_MANY, self::FIRST_OF_MANY + 1000);
		foreach ($this->menus as $index => $contextId) {
			$this->insertMenuItem($contextId, null, $this->insertPage($contextId, 'startpage'));
			$this->insertRelation($contextId, 0, 60000 + $index);
		}

		(new Version3000Date20261228000000($this->connectionAdapter))->postSchemaChange(new NullOutput(), fn () => new SchemaWrapper($this->connection), []);

		$nodeItems = array_filter($this->menuItems($this->menus), static fn (array $item): bool => $item[3] !== null);
		$this->assertCount(count($this->menus), $nodeItems, 'every application of both chunks gets its node item');
	}

	private function insertApplication(string $slug): int {
		$qb = $this->connectionAdapter->getQueryBuilder();
		$qb->insert('tables_applications_application')
			->values([
				'name' => $qb->createNamedParameter('Old'),
				'icon' => $qb->createNamedParameter('apps'),
				'description' => $qb->createNamedParameter(''),
				'owner_id' => $qb->createNamedParameter('migration-owner'),
				'owner_type' => $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT),
				'slug' => $qb->createNamedParameter($slug),
			])
			->executeStatement();
		return $this->applications[] = $qb->getLastInsertId();
	}

	private function insertPage(int $contextId, string $pageType): int {
		$qb = $this->connectionAdapter->getQueryBuilder();
		$qb->insert('tables_applications_page')
			->values([
				'context_id' => $qb->createNamedParameter($contextId, IQueryBuilder::PARAM_INT),
				'page_type' => $qb->createNamedParameter($pageType),
			])
			->executeStatement();
		return $qb->getLastInsertId();
	}

	private function insertRelation(int $contextId, int $nodeType, int $nodeId): int {
		$qb = $this->connectionAdapter->getQueryBuilder();
		$qb->insert('tables_applications_rel_application_node')
			->values([
				'context_id' => $qb->createNamedParameter($contextId, IQueryBuilder::PARAM_INT),
				'node_type' => $qb->createNamedParameter($nodeType, IQueryBuilder::PARAM_INT),
				'node_id' => $qb->createNamedParameter($nodeId, IQueryBuilder::PARAM_INT),
				'permissions' => $qb->createNamedParameter(1, IQueryBuilder::PARAM_INT),
				'slug' => $qb->createNamedParameter(($nodeType === Application::NODE_TYPE_VIEW ? ApplicationNodeRelation::DEFAULT_VIEW_SLUG_PREFIX : ApplicationNodeRelation::DEFAULT_TABLE_SLUG_PREFIX) . $nodeId),
			])
			->executeStatement();
		return $qb->getLastInsertId();
	}

	private function insertContent(int $pageId, int $relationId, int $order): void {
		$qb = $this->connectionAdapter->getQueryBuilder();
		$qb->insert('tables_applications_page_content')
			->values([
				'page_id' => $qb->createNamedParameter($pageId, IQueryBuilder::PARAM_INT),
				'node_rel_id' => $qb->createNamedParameter($relationId, IQueryBuilder::PARAM_INT),
				'order' => $qb->createNamedParameter($order, IQueryBuilder::PARAM_INT),
			])
			->executeStatement();
	}

	private function insertMenuItem(int $contextId, ?string $title, ?int $pageId, ?int $nodeRelId = null): void {
		$qb = $this->connectionAdapter->getQueryBuilder();
		$qb->insert('tables_applications_menu_item')
			->values([
				'context_id' => $qb->createNamedParameter($contextId, IQueryBuilder::PARAM_INT),
				'title' => $qb->createNamedParameter($title),
				'page_id' => $qb->createNamedParameter($pageId, $pageId === null ? IQueryBuilder::PARAM_NULL : IQueryBuilder::PARAM_INT),
				'node_rel_id' => $qb->createNamedParameter($nodeRelId, $nodeRelId === null ? IQueryBuilder::PARAM_NULL : IQueryBuilder::PARAM_INT),
			])
			->executeStatement();
	}

	/**
	 * @param list<int> $contextIds
	 * @return list<int>
	 */
	private function ids(string $table, string $column, array $contextIds): array {
		$qb = $this->connectionAdapter->getQueryBuilder();
		$qb->select('id')
			->from($table)
			->where($qb->expr()->in($column, $qb->createNamedParameter($contextIds, IQueryBuilder::PARAM_INT_ARRAY)));
		$result = $qb->executeQuery();
		$ids = array_map('intval', $result->fetchFirstColumn());
		$result->closeCursor();
		return $ids;
	}

	/**
	 * @param list<int>|null $contexts the applications, the fixed ones without
	 * @return list<array{int, int, ?int, ?int, ?string}> application, order, page, node relation and title of every item
	 */
	private function menuItems(?array $contexts = null): array {
		$qb = $this->connectionAdapter->getQueryBuilder();
		$qb->select('context_id', 'order', 'page_id', 'node_rel_id', 'title')
			->from('tables_applications_menu_item')
			->where($qb->expr()->in('context_id', $qb->createNamedParameter($contexts ?? self::CONTEXTS, IQueryBuilder::PARAM_INT_ARRAY)))
			->orderBy('context_id')
			->addOrderBy('order')
			->addOrderBy('id');
		$result = $qb->executeQuery();
		$items = [];
		while ($row = $result->fetchAssociative()) {
			$items[] = [
				(int)$row['context_id'],
				(int)$row['order'],
				$row['page_id'] === null ? null : (int)$row['page_id'],
				$row['node_rel_id'] === null ? null : (int)$row['node_rel_id'],
				$row['title'],
			];
		}
		$result->closeCursor();
		return $items;
	}
}
