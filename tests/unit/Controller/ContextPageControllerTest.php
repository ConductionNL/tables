<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Controller;

use OCA\Tables\Controller\ContextPageController;
use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Errors\ConflictError;
use OCA\Tables\Errors\NotFoundError;
use OCA\Tables\Errors\PermissionError;
use OCA\Tables\Model\FormConfig;
use OCA\Tables\Service\GridWidgetTypes;
use OCA\Tables\Service\PageFilterService;
use OCA\Tables\Service\PageListService;
use OCA\Tables\Service\PageService;
use OCA\Tables\Service\PageSidebarService;
use OCA\Tables\Service\PermissionsService;
use OCA\Tables\Service\WidgetFileTypes;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\DataResponse;
use OCP\IL10N;
use OCP\IRequest;
use OCP\Security\ISecureRandom;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class ContextPageControllerTest extends TestCase {
	private ContextPageController $controller;
	private PageService&MockObject $pageService;
	private PermissionsService&MockObject $permissionsService;
	private PageSidebarService&MockObject $pageSidebarService;

	private WidgetFileTypes&MockObject $widgetFileTypes;
	private PageListService&MockObject $pageListService;
	private PageFilterService&MockObject $pageFilterService;

	protected function setUp(): void {
		parent::setUp();
		$this->pageService = $this->createMock(PageService::class);
		$this->permissionsService = $this->createMock(PermissionsService::class);
		$this->pageSidebarService = $this->createMock(PageSidebarService::class);
		$this->pageListService = $this->createMock(PageListService::class);
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnArgument(0);
		$this->controller = new ContextPageController(
			$this->createMock(IRequest::class),
			$this->createMock(LoggerInterface::class),
			$l10n,
			'alice',
			$this->pageService,
			new GridWidgetTypes($l10n, $this->createMock(ISecureRandom::class)),
			$this->permissionsService,
			$this->pageSidebarService,
			$this->pageFilterService = $this->createMock(PageFilterService::class),
			$this->createMock(\OCA\Tables\Service\WidgetSourceService::class),
			$this->widgetFileTypes = $this->createMock(WidgetFileTypes::class),
			$this->pageListService,
		);
	}

	/**
	 * @return array<string, array{0: bool, 1: string, 2: list<string>}>
	 */
	public static function viewers(): array {
		$reader = ['Tasks', 'Report', 'Overview', 'Site', 'Note'];
		$manager = ['Tasks', 'Hidden', 'Report', 'Odd', 'Overview', 'Gone', 'Site', 'Note'];
		return [
			'a reader sees links to what they can read only' => [false, 'show', $reader],
			'a reader sees links to what they can read only, by slug' => [false, 'showBySlug', $reader],
			'a manager sees every link, broken ones too, so a save keeps them' => [true, 'show', $manager],
			'a manager sees every link by slug' => [true, 'showBySlug', $manager],
		];
	}

	/**
	 * @param 'show'|'showBySlug' $route
	 * @param list<string> $expected
	 */
	#[DataProvider('viewers')]
	public function testALinkToATableOrViewTheViewerCannotReadIsLeftOutForAReader(bool $manager, string $route, array $expected): void {
		$link = static fn (string $label, string $kind, string $target): array => ['type' => 'link', 'settings' => ['label' => $label, 'link' => ['kind' => $kind, 'target' => $target]]];
		$page = ['id' => 2, 'contextId' => 7, 'pageType' => 'grid', 'slug' => 'overview', 'title' => 'Overview', 'icon' => null, 'description' => null, 'widgets' => [
			$link('Tasks', 'table', '5'),
			$link('Hidden', 'view', '9'),
			$link('Report', 'view', '8'),
			$link('Odd', 'table', '5a'),
			$link('Overview', 'page', 'overview'),
			['type' => 'link', 'settings' => ['label' => 'Gone', 'link' => ['kind' => 'page', 'target' => 'deleted', 'broken' => true]]],
			$link('Site', 'url', 'https://example.com'),
			['type' => 'text', 'settings' => ['label' => 'Note', 'text' => 'Hi']],
		]];
		$this->pageService->method('find')->with(7, 2, 'alice')->willReturn($page);
		$this->pageService->method('findBySlug')->with(7, 'overview', 'alice')->willReturn($page);
		$this->permissionsService->method('canManageContextById')->with(7, 'alice')->willReturn($manager);
		$this->permissionsService->method('canReadRowsByElementId')->willReturnCallback(static fn (int $id, string $kind, ?string $userId): bool => $userId === 'alice'
			&& (($kind === 'table' && $id === 5) || ($kind === 'view' && $id === 8)));

		$response = $route === 'show' ? $this->controller->show(7, 2) : $this->controller->showBySlug(7, 'overview');
		$widgets = $response->getData()['widgets'];

		$this->assertSame($expected, array_map(static fn (array $widget): string => $widget['settings']['label'], $widgets));
	}

	/**
	 * @param list<string> $expected
	 */
	#[DataProvider('listViewers')]
	public function testALinksWidgetLosesTheItemsAReaderCannotOpen(bool $manager, array $expected): void {
		$item = static fn (string $label, string $kind, string $target): array => ['label' => $label, 'link' => ['kind' => $kind, 'target' => $target]];
		$page = ['id' => 2, 'contextId' => 7, 'pageType' => 'grid', 'slug' => 'overview', 'title' => 'Overview', 'icon' => null, 'description' => null, 'widgets' => [
			['type' => 'links', 'settings' => ['heading' => 'Go to', 'items' => [
				$item('Tasks', 'table', '5'),
				$item('Hidden', 'view', '9'),
				$item('Site', 'url', 'https://example.com'),
			]]],
		]];
		$this->pageService->method('find')->willReturn($page);
		$this->permissionsService->method('canManageContextById')->with(7, 'alice')->willReturn($manager);
		$this->permissionsService->method('canReadRowsByElementId')->willReturnCallback(static fn (int $id, string $kind, ?string $userId): bool => $kind === 'table' && $id === 5 && $userId === 'alice');

		$widgets = $this->controller->show(7, 2)->getData()['widgets'];

		$this->assertCount(1, $widgets);
		$this->assertSame('Go to', $widgets[0]['settings']['heading']);
		$this->assertSame($expected, array_column($widgets[0]['settings']['items'], 'label'));
	}

	/**
	 * @return array<string, array{0: bool, 1: list<string>}>
	 */
	public static function listViewers(): array {
		return [
			'a reader keeps the items they can open' => [false, ['Tasks', 'Site']],
			'a manager keeps every item, so a save keeps them' => [true, ['Tasks', 'Hidden', 'Site']],
		];
	}

	/**
	 * @return array<string, array{0: string, 1: list<mixed>, 2: \Closure(ContextPageController): DataResponse}>
	 */
	public static function endpoints(): array {
		$widgets = [['type' => 'text', 'gridX' => 0, 'gridY' => 0, 'gridWidth' => 6, 'gridHeight' => 2]];
		return [
			'show' => ['find', [7, 2], static fn (ContextPageController $controller) => $controller->show(7, 2)],
			'show by name' => ['findBySlug', [7, 'overview'], static fn (ContextPageController $controller) => $controller->showBySlug(7, 'overview')],
			'create' => ['createGridPage', [7, 'Overview', 'overview', 'star', 'At a glance'], static fn (ContextPageController $controller) => $controller->createGridPage(7, 'Overview', 'overview', 'star', 'At a glance')],
			'create list page' => ['createListPage', [7, 'Cases', 31, null, null, null], static fn (ContextPageController $controller) => $controller->createListPage(7, 'Cases', 31)],
			'update' => ['update', [7, 2, null, 'overview', '', null, $widgets, 4], static fn (ContextPageController $controller) => $controller->update(7, 2, null, 'overview', '', null, $widgets, 4)],
			'destroy' => ['delete', [7, 2], static fn (ContextPageController $controller) => $controller->destroy(7, 2)],
			'groups' => ['setGroups', [7, 2, ['intake'], 'alice'], static fn (ContextPageController $controller) => $controller->groups(7, 2, ['intake'])],
			'widget groups' => ['setWidgetGroups', [7, 2, 9, ['intake'], 'alice'], static fn (ContextPageController $controller) => $controller->widgetGroups(7, 2, 9, ['intake'])],
			'create detail page' => ['createDetailPage', [7, 'Case', 31, 'case', null, null], static fn (ContextPageController $controller) => $controller->createDetailPage(7, 'Case', 31, 'case')],
			'create form page' => ['createFormPage', [7, 'Request', 31, FormConfig::createFromInputArray(['steps' => [['columns' => [5]]]]), null, null, null], static fn (ContextPageController $controller) => $controller->createFormPage(7, 'Request', 31, ['steps' => [['columns' => [5]]]])],
			'create roadmap page' => ['createRoadmapPage', [7, 'Plans', null, null, null, null], static fn (ContextPageController $controller) => $controller->createRoadmapPage(7, 'Plans')],
		];
	}

	#[DataProvider('endpoints')]
	public function testAnEndpointReturnsThePage(string $method, array $arguments, \Closure $call): void {
		$page = ['id' => 2, 'contextId' => 7, 'pageType' => 'grid', 'slug' => 'overview', 'title' => 'Overview', 'icon' => null, 'description' => null, 'widgets' => []];
		$this->pageService->expects($this->once())->method($method)->with(...$arguments)->willReturn($page);

		$response = $call($this->controller);

		$this->assertSame([Http::STATUS_OK, $page], [$response->getStatus(), $response->getData()]);
	}

	public static function errors(): array {
		$endpoints = self::endpoints();
		$cases = [
			'show' => [new NotFoundError('Page 9 does not belong to application 7'), Http::STATUS_NOT_FOUND],
		];
		foreach (['create', 'update', 'destroy', 'groups', 'widget groups', 'create detail page', 'create form page', 'create roadmap page'] as $endpoint) {
			$cases[$endpoint . ', bad request'] = [new BadRequestError('Widget 0 needs a type.'), Http::STATUS_BAD_REQUEST];
			$cases[$endpoint . ', not found'] = [new NotFoundError('Application does not exist'), Http::STATUS_NOT_FOUND];
		}
		foreach (['groups', 'widget groups'] as $endpoint) {
			$cases[$endpoint . ', not a manager'] = [new PermissionError('Only managers of the application can limit its pages and widgets to groups'), Http::STATUS_FORBIDDEN];
		}
		$cases['update, saved by someone else'] = [new ConflictError('The page was changed by another save in the meantime.'), Http::STATUS_CONFLICT];
		$errors = [];
		foreach ($cases as $case => [$error, $status]) {
			[$method, , $call] = $endpoints[explode(',', $case)[0]];
			$errors[$case] = [$method, $call, $error, $status];
		}
		return $errors;
	}

	#[DataProvider('errors')]
	public function testAnErrorIsAnsweredWithItsStatus(string $method, \Closure $call, \Exception $error, int $status): void {
		$this->pageService->method($method)->willThrowException($error);

		$response = $call($this->controller);

		$this->assertSame($status, $response->getStatus());
		$this->assertArrayHasKey('message', $response->getData());
	}

	public function testAFormThatBreaksTheRulesIsABadRequestBeforeTheServiceRuns(): void {
		$this->pageService->expects($this->never())->method('createFormPage');

		$response = $this->controller->createFormPage(7, 'Request', 31, ['steps' => []]);

		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
		$this->assertNotSame('', $response->getData()['message']);
	}

	public function testTheFilterOfAPageIsReadAndKeptForTheUser(): void {
		$filters = [['field' => 'status', 'operator' => 'is-equal', 'value' => 'open']];
		$this->pageFilterService->expects($this->once())->method('get')->with(7, 2, 'alice')->willReturn($filters);
		$this->pageFilterService->expects($this->once())->method('set')->with(7, 2, 'alice', $filters)->willReturn($filters);

		$response = $this->controller->showFilter(7, 2);
		$this->assertSame([Http::STATUS_OK, $filters], [$response->getStatus(), $response->getData()]);
		$this->assertSame($filters, $this->controller->updateFilter(7, 2, $filters)->getData());
	}

	public function testAFilterSaveWithoutFiltersIsABadRequest(): void {
		$this->pageFilterService->expects($this->never())->method('set');

		$this->assertSame(Http::STATUS_BAD_REQUEST, $this->controller->updateFilter(7, 2)->getStatus());
	}

	public function testTheFilterOfAPageTheUserCannotOpenIsNotFound(): void {
		$this->pageFilterService->method('get')->willThrowException(new NotFoundError('Page 2 does not exist'));
		$this->pageFilterService->method('set')->willThrowException(new NotFoundError('Page 2 does not exist'));

		$this->assertSame(Http::STATUS_NOT_FOUND, $this->controller->showFilter(7, 2)->getStatus());
		$this->assertSame(Http::STATUS_NOT_FOUND, $this->controller->updateFilter(7, 2, [])->getStatus());
	}

	public function testABadRequestExplainsWhy(): void {
		$this->pageService->method('update')->willThrowException(new BadRequestError('Widget 0 needs a type.'));

		$this->assertSame('Widget 0 needs a type.', $this->controller->update(7, 2, null, null, null, null, [[]])->getData()['message']);
	}

	public function testTheListRouteSavesTheSettingsAsTheUser(): void {
		$settings = ['columns' => [3, 5], 'sort' => [['columnId' => 5, 'mode' => 'DESC']]];
		$page = ['id' => 2, 'contextId' => 7, 'pageType' => 'list', 'listSettings' => $settings + ['quickFilters' => [], 'opensDetail' => true], 'widgets' => []];
		$this->pageListService->expects($this->once())->method('setListSettings')->with(7, 2, $settings, 'alice')->willReturn($page);

		$response = $this->controller->updateListSettings(7, 2, $settings);

		$this->assertSame([Http::STATUS_OK, $page], [$response->getStatus(), $response->getData()]);
	}

	/**
	 * @return array<string, array{0: \Exception, 1: int}>
	 */
	public static function listErrors(): array {
		return [
			'invalid settings' => [new BadRequestError('Sort rule 0 sorts ASC or DESC.'), Http::STATUS_BAD_REQUEST],
			'a reader' => [new PermissionError('PermissionError: can not change the list of page 2'), Http::STATUS_FORBIDDEN],
			'another application' => [new NotFoundError('Page 2 does not belong to application 7'), Http::STATUS_NOT_FOUND],
		];
	}

	#[DataProvider('listErrors')]
	public function testTheListRouteAnswersAnErrorWithItsStatus(\Exception $error, int $status): void {
		$this->pageListService->method('setListSettings')->willThrowException($error);

		$response = $this->controller->updateListSettings(7, 2, ['opensDetail' => 'yes']);

		$this->assertSame($status, $response->getStatus());
		$this->assertArrayHasKey('message', $response->getData());
	}

	public function testWidgetTypesListsEveryType(): void {
		$response = $this->controller->widgetTypes();

		$this->assertSame(['header', 'text', 'data', 'objecttable', 'cardgrid', 'map', 'relatedrows', 'tables', 'banner', 'label', 'divider', 'row', 'tabs', 'container', 'image', 'video', 'stages', 'stat', 'delta', 'gauge', 'statsblock', 'chart', 'stackedbar', 'pagefilter', 'link', 'links', 'quicklinks', 'tile', 'menu'], array_column($response->getData(), 'type'));
		$this->assertSame('{}', json_encode($response->getData()[7]['settings']), 'a type without settings has an empty object');
		$this->assertSame('50', $response->getData()[2]['settings']['pageSize']['default']);
		$this->assertSame('field', $response->getData()[2]['settings']['titleField']['type']);
		$this->assertIsArray($response->getData()[0]['settings']);
	}

	public function testSavingTheSidebarAnswersTheSidebarAsThePageShowsIt(): void {
		$shown = [['tab' => 'relations', 'visible' => true, 'columnIds' => [12]], ['tab' => 'files', 'visible' => true, 'columnIds' => []], ['tab' => 'activity', 'visible' => true, 'columnIds' => []]];
		$this->pageSidebarService->expects($this->once())->method('save')->with(7, 31, [['tab' => 'relations', 'columnIds' => [12]]], 'alice')->willReturn($shown);

		$response = $this->controller->updateSidebar(7, 31, [['tab' => 'relations', 'columnIds' => [12]]]);

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame($shown, $response->getData());
	}

	public function testSavingTheSidebarAsAReaderIsForbidden(): void {
		$this->pageSidebarService->method('save')->willThrowException(new PermissionError('no'));

		$this->assertSame(Http::STATUS_FORBIDDEN, $this->controller->updateSidebar(7, 31, [['tab' => 'files']])->getStatus());
	}

	public function testASidebarThatDoesNotFitIsABadRequest(): void {
		$this->pageSidebarService->method('save')->willThrowException(new BadRequestError('no'));

		$this->assertSame(Http::STATUS_BAD_REQUEST, $this->controller->updateSidebar(7, 31, [['tab' => 'mails']])->getStatus());
	}

	public function testTheWidgetSourceRoutesRequireManageOnTheApplication(): void {
		foreach (['widgetSources', 'widgetSourceColumns'] as $method) {
			$attributes = (new \ReflectionMethod(ContextPageController::class, $method))->getAttributes(\OCA\Tables\Middleware\Attribute\RequirePermission::class);
			$this->assertCount(1, $attributes);
			$this->assertSame(['permission' => \OCA\Tables\AppInfo\Application::PERMISSION_MANAGE, 'type' => 'context', 'idParam' => 'contextId'], $attributes[0]->getArguments());
		}
	}

	public function testAWidgetFileOfAWrongTypeRefusesTheSave(): void {
		$widgets = [['type' => 'image', 'settings' => ['file' => '12']]];
		$this->widgetFileTypes->expects($this->once())->method('assertFileTypes')->with($widgets, 'alice')
			->willThrowException(new BadRequestError('The file of widget 0 is application/pdf'));
		$this->pageService->expects($this->never())->method('update');

		$this->assertSame(Http::STATUS_BAD_REQUEST, $this->controller->update(7, 3, null, null, null, null, $widgets, 4)->getStatus());
	}
}
