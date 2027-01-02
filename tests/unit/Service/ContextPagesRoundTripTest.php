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
use OCA\Tables\Db\ApplicationNodeRelation;
use OCA\Tables\Db\ApplicationNodeRelationMapper;
use OCA\Tables\Db\MenuItemMapper;
use OCA\Tables\Db\Page;
use OCA\Tables\Db\PageContentMapper;
use OCA\Tables\Db\PageMapper;
use OCA\Tables\Db\Table;
use OCA\Tables\Db\TableMapper;
use OCA\Tables\Db\View;
use OCA\Tables\Db\ViewMapper;
use OCA\Tables\Db\WidgetMapper;
use OCA\Tables\Helper\CircleHelper;
use OCA\Tables\Helper\GroupHelper;
use OCA\Tables\Helper\UserHelper;
use OCA\Tables\Model\MenuTarget;
use OCA\Tables\Model\TableScheme;
use OCA\Tables\Model\WidgetInput;
use OCA\Tables\Model\WidgetStyle;
use OCA\Tables\Service\ApplicationPreferencesService;
use OCA\Tables\Service\ApplicationService;
use OCA\Tables\Service\ApplicationSettingsService;
use OCA\Tables\Service\GridWidgetTypes;
use OCA\Tables\Service\MenuService;
use OCA\Tables\Service\PageFilterService;
use OCA\Tables\Service\PermissionsService;
use OCA\Tables\Service\ShareService;
use OCA\Tables\Service\Support\AuditLogServiceInterface;
use OCA\Tables\Service\TableService;
use OCA\Tables\Service\ViewService;
use OCA\Tables\Service\WidgetService;
use OCA\Tables\Tests\Unit\Database\DatabaseTestCase;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\MultipleObjectsReturnedException;
use OCP\IGroupManager;
use OCP\IL10N;
use OCP\INavigationManager;
use OCP\IURLGenerator;
use OCP\IUserManager;
use OCP\Security\ISecureRandom;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;

/**
 * Runs against the database: a grid page with widgets is exported and imported again,
 * and removing or deleting its parts cleans up the widget rows.
 */
class ContextPagesRoundTripTest extends DatabaseTestCase {
	private const OWNER = 'context-pages-round-trip-owner';

	private ApplicationService $service;
	private ApplicationMapper $contextMapper;
	private ApplicationNodeRelationMapper $nodeRelMapper;
	private PageMapper $pageMapper;
	private WidgetService $widgetService;
	private MenuService $menuService;
	private PermissionsService&MockObject $permissionsService;
	private ApplicationSettingsService&MockObject $settingsService;
	private LoggerInterface&MockObject $logger;
	private TableMapper&MockObject $tableMapper;
	private ViewMapper&MockObject $viewMapper;
	/** @var int[] */
	private array $contextIds = [];
	/** @var int[] tables whose test columns are removed afterwards */
	private array $sidebarTableIds = [];

	protected function setUp(): void {
		parent::setUp();
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnArgument(0);
		$userHelper = $this->createMock(UserHelper::class);
		$userHelper->method('getGroupIdsForUser')->willReturn([]);
		$this->contextMapper = new ApplicationMapper($this->connectionAdapter, $userHelper, $this->createMock(GroupHelper::class), $this->createMock(CircleHelper::class));
		$this->nodeRelMapper = new ApplicationNodeRelationMapper($this->connectionAdapter);
		$this->pageMapper = new PageMapper($this->connectionAdapter);
		$this->widgetService = new WidgetService(
			new WidgetMapper($this->connectionAdapter),
			new ApplicationNodeRelationMapper($this->connectionAdapter),
			$this->connectionAdapter,
			$this->createMock(\OCA\Tables\Service\WidgetColumnGuard::class),
		);
		$this->permissionsService = $this->createMock(PermissionsService::class);
		$this->tableMapper = $this->createMock(TableMapper::class);
		$this->viewMapper = $this->createMock(ViewMapper::class);
		$menuItemMapper = new MenuItemMapper($this->connectionAdapter);
		$this->menuService = new MenuService($this->contextMapper, new ApplicationNodeRelationMapper($this->connectionAdapter), $menuItemMapper, $this->permissionsService, $this->tableMapper, $this->viewMapper, $this->connectionAdapter, $l10n, $this->createMock(IGroupManager::class), $this->createMock(UserHelper::class), new \OCA\Tables\Db\PageMapper($this->connectionAdapter));
		$columnMapper = new \OCA\Tables\Db\ColumnMapper($this->connectionAdapter, $this->createMock(LoggerInterface::class));
		$this->service = new ApplicationService(
			$this->contextMapper,
			$this->nodeRelMapper,
			$this->pageMapper,
			new PageContentMapper($this->connectionAdapter),
			$this->logger = $this->createMock(LoggerInterface::class),
			$this->permissionsService,
			$this->createMock(IUserManager::class),
			$this->createMock(AuditLogServiceInterface::class),
			$this->connectionAdapter,
			$this->createMock(ShareService::class),
			false,
			$this->createMock(INavigationManager::class),
			$this->createMock(IURLGenerator::class),
			$this->tableMapper,
			$this->viewMapper,
			$this->widgetService,
			new GridWidgetTypes($l10n, $this->createMock(ISecureRandom::class), new \OCA\Tables\Service\WidgetFilterConverter(new ApplicationNodeRelationMapper($this->connectionAdapter), $columnMapper, $this->viewMapper)),
			$menuItemMapper,
			$this->menuService,
			$this->settingsService = $this->createMock(ApplicationSettingsService::class),
			$this->createMock(ApplicationPreferencesService::class),
			$this->createMock(PageFilterService::class),
			$columnMapper,
		);
	}

	protected function tearDown(): void {
		// every application of the test owner, also one an import left behind when it failed
		foreach ($this->contextMapper->findAll(self::OWNER) as $context) {
			$this->service->delete($context->getId(), self::OWNER);
		}
		foreach ($this->sidebarTableIds as $tableId) {
			$delete = $this->connection->getQueryBuilder();
			$delete->delete('tables_columns')->where($delete->expr()->eq('table_id', $delete->createNamedParameter($tableId)))->executeStatement();
		}
		parent::tearDown();
	}

	public function testExportedWidgetsAreImportedWithTheirNode(): void {
		[$context, $relation, $gridPageId] = $this->createContextWithGridPage();

		$exported = json_decode(json_encode(array_merge(
			$this->contextMapper->findById($context->getId(), self::OWNER)->jsonSerialize(),
			['pages' => $this->service->getPagesWithWidgets($this->contextMapper->findById($context->getId(), self::OWNER))],
		)), true);
		$exported['nodes'][$relation->getId()]['node_id'] = 4242;

		$imported = $this->service->importContext($exported, self::OWNER, [4242 => 4242], []);

		$importedContext = $this->contextMapper->findById($imported->getId(), self::OWNER);
		$importedRelationId = array_key_first($importedContext->getNodes());
		$importedPages = $this->service->getPagesWithWidgets($importedContext);
		$gridPages = array_values(array_filter($importedPages, static fn (array $page): bool => $page['page_type'] === Page::TYPE_GRID));
		$this->assertCount(1, $gridPages);
		$this->assertSame(['overview', 'Overview', 'star', 'At a glance'], [$gridPages[0]['slug'], $gridPages[0]['title'], $gridPages[0]['icon'], $gridPages[0]['description']]);
		$startPages = array_values(array_filter($importedPages, static fn (array $page): bool => $page['page_type'] === Page::TYPE_STARTPAGE));
		$this->assertSame('dashboard', $startPages[0]['slug']);

		$original = $this->service->getPagesWithWidgets($this->contextMapper->findById($context->getId(), self::OWNER))[$gridPageId]['widgets'];
		$withoutIds = static fn (array $widgets): array => array_map(static function (array $widget): array {
			unset($widget['id']);
			return $widget;
		}, $widgets);
		$expected = $withoutIds($original);
		$expected[1]['source'] = ['nodeRelId' => $importedRelationId];
		$expected[2]['source'] = ['nodeRelId' => $importedRelationId];
		$this->assertSame(['aggregate' => 'sum', 'field' => 'price', 'filter' => [[['columnId' => \OCA\Tables\Db\Column::TYPE_META_ID, 'operator' => 'is-greater-than', 'value' => '0']]], 'pageFilter' => 'follow'], $expected[2]['settings']);
		$this->assertNotSame($relation->getId(), $importedRelationId);
		$this->assertSame(json_encode($expected), json_encode($withoutIds($gridPages[0]['widgets'])));
		$this->assertSame(['background' => 'primary', 'border' => 'success'], $gridPages[0]['widgets'][0]['style']);
	}

	public function testAnExportedDetailPageIsImportedBoundToItsTable(): void {
		[$context, $relation] = $this->createContextWithGridPage();
		$this->contextIds[] = $context->getId();
		$detail = new Page();
		$detail->setContextId($context->getId());
		$detail->setPageType(Page::TYPE_DETAIL);
		$detail->setSlug('project');
		$detail->setTitle('Project');
		$detail->setNodeRelId($relation->getId());
		$this->pageMapper->insert($detail);

		$exported = json_decode(json_encode(array_merge(
			$this->contextMapper->findById($context->getId(), self::OWNER)->jsonSerialize(),
			['pages' => $this->service->getPagesWithWidgets($this->contextMapper->findById($context->getId(), self::OWNER))],
		)), true);
		$exported['nodes'][$relation->getId()]['node_id'] = 4242;

		$imported = $this->service->importContext($exported, self::OWNER, [4242 => 4242], []);
		$this->contextIds[] = $imported->getId();

		$importedContext = $this->contextMapper->findById($imported->getId(), self::OWNER);
		$detailPages = array_values(array_filter($importedContext->getPages(), static fn (array $page): bool => $page['page_type'] === Page::TYPE_DETAIL));
		$this->assertCount(1, $detailPages);
		$this->assertSame(['project', 'Project', array_key_first($importedContext->getNodes())], [$detailPages[0]['slug'], $detailPages[0]['title'], $detailPages[0]['node_rel_id']]);
	}

