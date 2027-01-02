<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Service;

use OCA\Tables\AppInfo\Application as AppInfo;
use OCA\Tables\Db\Application;
use OCA\Tables\Db\ApplicationMapper;
use OCA\Tables\Db\Column;
use OCA\Tables\Db\ColumnMapper;
use OCA\Tables\Db\MenuItemMapper;
use OCA\Tables\Db\Page;
use OCA\Tables\Db\PageContentMapper;
use OCA\Tables\Db\PageMapper;
use OCA\Tables\Db\View;
use OCA\Tables\Db\ViewMapper;
use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Errors\ConflictError;
use OCA\Tables\Errors\NotFoundError;
use OCA\Tables\Helper\UserHelper;
use OCA\Tables\Model\FormConfig;
use OCA\Tables\Model\WidgetInput;
use OCA\Tables\Service\GridWidgetTypes;
use OCA\Tables\Service\PageFilterService;
use OCA\Tables\Service\PageService;
use OCA\Tables\Service\ShareService;
use OCA\Tables\Service\PermissionsService;
use OCA\Tables\Service\WidgetService;
use OCA\Tables\Tests\Unit\Database\DbErrorStub;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\IDBConnection;
use OCP\IGroupManager;
use OCP\IL10N;
use OCP\Security\ISecureRandom;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class PageServiceTest extends TestCase {
	private PageFilterService&MockObject $pageFilterService;
	private const START_PAGE = 1;
	private const GRID_PAGE = 2;
	private const NODE_REL = 20;

	private PageService $service;
	/** @var array<int, Page> stored pages by id */
	private array $pages = [];
	private PageMapper&MockObject $pageMapper;
	private PageContentMapper&MockObject $pageContentMapper;
	private WidgetService&MockObject $widgetService;
	private ColumnMapper&MockObject $columnMapper;
	private ShareService&MockObject $shareService;
	private ViewMapper&MockObject $viewMapper;

	protected function setUp(): void {
		parent::setUp();
		$this->pages = [
			self::START_PAGE => $this->page(self::START_PAGE, Page::TYPE_STARTPAGE, 'dashboard', null),
			self::GRID_PAGE => $this->page(self::GRID_PAGE, Page::TYPE_GRID, 'overview', 'Overview'),
		];
		$context = new Application();
		$context->id = 7;
		$context->setNodes([self::NODE_REL => ['id' => self::NODE_REL, 'node_id' => 3, 'node_type' => AppInfo::NODE_TYPE_TABLE, 'permissions' => 1]]);
		$contextMapper = $this->createMock(ApplicationMapper::class);
		$contextMapper->method('findById')->willReturn($context);
		$contextMapper->method('lock')->willReturn(true);

		$this->pageMapper = $this->createMock(PageMapper::class);
		$this->pageMapper->method('findById')->willReturnCallback(function (int $pageId): Page {
			if (!isset($this->pages[$pageId])) {
				throw new DoesNotExistException('Page does not exist');
			}
			return clone $this->pages[$pageId];
		});
		$this->pageContentMapper = $this->createMock(PageContentMapper::class);
		$this->widgetService = $this->createMock(WidgetService::class);
		$this->columnMapper = $this->createMock(ColumnMapper::class);
		$this->viewMapper = $this->createMock(ViewMapper::class);
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnArgument(0);
		$this->columnMapper = $this->createMock(ColumnMapper::class);
		$this->shareService = $this->createMock(ShareService::class);
		$this->columnMapper->method('findAllByTable')->with(3)->willReturn([$this->column(31, false), $this->column(32, false), $this->column(33, true)]);

		$this->service = new PageService(
			$contextMapper,
			$this->pageMapper,
			$this->pageContentMapper,
			$this->widgetService,
			new GridWidgetTypes($l10n, $this->createMock(ISecureRandom::class)),
			$this->createMock(IDBConnection::class),
			$this->createMock(MenuItemMapper::class),
			$this->createMock(PermissionsService::class),
			$this->createMock(UserHelper::class),
			$this->createMock(IGroupManager::class),
			$this->columnMapper,
			$this->shareService,
			$this->pageFilterService = $this->createMock(PageFilterService::class),
			$this->viewMapper,
		);
	}

	private function column(int $id, bool $mandatory): Column {
		$column = new Column();
		$column->id = $id;
		$column->setTitle('Column ' . $id);
		$column->setMandatory($mandatory);
		return $column;
	}

	private function page(int $id, string $type, string $slug, ?string $title): Page {
		$page = new Page();
		$page->id = $id;
		$page->setContextId(7);
		$page->setPageType($type);
		$page->setSlug($slug);
		$page->setTitle($title);
		$page->setVersion(4);
		$page->resetUpdatedFields();
		return $page;
	}

	/**
	 * @return array<string, mixed>
	 */
	private static function widget(array $fields = []): array {
		return $fields + ['type' => 'text', 'gridX' => 0, 'gridY' => 0, 'gridWidth' => 6, 'gridHeight' => 2, 'settings' => ['text' => 'Hi']];
	}

	public function testFindReturnsThePageWithItsWidgetsAndVersion(): void {
		$widget = ['id' => 31, 'type' => 'text'];
		$this->widgetService->method('findByPageIds')->with([self::GRID_PAGE])->willReturn([self::GRID_PAGE => [$widget]]);

		$page = $this->service->find(7, self::GRID_PAGE);

		$this->assertSame([self::GRID_PAGE, 7, Page::TYPE_GRID, 'overview', 'Overview', 4, [$widget]], [
			$page['id'], $page['contextId'], $page['pageType'], $page['slug'], $page['title'], $page['version'], $page['widgets'],
		]);
	}

	public function testFindBySlugAsksTheMapperAndAnUnknownNameIsNotFound(): void {
		$this->pageMapper->method('findBySlug')->willReturnCallback(fn (int $contextId, string $name): Page => $name === 'overview' ? $this->pages[self::GRID_PAGE] : throw new DoesNotExistException('none'));
		$this->widgetService->method('findByPageIds')->willReturn([]);

		$this->assertSame(self::GRID_PAGE, $this->service->findBySlug(7, 'overview')['id']);
		$this->expectException(NotFoundError::class);
		$this->service->findBySlug(7, 'missing');
	}

	public function testAPageOfAnotherApplicationIsNotFound(): void {
		$this->pageMapper->expects($this->never())->method('raiseVersion');
		foreach ([
			'find' => fn () => $this->service->find(8, self::GRID_PAGE),
			'update' => fn () => $this->service->update(8, self::GRID_PAGE, 'Mine', null, null, null, null, null),
			'delete' => fn () => $this->service->delete(8, self::GRID_PAGE),
			'unknown page' => fn () => $this->service->find(7, 99),
		] as $case => $call) {
			try {
				$call();
				$this->fail($case . ' was found.');
			} catch (NotFoundError) {
				$this->addToAssertionCount(1);
			}
		}
	}

	public function testCreateInsertsAGridPageNamedByItsId(): void {
		$this->pageMapper->expects($this->once())->method('insertWithDefaultName')->willReturnCallback(static function (Page $page): Page {
			$page->id = 9;
			$page->setSlug('page_9');
			return $page;
		});

		$page = $this->service->createGridPage(7, ' Planning ', null, 'star', ' Next steps ');

		$this->assertSame([9, Page::TYPE_GRID, 'page_9', 'Planning', 'star', 'Next steps', []], [
			$page['id'], $page['pageType'], $page['slug'], $page['title'], $page['icon'], $page['description'], $page['widgets'],
		]);
	}

	public function testCreateAddsTheSettingsPageOnce(): void {
		$this->pageMapper->method('insertWithDefaultName')->willReturnCallback(static function (Page $page): Page {
			$page->id = 9;
			$page->setSlug('page_9');
			return $page;
		});
		$this->pageMapper->method('countByType')->with(7, Page::TYPE_SETTINGS)->willReturnOnConsecutiveCalls(0, 1);

		$this->assertSame(Page::TYPE_SETTINGS, $this->service->createGridPage(7, 'Settings', null, null, null, Page::TYPE_SETTINGS)['pageType']);
		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage('An application has at most one settings page.');
		$this->service->createGridPage(7, 'Settings', null, null, null, Page::TYPE_SETTINGS);
	}

	public function testOnlyGridAndSettingsPagesCanBeAdded(): void {
		$this->pageMapper->expects($this->never())->method('insertWithDefaultName');

		$this->expectException(BadRequestError::class);
		$this->service->createGridPage(7, 'Home', null, null, null, Page::TYPE_STARTPAGE);
	}

	public function testTheSettingsPageHoldsNoWidgets(): void {
		$settings = new Page();
		$settings->id = 12;
		$settings->setContextId(7);
		$settings->setPageType(Page::TYPE_SETTINGS);
		$settings->setSlug('settings');
		$settings->setVersion(1);
		$this->pages[12] = $settings;
		$this->pageMapper->expects($this->never())->method('raiseVersion');

		$this->expectException(BadRequestError::class);
		$this->service->update(7, 12, null, null, null, null, [self::widget()], 1);
	}

	public function testCreateRoadmapPageStoresTheCheckedSettingsAsJson(): void {
		$this->pageMapper->expects($this->once())->method('insertWithDefaultName')->willReturnCallback(static function (Page $page): Page {
			$page->id = 11;
			$page->setSlug('page_11');
			return $page;
		});

		$page = $this->service->createRoadmapPage(7, 'Roadmap', null, null, null, [
			'features' => [['title' => ' Export ']],
			'roadmap' => [['title' => 'Maps', 'status' => 'done']],
		]);

		$this->assertSame([Page::TYPE_ROADMAP, 'Roadmap'], [$page['pageType'], $page['title']]);
		$this->assertSame('Export', $page['settings']['features'][0]['title']);
		$this->assertSame('done', $page['settings']['roadmap'][0]['status']);
	}

	public function testCreateRoadmapPageRefusesInvalidSettingsBeforeAnyWrite(): void {
		$this->pageMapper->expects($this->never())->method('insertWithDefaultName');
		$this->pageMapper->expects($this->never())->method('insert');

		$this->expectException(BadRequestError::class);
		$this->service->createRoadmapPage(7, 'Roadmap', null, null, null, ['roadmap' => [['title' => 'Maps', 'status' => 'later']]]);
	}

	public function testUpdateReplacesTheEntriesOfARoadmapPage(): void {
		$this->pages[3] = $this->page(3, Page::TYPE_ROADMAP, 'roadmap', 'Roadmap');
		$this->pageMapper->expects($this->once())->method('raiseVersion')->with(3, 4)->willReturn(true);
		$this->pageMapper->method('findVersion')->willReturn(5);
		$this->widgetService->method('findByPageIds')->willReturn([]);
		$updated = [];
		$this->pageMapper->expects($this->once())->method('update')->willReturnCallback(static function (Page $page) use (&$updated): Page {
			$updated = array_keys($page->getUpdatedFields());
			return $page;
		});

		$page = $this->service->update(7, 3, null, null, null, null, null, 4, settings: ['roadmap' => [['title' => ' Maps ', 'status' => 'inProgress']]]);

		$this->assertSame(['settings'], $updated);
		$this->assertSame(['features' => [], 'roadmap' => [['title' => 'Maps', 'description' => '', 'status' => 'inProgress']]], $page['settings']);
		$this->assertSame(5, $page['version']);
	}

	public static function refusedSettingsUpdates(): array {
		return [
			'a grid page has no settings' => [self::GRID_PAGE, 4, ['features' => []]],
			'without the version it is based on' => [3, null, ['features' => []]],
			'invalid entries' => [3, 4, ['roadmap' => [['title' => 'Maps', 'status' => 'later']]]],
		];
	}

	/**
	 * @dataProvider refusedSettingsUpdates
	 */
	public function testUpdateRefusesSettingsItCannotStoreBeforeAnyWrite(int $pageId, ?int $version, array $settings): void {
		$this->pages[3] = $this->page(3, Page::TYPE_ROADMAP, 'roadmap', 'Roadmap');
		$this->pageMapper->expects($this->never())->method('raiseVersion');
		$this->pageMapper->expects($this->never())->method('update');

		$this->expectException(BadRequestError::class);
		$this->service->update(7, $pageId, null, null, null, null, null, $version, settings: $settings);
	}

	public function testCreateKeepsAGivenSlugAndReportsATakenOne(): void {
		$this->pageMapper->method('insert')->willReturnCallback(static function (Page $page): Page {
			if ($page->getSlug() === 'taken') {
				throw DbErrorStub::uniqueViolation();
			}
			$page->id = 9;
			return $page;
		});

		$this->assertSame('planning', $this->service->createGridPage(7, 'Planning', 'planning', null, null)['slug']);
		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage('The slug taken is already used');
		$this->service->createGridPage(7, 'Planning', 'taken', null, null);
	}

	public function testCreateDetailPageBindsItToATableOfTheApplication(): void {
		$this->pageMapper->method('hasDetailPageForNodeRel')->with(7, self::NODE_REL)->willReturn(false);
		$this->pageMapper->expects($this->once())->method('insertWithDefaultName')->willReturnCallback(static function (Page $page): Page {
			$page->id = 10;
			$page->setSlug('page_10');
			return $page;
		});

		$page = $this->service->createDetailPage(7, ' Case ', self::NODE_REL, null, null, null);

		$this->assertSame([10, Page::TYPE_DETAIL, 'Case', self::NODE_REL, []], [
			$page['id'], $page['pageType'], $page['title'], $page['nodeRelId'], $page['widgets'],
		]);
	}

	public function testCreateListPageBindsItToATableOrViewAndRefusesAnyOtherNode(): void {
		$context = new Application();
		$context->id = 7;
		$context->setNodes([
			self::NODE_REL => ['id' => self::NODE_REL, 'node_id' => 3, 'node_type' => AppInfo::NODE_TYPE_TABLE, 'permissions' => 1],
			21 => ['id' => 21, 'node_id' => 5, 'node_type' => AppInfo::NODE_TYPE_VIEW, 'permissions' => 1],
		]);
		$contextMapper = $this->createMock(ApplicationMapper::class);
		$contextMapper->method('findById')->willReturn($context);
		$contextMapper->method('lock')->willReturn(true);
		$this->pageMapper->expects($this->exactly(2))->method('insertWithDefaultName')->willReturnCallback(static function (Page $page): Page {
			$page->id = 30 + $page->getNodeRelId();
			return $page;
		});
		$service = new PageService($contextMapper, $this->pageMapper, $this->pageContentMapper, $this->widgetService, new GridWidgetTypes($this->createMock(IL10N::class), $this->createMock(ISecureRandom::class)), $this->createMock(IDBConnection::class), $this->createMock(MenuItemMapper::class), $this->createMock(PermissionsService::class), $this->createMock(UserHelper::class), $this->createMock(IGroupManager::class), $this->columnMapper, $this->shareService, $this->createMock(PageFilterService::class), $this->viewMapper);

		foreach ([self::NODE_REL, 21] as $nodeRelId) {
			$page = $service->createListPage(7, 'Cases', $nodeRelId, null, null, null);
			$this->assertSame([Page::TYPE_LIST, 'Cases', $nodeRelId], [$page['pageType'], $page['title'], $page['nodeRelId']]);
		}
		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage('is not a table or view of application 7');
		$service->createListPage(7, 'Cases', 99, null, null, null);
	}

	public function testCreateDetailPageRefusesANodeThatIsNotATableOfTheApplication(): void {
		$context = new Application();
		$context->id = 7;
		$context->setNodes([
			self::NODE_REL => ['id' => self::NODE_REL, 'node_id' => 3, 'node_type' => AppInfo::NODE_TYPE_TABLE, 'permissions' => 1],
			21 => ['id' => 21, 'node_id' => 5, 'node_type' => AppInfo::NODE_TYPE_VIEW, 'permissions' => 1],
		]);
		$contextMapper = $this->createMock(ApplicationMapper::class);
		$contextMapper->method('findById')->willReturn($context);
		$contextMapper->method('lock')->willReturn(true);
		$this->pageMapper->expects($this->never())->method('insertWithDefaultName');
		$service = new PageService($contextMapper, $this->pageMapper, $this->pageContentMapper, $this->widgetService, new GridWidgetTypes($this->createMock(IL10N::class), $this->createMock(ISecureRandom::class)), $this->createMock(IDBConnection::class), $this->createMock(MenuItemMapper::class), $this->createMock(PermissionsService::class), $this->createMock(UserHelper::class), $this->createMock(IGroupManager::class), $this->createMock(ColumnMapper::class), $this->createMock(ShareService::class), $this->createMock(PageFilterService::class), $this->viewMapper);

		foreach (['a view' => 21, 'a node of another application' => 99] as $case => $nodeRelId) {
			try {
				$service->createDetailPage(7, 'Case', $nodeRelId, null, null, null);
				$this->fail($case . ' was accepted.');
			} catch (BadRequestError $e) {
				$this->assertStringContainsString('is not a table of application 7', $e->getMessage());
			}
		}
	}

	public function testCreateFormPageStoresItsStepsAndBindsItToATableOfTheApplication(): void {
		$this->pageMapper->expects($this->once())->method('insertWithDefaultName')->willReturnCallback(static function (Page $page): Page {
			$page->id = 12;
			$page->setSlug('page_12');
			return $page;
		});
		$form = FormConfig::createFromInputArray(['steps' => [['title' => 'You', 'columns' => [32, 31]], ['columns' => [33]]], 'afterSubmit' => 'open']);

		$page = $this->service->createFormPage(7, 'Request', self::NODE_REL, $form, null, null, null);

		$this->assertSame([12, Page::TYPE_FORM, self::NODE_REL], [$page['id'], $page['pageType'], $page['nodeRelId']]);
		$this->assertSame([
			'steps' => [['title' => 'You', 'columns' => [32, 31]], ['title' => null, 'columns' => [33]]],
			'afterSubmit' => 'open',
			'confirmation' => null,
		], $page['form']);
	}

	public function testCreateFormPageRefusesAColumnOfAnotherTable(): void {
		$this->pageMapper->expects($this->never())->method('insertWithDefaultName');
		$form = FormConfig::createFromInputArray(['steps' => [['columns' => [31, 99]]]]);

		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage('not columns of its table: 99');
		$this->service->createFormPage(7, 'Request', self::NODE_REL, $form, null, null, null);
	}

	public function testCreateFormPageRefusesAFormThatLeavesOutAMandatoryColumn(): void {
		$this->pageMapper->expects($this->never())->method('insertWithDefaultName');

		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage('leaves out mandatory columns, so it could never be submitted: Column 33');
		$this->service->createFormPage(7, 'Request', self::NODE_REL, FormConfig::createFromInputArray(['steps' => [['columns' => [31, 32]]]]), null, null, null);
	}

	public function testCreateFormPageRefusesANodeThatIsNotATableOfTheApplication(): void {
		$this->pageMapper->expects($this->never())->method('insertWithDefaultName');

		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage('is not a table of application 7');
		$this->service->createFormPage(7, 'Request', 99, FormConfig::createFromInputArray(['steps' => [['columns' => [31]]]]), null, null, null);
	}

	public function testAFormPageChangesItsFormThroughUpdateAndHasNoWidgets(): void {
		$this->pages[12] = $this->page(12, Page::TYPE_FORM, 'request', 'Request');
		$this->pages[12]->setNodeRelId(self::NODE_REL);
		$this->pages[12]->setFormConfig(FormConfig::createFromInputArray(['steps' => [['columns' => [31]]]])->toJson());
		$this->pageMapper->method('raiseVersion')->willReturn(true);
		$this->pageMapper->method('findVersion')->willReturn(2);
		$this->widgetService->method('findByPageIds')->willReturn([]);

		$page = $this->service->update(7, 12, null, null, null, null, null, null, null, FormConfig::createFromInputArray(['steps' => [['columns' => [33, 31]]]]));
		$this->assertSame([33, 31], $page['form']['steps'][0]['columns']);

		try {
			$this->service->update(7, 12, null, null, null, null, [], 1);
			$this->fail('Widgets on a form page were accepted.');
		} catch (BadRequestError $e) {
			$this->assertStringContainsString('has no widgets', $e->getMessage());
		}
		try {
			$this->service->update(7, self::GRID_PAGE, null, null, null, null, null, null, null, FormConfig::createFromInputArray(['steps' => [['columns' => [31]]]]));
			$this->fail('A form on a grid page was accepted.');
		} catch (BadRequestError $e) {
			$this->assertStringContainsString('Only a form page has a form', $e->getMessage());
		}
	}

	public function testATableHasAtMostOneDetailPagePerApplication(): void {
		$this->pageMapper->method('hasDetailPageForNodeRel')->willReturn(true);
		$this->pageMapper->expects($this->never())->method('insertWithDefaultName');

		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage('already has a detail page');
		$this->service->createDetailPage(7, 'Case', self::NODE_REL, null, null, null);
	}

	public function testADetailPageIsFoundLikeAGridPage(): void {
		$this->pages[11] = $this->page(11, Page::TYPE_DETAIL, 'case', 'Case');
		$this->pages[11]->setNodeRelId(self::NODE_REL);
		$this->widgetService->method('findByPageIds')->willReturn([]);

		$page = $this->service->find(7, 11);

		$this->assertSame([Page::TYPE_DETAIL, self::NODE_REL], [$page['pageType'], $page['nodeRelId']]);
	}

	public function testAListPageIsFoundWithItsNodeAndListSettings(): void {
		$this->pages[12] = $this->page(12, Page::TYPE_LIST, 'cases', 'Cases');
		$this->pages[12]->setNodeRelId(self::NODE_REL);
		$this->pages[12]->setListSettingsList(['columns' => [5], 'sort' => [], 'quickFilters' => [], 'opensDetail' => true]);
		$this->widgetService->method('findByPageIds')->willReturn([]);

		$page = $this->service->find(7, 12);

		$this->assertSame([Page::TYPE_LIST, self::NODE_REL, [5]], [$page['pageType'], $page['nodeRelId'], $page['listSettings']['columns']]);
	}

	public function testADetailPageIsBoundAgainThroughUpdateAndOtherPagesAreRefused(): void {
		$this->pages[11] = $this->page(11, Page::TYPE_DETAIL, 'case', 'Case');
		$this->pageMapper->method('raiseVersion')->willReturn(true);
		$this->pageMapper->method('findVersion')->willReturn(5);
		$this->pageMapper->method('hasDetailPageForNodeRel')->willReturn(false);
		$this->pageMapper->expects($this->once())->method('update')->willReturnCallback(function (Page $page): Page {
			$this->assertSame(self::NODE_REL, $page->getNodeRelId());
			return $page;
		});
		$this->widgetService->method('findByPageIds')->willReturn([]);

		$this->assertSame(self::NODE_REL, $this->service->update(7, 11, null, null, null, null, null, null, self::NODE_REL)['nodeRelId']);

		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage('Only a detail, form or list page is bound to a table.');
		$this->service->update(7, self::GRID_PAGE, null, null, null, null, null, null, self::NODE_REL);
	}

	public function testADetailPageHoldsARowWidget(): void {
		$this->pages[11] = $this->page(11, Page::TYPE_DETAIL, 'case', 'Case');
		$this->pageMapper->method('raiseVersion')->willReturn(true);
		$this->pageMapper->method('findVersion')->willReturn(5);
		$synced = null;
		$this->widgetService->expects($this->once())->method('syncPage')->willReturnCallback(function (int $pageId, array $widgets) use (&$synced): array {
			$synced = $widgets;
			return [];
		});

		$this->service->update(7, 11, null, null, null, null, [self::widget(['type' => 'row', 'settings' => ['part' => 'metadata']])], 4);

		$this->assertSame(['row'], array_map(static fn (WidgetInput $w): string => $w->type, $synced));
	}

	public function testAListPageIsBoundAgainAndLosesTheSettingsOfItsOldNode(): void {
		$listPage = $this->page(12, Page::TYPE_LIST, 'cases', 'Cases');
		$listPage->setNodeRelId(99);
		$listPage->setListSettingsList(['columns' => [5], 'sort' => [], 'quickFilters' => [], 'opensDetail' => true]);
		$listPage->resetUpdatedFields();
		$this->pages[12] = $listPage;
		$this->pageMapper->method('raiseVersion')->willReturn(true);
		$this->pageMapper->method('findVersion')->willReturn(5);
		$this->pageMapper->expects($this->never())->method('hasDetailPageForNodeRel');
		$this->pageMapper->expects($this->once())->method('update')->willReturnArgument(0);
		$this->widgetService->method('findByPageIds')->willReturn([]);

		$page = $this->service->update(7, 12, null, null, null, null, null, null, self::NODE_REL);

		$this->assertSame([self::NODE_REL, null], [$page['nodeRelId'], $page['listSettings']]);

		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage('is not a table or view of application 7');
		$this->service->update(7, 12, null, null, null, null, null, null, 77);
	}

	public function testCreateInAnApplicationThatIsGoneIsNotFound(): void {
		$contextMapper = $this->createMock(ApplicationMapper::class);
		$contextMapper->method('lock')->willReturn(false);
		$this->pageMapper = $this->createMock(PageMapper::class);
		$this->pageMapper->expects($this->never())->method('insertWithDefaultName');
		$service = new PageService($contextMapper, $this->pageMapper, $this->pageContentMapper, $this->widgetService, new GridWidgetTypes($this->createMock(IL10N::class), $this->createMock(ISecureRandom::class)), $this->createMock(IDBConnection::class), $this->createMock(MenuItemMapper::class), $this->createMock(PermissionsService::class), $this->createMock(UserHelper::class), $this->createMock(IGroupManager::class), $this->createMock(ColumnMapper::class), $this->createMock(ShareService::class), $this->createMock(PageFilterService::class), $this->viewMapper);

		$this->expectException(NotFoundError::class);
		$service->createGridPage(7, 'Planning', null, null, null);
	}

	public static function writesOfAPage(): array {
		return [
			'update of the fields' => [static fn (PageService $service): array => $service->update(7, self::GRID_PAGE, 'Planning', null, null, null, null, null)],
			'update of the widgets' => [static fn (PageService $service): array => $service->update(7, self::GRID_PAGE, null, null, null, null, [self::widget()], 4)],
			'delete' => [static fn (PageService $service): array => $service->delete(7, self::GRID_PAGE)],
		];
	}

	#[DataProvider('writesOfAPage')]
	public function testAWriteToAPageOfAnApplicationThatIsGoneStopsAtTheApplicationLock(\Closure $write): void {
		$context = new Application();
		$context->id = 7;
		$context->setNodes([]);
		$contextMapper = $this->createMock(ApplicationMapper::class);
		$contextMapper->method('findById')->willReturn($context);
		$contextMapper->expects($this->once())->method('lock')->with(7)->willReturn(false);
		$this->pageMapper->expects($this->never())->method('raiseVersion');
		$this->pageMapper->expects($this->never())->method('update');
		$this->pageMapper->expects($this->never())->method('deleteByPageId');
		$this->widgetService->expects($this->never())->method($this->anything());
		$menuItemMapper = $this->createMock(MenuItemMapper::class);
		$menuItemMapper->expects($this->never())->method($this->anything());
		$service = new PageService($contextMapper, $this->pageMapper, $this->pageContentMapper, $this->widgetService, new GridWidgetTypes($this->createMock(IL10N::class), $this->createMock(ISecureRandom::class)), $this->createMock(IDBConnection::class), $menuItemMapper, $this->createMock(PermissionsService::class), $this->createMock(UserHelper::class), $this->createMock(IGroupManager::class), $this->createMock(ColumnMapper::class), $this->createMock(ShareService::class), $this->createMock(PageFilterService::class), $this->viewMapper);

		$this->expectException(NotFoundError::class);
		$this->expectExceptionMessage('Application 7 does not exist');
		$write($service);
	}

	public static function blankTitles(): array {
		return [
			'empty' => [''],
			'spaces' => ['   '],
			'no-break and zero width spaces' => ["\u{00A0}\u{200B}"],
			'too long' => [str_repeat('a', 201)],
		];
	}

	#[DataProvider('blankTitles')]
	public function testAGridPageNeedsATitle(string $title): void {
		$this->pageMapper->expects($this->never())->method('raiseVersion');
		try {
			$this->service->createGridPage(7, $title, null, null, null);
			$this->fail('A page was created without a title.');
		} catch (BadRequestError $e) {
			$this->assertStringContainsString('A page title needs 1 to 200 characters', $e->getMessage());
		}
		$this->expectException(BadRequestError::class);
		$this->service->update(7, self::GRID_PAGE, $title, null, null, null, null, null);
	}

	public function testTheStartPageCanLoseItsTitleAgain(): void {
		$this->pageMapper->method('raiseVersion')->willReturn(true);
		$this->widgetService->method('findByPageIds')->willReturn([]);
		$saved = [];
		$this->pageMapper->method('update')->willReturnCallback(static function (Page $page) use (&$saved): Page {
			$saved[] = $page->getTitle();
			return $page;
		});

		$this->service->update(7, self::START_PAGE, 'Start', null, null, null, null, null);
		$page = $this->service->update(7, self::START_PAGE, '', null, null, null, null, null);

		$this->assertSame(['Start', null], $saved);
		$this->assertNull($page['title']);
	}

	public function testUpdateSyncsWidgetsAndAnswersWithWhatWasStored(): void {
		$this->pageMapper->expects($this->once())->method('raiseVersion')->with(self::GRID_PAGE, 4)->willReturn(true);
		$this->pageMapper->method('findVersion')->willReturn(5);
		$stored = [['id' => 31, 'type' => 'text'], ['id' => 32, 'type' => 'data']];
		$synced = null;
		$this->widgetService->expects($this->once())->method('syncPage')->willReturnCallback(function (int $pageId, array $widgets) use (&$synced, $stored): array {
			$synced = $widgets;
			return $stored;
		});
		$this->widgetService->expects($this->never())->method('findByPageIds');

		$page = $this->service->update(7, self::GRID_PAGE, null, null, null, null, [
			self::widget(['id' => 31]),
			self::widget(['type' => 'data', 'settings' => [], 'source' => ['nodeRelId' => self::NODE_REL]]),
		], 4);

		$this->assertSame([[31, 'text', null], [null, 'data', self::NODE_REL]], array_map(static fn (WidgetInput $w): array => [$w->id, $w->type, $w->nodeRelId], $synced));
		$this->assertSame([$stored, 5], [$page['widgets'], $page['version']]);
	}

	public function testWidgetsCanSitInTheTabsOfATabsWidgetListedAfterThem(): void {
		$this->pageMapper->method('raiseVersion')->willReturn(true);
		$synced = null;
		$this->widgetService->expects($this->once())->method('syncPage')->willReturnCallback(function (int $pageId, array $widgets) use (&$synced): array {
			$synced = $widgets;
			return [];
		});

		$this->service->update(7, self::GRID_PAGE, null, null, null, null, [
			self::widget(['settings' => ['text' => 'In the second tab'], 'parentIndex' => 1, 'parentTab' => 'closed']),
			self::widget(['type' => 'tabs', 'settings' => ['tabs' => [['key' => 'open', 'title' => 'Open'], ['key' => 'closed', 'title' => " Closed\u{200B}"]]]]),
		], 4);

		$this->assertSame([[1, 'closed'], [null, null]], array_map(static fn (WidgetInput $w): array => [$w->parentIndex, $w->parentTab], $synced));
		$this->assertSame(['open', 'closed'], array_column($synced[1]->settings['tabs'], 'key'));
		$this->assertSame('Closed', $synced[1]->settings['tabs'][1]['title']);
	}

	public function testAPageReadFromTheApiCanBeSentBackAsItIs(): void {
		$this->pageMapper->method('raiseVersion')->willReturn(true);
		$synced = null;
		$this->widgetService->expects($this->once())->method('syncPage')->willReturnCallback(function (int $pageId, array $widgets) use (&$synced): array {
			$synced = $widgets;
			return [];
		});

		$this->service->update(7, self::GRID_PAGE, null, null, null, null, [
			self::widget(['id' => 31, 'settings' => ['text' => 'In a tab'], 'parentId' => 32, 'parentTab' => 'closed']),
			self::widget(['id' => 32, 'type' => 'tabs', 'settings' => ['tabs' => [['key' => 'open', 'title' => 'Open'], ['key' => 'closed', 'title' => 'Closed']]]]),
		], 4);

		$this->assertSame([[1, 'closed'], [null, null]], array_map(static fn (WidgetInput $w): array => [$w->parentIndex, $w->parentTab], $synced));
	}

	private function sourceColumn(int $id, int $tableId, string $type): Column {
		$column = new Column();
		$column->id = $id;
		$column->setTableId($tableId);
		$column->setType($type);
		return $column;
	}

	private static function stages(int $columnId): array {
		return self::widget(['type' => 'stages', 'gridWidth' => 12, 'gridHeight' => 2, 'source' => ['nodeRelId' => self::NODE_REL], 'settings' => ['column' => $columnId]]);
	}

	public function testAStagesWidgetOnASelectionColumnOfItsSourceIsSaved(): void {
		$this->pageMapper->method('raiseVersion')->willReturn(true);
		$this->columnMapper->method('find')->with(41)->willReturn($this->sourceColumn(41, 3, 'selection'));
		$this->widgetService->expects($this->once())->method('syncPage')->willReturn([]);

		$this->service->update(7, self::GRID_PAGE, null, null, null, null, [self::stages(41)], 4);
	}

	/**
	 * @dataProvider wrongStageColumns
	 */
	public function testAStagesWidgetRefusesAColumnThatIsNoSelectionOfItsSource(int $tableId, string $type, string $message): void {
		$this->columnMapper->method('find')->willReturn($this->sourceColumn(41, $tableId, $type));
		$this->widgetService->expects($this->never())->method('syncPage');
		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage($message);

		$this->service->update(7, self::GRID_PAGE, null, null, null, null, [self::stages(41)], 4);
	}

	public static function wrongStageColumns(): array {
		return [
			'a text column' => [3, 'text', 'stages.column must be a selection column'],
			'a selection column of another table' => [8, 'selection', 'stages.column is not a column of the source'],
		];
	}

	public function testAStagesWidgetRefusesAColumnThatDoesNotExist(): void {
		$this->columnMapper->method('find')->willThrowException(new DoesNotExistException('gone'));
		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage('is not a column of the source');

		$this->service->update(7, self::GRID_PAGE, null, null, null, null, [self::stages(41)], 4);
	}

	public function testAStagesWidgetOnAViewTakesItsColumnFromTheViewsTable(): void {
		$this->pageMapper->method('raiseVersion')->willReturn(true);
		$view = new View();
		$view->setTableId(3);
		$this->viewMapper->method('find')->with(9)->willReturn($view);
		$this->columnMapper->method('find')->willReturn($this->sourceColumn(41, 3, 'selection'));
		$this->widgetService->expects($this->once())->method('syncPage')->willReturn([]);
		$context = new Application();
		$context->id = 7;
		$context->setNodes([self::NODE_REL => ['id' => self::NODE_REL, 'node_id' => 9, 'node_type' => AppInfo::NODE_TYPE_VIEW, 'permissions' => 1]]);
		$contextMapper = $this->createMock(ApplicationMapper::class);
		$contextMapper->method('findById')->willReturn($context);
		$contextMapper->method('lock')->willReturn(true);
		$service = new PageService($contextMapper, $this->pageMapper, $this->pageContentMapper, $this->widgetService, new GridWidgetTypes($this->createMock(IL10N::class), $this->createMock(ISecureRandom::class)), $this->createMock(IDBConnection::class), $this->createMock(MenuItemMapper::class), $this->createMock(PermissionsService::class), $this->createMock(UserHelper::class), $this->createMock(IGroupManager::class), $this->columnMapper, $this->createMock(ShareService::class), $this->createMock(PageFilterService::class), $this->viewMapper);

		$service->update(7, self::GRID_PAGE, null, null, null, null, [self::stages(41)], 4);
	}

	public function testTheStartPageHoldsWidgets(): void {
		$this->pageMapper->method('raiseVersion')->willReturn(true);
		$this->widgetService->expects($this->once())->method('syncPage')->with(self::START_PAGE)->willReturn([]);

		$this->service->update(7, self::START_PAGE, null, null, null, null, [self::widget()], 4);
	}

	private static function link(string $kind, string $target): array {
		return self::widget(['type' => 'link', 'gridWidth' => 3, 'gridHeight' => 1, 'settings' => ['label' => 'Open', 'link' => ['kind' => $kind, 'target' => $target]]]);
	}

	public function testALinkToAPageOrTableOfTheApplicationIsSaved(): void {
		$this->pageMapper->method('raiseVersion')->willReturn(true);
		$this->pageMapper->method('findBySlug')->with(7, 'overview')->willReturn($this->pages[self::GRID_PAGE]);
		$this->widgetService->expects($this->once())->method('syncPage')->willReturn([]);

		$this->service->update(7, self::GRID_PAGE, null, null, null, null, [self::link('table', '3'), self::link('page', 'overview'), self::link('url', 'https://example.org')], 4);
	}

	public function testAnItemOfALinksWidgetOutsideTheApplicationIsRefused(): void {
		$this->pageMapper->method('findBySlug')->willThrowException(new DoesNotExistException('Page does not exist'));
		$this->widgetService->expects($this->never())->method('syncPage');
		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage('Widget 0 links to a table that is not part of this application');

		$this->service->update(7, self::GRID_PAGE, null, null, null, null, [self::widget(['type' => 'links', 'gridWidth' => 4, 'gridHeight' => 4, 'settings' => ['items' => [
			['label' => 'Tasks', 'link' => ['kind' => 'table', 'target' => '3']],
			['label' => 'Elsewhere', 'link' => ['kind' => 'table', 'target' => '99']],
		]]])], 4);
	}

	private static function brokenLink(string $kind, string $target): array {
		return self::widget(['type' => 'link', 'gridWidth' => 3, 'gridHeight' => 1, 'settings' => ['label' => 'Open', 'link' => ['kind' => $kind, 'target' => $target, 'broken' => true]]]);
	}

	public function testAPageWhoseLinkTargetWasDeletedCanStillBeSaved(): void {
		$this->pageMapper->method('raiseVersion')->willReturn(true);
		$this->pageMapper->method('findBySlug')->willThrowException(new DoesNotExistException('Page does not exist'));
		$synced = null;
		$this->widgetService->expects($this->once())->method('syncPage')->willReturnCallback(static function (int $pageId, array $inputs) use (&$synced): array {
			$synced = $inputs;
			return [];
		});

		$this->service->update(7, self::GRID_PAGE, null, null, null, null, [self::brokenLink('page', 'gone'), self::brokenLink('table', '99')], 4);

		$this->assertSame(['kind' => 'page', 'target' => 'gone', 'broken' => true], $synced[0]->settings['link']);
		$this->assertSame(['kind' => 'table', 'target' => '99', 'broken' => true], $synced[1]->settings['link']);
	}

	public function testABrokenLinkToAPageThatExistsAgainIsRepaired(): void {
		$this->pageMapper->method('raiseVersion')->willReturn(true);
		$this->pageMapper->method('findBySlug')->with(7, 'overview')->willReturn($this->pages[self::GRID_PAGE]);
		$synced = null;
		$this->widgetService->expects($this->once())->method('syncPage')->willReturnCallback(static function (int $pageId, array $inputs) use (&$synced): array {
			$synced = $inputs;
			return [];
		});

		$this->service->update(7, self::GRID_PAGE, null, null, null, null, [self::brokenLink('page', 'overview'), self::brokenLink('table', '3')], 4);

		$this->assertSame(['kind' => 'page', 'target' => 'overview'], $synced[0]->settings['link']);
		// a table id is per instance, so a broken table link stays broken even when the id is a table here
		$this->assertSame(['kind' => 'table', 'target' => '3', 'broken' => true], $synced[1]->settings['link']);
	}

	/**
	 * @dataProvider linksOutsideTheApplication
	 */
	public function testALinkOutsideTheApplicationIsRefused(string $kind, string $target): void {
		$this->pageMapper->method('findBySlug')->willThrowException(new DoesNotExistException('Page does not exist'));
		$this->widgetService->expects($this->never())->method('syncPage');
		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage('not part of this application');
		$this->service->update(7, self::GRID_PAGE, null, null, null, null, [self::link($kind, $target)], 4);
	}

	public static function linksOutsideTheApplication(): array {
		return [
			'another table' => ['table', '4'],
			'the table as a view' => ['view', '3'],
			'a page of another application' => ['page', 'elsewhere'],
		];
	}

	public function testASaveOfWidgetsNamesTheVersionItIsBasedOn(): void {
		$this->widgetService->expects($this->never())->method('syncPage');
		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage('names the version of the page');
		$this->service->update(7, self::GRID_PAGE, null, null, null, null, [self::widget()], null);
	}

	public function testASaveBasedOnAnOlderVersionIsAConflict(): void {
		$this->pageMapper->method('raiseVersion')->willReturn(false);
		$this->widgetService->expects($this->never())->method('syncPage');

		$this->expectException(ConflictError::class);
		$this->service->update(7, self::GRID_PAGE, null, null, null, null, [self::widget()], 3);
	}

	public function testASaveOfAPageDeletedInTheMeantimeIsNotFound(): void {
		$this->pageMapper->method('raiseVersion')->willReturnCallback(function (): bool {
			unset($this->pages[self::GRID_PAGE]);
			return false;
		});
		$this->widgetService->expects($this->never())->method('syncPage');

		$this->expectException(NotFoundError::class);
		$this->service->update(7, self::GRID_PAGE, null, null, null, null, [self::widget()], 4);
	}

	public function testAWidgetThatIsNotOnThePageIsRefusedByName(): void {
		$this->pageMapper->method('raiseVersion')->willReturn(true);
		$this->widgetService->method('syncPage')->willThrowException(new \InvalidArgumentException('Widget 31 is not on page 2'));

		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage('Widget 31 is not on page 2');
		$this->service->update(7, self::GRID_PAGE, null, null, null, null, [self::widget(['id' => 31])], 4);
	}

	public function testASaveAnswersWithTheVersionOfTheLockedRow(): void {
		$this->pageMapper->expects($this->once())->method('raiseVersion')->with(self::GRID_PAGE, null)->willReturn(true);
		$this->pageMapper->method('findVersion')->with(self::GRID_PAGE)->willReturn(9);
		$this->widgetService->method('findByPageIds')->willReturn([]);

		$this->assertSame(9, $this->service->update(7, self::GRID_PAGE, 'Planning', null, null, null, null, null)['version']);
	}

	public function testUpdateChangesThePageFields(): void {
		$this->pageMapper->method('raiseVersion')->willReturn(true);
		$this->widgetService->method('findByPageIds')->willReturn([]);
		$updated = null;
		$this->pageMapper->expects($this->once())->method('update')->willReturnCallback(static function (Page $page) use (&$updated): Page {
			$updated = [$page->getTitle(), $page->getSlug(), $page->getIcon(), $page->getDescription()];
			return $page;
		});

		$this->service->update(7, self::GRID_PAGE, 'Planning', 'overview', 'star', 'Next steps', null, null);

		$this->assertSame(['Planning', 'overview', 'star', 'Next steps'], $updated);
	}

	public function testTheSlugOfAPageCannotChange(): void {
		$this->pageMapper->expects($this->never())->method('raiseVersion');
		$this->pageMapper->expects($this->never())->method('update');

		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage('The slug of a page cannot be changed.');
		$this->service->update(7, self::GRID_PAGE, 'Planning', 'planning', null, null, null, null);
	}

	public function testAUniqueViolationWithoutARenameIsNotTakenForOne(): void {
		$this->pageMapper->method('raiseVersion')->willReturn(true);
		$this->widgetService->method('syncPage')->willThrowException(DbErrorStub::uniqueViolation());

		$this->expectException(DbErrorStub::class);
		$this->service->update(7, self::GRID_PAGE, null, null, null, null, [self::widget()], 4);
	}

	public static function refusedSlugs(): array {
		return [
			'upper case' => ['Planning', 'A slug has 1 to 200 lower case letters'],
			'reserved for automatic names' => ['page_5', 'The slug page_5 is reserved'],
		];
	}

	#[DataProvider('refusedSlugs')]
	public function testAnInvalidSlugIsRefused(string $slug, string $message): void {
		$this->pageMapper->expects($this->never())->method('insert');

		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage($message);
		$this->service->createGridPage(7, 'Planning', $slug, null, null);
	}

	public function testAPageKeepsItsOwnAutomaticName(): void {
		$this->pages[self::GRID_PAGE]->setSlug('page_2');
		$this->pageMapper->method('raiseVersion')->willReturn(true);
		$this->widgetService->method('findByPageIds')->willReturn([]);

		$this->assertSame('page_2', $this->service->update(7, self::GRID_PAGE, null, 'page_2', null, null, null, null)['slug']);
	}

	public function testAnUnknownIconIsRefused(): void {
		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage('The icon of a page must be the name of an icon.');
		$this->service->update(7, self::GRID_PAGE, null, null, 'no-such-icon', null, null, null);
	}

	public static function invalidWidgets(): array {
		return [
			'not an object' => [['x'], 'Widget 0 must be an object'],
			'unknown type' => [[self::widget(['type' => 'radar'])], 'Unknown widget type'],
			'row widget on a grid page' => [[self::widget(['type' => 'row', 'settings' => ['part' => 'fields']])], 'only fits on a detail page'],
			'source of another application' => [[self::widget(['type' => 'data', 'settings' => [], 'source' => ['nodeRelId' => 99]])], 'The source of widget 0'],
			'the same id twice' => [[self::widget(['id' => 31]), self::widget(['id' => 31])], 'Widget 1 has the id of another widget'],
			'too many' => [array_fill(0, 101, self::widget()), 'A page holds at most 100 widgets'],
			'tab without tabs widget' => [[self::widget(['parentTab' => 'open'])], 'names a tab but no tabs widget'],
			'parent not a tabs widget' => [[self::widget(), self::widget(['parentIndex' => 0, 'parentTab' => 'open'])], 'Widget 1 must sit in a tabs widget'],
			'parentIndex not a number' => [[self::widget(['parentIndex' => '0', 'parentTab' => 'open'])], 'parentIndex of widget 0 must be a number'],
			'parentIndex and parentId' => [[self::widget(['id' => 32, 'type' => 'tabs', 'settings' => ['tabs' => [['key' => 'open', 'title' => 'Open'], ['key' => 'closed', 'title' => 'Closed']]]]), self::widget(['parentIndex' => 0, 'parentId' => 32, 'parentTab' => 'open'])], 'not both'],
			'parentId not listed' => [[self::widget(['parentId' => 99, 'parentTab' => 'open'])], 'names a tabs widget that is not in the list'],
			'parentIndex past the list' => [[self::widget(['parentIndex' => 5, 'parentTab' => 'open'])], 'Widget 0 must sit in a tabs widget'],
			'tabs in tabs' => [[self::widget(['type' => 'tabs', 'settings' => ['tabs' => [['key' => 'open', 'title' => 'Open'], ['key' => 'closed', 'title' => 'Closed']]]]), self::widget(['type' => 'tabs', 'settings' => ['tabs' => [['key' => 'open', 'title' => 'Open'], ['key' => 'closed', 'title' => 'Closed']]], 'parentIndex' => 0, 'parentTab' => 'open'])], 'more than one level deep'],
			'unknown tab' => [[self::widget(['type' => 'tabs', 'settings' => ['tabs' => [['key' => 'open', 'title' => 'Open'], ['key' => 'closed', 'title' => 'Closed']]]]), self::widget(['parentIndex' => 0, 'parentTab' => 'archived'])], 'must name the key of one of the tabs'],
			'tab named by position' => [[self::widget(['type' => 'tabs', 'settings' => ['tabs' => [['key' => 'open', 'title' => 'Open'], ['key' => 'closed', 'title' => 'Closed']]]]), self::widget(['parentIndex' => 0, 'parentTab' => 1])], 'must be the key of a tab'],
			'tabs as text' => [[self::widget(['type' => 'tabs', 'settings' => ['tabs' => "Open\nClosed"]])], 'must be a list of tabs'],
			'no tabs' => [[self::widget(['type' => 'tabs', 'settings' => ['tabs' => []]])], 'needs at least one tab'],
			'blank tab title' => [[self::widget(['type' => 'tabs', 'settings' => ['tabs' => [['key' => 'a', 'title' => "\u{00A0}\u{200B}"]]]])], 'Tab 0 of widget setting tabs.tabs needs a title'],
			'the same key twice' => [[self::widget(['type' => 'tabs', 'settings' => ['tabs' => [['key' => 'a', 'title' => 'A'], ['key' => 'a', 'title' => 'B']]]])], 'Tab 1 of widget setting tabs.tabs has the key of another tab'],
			'a key with a space' => [[self::widget(['type' => 'tabs', 'settings' => ['tabs' => [['key' => 'a b', 'title' => 'A']]]])], 'needs a key of at most 32'],
			'too many tabs' => [[self::widget(['type' => 'tabs', 'settings' => ['tabs' => array_map(static fn (int $n): array => ['title' => 'Tab ' . $n], range(1, 21))]])], 'holds at most 20 tabs'],
		];
	}

	#[DataProvider('invalidWidgets')]
	public function testInvalidWidgetsAreRefusedBeforeAnyWrite(array $widgets, string $message): void {
		$this->pageMapper->expects($this->never())->method('raiseVersion');
		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage($message);
		$this->service->update(7, self::GRID_PAGE, null, null, null, null, $widgets, 4);
	}

	public function testDeleteRemovesAGridPageWithItsWidgets(): void {
		$this->pageMapper->expects($this->once())->method('raiseVersion')->with(self::GRID_PAGE, null)->willReturn(true);
		$this->widgetService->method('findByPageIds')->willReturn([self::GRID_PAGE => [['id' => 31]]]);
		$this->widgetService->expects($this->once())->method('deleteByPageIds')->with([self::GRID_PAGE]);
		$this->pageMapper->expects($this->once())->method('deleteByPageId')->with(self::GRID_PAGE);
		$this->pageFilterService->expects($this->once())->method('deleteForPages')->with([self::GRID_PAGE]);

		$this->assertSame([['id' => 31]], $this->service->delete(7, self::GRID_PAGE)['widgets']);
	}

	public function testDeletingAPageMarksTheLinksToItInTheSameApplicationBroken(): void {
		$this->pageMapper->method('raiseVersion')->willReturn(true);
		$this->pageMapper->method('getPageIdsForContext')->with(7)->willReturn([self::START_PAGE]);
		$this->widgetService->expects($this->once())->method('markLinksBroken')->with([self::START_PAGE], 'page', 'overview');

		$this->service->delete(7, self::GRID_PAGE);
	}

	public function testDeletingAPageDeletesItsLinkShares(): void {
		$this->pageMapper->method('raiseVersion')->willReturn(true);
		$this->shareService->expects($this->once())->method('deleteAllForPages')->with([self::GRID_PAGE]);

		$this->service->delete(7, self::GRID_PAGE);
	}

	public function testALinkShareStaysWhenThePageIsNotDeleted(): void {
		$this->pageMapper->method('raiseVersion')->willReturn(false);
		$this->shareService->expects($this->never())->method('deleteAllForPages');

		$this->expectException(NotFoundError::class);
		$this->service->delete(7, self::GRID_PAGE);
	}

	public function testTheStartPageCannotBeDeleted(): void {
		$this->pageMapper->expects($this->never())->method('deleteByPageId');
		$this->expectException(BadRequestError::class);
		$this->service->delete(7, self::START_PAGE);
	}

	public function testADeleteOfAPageDeletedInTheMeantimeIsNotFound(): void {
		$this->pageMapper->method('raiseVersion')->willReturn(false);
		$this->pageMapper->expects($this->never())->method('deleteByPageId');
		$this->expectException(NotFoundError::class);
		$this->service->delete(7, self::GRID_PAGE);
	}
}
