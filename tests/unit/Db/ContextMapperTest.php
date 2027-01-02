<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Db;

use OCA\Tables\AppInfo\Application as AppInfo;
use OCA\Tables\Db\Application;
use OCA\Tables\Db\ApplicationMapper;
use OCA\Tables\Db\ApplicationNodeRelation;
use OCA\Tables\Db\ApplicationNodeRelationMapper;
use OCA\Tables\Db\Page;
use OCA\Tables\Db\PageContent;
use OCA\Tables\Db\PageContentMapper;
use OCA\Tables\Db\PageMapper;
use OCA\Tables\Helper\CircleHelper;
use OCA\Tables\Helper\PageSidebar;
use OCA\Tables\Helper\GroupHelper;
use OCA\Tables\Helper\UserHelper;
use OCA\Tables\Model\FormConfig;
use OCA\Tables\Tests\Unit\Database\DatabaseTestCase;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\DB\Exception;

/**
 * Runs against the database: the pages of a context as the mapper reads them.
 */
class ContextMapperTest extends DatabaseTestCase {
	private const OWNER = 'context-mapper-test-owner';

	private ApplicationMapper $mapper;
	private ApplicationNodeRelationMapper $nodeRelMapper;
	private PageMapper $pageMapper;
	private PageContentMapper $pageContentMapper;
	/** @var Application[] */
	private array $contexts = [];

	protected function setUp(): void {
		parent::setUp();
		$userHelper = $this->createMock(UserHelper::class);
		$userHelper->method('getGroupIdsForUser')->willReturn([]);
		$this->mapper = new ApplicationMapper($this->connectionAdapter, $userHelper, $this->createMock(GroupHelper::class), $this->createMock(CircleHelper::class));
		$this->nodeRelMapper = new ApplicationNodeRelationMapper($this->connectionAdapter);
		$this->pageMapper = new PageMapper($this->connectionAdapter);
		$this->pageContentMapper = new PageContentMapper($this->connectionAdapter);
	}

	protected function tearDown(): void {
		foreach ($this->contexts as $context) {
			foreach ($this->pageMapper->getPageIdsForContext($context->getId()) as $pageId) {
				$this->pageContentMapper->deleteByPageId($pageId);
				$this->pageMapper->deleteByPageId($pageId);
			}
			$this->nodeRelMapper->deleteAllByContextId($context->getId());
			$this->mapper->delete($context);
		}
		parent::tearDown();
	}

	public function testGridPageHasItsFieldsAndNoStartPageContent(): void {
		$context = $this->createContext();
		$first = $this->addNode($context, 11);
		$second = $this->addNode($context, 12);
		$startPage = $this->addPage($context, Page::TYPE_STARTPAGE, 'dashboard', null, null, null);
		$firstContent = $this->addContent($startPage, $first, 10);
		$secondContent = $this->addContent($startPage, $second, 20);
		$gridPage = $this->addPage($context, Page::TYPE_GRID, 'overview', 'Overview', 'star', 'Open work at a glance');

		$pages = $this->mapper->findById($context->getId(), self::OWNER)->getPages();

		$this->assertEqualsCanonicalizing([$startPage->getId(), $gridPage->getId()], array_keys($pages));
		$this->assertSame([
			'content' => [],
			'id' => $gridPage->getId(),
			'page_type' => Page::TYPE_GRID,
			'slug' => 'overview',
			'title' => 'Overview',
			'icon' => 'star',
			'description' => 'Open work at a glance',
			'node_rel_id' => null,
			'settings' => null,
		], $pages[$gridPage->getId()]);
		$this->assertNull($pages[$startPage->getId()]['title']);
		$this->assertSame('dashboard', $pages[$startPage->getId()]['slug']);
		$this->assertSame([$firstContent->getId(), $secondContent->getId()], array_keys($pages[$startPage->getId()]['content']));
		$found = array_values(array_filter($this->mapper->findAll(self::OWNER), static fn (Application $found): bool => $found->getId() === $context->getId()));
		$this->assertSame($pages, $found[0]->getPages());
		$this->assertSame([$first->getId(), $second->getId()], array_keys($this->mapper->findById($context->getId(), self::OWNER)->getNodes()));
	}

	public function testTheApplicationAndItsNodesComeWithTheirSlugs(): void {
		$slug = 'mapper_slugs_' . bin2hex(random_bytes(4));
		$context = $this->createContext($slug);
		$first = $this->addNode($context, 11);
		$second = $this->addNode($context, 12);
		$startPage = $this->addPage($context, Page::TYPE_STARTPAGE, 'dashboard', null, null, null);
		$this->addContent($startPage, $first, 10);
		$this->addContent($startPage, $second, 20);

		$found = $this->mapper->findById($context->getId(), self::OWNER);

		$this->assertSame($slug, $found->getSlug());
		$this->assertSame([$first->getId() => 'table_11', $second->getId() => 'table_12'], array_map(static fn (array $node): string => $node['slug'], $found->getNodes()));
	}