	public function testAUserMigrationKeepsTheSidebarOfADetailPageOnTheColumnsOfTheImport(): void {
		[$context, $relation] = $this->createContextWithGridPage();
		$detail = new Page();
		$detail->setContextId($context->getId());
		$detail->setPageType(Page::TYPE_DETAIL);
		$detail->setSlug('project');
		$detail->setTitle('Project');
		$detail->setNodeRelId($relation->getId());
		$detail->setSidebarList([['tab' => 'relations', 'visible' => true, 'columnIds' => [43, 41]], ['tab' => 'files', 'visible' => true, 'columnIds' => []], ['tab' => 'activity', 'visible' => false, 'columnIds' => []]]);
		$this->pageMapper->insert($detail);

		$exported = json_decode(json_encode(array_merge(
			$this->contextMapper->findById($context->getId(), self::OWNER)->jsonSerialize(),
			['pages' => $this->service->getPagesWithWidgets($this->contextMapper->findById($context->getId(), self::OWNER))],
		)), true);
		$exported['nodes'][$relation->getId()]['node_id'] = 4242;

		$imported = $this->service->importContext($exported, self::OWNER, [4242 => 4242], [], [], [41 => 51]);

		$importedDetail = array_values(array_filter($this->contextMapper->findById($imported->getId(), self::OWNER)->getPages(), static fn (array $page): bool => $page['page_type'] === Page::TYPE_DETAIL))[0];
		$this->assertSame([['tab' => 'relations', 'visible' => true, 'columnIds' => [51]], ['tab' => 'files', 'visible' => true, 'columnIds' => []], ['tab' => 'activity', 'visible' => false, 'columnIds' => []]], $this->pageMapper->findById((int)$importedDetail['id'])->getSidebarList());
	}

	public function testAUserMigrationKeepsFormPagesTheSettingsPageAndTheListSettings(): void {
		[$context, $relation] = $this->createContextWithGridPage();
		$form = new Page();
		$form->setContextId($context->getId());
		$form->setPageType(Page::TYPE_FORM);
		$form->setSlug('intake');
		$form->setTitle('Intake');
		$form->setNodeRelId($relation->getId());
		$form->setFormConfig(\OCA\Tables\Model\FormConfig::createFromInputArray(['steps' => [['title' => 'You', 'columns' => [41, 42]], ['title' => 'Gone', 'columns' => [43]]], 'afterSubmit' => 'open'])->toJson());
		$this->pageMapper->insert($form);
		$settings = new Page();
		$settings->setContextId($context->getId());
		$settings->setPageType(Page::TYPE_SETTINGS);
		$settings->setSlug('setup');
		$settings->setTitle('Setup');
		$this->pageMapper->insert($settings);
		$list = new Page();
		$list->setContextId($context->getId());
		$list->setPageType(Page::TYPE_LIST);
		$list->setSlug('cases');
		$list->setTitle('Cases');
		$list->setNodeRelId($relation->getId());
		$list->setListSettingsList(['columns' => [41, 43, 42], 'sort' => [['columnId' => 43, 'mode' => 'ASC'], ['columnId' => 42, 'mode' => 'DESC']], 'quickFilters' => [41], 'opensDetail' => false]);
		$this->pageMapper->insert($list);

		$exported = json_decode(json_encode(array_merge(
			$this->contextMapper->findById($context->getId(), self::OWNER)->jsonSerialize(),
			['pages' => $this->service->getPagesWithWidgets($this->contextMapper->findById($context->getId(), self::OWNER))],
		)), true);
		$exported['nodes'][$relation->getId()]['node_id'] = 4242;

		$imported = $this->service->importContext($exported, self::OWNER, [4242 => 4242], [], [], [41 => 51, 42 => 52]);

		$importedContext = $this->contextMapper->findById($imported->getId(), self::OWNER);
		$importedRelationId = array_key_first($importedContext->getNodes());
		$byType = [];
		foreach ($importedContext->getPages() as $pageId => $page) {
			$byType[$page['page_type']] = $this->pageMapper->findById((int)$pageId);
		}
		$this->assertSame(['intake', 'Intake', $importedRelationId], [$byType[Page::TYPE_FORM]->getSlug(), $byType[Page::TYPE_FORM]->getTitle(), $byType[Page::TYPE_FORM]->getNodeRelId()]);
		$this->assertSame(['steps' => [['title' => 'You', 'columns' => [51, 52]]], 'afterSubmit' => 'open', 'confirmation' => null], json_decode((string)$byType[Page::TYPE_FORM]->getFormConfig(), true));
		$this->assertSame(['setup', 'Setup'], [$byType[Page::TYPE_SETTINGS]->getSlug(), $byType[Page::TYPE_SETTINGS]->getTitle()]);
		$this->assertSame($importedRelationId, $byType[Page::TYPE_LIST]->getNodeRelId());
		$this->assertSame(['columns' => [51, 52], 'sort' => [['columnId' => 52, 'mode' => 'DESC']], 'quickFilters' => [51], 'opensDetail' => false], $byType[Page::TYPE_LIST]->getListSettingsList());
	}

	public function testAUserMigrationKeepsTheGroupsOfItsPagesAndAMissingGroupKeepsAPageHidden(): void {
		$this->permissionsService->method('canManageContext')->willReturn(true);
		[$context, $relation, $gridPageId] = $this->createContextWithGridPage();
		$this->limitPage($gridPageId, ['casework', 'group-of-another-instance']);
		$this->limitPage($this->insertGridPage($context->getId(), 'closed', 'Closed')->getId(), []);
		$this->insertGridPage($context->getId(), 'open', 'Open');

		$contexts = array_values(array_filter($this->service->findAll(self::OWNER), static fn (Application $found): bool => $found->getId() === $context->getId()));
		$this->service->addWidgetsToPages($contexts);
		$exported = json_decode(json_encode($contexts[0]->jsonSerialize()), true);
		$exported['nodes'][$relation->getId()]['node_id'] = 4242;

		$imported = $this->service->importContext($exported, self::OWNER, [4242 => 4242], []);

		$this->assertSame(
			['closed' => [], 'open' => null, 'overview' => ['casework', 'group-of-another-instance']],
			$this->groupsBySlug($imported->getId(), ['closed', 'open', 'overview']),
		);
	}

	public function testASchemeCarriesTheGroupsOfItsPagesAndOneWithoutGroupsKeepsThem(): void {
		$this->permissionsService->method('canManageContext')->willReturn(true);
		$context = $this->service->create('Projects', 'tables', '', [], self::OWNER, AppInfo::OWNER_TYPE_USER);
		$staff = $this->insertGridPage($context->getId(), 'staff', 'Staff')->getId();
		$this->limitPage($staff, ['hr']);
		$kept = $this->insertGridPage($context->getId(), 'kept', 'Kept')->getId();
		$this->limitPage($kept, ['board']);

		$scheme = $this->service->getScheme($context->getId(), self::OWNER)->jsonSerialize();
		$pages = json_decode(json_encode(array_values($scheme['pages'])), true);
		$this->assertSame(['hr'], array_column($pages, 'groups', 'slug')['staff'] ?? null, 'the scheme export carries the groups of a page');

		$this->limitPage($staff, null);
		foreach ($pages as $index => $page) {
			if ($page['slug'] === 'kept') {
				unset($pages[$index]['groups']);
			}
		}
		$pages[] = ['page_type' => Page::TYPE_GRID, 'slug' => 'board_only', 'title' => 'Board only', 'groups' => ['group-of-another-instance'], 'widgets' => []];
		$this->service->importScheme($context->getId(), 'Projects', 'tables', '', [], ['addTables' => [], 'modifyTables' => []], self::OWNER, null, $pages);

		$this->assertSame(
			['board_only' => ['group-of-another-instance'], 'kept' => ['board'], 'staff' => ['hr']],
			$this->groupsBySlug($context->getId(), ['board_only', 'kept', 'staff']),
		);
	}

	/**
	 * @param list<string>|null $groups
	 */
	private function limitPage(int $pageId, ?array $groups): void {
		$page = $this->pageMapper->findById($pageId);
		$page->resetUpdatedFields();
		$page->setGroupsList($groups);
		$this->pageMapper->update($page);
	}

	/**
	 * @param list<string> $slugs
	 * @return array<string, list<string>|null> the stored groups of the pages with these slugs, by slug
	 */
	private function groupsBySlug(int $contextId, array $slugs): array {
		$groups = [];
		foreach (array_keys($this->contextMapper->findById($contextId, self::OWNER)->getPages() ?? []) as $pageId) {
			$page = $this->pageMapper->findById((int)$pageId);
			if (in_array($page->getSlug(), $slugs, true)) {
				$groups[(string)$page->getSlug()] = $page->getGroupsList();
			}
		}
		ksort($groups);
		return $groups;
	}

	/**
	 * An application as an account export writes it, with the given settings.
	 *
	 * @return array<string, mixed>
	 */
	private function exportedWithSettings(array $settings): array {
		$context = $this->service->create('Projects', 'tables', '', [], self::OWNER, AppInfo::OWNER_TYPE_USER);
		return json_decode(json_encode(array_merge(
			$this->contextMapper->findById($context->getId(), self::OWNER)->jsonSerialize(),
			['pages' => $this->service->getPagesWithWidgets($this->contextMapper->findById($context->getId(), self::OWNER)), 'settings' => $settings],
		)), true);
	}

	public function testAUserMigrationRestoresTheSettingsOnTheNewApplication(): void {
		$settings = ['schema' => ['type' => 'object', 'properties' => ['city' => ['type' => 'string']]], 'values' => ['city' => 'Utrecht']];
		$exported = $this->exportedWithSettings($settings);
		$restoredOn = null;
		$this->settingsService->expects($this->once())->method('restore')->willReturnCallback(function (int $contextId, mixed $restored, string $userId) use (&$restoredOn, $settings): void {
			$this->assertSame([$settings, self::OWNER], [$restored, $userId]);
			$restoredOn = $contextId;
		});

		$imported = $this->service->importContext($exported, self::OWNER, [], [], [], []);

		$this->assertNotSame($exported['id'], $imported->getId());
		$this->assertSame($imported->getId(), $restoredOn);
	}

	public function testAUserMigrationWithSettingsThatDoNotFitStillCreatesTheApplicationAndLogsThem(): void {
		$exported = $this->exportedWithSettings(['schema' => ['type' => 'object'], 'values' => ['city' => 'Utrecht']]);
		$this->settingsService->method('restore')->willThrowException(new \OCA\Tables\Errors\BadRequestError('The values do not match the schema'));
		$this->logger->expects($this->once())->method('warning')->with($this->stringContains('The values do not match the schema'));

		$imported = $this->service->importContext($exported, self::OWNER, [], [], [], []);

		$this->assertSame('Projects', $this->contextMapper->findById($imported->getId(), self::OWNER)->getName());
	}

