<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Db;

use OCA\Tables\Db\Page;
use OCA\Tables\Db\PageMapper;
use OCA\Tables\Model\FormConfig;
use OCA\Tables\Tests\Unit\Database\DatabaseTestCase;
use OCP\DB\Exception;
use OCP\DB\QueryBuilder\IExpressionBuilder;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * Runs against the database.
 */
class PageTest extends DatabaseTestCase {
	private const CONTEXT = 990301;
	private const OTHER_CONTEXT = 990302;

	private PageMapper $mapper;

	protected function setUp(): void {
		parent::setUp();
		$this->mapper = new PageMapper($this->connectionAdapter);
	}

	protected function tearDown(): void {
		foreach ([self::CONTEXT, self::OTHER_CONTEXT] as $contextId) {
			foreach ($this->mapper->getPageIdsForContext($contextId) as $pageId) {
				$this->mapper->deleteByPageId($pageId);
			}
		}
		parent::tearDown();
	}

	public function testAGridPageKeepsItsTitleIconAndDescription(): void {
		$page = new Page();
		$page->setContextId(self::CONTEXT);
		$page->setPageType(Page::TYPE_GRID);
		$page->setSlug('overview');
		$page->setTitle('Overview');
		$page->setIcon('star');
		$page->setDescription('Open tasks by team');
		$page = $this->mapper->insert($page);

		$this->assertSame([
			'id' => $page->getId(),
			'contextId' => self::CONTEXT,
			'pageType' => 'grid',
			'slug' => 'overview',
			'title' => 'Overview',
			'icon' => 'star',
			'description' => 'Open tasks by team',
			'settings' => null,
			'version' => 0,
			'nodeRelId' => null,
			'sidebar' => [
				['tab' => 'files', 'visible' => true, 'columnIds' => []],
				['tab' => 'relations', 'visible' => true, 'columnIds' => []],
				['tab' => 'activity', 'visible' => true, 'columnIds' => []],
			],
			'form' => null,
			'listSettings' => null,
		], $this->load($page->getId())->jsonSerialize());
	}

	public function testAFormPageKeepsItsStepsAndLosesItsTableWhenTheNodeIsCleared(): void {
		$form = FormConfig::createFromInputArray(['steps' => [['title' => 'You', 'columns' => [7, 3]], ['columns' => [9]]], 'confirmation' => 'Thanks']);
		$page = new Page();
		$page->setContextId(self::CONTEXT);
		$page->setPageType(Page::TYPE_FORM);
		$page->setSlug('request');
		$page->setTitle('Request');
		$page->setNodeRelId(43);
		$page->setFormConfig($form->toJson());
		$page = $this->mapper->insert($page);

		$this->assertSame($form->jsonSerialize(), $this->load($page->getId())->jsonSerialize()['form']);
		$this->assertFalse($this->mapper->hasDetailPageForNodeRel(self::CONTEXT, 43));

		$this->mapper->clearNodeRelIds([43]);

		$this->assertNull($this->load($page->getId())->getNodeRelId());
		$this->assertSame($form->jsonSerialize(), $this->load($page->getId())->jsonSerialize()['form']);
	}

	public function testNodesAreClearedFromPagesInEveryChunk(): void {
		$first = $this->insertForm('first', ['steps' => [['columns' => [7]]]]);
		$last = $this->insertForm('last', ['steps' => [['columns' => [7]]]]);
		foreach ([$first => 990001, $last => 992500] as $pageId => $nodeRelId) {
			$page = $this->load($pageId);
			$page->setNodeRelId($nodeRelId);
			$this->mapper->update($page);
		}

		$this->mapper->clearNodeRelIds(range(990001, 992500));

		$this->assertNull($this->load($first)->getNodeRelId());
		$this->assertNull($this->load($last)->getNodeRelId());
	}

	public function testNoStatementClearingNodesListsMoreThanTheInLimit(): void {
		$qb = $this->createMock(IQueryBuilder::class);
		foreach (['update', 'set', 'where'] as $method) {
			$qb->method($method)->willReturnSelf();
		}
		$qb->method('expr')->willReturn($this->createMock(IExpressionBuilder::class));
		$sizes = [];
		$qb->method('setParameter')->willReturnCallback(static function (string $key, array $value) use (&$sizes, $qb): IQueryBuilder {
			$sizes[] = count($value);
			return $qb;
		});
		$qb->expects($this->exactly(3))->method('executeStatement');
		$db = $this->createMock(IDBConnection::class);
		$db->method('getQueryBuilder')->willReturn($qb);

		(new PageMapper($db))->clearNodeRelIds(range(1, 2500));

		$this->assertSame([1000, 1000, 500], $sizes);
	}

