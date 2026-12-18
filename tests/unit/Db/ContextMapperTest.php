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
use OCA\Tables\Helper\GroupHelper;
use OCA\Tables\Helper\UserHelper;
use OCA\Tables\Tests\Unit\Database\DatabaseTestCase;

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
		], $pages[$gridPage->getId()]);
		$this->assertNull($pages[$startPage->getId()]['title']);
		$this->assertSame('dashboard', $pages[$startPage->getId()]['slug']);
		$this->assertSame([$firstContent->getId(), $secondContent->getId()], array_keys($pages[$startPage->getId()]['content']));
		$found = array_values(array_filter($this->mapper->findAll(self::OWNER), static fn (Application $found): bool => $found->getId() === $context->getId()));
		$this->assertSame($pages, $found[0]->getPages());
		$this->assertSame([$first->getId(), $second->getId()], array_keys($this->mapper->findById($context->getId(), self::OWNER)->getNodes()));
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

	private function createContext(): Application {
		$context = new Application();
		$context->setName('Mapper test');
		$context->setIcon('tables');
		$context->setDescription('');
		$context->setOwnerId(self::OWNER);
		$context->setOwnerType(AppInfo::OWNER_TYPE_USER);
		$this->contexts[] = $context = $this->mapper->insert($context);
		return $context;
	}

	private function addNode(Application $context, int $nodeId): ApplicationNodeRelation {
		$relation = new ApplicationNodeRelation();
		$relation->setContextId($context->getId());
		$relation->setNodeId($nodeId);
		$relation->setNodeType(AppInfo::NODE_TYPE_TABLE);
		$relation->setPermissions(AppInfo::PERMISSION_READ);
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