	public function testAStartPageExportedWithoutWidgetsIsFilledOnImportAndOneWithAnEmptyListIsNot(): void {
		[$context, $relation] = $this->createContextWithGridPage();
		$exported = json_decode(json_encode(array_merge(
			$this->contextMapper->findById($context->getId(), self::OWNER)->jsonSerialize(),
			['pages' => $this->service->getPagesWithWidgets($this->contextMapper->findById($context->getId(), self::OWNER))],
		)), true);
		$exported['nodes'][$relation->getId()]['node_id'] = 4244;
		$startPageKey = array_key_first(array_filter($exported['pages'], static fn (array $page): bool => $page['page_type'] === Page::TYPE_STARTPAGE));

		$older = $exported;
		unset($older['pages'][$startPageKey]['widgets']);
		$withoutWidgets = $exported;
		$withoutWidgets['pages'][$startPageKey]['widgets'] = [];

		$startPageWidgets = function (array $export, int $tableId): array {
			$imported = $this->service->importContext($export, self::OWNER, [4244 => $tableId], []);
			$importedContext = $this->contextMapper->findById($imported->getId(), self::OWNER);
			$pages = array_values(array_filter($this->service->getPagesWithWidgets($importedContext), static fn (array $page): bool => $page['page_type'] === Page::TYPE_STARTPAGE));
			return array_map(static fn (array $widget): array => [$widget['type'], $widget['source']['nodeRelId'] ?? null], $pages[0]['widgets']);
		};

		$this->assertSame([['tables', null]], $startPageWidgets($older, 4244));
		$this->assertSame([], $startPageWidgets($withoutWidgets, 4245));
	}

	public function testWidgetsInTabsComeAlongInTheirTabsWidgetAndOrphansStayOnThePage(): void {
		[$context, $relation, $gridPageId] = $this->createContextWithGridPage();
		$this->widgetService->insertAll($gridPageId, [
			new WidgetInput(null, 'tabs', null, null, null, 0, 7, 12, 8, ['tabs' => [['key' => 'open', 'title' => 'Open'], ['key' => 'closed', 'title' => 'Closed']]], null),
			new WidgetInput(null, 'text', null, null, null, 0, 0, 6, 2, ['text' => 'Closed ones'], null, 0, 'closed'),
		]);
		$exported = json_decode(json_encode(array_merge(
			$this->contextMapper->findById($context->getId(), self::OWNER)->jsonSerialize(),
			['pages' => $this->service->getPagesWithWidgets($this->contextMapper->findById($context->getId(), self::OWNER))],
		)), true);
		$exported['nodes'][$relation->getId()]['node_id'] = 4246;
		// A widget whose tabs widget did not come along, listed first so the positions of the others shift
		array_unshift($exported['pages'][$gridPageId]['widgets'], ['type' => 'text', 'gridX' => 0, 'gridY' => 0, 'gridWidth' => 6, 'gridHeight' => 2, 'settings' => ['text' => 'Orphan'], 'parentId' => 999999, 'parentTab' => 'open']);

		$imported = $this->service->importContext($exported, self::OWNER, [4246 => 4246], []);
		$this->assertNotNull($imported);

		$pages = $this->service->getPagesWithWidgets($this->contextMapper->findById($imported->getId(), self::OWNER));
		$grid = array_values(array_filter($pages, static fn (array $page): bool => $page['page_type'] === Page::TYPE_GRID))[0];
		$importedTabs = array_values(array_filter($grid['widgets'], static fn (array $widget): bool => $widget['type'] === 'tabs'))[0];
		$texts = array_map(static fn (array $widget): array => [$widget['settings']['text'], $widget['parentId'], $widget['parentTab']], array_filter($grid['widgets'], static fn (array $widget): bool => $widget['type'] === 'text'));
		usort($texts, static fn (array $a, array $b): int => strcmp($a[0], $b[0]));
		$this->assertSame([['Closed ones', $importedTabs['id'], 'closed'], ['Orphan', null, null]], $texts);
		$this->assertSame(['open', 'closed'], array_column($importedTabs['settings']['tabs'], 'key'));
	}

	public function testWidgetsInAContainerComeAlongInTheirContainerAndOrphansStayOnThePage(): void {
		[$context, $relation, $gridPageId] = $this->createContextWithGridPage();
		$this->widgetService->insertAll($gridPageId, [
			new WidgetInput(null, 'container', null, null, null, 0, 7, 12, 8, ['border' => 'none'], null),
			new WidgetInput(null, 'text', null, null, null, 0, 0, 6, 2, ['text' => 'Grouped'], null, 0),
		]);
		$exported = json_decode(json_encode(array_merge(
			$this->contextMapper->findById($context->getId(), self::OWNER)->jsonSerialize(),
			['pages' => $this->service->getPagesWithWidgets($this->contextMapper->findById($context->getId(), self::OWNER))],
		)), true);
		$exported['nodes'][$relation->getId()]['node_id'] = 4247;
		// A widget whose container did not come along, listed first so the positions of the others shift
		array_unshift($exported['pages'][$gridPageId]['widgets'], ['type' => 'text', 'gridX' => 0, 'gridY' => 0, 'gridWidth' => 6, 'gridHeight' => 2, 'settings' => ['text' => 'Orphan'], 'parentId' => 999999]);

		$imported = $this->service->importContext($exported, self::OWNER, [4247 => 4247], []);
		$this->assertNotNull($imported);

		$pages = $this->service->getPagesWithWidgets($this->contextMapper->findById($imported->getId(), self::OWNER));
		$grid = array_values(array_filter($pages, static fn (array $page): bool => $page['page_type'] === Page::TYPE_GRID))[0];
		$containers = array_values(array_filter($grid['widgets'], static fn (array $widget): bool => $widget['type'] === 'container'));
		$texts = array_map(static fn (array $widget): array => [$widget['settings']['text'], $widget['parentId'], $widget['parentTab']], array_filter($grid['widgets'], static fn (array $widget): bool => $widget['type'] === 'text'));
		usort($texts, static fn (array $a, array $b): int => strcmp($a[0], $b[0]));
		$this->assertCount(1, $containers);
		$this->assertSame([['Grouped', $containers[0]['id'], null], ['Orphan', null, null]], $texts);
		$this->assertSame('none', $containers[0]['settings']['border']);
	}

	public function testAnUnknownIconIsDroppedOnImport(): void {
		[$context, $relation, $gridPageId] = $this->createContextWithGridPage();
		$exported = json_decode(json_encode(array_merge(
			$this->contextMapper->findById($context->getId(), self::OWNER)->jsonSerialize(),
			['pages' => $this->service->getPagesWithWidgets($this->contextMapper->findById($context->getId(), self::OWNER))],
		)), true);
		$exported['nodes'][$relation->getId()]['node_id'] = 4243;
		$exported['pages'][$gridPageId]['icon'] = 'no-such-icon';
		$exported['pages'][$gridPageId]['widgets'][0]['icon'] = '../star';

		$imported = $this->service->importContext($exported, self::OWNER, [4243 => 4243], []);

		$importedPages = $this->service->getPagesWithWidgets($this->contextMapper->findById($imported->getId(), self::OWNER));
		$gridPages = array_values(array_filter($importedPages, static fn (array $page): bool => $page['page_type'] === Page::TYPE_GRID));
		$this->assertNull($gridPages[0]['icon']);
		$this->assertNull($gridPages[0]['widgets'][0]['icon']);
		$this->assertSame('Where to start', $gridPages[0]['widgets'][0]['description']);
	}

	public function testRemovingTheNodeKeepsTheWidgetAndDeletingTheContextRemovesIt(): void {
		[$context, $relation, $gridPageId] = $this->createContextWithGridPage();

		$this->service->removeNodeFromContextAndPages($relation->getId());

		$widgets = $this->widgetService->findByPageIds([$gridPageId])[$gridPageId];
		$this->assertCount(3, $widgets);
		$this->assertNull($widgets[1]['source']);
		$this->assertSame('data', $widgets[1]['type']);
		$this->assertNull($widgets[2]['source']);

		$this->service->delete($context->getId(), self::OWNER);

		$this->assertSame([], $this->widgetService->findByPageIds([$gridPageId]));
		$this->assertSame([], $this->pageMapper->getPageIdsForContext($context->getId()));
	}

	public function testTheVersionOfAPageIsReadAfterEveryRaise(): void {
		[, , $gridPageId] = $this->createContextWithGridPage();
		$initial = $this->pageMapper->findById($gridPageId)->getVersion();

		$this->assertTrue($this->pageMapper->raiseVersion($gridPageId, null));
		$this->assertTrue($this->pageMapper->raiseVersion($gridPageId, null));

		$this->assertSame($initial + 2, $this->pageMapper->findVersion($gridPageId));
	}

	public function testAnApplicationOfTwoTablesAndAViewIsImportedWithEachNodeOnItsOwnTarget(): void {
		$this->permissionsService->method('canManageNodeById')->willReturn(true);
		$node = static fn (int $id, int $type): array => ['id' => $id, 'type' => $type, 'permissions' => AppInfo::PERMISSION_READ];
		$context = $this->service->create('Two tables', 'tables', '', [
			$node(4151, AppInfo::NODE_TYPE_TABLE),
			$node(4152, AppInfo::NODE_TYPE_TABLE),
			$node(4153, AppInfo::NODE_TYPE_VIEW),
		], self::OWNER, AppInfo::OWNER_TYPE_USER);
		$stored = $this->contextMapper->findById($context->getId(), self::OWNER);
		$relationIds = array_column($stored->getNodes(), 'id', 'node_id');
		$page = new Page();
		$page->setContextId($context->getId());
		$page->setPageType(Page::TYPE_GRID);
		$page->setSlug('overview');
		$page = $this->pageMapper->insert($page);
		foreach ([4151, 4152, 4153] as $y => $nodeId) {
			$this->widgetService->insertAll($page->getId(), [new WidgetInput(null, 'data', 'Node ' . $nodeId, null, null, 0, $y * 5, 12, 5, [], $relationIds[$nodeId])]);
		}
		$stored = $this->contextMapper->findById($context->getId(), self::OWNER);
		$exported = json_decode(json_encode(array_merge($stored->jsonSerialize(), ['pages' => $this->service->getPagesWithWidgets($stored)])), true);

		$imported = $this->service->importContext($exported, self::OWNER, [4151 => 5151, 4152 => 5152], [4153 => 5153]);

		$importedContext = $this->contextMapper->findById($imported->getId(), self::OWNER);
		$nodes = array_values($importedContext->getNodes());
		$this->assertSame(
			[[5151, AppInfo::NODE_TYPE_TABLE], [5152, AppInfo::NODE_TYPE_TABLE], [5153, AppInfo::NODE_TYPE_VIEW]],
			array_map(static fn (array $node): array => [$node['node_id'], $node['node_type']], $nodes),
		);
		$importedRelationIds = array_column($nodes, 'id', 'node_id');
		$startPage = array_values(array_filter($importedContext->getPages(), static fn (array $page): bool => $page['page_type'] === Page::TYPE_STARTPAGE))[0];
		$this->assertEqualsCanonicalizing(array_values($importedRelationIds), array_column($startPage['content'], 'node_rel_id'));
		$gridPage = array_values(array_filter($this->service->getPagesWithWidgets($importedContext), static fn (array $page): bool => $page['page_type'] === Page::TYPE_GRID))[0];
		$this->assertSame(
			['Node 4151' => $importedRelationIds[5151], 'Node 4152' => $importedRelationIds[5152], 'Node 4153' => $importedRelationIds[5153]],
			array_combine(array_column($gridPage['widgets'], 'title'), array_map(static fn (array $widget): ?int => $widget['source']['nodeRelId'] ?? null, $gridPage['widgets'])),
		);
	}