	public function testADeletedColumnLeavesTheFormsThatListIt(): void {
		$both = $this->insertForm('both', ['steps' => [['title' => 'One', 'columns' => [31, 3151]], ['title' => 'Two', 'columns' => [7]]]]);
		$only = $this->insertForm('only', ['steps' => [['columns' => [7]]]]);
		$other = $this->insertForm('other', ['steps' => [['columns' => [3151]]]]);

		$this->mapper->removeColumnFromForms(7);

		$this->assertSame([['title' => 'One', 'columns' => [31, 3151]]], $this->load($both)->jsonSerialize()['form']['steps']);
		$this->assertNull($this->load($only)->getFormConfig());
		$this->assertSame([['title' => null, 'columns' => [3151]]], $this->load($other)->jsonSerialize()['form']['steps']);
	}

	public function testAStoredFormThatNoLongerValidatesNeitherBlocksAColumnDeletionNorItsPage(): void {
		$stale = $this->insertForm('stale', ['steps' => [['columns' => [7]]]]);
		$page = $this->load($stale);
		$page->setFormConfig(json_encode(['steps' => [['columns' => [7, 7]]]]));
		$this->mapper->update($page);
		$only = $this->insertForm('only', ['steps' => [['columns' => [7]]]]);

		$this->mapper->removeColumnFromForms(7);

		$this->assertNull($this->load($only)->getFormConfig());
		$this->assertNull($this->load($stale)->jsonSerialize()['form']);
	}

	public function testTheGroupsOfTheLimitedPagesAreFoundForSeveralApplicationsAtOnce(): void {
		$limited = $this->insertNamed(self::CONTEXT, 'limited');
		$limited->setGroupsList(['intake']);
		$this->mapper->update($limited);
		$this->insertNamed(self::CONTEXT, 'open');
		$none = $this->insertNamed(self::OTHER_CONTEXT, 'none');
		$none->setGroupsList([]);
		$this->mapper->update($none);

		$this->assertSame([
			self::CONTEXT => [$limited->getId() => '["intake"]'],
			self::OTHER_CONTEXT => [$none->getId() => '[]'],
		], $this->mapper->findGroupsByContextIds([self::CONTEXT, self::OTHER_CONTEXT]));
		$this->assertSame([$limited->getId() => '["intake"]'], $this->mapper->findGroupsByContextId(self::CONTEXT));
		$this->assertSame([], $this->mapper->findGroupsByContextIds([]));
	}

	public function testPagesAreFoundByTheirGroupTheirTypeAndTheirSidebar(): void {
		$pages = [];
		foreach (['books' => ['Bücher/2026'], 'quoted' => ['a_b', 'he said "x"'], 'similar' => ['aXb'], 'open' => null] as $slug => $groups) {
			$page = $this->insertNamed(self::CONTEXT, $slug);
			$page->setGroupsList($groups);
			$pages[$slug] = $this->mapper->update($page)->getId();
		}
		$detail = new Page();
		$detail->setContextId(self::OTHER_CONTEXT);
		$detail->setPageType(Page::TYPE_DETAIL);
		$detail->setSlug('case');
		$detail->setSidebarList([['tab' => 'files', 'visible' => false, 'columnIds' => []]]);
		$detail = $this->mapper->insert($detail);
		$found = fn (string $groupId): array => array_map(static fn (Page $page): int => $page->getId(), $this->mapper->findLimitedToGroup($groupId));
		$ids = static fn (array $list): array => array_map(static fn (Page $page): int => $page->getId(), $list);

		$this->assertSame([$pages['books']], $found('Bücher/2026'));
		$this->assertSame([$pages['quoted']], $found('a_b'));
		$this->assertSame([$pages['quoted']], $found('he said "x"'));
		$this->assertSame([$pages['books'], $pages['quoted'], $pages['similar']], $ids($this->mapper->findLimitedByContextId(self::CONTEXT)));
		$this->assertSame(4, $this->mapper->countByType(self::CONTEXT, Page::TYPE_GRID));
		$this->assertSame(0, $this->mapper->countByType(self::CONTEXT, Page::TYPE_DETAIL));
		$this->assertSame(1, $this->mapper->countByType(self::OTHER_CONTEXT, Page::TYPE_DETAIL));
		$this->assertContains($detail->getId(), $ids($this->mapper->findWithSidebar()));
		$this->assertNotContains($pages['open'], $ids($this->mapper->findWithSidebar()));
	}

	private function insertForm(string $slug, array $form): int {
		$page = new Page();
		$page->setContextId(self::CONTEXT);
		$page->setPageType(Page::TYPE_FORM);
		$page->setSlug($slug);
		$page->setTitle(ucfirst($slug));
		$page->setFormConfig(FormConfig::createFromInputArray($form)->toJson());
		return $this->mapper->insert($page)->getId();
	}