	public function testDetailPageNamesTheTableItIsBoundTo(): void {
		$context = $this->createContext();
		$table = $this->addNode($context, 13);
		$this->addPage($context, Page::TYPE_STARTPAGE, 'dashboard', null, null, null);
		$detailPage = $this->addPage($context, Page::TYPE_DETAIL, 'ticket', 'Ticket', null, null);
		$detailPage->setNodeRelId($table->getId());
		$this->pageMapper->update($detailPage);

		$pages = $this->mapper->findById($context->getId(), self::OWNER)->getPages();

		$this->assertSame(Page::TYPE_DETAIL, $pages[$detailPage->getId()]['page_type']);
		$this->assertSame($table->getId(), $pages[$detailPage->getId()]['node_rel_id']);
		$this->assertSame([], $pages[$detailPage->getId()]['content']);
	}

	public function testAFormPageComesWithItsStepsAndADetailPageWithItsSidebar(): void {
		$context = $this->createContext();
		$table = $this->addNode($context, 14);
		$this->addPage($context, Page::TYPE_STARTPAGE, 'dashboard', null, null, null);
		$form = FormConfig::createFromInputArray(['steps' => [['title' => 'You', 'columns' => [7, 3]]], 'confirmation' => 'Thanks']);
		$formPage = $this->addPage($context, Page::TYPE_FORM, 'request', 'Request', null, null);
		$formPage->setFormConfig($form->toJson());
		$this->pageMapper->update($formPage);
		$sidebar = [['tab' => 'files', 'visible' => false, 'columnIds' => []]];
		$detailPage = $this->addPage($context, Page::TYPE_DETAIL, 'ticket', 'Ticket', null, null);
		$detailPage->setNodeRelId($table->getId());
		$detailPage->setSidebar(PageSidebar::encode($sidebar));
		$this->pageMapper->update($detailPage);

		$pages = $this->mapper->findById($context->getId(), self::OWNER)->getPages();

		$this->assertSame($form->jsonSerialize(), $pages[$formPage->getId()]['form']);
		$this->assertSame(PageSidebar::decode(PageSidebar::encode($sidebar)), $pages[$detailPage->getId()]['sidebar']);
	}

	public function testAStoredFormThatNoLongerValidatesLeavesTheApplicationReadable(): void {
		$context = $this->createContext();
		$this->addPage($context, Page::TYPE_STARTPAGE, 'dashboard', null, null, null);
		$formPage = $this->addPage($context, Page::TYPE_FORM, 'request', 'Request', null, null);
		$formPage->setFormConfig(json_encode(['steps' => [['columns' => [7, 7]]]]));
		$this->pageMapper->update($formPage);

		$pages = $this->mapper->findById($context->getId(), self::OWNER)->getPages();

		$this->assertNull($pages[$formPage->getId()]['form']);
		$this->assertContains($context->getId(), array_map(static fn (Application $found): int => $found->getId(), $this->mapper->findAll(self::OWNER)));
	}

	public function testEveryShareComesWithItsRights(): void {
		$context = $this->createContext();
		$this->addPage($context, Page::TYPE_STARTPAGE, 'dashboard', null, null, null);
		$qb = $this->connectionAdapter->getQueryBuilder();
		$qb->insert('tables_shares')
			->values([
				'sender' => $qb->createNamedParameter(self::OWNER),
				'receiver' => $qb->createNamedParameter('context-mapper-test-reader'),
				'receiver_type' => $qb->createNamedParameter('user'),
				'node_id' => $qb->createNamedParameter($context->getId(), IQueryBuilder::PARAM_INT),
				'node_type' => $qb->createNamedParameter('context'),
				'permission_read' => $qb->createNamedParameter(true, IQueryBuilder::PARAM_BOOL),
				'permission_create' => $qb->createNamedParameter(false, IQueryBuilder::PARAM_BOOL),
				'permission_update' => $qb->createNamedParameter(true, IQueryBuilder::PARAM_BOOL),
				'permission_delete' => $qb->createNamedParameter(false, IQueryBuilder::PARAM_BOOL),
				'permission_manage' => $qb->createNamedParameter(false, IQueryBuilder::PARAM_BOOL),
				'created_at' => $qb->createNamedParameter('2026-01-01 00:00:00'),
				'last_edit_at' => $qb->createNamedParameter('2026-01-01 00:00:00'),
			])
			->executeStatement();
		$shareId = $qb->getLastInsertId();

		try {
			$sharing = $this->mapper->findById($context->getId(), self::OWNER)->getSharing();

			$this->assertSame(['read' => true, 'create' => false, 'update' => true, 'delete' => false, 'manage' => false], $sharing[$shareId]['permissions']);
		} finally {
			$delete = $this->connectionAdapter->getQueryBuilder();
			$delete->delete('tables_shares')->where($delete->expr()->eq('id', $delete->createNamedParameter($shareId, IQueryBuilder::PARAM_INT)))->executeStatement();
		}
	}