	/**
	 * @return array{0: Application, 1: ApplicationNodeRelation, 2: int}
	 */
	private function createContextWithGridPage(): array {
		$context = $this->service->create('Projects', 'tables', '', [], self::OWNER, AppInfo::OWNER_TYPE_USER);
		$relation = $this->service->addNodeToContext($context, 4141, AppInfo::NODE_TYPE_TABLE, AppInfo::PERMISSION_READ);
		$this->service->addNodeRelToPage($relation);

		$page = new Page();
		$page->setContextId($context->getId());
		$page->setPageType(Page::TYPE_GRID);
		$page->setSlug('overview');
		$page->setTitle('Overview');
		$page->setIcon('star');
		$page->setDescription('At a glance');
		$page = $this->pageMapper->insert($page);

		$this->widgetService->insertAll($page->getId(), [
			new WidgetInput(null, 'header', 'Welcome', 'home', 'Where to start', 0, 0, 12, 2, ['heading' => 'Projects', 'subheading' => '', 'textAlign' => 'center', 'color' => 'success', 'linkLabel' => '', 'linkUrl' => '', 'backgroundImage' => ''], null, style: WidgetStyle::createFromInputArray(['background' => 'primary', 'border' => 'success'])),
			new WidgetInput(null, 'data', null, null, null, 0, 2, 12, 5, ['pageSize' => '50', 'titleField' => ''], $relation->getId()),
			new WidgetInput(null, 'stat', 'Open', null, null, 0, 7, 3, 2, ['aggregate' => 'sum', 'field' => 'price', 'filter' => [[['columnId' => \OCA\Tables\Db\Column::TYPE_META_ID, 'operator' => 'is-greater-than', 'value' => '0']]], 'pageFilter' => 'follow'], $relation->getId()),
		]);

		return [$context, $relation, $page->getId()];
	}

	public function testASchemeCarriesPagesWithWidgetsOnTheirTablesAndViewsByUuid(): void {
		$this->permissionsService->method('canManageNodeById')->willReturnCallback(static fn (int $type, int $id): bool => $id !== 5199);
		$this->permissionsService->method('canManageContext')->willReturn(true);
		$this->tableMapper->method('findMany')->willReturnCallback(static fn (array $ids): array => array_combine($ids, array_map(static fn (): Table => new Table(), $ids)));
		$node = static fn (int $id, int $type): array => ['id' => $id, 'type' => $type, 'permissions' => AppInfo::PERMISSION_READ | AppInfo::PERMISSION_MANAGE];
		$source = $this->service->create('Source', 'tables', '', [$node(4181, AppInfo::NODE_TYPE_TABLE), $node(4182, AppInfo::NODE_TYPE_VIEW)], self::OWNER, AppInfo::OWNER_TYPE_USER);
		$this->contextIds[] = $source->getId();
		$relationIds = array_column($this->contextMapper->findById($source->getId(), self::OWNER)->getNodes(), 'id', 'node_id');
		$overview = $this->insertGridPage($source->getId(), 'overview', 'Overview');
		$this->widgetService->insertAll($overview->getId(), [
			new WidgetInput(null, 'header', null, null, null, 0, 0, 12, 2, ['heading' => 'Source'], null),
			new WidgetInput(null, 'data', 'Tasks', null, null, 0, 2, 12, 5, [], $relationIds[4181]),
			new WidgetInput(null, 'data', 'Open tasks', null, null, 0, 7, 12, 5, [], $relationIds[4182]),
			new WidgetInput(null, 'links', null, null, null, 0, 22, 4, 4, ['heading' => '', 'items' => [
				['label' => 'Tasks', 'link' => ['kind' => 'table', 'target' => '4181']],
				['label' => 'Open tasks', 'link' => ['kind' => 'view', 'target' => '4182']],
				['label' => 'Site', 'link' => ['kind' => 'url', 'target' => 'https://example.org']],
				['label' => 'Elsewhere', 'link' => ['kind' => 'table', 'target' => '4999']],
			]], null),
		]);
		$notes = $this->insertGridPage($source->getId(), null, 'Notes');
		$this->menuService->create($source->getId(), 'Notes', null, null, MenuTarget::fromArray(['pageId' => $notes->getId()]), self::OWNER);
		$task = new Page();
		$task->setContextId($source->getId());
		$task->setPageType(Page::TYPE_DETAIL);
		$task->setSlug('task');
		$task->setTitle('Task');
		$task->setNodeRelId($relationIds[4181]);
		$this->pageMapper->insert($task);
		$cases = new Page();
		$cases->setContextId($source->getId());
		$cases->setPageType(Page::TYPE_LIST);
		$cases->setSlug('cases');
		$cases->setTitle('Cases');
		$cases->setNodeRelId($relationIds[4182]);
		$cases->setListSettingsList(['columns' => [41], 'sort' => [], 'quickFilters' => [], 'opensDetail' => true]);
		$this->pageMapper->insert($cases);

		$tableService = $this->createMock(TableService::class);
		$tableService->method('find')->willReturnCallback(static fn (int $id): Table => self::withUuid(new Table(), $id, sprintf('00000001-0000-4000-8000-%012d', $id)));
		$tableService->method('getScheme')->willReturn($this->createMock(TableScheme::class));
		$tableService->method('findAll')->willReturn([self::withUuid(new Table(), 5181, '00000001-0000-4000-8000-000000004181')]);
		$tableService->method('compareTableSchemeChanges')->willReturn(['hasChanges' => false]);
		$viewService = $this->createMock(ViewService::class);
		$viewService->method('find')->willReturnCallback(static function (int $id): View {
			$view = self::withUuid(new View(), $id, sprintf('00000002-0000-4000-8000-%012d', $id));
			$view->setTableId(4181);
			return $view;
		});
		$scheme = $this->withServices([TableService::class => $tableService, ViewService::class => $viewService], fn (): array => json_decode(json_encode($this->service->getScheme($source->getId(), self::OWNER)), true));
		$exportedTask = array_values(array_filter($scheme['pages'], static fn (array $page): bool => $page['slug'] === 'task'))[0];
		$this->assertSame([Page::TYPE_DETAIL, 'table', '00000001-0000-4000-8000-000000004181'], [$exportedTask['page_type'], $exportedTask['targetType'], $exportedTask['targetUuid']]);
		$exportedCases = array_values(array_filter($scheme['pages'], static fn (array $page): bool => $page['slug'] === 'cases'))[0];
		$this->assertSame([Page::TYPE_LIST, 'view', '00000002-0000-4000-8000-000000004182'], [$exportedCases['page_type'], $exportedCases['targetType'], $exportedCases['targetUuid']]);
		$this->assertSame(['targetType' => 'view', 'targetUuid' => '00000002-0000-4000-8000-000000004182'], array_diff_key(array_values(array_filter($scheme['pages'], static fn (array $page): bool => $page['slug'] === 'overview'))[0]['widgets'][2]['source'], ['nodeRelId' => true]));
		$this->assertSame(
			['kind' => 'table', 'target' => '4181', 'targetUuid' => '00000001-0000-4000-8000-000000004181'],
			array_values(array_filter($scheme['pages'], static fn (array $page): bool => $page['slug'] === 'overview'))[0]['widgets'][3]['settings']['items'][0]['link'],
		);
		// a link to a table that is not a node of the application names no database id
		$this->assertSame(
			['kind' => 'table', 'target' => '', 'broken' => true],
			array_values(array_filter($scheme['pages'], static fn (array $page): bool => $page['slug'] === 'overview'))[0]['widgets'][3]['settings']['items'][3]['link'],
		);
		// the columns of the tables are not under test here
		$scheme['tables'] = [['uuid' => '00000001-0000-4000-8000-000000004181', 'views' => [['uuid' => '00000002-0000-4000-8000-000000004182']]]];
		$overviewWidgets = &$scheme['pages'][array_key_first(array_filter($scheme['pages'], static fn (array $page): bool => $page['slug'] === 'overview'))]['widgets'];
		$overviewWidgets[] = ['type' => 'data', 'title' => 'Elsewhere', 'gridX' => 0, 'gridY' => 12, 'gridWidth' => 12, 'gridHeight' => 5, 'settings' => [], 'source' => ['targetType' => 'table', 'targetUuid' => '00000001-0000-4000-8000-000000004199']];
		// here and manageable, but not a node of the scheme: a widget does not add it
		$overviewWidgets[] = ['type' => 'data', 'title' => 'Not a resource', 'gridX' => 0, 'gridY' => 17, 'gridWidth' => 12, 'gridHeight' => 5, 'settings' => [], 'source' => ['targetType' => 'table', 'targetUuid' => '00000001-0000-4000-8000-000000004198']];
		unset($overviewWidgets);
		$target = $this->service->create('Target', 'tables', '', [], self::OWNER, AppInfo::OWNER_TYPE_USER);
		$this->contextIds[] = $targetId = $target->getId();

		$this->tableMapper->method('findByUuid')->willReturnCallback(static fn (string $uuid): Table => match ($uuid) {
			'00000001-0000-4000-8000-000000004181' => self::withUuid(new Table(), 5181, $uuid),
			'00000001-0000-4000-8000-000000004198' => self::withUuid(new Table(), 5198, $uuid),
			'00000001-0000-4000-8000-000000004199' => self::withUuid(new Table(), 5199, $uuid),
			default => throw new DoesNotExistException('No table'),
		});
		$this->viewMapper->method('findByUuid')->willReturnCallback(static fn (string $uuid): View => $uuid === '00000002-0000-4000-8000-000000004182' ? self::withUuid(new View(), 5182, $uuid) : throw new DoesNotExistException('No view'));
		$this->viewMapper->method('findByTableIdsAndUuids')->willReturnCallback(static fn (array $tableIds, array $uuids): array => $tableIds === [5181] && $uuids === ['00000002-0000-4000-8000-000000004182'] ? [self::viewOfTable(5182, '00000002-0000-4000-8000-000000004182', 5181)] : []);
		$this->tableMapper->method('findAllByUuids')->willReturnCallback(static fn (array $uuids): array => array_values(array_filter([
			in_array('00000001-0000-4000-8000-000000004181', $uuids, true) ? self::withUuid(new Table(), 5181, '00000001-0000-4000-8000-000000004181') : null,
		])));
		$this->viewMapper->method('findAllByUuids')->willReturnCallback(static fn (array $uuids): array => in_array('00000002-0000-4000-8000-000000004182', $uuids, true) ? [self::viewOfTable(5182, '00000002-0000-4000-8000-000000004182', 5181)] : []);
		$preview = $this->withServices([TableService::class => $tableService], fn (): array => $this->service->compareSchemeChanges($targetId, $scheme, self::OWNER));

		$this->assertSame([], $preview['pages']['skipped']);
		$this->assertSame(
			[['update', Page::TYPE_STARTPAGE, 1, 0], ['add', Page::TYPE_GRID, 6, 2], ['add', Page::TYPE_GRID, 0, 0], ['add', Page::TYPE_DETAIL, 0, 0], ['add', Page::TYPE_LIST, 0, 0]],
			array_map(static fn (array $page): array => [$page['action'], $page['pageType'], $page['widgetCount'], $page['unlinkedWidgetCount']], $preview['pages']['summary']),
		);
		$this->assertSame([], $preview['menu']['skipped']);
		$this->service->addNodeToContext($this->contextMapper->findById($targetId, self::OWNER), 5181, AppInfo::NODE_TYPE_TABLE, AppInfo::PERMISSION_MANAGE);
		$this->service->addNodeToContext($this->contextMapper->findById($targetId, self::OWNER), 5182, AppInfo::NODE_TYPE_VIEW, AppInfo::PERMISSION_MANAGE);
		$this->service->importScheme($targetId, 'Target', 'tables', '', $scheme['nodes'], ['addTables' => [], 'modifyTables' => []], self::OWNER, $preview['menu']['to'], $preview['pages']['to']);

		$target = $this->contextMapper->findById($targetId, self::OWNER);
		$targetRelationIds = array_column($target->getNodes(), 'id', 'node_id');
		$this->assertEqualsCanonicalizing([5181, 5182], array_keys($targetRelationIds));
		$pages = $this->service->getPagesWithWidgets($target);
		$byTitle = array_column(array_filter($pages, static fn (array $page): bool => $page['title'] !== null), null, 'title');
		$this->assertSame('overview', $byTitle['Overview']['slug']);
		$this->assertSame(
			[['header', null], ['data', $targetRelationIds[5181]], ['data', $targetRelationIds[5182]], ['data', null], ['data', null], ['links', null]],
			array_map(static fn (array $widget): array => [$widget['type'], $widget['source']['nodeRelId'] ?? null], $byTitle['Overview']['widgets']),
		);
		$this->assertSame(
			[['kind' => 'table', 'target' => '5181'], ['kind' => 'view', 'target' => '5182'], ['kind' => 'url', 'target' => 'https://example.org'], ['kind' => 'table', 'target' => '', 'broken' => true]],
			array_column($byTitle['Overview']['widgets'][5]['settings']['items'], 'link'),
		);
		$this->assertSame([Page::TYPE_DETAIL, 'task', $targetRelationIds[5181]], [$byTitle['Task']['page_type'], $byTitle['Task']['slug'], $byTitle['Task']['node_rel_id']]);
		// the list settings come along; column 41 is not a column of the view's table here, so it is left out
		$this->assertSame([Page::TYPE_LIST, 'cases', $targetRelationIds[5182], ['columns' => [], 'sort' => [], 'quickFilters' => [], 'opensDetail' => true]], [$byTitle['Cases']['page_type'], $byTitle['Cases']['slug'], $byTitle['Cases']['node_rel_id'], $this->pageMapper->findById($byTitle['Cases']['id'])->getListSettingsList()]);
		$notesId = $byTitle['Notes']['id'];
		$this->assertSame('page_' . $notesId, $byTitle['Notes']['slug']);
		$this->assertSame([['pageId' => $notesId]], array_column(array_values(array_filter($this->menuService->findAll($targetId, self::OWNER)['menu'], static fn (array $item): bool => $item['title'] === 'Notes')), 'target'));
	}