	public function testATablePageKeepsItsListSettings(): void {
		$page = new Page();
		$page->setContextId(self::CONTEXT);
		$page->setPageType(Page::TYPE_GRID);
		$page->setSlug('cases');
		$settings = ['columns' => [7, 5], 'sort' => [['columnId' => 5, 'mode' => 'DESC']], 'quickFilters' => [7], 'opensDetail' => false];
		$page->setListSettingsList($settings);
		$page = $this->mapper->insert($page);

		$this->assertSame($settings, $this->load($page->getId())->getListSettingsList());
		$this->assertSame($settings, $this->load($page->getId())->jsonSerialize()['listSettings']);
	}

	public function testOnlyListPagesWithSettingsAreFoundForAColumnCleanup(): void {
		$settings = ['columns' => [7], 'sort' => [], 'quickFilters' => [], 'opensDetail' => true];
		$withSettings = $this->insertNamed(self::CONTEXT, 'cases');
		$withSettings->setPageType(Page::TYPE_LIST);
		$withSettings->setListSettingsList($settings);
		$this->mapper->update($withSettings);
		$withoutSettings = $this->insertNamed(self::CONTEXT, 'all_cases');
		$withoutSettings->setPageType(Page::TYPE_LIST);
		$this->mapper->update($withoutSettings);
		$gridWithSettings = $this->insertNamed(self::OTHER_CONTEXT, 'grid');
		$gridWithSettings->setListSettingsList($settings);
		$this->mapper->update($gridWithSettings);

		$found = array_map(static fn (Page $page): int => $page->getId(), $this->mapper->findListPagesWithSettings());

		$this->assertContains($withSettings->getId(), $found);
		$this->assertNotContains($withoutSettings->getId(), $found);
		$this->assertNotContains($gridWithSettings->getId(), $found);
	}

	public function testADetailPageKeepsItsTableUntilTheNodeIsCleared(): void {
		$page = new Page();
		$page->setContextId(self::CONTEXT);
		$page->setPageType(Page::TYPE_DETAIL);
		$page->setSlug('case');
		$page->setTitle('Case');
		$page->setNodeRelId(41);
		$page = $this->mapper->insert($page);

		$this->assertSame(41, $this->load($page->getId())->getNodeRelId());
		$this->assertTrue($this->mapper->hasDetailPageForNodeRel(self::CONTEXT, 41));
		$this->assertFalse($this->mapper->hasDetailPageForNodeRel(self::OTHER_CONTEXT, 41));

		$this->mapper->clearNodeRelIds([41, 42]);

		$this->assertNull($this->load($page->getId())->getNodeRelId());
		$this->assertFalse($this->mapper->hasDetailPageForNodeRel(self::CONTEXT, 41));
		$this->assertSame('detail', $this->load($page->getId())->getPageType());
	}

	public function testAPageWithoutAGivenNameIsNamedByItsId(): void {
		$page = new Page();
		$page->setContextId(self::CONTEXT);
		$page->setPageType(Page::TYPE_GRID);
		$page->setTitle('Overview');
		$page = $this->mapper->insertWithDefaultName($page);

		$this->assertSame('page_' . $page->getId(), $page->getSlug());
		$this->assertSame('page_' . $page->getId(), $this->load($page->getId())->getSlug());
	}

	public function testOnlyTheAutomaticFormIsADefaultSlug(): void {
		foreach (['page_7' => true, 'page_123456' => true, 'page' => false, 'page_' => false, 'page_7a' => false, 'my_page_7' => false, 'dashboard' => false] as $name => $isDefault) {
			$this->assertSame($isDefault, Page::isDefaultSlug($name), $name);
		}
	}

	public function testASlugIsUniqueWithinAnApplication(): void {
		$this->insertNamed(self::CONTEXT, 'sales');
		$this->insertNamed(self::OTHER_CONTEXT, 'sales');

		try {
			$this->insertNamed(self::CONTEXT, 'sales');
			$this->fail('The unique index accepted a second page named sales');
		} catch (Exception $e) {
			$this->assertSame(Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION, $e->getReason());
		}
		$this->assertCount(1, $this->mapper->getPageIdsForContext(self::CONTEXT));
	}

	private function insertNamed(int $contextId, string $slug): Page {
		$page = new Page();
		$page->setContextId($contextId);
		$page->setPageType(Page::TYPE_GRID);
		$page->setSlug($slug);
		return $this->mapper->insert($page);
	}

	private function load(int $pageId): Page {
		$qb = $this->connectionAdapter->getQueryBuilder();
		$qb->select('*')
			->from('tables_applications_page')
			->where($qb->expr()->eq('id', $qb->createNamedParameter($pageId, IQueryBuilder::PARAM_INT)));
		$result = $qb->executeQuery();
		$row = $result->fetchAssociative();
		$result->closeCursor();
		$this->assertIsArray($row);
		return Page::fromRow($row);
	}
}