	public function testOnlyTheStartPageIsLoadedWhenTheOtherPagesAreNotAsked(): void {
		$context = $this->createContext();
		$startPage = $this->addPage($context, Page::TYPE_STARTPAGE, 'dashboard', null, null, null);
		$this->addPage($context, Page::TYPE_GRID, 'overview', 'Overview', null, null);

		$this->assertSame([$startPage->getId()], array_keys($this->mapper->findById($context->getId(), self::OWNER, false)->getPages()));
		$found = array_values(array_filter($this->mapper->findAll(self::OWNER, false), static fn (Application $found): bool => $found->getId() === $context->getId()));
		$this->assertSame([$startPage->getId()], array_keys($found[0]->getPages()));
	}

	public function testLockingFindsTheApplicationAndLeavesItAsItIs(): void {
		$context = $this->createContext();

		$this->connectionAdapter->beginTransaction();
		try {
			$this->assertSame([true, false], [$this->mapper->lock($context->getId()), $this->mapper->lock(999999999)]);
		} finally {
			$this->connectionAdapter->commit();
		}
		$this->assertSame('Mapper test', $this->mapper->findById($context->getId(), self::OWNER)->getName());
	}

	public function testFindsTheSlugsWithABaseAndNoOthers(): void {
		$base = 'mapper_base_' . bin2hex(random_bytes(4));
		foreach ([$base, $base . '_2', $base . '_x', $base . '2', 'a' . $base, $base . 'x_2'] as $slug) {
			$this->createContext($slug);
		}

		$this->assertEqualsCanonicalizing([$base, $base . '_2', $base . '_x'], array_keys($this->mapper->findSlugsWithBase($base)));
	}

	public function testTheSlugIsUniqueOnTheInstance(): void {
		$slug = 'mapper_unique_' . bin2hex(random_bytes(4));
		$this->createContext($slug);

		$context = new Application();
		$context->setName('Other owner');
		$context->setIcon('tables');
		$context->setDescription('');
		$context->setOwnerId(self::OWNER . '-other');
		$context->setOwnerType(AppInfo::OWNER_TYPE_USER);
		$context->setSlug($slug);
		try {
			$this->contexts[] = $this->mapper->insert($context);
			$this->fail('A second application got the slug.');
		} catch (Exception $e) {
			$this->assertSame(Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION, $e->getReason());
		}
	}

	private function createContext(?string $slug = null): Application {
		$context = new Application();
		$context->setName('Mapper test');
		$context->setIcon('tables');
		$context->setDescription('');
		$context->setOwnerId(self::OWNER);
		$context->setOwnerType(AppInfo::OWNER_TYPE_USER);
		$context->setSlug($slug ?? 'mapper_test_' . bin2hex(random_bytes(8)));
		$this->contexts[] = $context = $this->mapper->insert($context);
		return $context;
	}

	private function addNode(Application $context, int $nodeId): ApplicationNodeRelation {
		$relation = new ApplicationNodeRelation();
		$relation->setContextId($context->getId());
		$relation->setNodeId($nodeId);
		$relation->setNodeType(AppInfo::NODE_TYPE_TABLE);
		$relation->setPermissions(AppInfo::PERMISSION_READ);
		$relation->setSlug('table_' . $nodeId);
		return $this->nodeRelMapper->insert($relation);
	}

	private function addPage(Application $context, string $type, string $slug, ?string $title, ?string $icon, ?string $description): Page {
		$page = new Page();
		$page->setContextId($context->getId());
		$page->setPageType($type);
		$page->setSlug($slug);
		$page->setTitle($title);
		$page->setIcon($icon);
		$page->setDescription($description);
		return $this->pageMapper->insert($page);
	}

	private function addContent(Page $page, ApplicationNodeRelation $relation, int $order): PageContent {
		$content = new PageContent();
		$content->setPageId($page->getId());
		$content->setNodeRelId($relation->getId());
		$content->setOrder($order);
		return $this->pageContentMapper->insert($content);
	}
}