	public function testAPreviewCountsTheTablesAndViewsTheImportAddsAsResources(): void {
		$this->tableMapper->method('findByUuid')->willThrowException(new DoesNotExistException('No table'));
		$this->viewMapper->method('findByUuid')->willThrowException(new DoesNotExistException('No view'));
		$tableService = $this->createMock(TableService::class);
		$tableService->method('findAll')->willReturn([]);
		$target = $this->service->create('Target', 'tables', '', [], self::OWNER, AppInfo::OWNER_TYPE_USER);
		$this->contextIds[] = $target->getId();
		$widget = static fn (string $title, string $type, string $uuid): array => ['type' => 'data', 'title' => $title, 'gridX' => 0, 'gridY' => 0, 'gridWidth' => 12, 'gridHeight' => 5, 'settings' => [], 'source' => ['targetType' => $type, 'targetUuid' => $uuid]];

		$preview = $this->withServices([TableService::class => $tableService], fn (): array => $this->service->compareSchemeChanges($target->getId(), [
			'nodes' => [
				['node_type' => AppInfo::NODE_TYPE_TABLE, 'node_uuid' => 'new-table', 'permissions' => 1],
				['node_type' => AppInfo::NODE_TYPE_VIEW, 'node_uuid' => 'new-view', 'permissions' => 1],
				['node_type' => AppInfo::NODE_TYPE_VIEW, 'node_uuid' => 'gone-view', 'permissions' => 1],
			],
			'tables' => [['uuid' => 'new-table', 'views' => [['uuid' => 'new-view']]]],
			'pages' => [['page_type' => Page::TYPE_GRID, 'slug' => 'overview', 'widgets' => [
				$widget('Added table', 'table', 'new-table'),
				$widget('Added view', 'view', 'new-view'),
				$widget('Gone', 'view', 'gone-view'),
			]]],
		], self::OWNER));

		$this->assertSame(['Added table', 'Added view', 'Gone'], array_column($preview['pages']['to'][0]['widgets'], 'title'));
		$this->assertSame([], $preview['pages']['skipped']);
		$this->assertSame([3, 1], [$preview['pages']['summary'][0]['widgetCount'], $preview['pages']['summary'][0]['unlinkedWidgetCount']]);
	}

	public function testThePreviewReportsSettingsThatDoNotMatchTheirSchema(): void {
		$tableService = $this->createMock(TableService::class);
		$tableService->method('findAll')->willReturn([]);
		$target = $this->service->create('Target', 'tables', '', [], self::OWNER, AppInfo::OWNER_TYPE_USER);
		$settings = ['schema' => ['type' => 'object', 'properties' => ['max' => ['type' => 'integer']]], 'values' => ['max' => 'many']];
		$this->settingsService->method('validateImport')->with($settings)->willThrowException(new \OCA\Tables\Errors\BadRequestError('Setting max must be an integer'));

		$preview = $this->withServices([TableService::class => $tableService], fn (): array => $this->service->compareSchemeChanges($target->getId(), ['settings' => $settings], self::OWNER));

		$this->assertSame('Setting max must be an integer', $preview['settings']['error']);
	}

	public function testThePreviewListsTheSettingsAValidSchemeChanges(): void {
		$tableService = $this->createMock(TableService::class);
		$tableService->method('findAll')->willReturn([]);
		$target = $this->service->create('Target', 'tables', '', [], self::OWNER, AppInfo::OWNER_TYPE_USER);
		$current = ['schema' => ['type' => 'object', 'properties' => ['max' => ['type' => 'integer']]], 'values' => ['max' => 3]];
		$settings = ['schema' => $current['schema'], 'values' => ['max' => 5]];
		$this->settingsService->method('export')->willReturn($current);
		$this->settingsService->method('exportObjects')->willReturn(['schema' => json_decode(json_encode($current['schema'])), 'values' => json_decode(json_encode($current['values']))]);
		$this->settingsService->method('validateImport')->willReturnArgument(0);

		$changed = $this->withServices([TableService::class => $tableService], fn (): array => $this->service->compareSchemeChanges($target->getId(), ['settings' => $settings], self::OWNER));
		$same = $this->withServices([TableService::class => $tableService], fn (): array => $this->service->compareSchemeChanges($target->getId(), ['settings' => $current], self::OWNER));

		$this->assertSame([true, null, $settings], [$changed['settings']['changed'], $changed['settings']['error'], $changed['settings']['to']]);
		$this->assertSame('{"schema":{"type":"object","properties":{"max":{"type":"integer"}}},"values":{"max":3}}', json_encode($changed['settings']['from']));
		$this->assertFalse($same['settings']['changed']);
	}

	public function testTheStartPageKeepsItsWidgetsThroughASchemeAndTheImportRaisesTheVersion(): void {
		$this->permissionsService->method('canManageContext')->willReturn(true);
		$context = $this->service->create('Projects', 'tables', '', [], self::OWNER, AppInfo::OWNER_TYPE_USER);
		$startPageId = (int)array_key_first($this->contextMapper->findById($context->getId(), self::OWNER)->getPages());
		$this->widgetService->insertAll($startPageId, [
			new WidgetInput(null, 'header', 'Welcome', null, null, 0, 0, 12, 2, ['heading' => 'Projects'], null),
		]);
		$versionBefore = $this->pageMapper->findById($startPageId)->getVersion();
		$scheme = json_decode(json_encode(['pages' => $this->service->getPagesWithWidgets($this->contextMapper->findById($context->getId(), self::OWNER))]), true);
		$this->widgetService->syncPage($startPageId, []);

		$this->service->importScheme($context->getId(), 'Projects', 'tables', '', [], ['addTables' => [], 'modifyTables' => []], self::OWNER, null, $scheme['pages']);

		$widgets = $this->widgetService->findByPageIds([$startPageId])[$startPageId] ?? [];
		$this->assertSame([['tables', null], ['header', 'Welcome']], array_map(static fn (array $widget): array => [$widget['type'], $widget['title']], $widgets));
		$this->assertFalse($this->pageMapper->raiseVersion($startPageId, $versionBefore), 'a save based on the version from before the import is refused');
	}

	public function testASchemeCarriesTheSettingsOfTheApplication(): void {
		$this->permissionsService->method('canManageContext')->willReturn(true);
		$context = $this->service->create('Projects', 'tables', '', [], self::OWNER, AppInfo::OWNER_TYPE_USER);
		$settings = ['schema' => (object)['type' => 'object', 'properties' => new \stdClass()], 'values' => (object)['currency' => 'EUR']];
		$this->settingsService->expects($this->once())->method('exportObjects')->with($context->getId())->willReturn($settings);

		$scheme = json_encode($this->service->getScheme($context->getId(), self::OWNER));

		$this->assertStringContainsString('"settings":{"schema":{"type":"object","properties":{}},"values":{"currency":"EUR"}}', $scheme);
	}

	public function testTheSchemeOfAnApplicationWithoutSettingsHoldsEmptyObjects(): void {
		$this->assertSame('{"schema":{},"values":{}}', json_encode((new \OCA\Tables\Model\ContextScheme('Projects', 'tables', ''))->jsonSerialize()['settings']));
	}

	public function testImportingASchemeWithSettingsRestoresThemOnTheTargetApplication(): void {
		$this->permissionsService->method('canManageContext')->willReturn(true);
		$context = $this->service->create('Projects', 'tables', '', [], self::OWNER, AppInfo::OWNER_TYPE_USER);
		$settings = ['schema' => ['currency' => ['type' => 'string', 'title' => 'Currency']], 'values' => ['currency' => 'EUR']];
		$this->settingsService->expects($this->once())->method('validateImport')->with($settings);
		$this->settingsService->expects($this->once())->method('import')->with($context->getId(), $settings, self::OWNER);

		$this->service->importScheme($context->getId(), 'Projects', 'tables', '', [], ['addTables' => [], 'modifyTables' => []], self::OWNER, null, null, $settings);
	}

	public function testASchemeImportedAgainKeepsTheGroupsAndStyleOfItsWidgetsAndTheIdsOfUnchangedOnes(): void {
		$this->permissionsService->method('canManageContext')->willReturn(true);
		$context = $this->service->create('Projects', 'tables', '', [], self::OWNER, AppInfo::OWNER_TYPE_USER);
		$startPageId = (int)array_key_first($this->contextMapper->findById($context->getId(), self::OWNER)->getPages());
		[$salaries, $notes] = $this->widgetService->syncPage($startPageId, [
			new WidgetInput(null, 'text', 'Salaries', null, null, 0, 0, 12, 2, ['text' => 'Bands'], null, style: WidgetStyle::createFromInputArray(['background' => 'warning']), groups: ['hr'], hasGroups: true),
			new WidgetInput(null, 'text', 'Notes', null, null, 0, 2, 12, 2, ['text' => 'Old'], null, groups: ['board'], hasGroups: true),
		]);
		$scheme = json_decode(json_encode(['pages' => $this->service->getPagesWithWidgets($this->contextMapper->findById($context->getId(), self::OWNER))]), true);
		$scheme['pages'][$startPageId]['widgets'][1]['title'] = 'Minutes';

		$this->service->importScheme($context->getId(), 'Projects', 'tables', '', [], ['addTables' => [], 'modifyTables' => []], self::OWNER, null, array_values($scheme['pages']));

		$widgets = array_column($this->widgetService->findByPageIds([$startPageId])[$startPageId] ?? [], null, 'title');
		$this->assertSame($salaries['id'], $widgets['Salaries']['id']);
		$this->assertSame(['hr'], $widgets['Salaries']['groups']);
		$this->assertSame('warning', $widgets['Salaries']['style']['background'] ?? null);
		$this->assertNotSame($notes['id'], $widgets['Minutes']['id']);
		$this->assertSame(['board'], $widgets['Minutes']['groups']);
	}

	public function testWidgetsInTabsComeAlongThroughASchemeAndOrphansStayOnThePage(): void {
		$tableService = $this->createMock(TableService::class);
		$tableService->method('findAll')->willReturn([]);
		[$source, , $gridPageId] = $this->createContextWithGridPage();
		$this->widgetService->syncPage($gridPageId, [
			new WidgetInput(null, 'tabs', null, null, null, 0, 7, 12, 8, ['tabs' => [['key' => 'open', 'title' => 'Open'], ['key' => 'closed', 'title' => 'Closed']]], null),
			new WidgetInput(null, 'text', null, null, null, 0, 0, 6, 2, ['text' => 'Closed ones'], null, 0, 'closed'),
		]);
		$pages = json_decode(json_encode($this->service->getPagesWithWidgets($this->contextMapper->findById($source->getId(), self::OWNER))), true);
		$gridPage = $pages[$gridPageId];
		// A widget whose tabs widget did not come along, listed first so the positions of the others shift
		array_unshift($gridPage['widgets'], ['type' => 'text', 'gridX' => 0, 'gridY' => 0, 'gridWidth' => 6, 'gridHeight' => 2, 'settings' => ['text' => 'Orphan'], 'parentId' => 999999, 'parentTab' => 'open']);
		$target = $this->service->create('Target', 'tables', '', [], self::OWNER, AppInfo::OWNER_TYPE_USER);

		$preview = $this->withServices([TableService::class => $tableService], fn (): array => $this->service->compareSchemeChanges($target->getId(), ['pages' => [$gridPage]], self::OWNER));
		$this->service->importScheme($target->getId(), 'Target', 'tables', '', [], ['addTables' => [], 'modifyTables' => []], self::OWNER, null, $preview['pages']['to']);

		$imported = $this->service->getPagesWithWidgets($this->contextMapper->findById($target->getId(), self::OWNER));
		$grid = array_values(array_filter($imported, static fn (array $page): bool => $page['page_type'] === Page::TYPE_GRID))[0];
		$importedTabs = array_values(array_filter($grid['widgets'], static fn (array $widget): bool => $widget['type'] === 'tabs'))[0];
		$texts = array_map(static fn (array $widget): array => [$widget['settings']['text'], $widget['parentId'], $widget['parentTab']], array_filter($grid['widgets'], static fn (array $widget): bool => $widget['type'] === 'text'));
		usort($texts, static fn (array $a, array $b): int => strcmp($a[0], $b[0]));
		$this->assertSame([['Closed ones', $importedTabs['id'], 'closed'], ['Orphan', null, null]], $texts);
		$this->assertSame(['open', 'closed'], array_column($importedTabs['settings']['tabs'], 'key'));
	}

	public function testAGridPageWithoutATitleIsNamedByItsSlug(): void {
		$tableService = $this->createMock(TableService::class);
		$tableService->method('findAll')->willReturn([]);
		$target = $this->service->create('Target', 'tables', '', [], self::OWNER, AppInfo::OWNER_TYPE_USER);
		$pages = [
			['id' => 1, 'page_type' => Page::TYPE_GRID, 'slug' => 'reports', 'title' => '   '],
			['id' => 2, 'page_type' => Page::TYPE_GRID, 'slug' => 'page_77', 'title' => null],
		];

		$preview = $this->withServices([TableService::class => $tableService], fn (): array => $this->service->compareSchemeChanges($target->getId(), ['pages' => $pages], self::OWNER));
		$this->service->importScheme($target->getId(), 'Target', 'tables', '', [], ['addTables' => [], 'modifyTables' => []], self::OWNER, null, $preview['pages']['to']);

		$this->assertSame(['reports', null], array_column($preview['pages']['summary'], 'title'));
		$gridPages = array_values(array_filter($this->contextMapper->findById($target->getId(), self::OWNER)->getPages(), static fn (array $page): bool => $page['page_type'] === Page::TYPE_GRID));
		usort($gridPages, static fn (array $a, array $b): int => $a['id'] <=> $b['id']);
		$this->assertSame(['reports', 'page_' . $gridPages[1]['id']], array_column($gridPages, 'title'));
		$this->assertSame(array_column($gridPages, 'slug'), array_column($gridPages, 'title'));
	}

	public function testASchemeCarriesTheSidebarOfADetailPageOntoTheColumnsOfTheImport(): void {
		$uuid = '00000001-0000-4000-8000-000009151810';
		$this->sidebarTableIds[] = $tableId = 9151810;
		$columnId = fn (string $columnUuid): int => $this->createTestColumn($tableId, ['title' => $columnUuid, 'uuid' => $columnUuid])['id'];
		$amount = $columnId('00000003-0000-4000-8000-000000000001');
		$owner = $columnId('00000003-0000-4000-8000-000000000002');
		$stayed = $columnId('00000003-0000-4000-8000-000000000003');
		$this->permissionsService->method('canManageTable')->willReturn(true);
		$this->permissionsService->method('canManageContext')->willReturn(true);
		$this->permissionsService->method('canManageNodeById')->willReturn(true);
		$table = self::withUuid(new Table(), $tableId, $uuid);
		$this->tableMapper->method('findAllByUuids')->willReturn([$table]);
		$this->tableMapper->method('findByUuid')->willReturn($table);
		$tableService = $this->createMock(TableService::class);
		$tableService->method('findAll')->willReturn([$table]);
		$tableService->method('find')->willReturn($table);
		$tableService->method('getScheme')->willReturn($this->createMock(TableScheme::class));
		$tableService->method('compareTableSchemeChanges')->willReturn(['hasChanges' => false]);
		$target = $this->service->create('Target', 'tables', '', [], self::OWNER, AppInfo::OWNER_TYPE_USER);
		$this->contextIds[] = $targetId = $target->getId();
		// the scheme names its columns by the ids of the instance it came from
		$tables = ['addTables' => [], 'modifyTables' => [[
			'uuid' => $uuid,
			'columns' => [
				['id' => 90001, 'uuid' => '00000003-0000-4000-8000-000000000001'],
				['id' => 90002, 'uuid' => '00000003-0000-4000-8000-000000000002'],
				['id' => 90003, 'uuid' => '00000003-0000-4000-8000-000000000099'],
			],
			'views' => [], 'columnOrder' => [], 'sort' => [],
		]]];
		$page = ['id' => 1, 'page_type' => Page::TYPE_DETAIL, 'slug' => 'task', 'title' => 'Task', 'targetType' => 'table', 'targetUuid' => $uuid];
		$sidebar = [
			// 90003 has no column here, and the id of a column of a table that stayed is kept
			['tab' => 'relations', 'visible' => true, 'columnIds' => [90002, 90003, $stayed, 90001]],
			['tab' => 'activity', 'visible' => false, 'columnIds' => []],
		];
		$nodes = [['node_type' => AppInfo::NODE_TYPE_TABLE, 'node_uuid' => $uuid]];
		$import = function (array $page) use ($tableService, $targetId, $tables, $nodes): void {
			$preview = $this->withServices([TableService::class => $tableService], fn (): array => $this->service->compareSchemeChanges($targetId, ['pages' => [$page], 'nodes' => $nodes], self::OWNER));
			$this->assertSame([], $preview['pages']['skipped']);
			$this->withServices([TableService::class => $tableService], fn () => $this->service->importScheme($targetId, 'Target', 'tables', '', $nodes, $tables, self::OWNER, null, $preview['pages']['to']));
		};
		$taskSidebar = function () use ($targetId): array {
			$pages = $this->service->getPagesWithWidgets($this->contextMapper->findById($targetId, self::OWNER));
			return array_values(array_filter($pages, static fn (array $page): bool => $page['slug'] === 'task'))[0]['sidebar'];
		};
		$this->service->addNodeToContext($this->contextMapper->findById($targetId, self::OWNER), $tableId, AppInfo::NODE_TYPE_TABLE, AppInfo::PERMISSION_MANAGE);

		$import(['sidebar' => $sidebar] + $page);
		$expected = [
			['tab' => 'relations', 'visible' => true, 'columnIds' => [$owner, $stayed, $amount]],
			['tab' => 'activity', 'visible' => false, 'columnIds' => []],
		];
		$this->assertSame($expected, $taskSidebar());

		// a scheme page without a sidebar leaves the page its own
		$import($page);
		$this->assertSame($expected, $taskSidebar());
	}

	public function testASchemeCarriesFormAndSettingsPagesListSettingsAndWidgetFiltersOntoTheColumnsOfTheImport(): void {
		$uuid = '00000001-0000-4000-8000-000009151811';
		$this->sidebarTableIds[] = $tableId = 9151811;
		$columnId = fn (string $columnUuid, string $technicalName): int => $this->createTestColumn($tableId, ['title' => $columnUuid, 'uuid' => $columnUuid, 'technical_name' => $technicalName])['id'];
		$amount = $columnId('00000003-0000-4000-8000-000000000011', 'amount');
		$owner = $columnId('00000003-0000-4000-8000-000000000012', 'owner');
		$stayed = $columnId('00000003-0000-4000-8000-000000000013', 'status');
		$this->permissionsService->method('canManageTable')->willReturn(true);
		$this->permissionsService->method('canManageContext')->willReturn(true);
		$this->permissionsService->method('canManageNodeById')->willReturn(true);
		$table = self::withUuid(new Table(), $tableId, $uuid);
		$this->tableMapper->method('findAllByUuids')->willReturn([$table]);
		$this->tableMapper->method('findByUuid')->willReturn($table);
		$tableService = $this->createMock(TableService::class);
		$tableService->method('findAll')->willReturn([$table]);
		$tableService->method('find')->willReturn($table);
		$tableService->method('compareTableSchemeChanges')->willReturn(['hasChanges' => false]);
		$target = $this->service->create('Target', 'tables', '', [], self::OWNER, AppInfo::OWNER_TYPE_USER);
		$this->contextIds[] = $targetId = $target->getId();
		$tables = ['addTables' => [], 'modifyTables' => [[
			'uuid' => $uuid,
			'columns' => [
				['id' => 90011, 'uuid' => '00000003-0000-4000-8000-000000000011'],
				['id' => 90012, 'uuid' => '00000003-0000-4000-8000-000000000012'],
				['id' => 90013, 'uuid' => '00000003-0000-4000-8000-000000000099'],
			],
			'views' => [], 'columnOrder' => [], 'sort' => [],
		]]];
		$target = ['targetType' => 'table', 'targetUuid' => $uuid];
		$pages = [
			['id' => 1, 'page_type' => Page::TYPE_LIST, 'slug' => 'cases', 'title' => 'Cases', 'listSettings' => ['columns' => [90012, 90013, $stayed], 'sort' => [['columnId' => 90011, 'mode' => 'DESC']], 'quickFilters' => [$stayed, 90013], 'opensDetail' => false]] + $target,
			['id' => 2, 'page_type' => Page::TYPE_FORM, 'slug' => 'intake', 'title' => 'Intake', 'form' => ['steps' => [['title' => 'One', 'columns' => [90011, 90098]], ['title' => 'Gone', 'columns' => [90013]]], 'afterSubmit' => 'confirm', 'confirmation' => 'Thanks']] + $target,
			['id' => 3, 'page_type' => Page::TYPE_SETTINGS, 'slug' => 'setup', 'title' => 'Setup'],
			['id' => 4, 'page_type' => Page::TYPE_GRID, 'slug' => 'numbers', 'title' => 'Numbers', 'widgets' => [
				['type' => 'stat', 'title' => 'Open', 'gridX' => 0, 'gridY' => 0, 'gridWidth' => 3, 'gridHeight' => 2, 'source' => $target,
					'settings' => ['aggregate' => 'count', 'filter' => [[['column' => 'status', 'operator' => 'is-equal', 'value' => 'open'], ['columnId' => -1, 'operator' => 'is-greater-than', 'value' => '0']]]]],
				['type' => 'stat', 'title' => 'Old', 'gridX' => 3, 'gridY' => 0, 'gridWidth' => 3, 'gridHeight' => 2, 'source' => $target,
					'settings' => ['aggregate' => 'count', 'filter' => [[['columnId' => 90011, 'operator' => 'is-equal', 'value' => 'x']]]]],
			]],
		];
		$nodes = [['node_type' => AppInfo::NODE_TYPE_TABLE, 'node_uuid' => $uuid]];
		$this->service->addNodeToContext($this->contextMapper->findById($targetId, self::OWNER), $tableId, AppInfo::NODE_TYPE_TABLE, AppInfo::PERMISSION_MANAGE);

		$preview = $this->withServices([TableService::class => $tableService], fn (): array => $this->service->compareSchemeChanges($targetId, ['pages' => $pages, 'nodes' => $nodes], self::OWNER));
		$this->assertSame([], $preview['pages']['skipped']);
		$this->withServices([TableService::class => $tableService], fn () => $this->service->importScheme($targetId, 'Target', 'tables', '', $nodes, $tables, self::OWNER, null, $preview['pages']['to']));

		$context = $this->contextMapper->findById($targetId, self::OWNER);
		$relId = array_key_first($context->getNodes());
		$bySlug = [];
		foreach ($this->service->getPagesWithWidgets($context) as $pageId => $page) {
			$bySlug[$page['slug']] = ['entity' => $this->pageMapper->findById((int)$pageId)] + $page;
		}
		$this->assertSame([Page::TYPE_LIST, $relId], [$bySlug['cases']['page_type'], $bySlug['cases']['entity']->getNodeRelId()]);
		$this->assertSame(['columns' => [$owner, $stayed], 'sort' => [['columnId' => $amount, 'mode' => 'DESC']], 'quickFilters' => [$stayed], 'opensDetail' => false], $bySlug['cases']['entity']->getListSettingsList());
		$this->assertSame([Page::TYPE_FORM, $relId], [$bySlug['intake']['page_type'], $bySlug['intake']['entity']->getNodeRelId()]);
		$this->assertSame(['steps' => [['title' => 'One', 'columns' => [$amount]]], 'afterSubmit' => 'confirm', 'confirmation' => 'Thanks'], json_decode((string)$bySlug['intake']['entity']->getFormConfig(), true));
		$this->assertSame(Page::TYPE_SETTINGS, $bySlug['setup']['page_type']);
		$this->assertSame([[['columnId' => $stayed, 'operator' => 'is-equal', 'value' => 'open'], ['columnId' => -1, 'operator' => 'is-greater-than', 'value' => '0']]], $bySlug['numbers']['widgets'][0]['settings']['filter']);
		$this->assertSame([], $bySlug['numbers']['widgets'][1]['settings']['filter'] ?? []);

		// a second settings page of another name updates the one the application has
		$this->withServices([TableService::class => $tableService], fn () => $this->service->importScheme($targetId, 'Target', 'tables', '', $nodes, $tables, self::OWNER, null, [['id' => 5, 'page_type' => Page::TYPE_SETTINGS, 'slug' => 'options', 'title' => 'Options']]));
		$settingsPages = array_values(array_filter($this->contextMapper->findById($targetId, self::OWNER)->getPages(), static fn (array $page): bool => $page['page_type'] === Page::TYPE_SETTINGS));
		$this->assertSame([['setup', 'Options']], array_map(static fn (array $page): array => [$page['slug'], $page['title']], $settingsPages));
	}

	public function testASchemeNeverBindsASecondDetailPageToATable(): void {
		$this->permissionsService->method('canManageContext')->willReturn(true);
		$this->permissionsService->method('canManageNodeById')->willReturn(true);
		$tableService = $this->createMock(TableService::class);
		$tableService->method('findAll')->willReturn([self::withUuid(new Table(), 4191, '00000001-0000-4000-8000-000000004191'), self::withUuid(new Table(), 4192, '00000001-0000-4000-8000-000000004192')]);
		$target = $this->service->create('Target', 'tables', '', [], self::OWNER, AppInfo::OWNER_TYPE_USER);
		$this->contextIds[] = $targetId = $target->getId();
		$context = $this->contextMapper->findById($targetId, self::OWNER);
		$first = $this->service->addNodeToContext($context, 4191, AppInfo::NODE_TYPE_TABLE, AppInfo::PERMISSION_MANAGE);
		$second = $this->service->addNodeToContext($context, 4192, AppInfo::NODE_TYPE_TABLE, AppInfo::PERMISSION_MANAGE);
		foreach (['orders' => $first, 'customers' => $second] as $slug => $relation) {
			$page = new Page();
			$page->setContextId($targetId);
			$page->setPageType(Page::TYPE_DETAIL);
			$page->setSlug($slug);
			$page->setTitle(ucfirst($slug));
			$page->setNodeRelId($relation->getId());
			$this->pageMapper->insert($page);
		}
		$tableOf = static fn (string $uuid): Table => self::withUuid(new Table(), (int)substr($uuid, -4), $uuid);
		$this->tableMapper->method('findByUuid')->willReturnCallback($tableOf);
		$this->tableMapper->method('findAllByUuids')->willReturnCallback(static fn (array $uuids): array => array_map($tableOf, $uuids));
		$nodes = [['node_type' => AppInfo::NODE_TYPE_TABLE, 'node_uuid' => '00000001-0000-4000-8000-000000004191'], ['node_type' => AppInfo::NODE_TYPE_TABLE, 'node_uuid' => '00000001-0000-4000-8000-000000004192']];
		$pages = [['id' => 1, 'page_type' => Page::TYPE_DETAIL, 'slug' => 'orders', 'title' => 'Orders', 'targetType' => 'table', 'targetUuid' => '00000001-0000-4000-8000-000000004192']];

		$preview = $this->withServices([TableService::class => $tableService], fn (): array => $this->service->compareSchemeChanges($targetId, ['pages' => $pages, 'nodes' => $nodes], self::OWNER));
		$this->assertSame([], $preview['pages']['skipped']);
		$this->assertSame([['update', Page::TYPE_DETAIL]], array_map(static fn (array $page): array => [$page['action'], $page['pageType']], $preview['pages']['summary']));
		$this->withServices([TableService::class => $tableService], fn () => $this->service->importScheme($targetId, 'Target', 'tables', '', $nodes, ['addTables' => [], 'modifyTables' => []], self::OWNER, null, $preview['pages']['to']));

		$bound = array_column(array_filter($this->contextMapper->findById($targetId, self::OWNER)->getPages(), static fn (array $page): bool => $page['page_type'] === Page::TYPE_DETAIL), 'node_rel_id', 'slug');
		$this->assertSame(['orders' => $first->getId(), 'customers' => $second->getId()], $bound);
	}

	public function testADetailPageWhoseTableIsNotInTheApplicationIsSkipped(): void {
		$tableService = $this->createMock(TableService::class);
		$tableService->method('findAll')->willReturn([]);
		$target = $this->service->create('Target', 'tables', '', [], self::OWNER, AppInfo::OWNER_TYPE_USER);
		$this->contextIds[] = $target->getId();
		$pages = [
			['id' => 1, 'page_type' => Page::TYPE_DETAIL, 'slug' => 'task', 'title' => 'Task', 'targetType' => 'table', 'targetUuid' => '00000001-0000-4000-8000-000000004181'],
			['id' => 2, 'page_type' => Page::TYPE_DETAIL, 'slug' => 'loose', 'title' => 'Loose'],
		];

		$preview = $this->withServices([TableService::class => $tableService], fn (): array => $this->service->compareSchemeChanges($target->getId(), ['pages' => $pages], self::OWNER));
		$this->service->importScheme($target->getId(), 'Target', 'tables', '', [], ['addTables' => [], 'modifyTables' => []], self::OWNER, null, $preview['pages']['to']);

		$this->assertSame([], $preview['pages']['summary']);
		$this->assertSame(['the table of a detail page is not in the application', 'the table of a detail page is not in the application'], array_column($preview['pages']['skipped'], 'reason'));
		$this->assertSame([], array_filter($this->contextMapper->findById($target->getId(), self::OWNER)->getPages(), static fn (array $page): bool => $page['page_type'] === Page::TYPE_DETAIL));
	}

	public function testAGridPageNamedLikeTheStartPageIsANewPageAndItsMenuItemOpensIt(): void {
		$tableService = $this->createMock(TableService::class);
		$tableService->method('findAll')->willReturn([]);
		$target = $this->service->create('Target', 'tables', '', [], self::OWNER, AppInfo::OWNER_TYPE_USER);
		$startPages = $this->contextMapper->findById($target->getId(), self::OWNER)->getPages();
		$startPageId = (int)array_key_first($startPages);
		$startPageName = $startPages[$startPageId]['slug'];
		$pages = [['id' => 1, 'page_type' => Page::TYPE_STARTPAGE, 'slug' => 'home'], ['id' => 2, 'page_type' => Page::TYPE_GRID, 'slug' => $startPageName, 'title' => 'Reports']];
		$menu = [['title' => null, 'target' => ['page' => 'home']], ['title' => null, 'displayTitle' => 'Reports', 'target' => ['page' => $startPageName]]];

		$preview = $this->withServices([TableService::class => $tableService], fn (): array => $this->service->compareSchemeChanges($target->getId(), ['pages' => $pages, 'menu' => $menu], self::OWNER));
		$this->service->importScheme($target->getId(), 'Target', 'tables', '', [], ['addTables' => [], 'modifyTables' => []], self::OWNER, $preview['menu']['to'], $preview['pages']['to']);

		$this->assertSame(['add', ['page' => $startPageName], ['page' => '#1']], [$preview['pages']['summary'][1]['action'], $preview['menu']['to'][0]['target'], $preview['menu']['to'][1]['target']]);
		$imported = $this->contextMapper->findById($target->getId(), self::OWNER)->getPages();
		$gridPageIds = array_keys(array_filter($imported, static fn (array $page): bool => $page['page_type'] === Page::TYPE_GRID));
		$this->assertCount(1, $gridPageIds);
		$this->assertSame($startPageName, $imported[$startPageId]['slug']);
		$this->assertSame('page_' . $gridPageIds[0], $imported[$gridPageIds[0]]['slug']);
		$this->assertSame([['pageId' => $startPageId], ['pageId' => $gridPageIds[0]]], array_column($this->menuService->findAll($target->getId(), self::OWNER)['menu'], 'target'));
	}

	public function testAPreviewFindsAViewWithinItsOwnTableWhenViewsShareAUuid(): void {
		$this->permissionsService->method('canManageNodeById')->willReturnCallback(static fn (int $type, int $id): bool => [$type, $id] === [AppInfo::NODE_TYPE_VIEW, 6102]);
		$this->viewMapper->method('findByUuid')->willThrowException(new MultipleObjectsReturnedException('Two views'));
		$this->viewMapper->expects($this->once())->method('findByTableIdsAndUuids')->with([6002], ['shared-view'])
			->willReturn([self::viewOfTable(6102, 'shared-view', 6002)]);
		$tableService = $this->createMock(TableService::class);
		$tableService->method('findAll')->willReturn([self::withUuid(new Table(), 6001, 'first-table'), self::withUuid(new Table(), 6002, 'second-table')]);
		$tableService->method('compareTableSchemeChanges')->willReturn(['hasChanges' => false]);
		$target = $this->service->create('Target', 'tables', '', [], self::OWNER, AppInfo::OWNER_TYPE_USER);
		$widget = ['type' => 'data', 'title' => 'Shared', 'gridX' => 0, 'gridY' => 0, 'gridWidth' => 12, 'gridHeight' => 5, 'settings' => [], 'source' => ['targetType' => 'view', 'targetUuid' => 'shared-view']];

		$preview = $this->withServices([TableService::class => $tableService], fn (): array => $this->service->compareSchemeChanges($target->getId(), [
			'nodes' => [['node_type' => AppInfo::NODE_TYPE_VIEW, 'node_uuid' => 'shared-view', 'permissions' => 1]],
			'tables' => [['uuid' => 'second-table', 'views' => [['uuid' => 'shared-view']]]],
			'pages' => [['page_type' => Page::TYPE_GRID, 'slug' => 'overview', 'widgets' => [$widget]]],
			'menu' => [['title' => 'Shared', 'target' => ['view' => 'shared-view']], ['title' => 'Unknown', 'target' => ['view' => 'unknown-view']]],
		], self::OWNER));

		$this->assertSame(0, $preview['pages']['summary'][0]['unlinkedWidgetCount']);
		$this->assertSame(['Shared'], array_column($preview['menu']['to'], 'title'));
		$this->assertSame(['Unknown'], array_column($preview['menu']['skipped'], 'title'));
	}

	public function testAPreviewWithoutPagesOrMenuLooksNothingUp(): void {
		$this->tableMapper->expects($this->never())->method('findByUuid');
		$this->viewMapper->expects($this->never())->method('findByUuid');
		$this->viewMapper->expects($this->never())->method('findByTableIdsAndUuids');
		$this->permissionsService->expects($this->never())->method('canManageNodeById');
		$tableService = $this->createMock(TableService::class);
		$tableService->method('findAll')->willReturn([]);
		$target = $this->service->create('Target', 'tables', '', [], self::OWNER, AppInfo::OWNER_TYPE_USER);

		$preview = $this->withServices([TableService::class => $tableService], fn (): array => $this->service->compareSchemeChanges($target->getId(), [
			'nodes' => [['node_type' => AppInfo::NODE_TYPE_VIEW, 'node_uuid' => 'some-view', 'permissions' => 1]],
			'pages' => [],
		], self::OWNER));

		$this->assertSame(['to' => [], 'summary' => [], 'skipped' => []], $preview['pages']);
	}

	private function insertGridPage(int $contextId, ?string $slug, string $title): Page {
		$page = new Page();
		$page->setContextId($contextId);
		$page->setPageType(Page::TYPE_GRID);
		$page->setTitle($title);
		if ($slug === null) {
			return $this->pageMapper->insertWithDefaultName($page);
		}
		$page->setSlug($slug);
		return $this->pageMapper->insert($page);
	}

	private static function viewOfTable(int $id, string $uuid, int $tableId): View {
		$view = self::withUuid(new View(), $id, $uuid);
		$view->setTableId($tableId);
		return $view;
	}

	/**
	 * @template T of Table|View
	 * @param T $node
	 * @return T
	 */
	private static function withUuid(Table|View $node, int $id, string $uuid): Table|View {
		$node->id = $id;
		$node->setUuid($uuid);
		return $node;
	}

	/**
	 * Runs a callback with services of the server container replaced, as the scheme
	 * export and preview get them from there.
	 *
	 * @param array<class-string, object> $services
	 */
	private function withServices(array $services, callable $callback): mixed {
		$container = \OC::$server->getAppContainerForService(TableService::class) ?? \OC::$server;
		$real = [];
		foreach ($services as $class => $service) {
			$real[$class] = \OCP\Server::get($class);
			$container->registerService($class, static fn () => $service);
		}
		try {
			return $callback();
		} finally {
			foreach ($real as $class => $service) {
				$container->registerService($class, static fn () => $service);
			}
		}
	}
}
