<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Controller;

use OCA\Tables\AppInfo\Application;
use OCA\Tables\Db\Page;
use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Errors\ConflictError;
use OCA\Tables\Errors\NotFoundError;
use OCA\Tables\Errors\PermissionError;
use OCA\Tables\Middleware\Attribute\RequirePermission;
use OCA\Tables\Model\FormConfig;
use OCA\Tables\ResponseDefinitions;
use OCA\Tables\Service\GridWidgetTypes;
use OCA\Tables\Service\PageFilterService;
use OCA\Tables\Service\PageListService;
use OCA\Tables\Service\PageService;
use OCA\Tables\Service\PageSidebarService;
use OCA\Tables\Service\PermissionsService;
use OCA\Tables\Service\WidgetFileTypes;
use OCA\Tables\Service\WidgetSourceService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\ApiRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\AppFramework\Http\DataResponse;
use OCP\DB\Exception;
use OCP\IL10N;
use OCP\IRequest;
use Psr\Log\LoggerInterface;

/**
 * @psalm-import-type TablesPage from ResponseDefinitions
 * @psalm-import-type TablesSidebarTab from ResponseDefinitions
 * @psalm-import-type TablesFormConfig from ResponseDefinitions
 * @psalm-import-type TablesWidgetType from ResponseDefinitions
 * @psalm-import-type TablesWidgetInput from ResponseDefinitions
 * @psalm-import-type TablesWidgetLink from ResponseDefinitions
 * @psalm-import-type TablesPageList from ResponseDefinitions
 */
class ContextPageController extends AOCSController {
	public function __construct(
		IRequest $request,
		LoggerInterface $logger,
		IL10N $n,
		string $userId,
		private readonly PageService $pageService,
		private readonly GridWidgetTypes $gridWidgetTypes,
		private readonly PermissionsService $permissionsService,
		private readonly PageSidebarService $pageSidebarService,
		private readonly PageFilterService $pageFilterService,
		private readonly WidgetSourceService $widgetSourceService,
		private readonly WidgetFileTypes $widgetFileTypes,
		private readonly PageListService $pageListService,
	) {
		parent::__construct($request, $logger, $n, $userId);
	}

	/**
	 * [api v2] Get the page filter the user picked on a page
	 *
	 * @param int $contextId ID of the application
	 * @param int $pageId ID of the page
	 * @return DataResponse<Http::STATUS_OK, list<array{field: string, operator: string, value: string}>, array{}>|DataResponse<Http::STATUS_INTERNAL_SERVER_ERROR|Http::STATUS_NOT_FOUND, array{message: string}, array{}>
	 *
	 * 200: Filter returned, an empty list when none is kept
	 * 404: Not found, also when the user has no access to the application
	 */
	#[NoAdminRequired]
	#[RequirePermission(permission: Application::PERMISSION_READ, type: 'context', idParam: 'contextId')]
	#[ApiRoute(verb: 'GET', url: '/api/2/contexts/{contextId}/pages/{pageId}/filter', requirements: ['contextId' => '\d+', 'pageId' => '\d+'])]
	#[ApiRoute(verb: 'GET', url: '/api/2/applications/{contextId}/pages/{pageId}/filter', requirements: ['contextId' => '\d+', 'pageId' => '\d+'], postfix: 'application')]
	public function showFilter(int $contextId, int $pageId): DataResponse {
		try {
			return new DataResponse($this->pageFilterService->get($contextId, $pageId, $this->userId));
		} catch (NotFoundError $e) {
			return $this->handleNotFoundError($e);
		} catch (\Exception $e) {
			return $this->handleError($e);
		}
	}

	/**
	 * [api v2] Keep the page filter the user picked on a page
	 *
	 * Kept for this user only, never in the page. An empty list forgets it.
	 *
	 * @param int $contextId ID of the application
	 * @param int $pageId ID of the page
	 * @param list<array{field: string, operator?: string, value: string}>|null $filters Field, operator and value of each filter, as for the rows listing; required, an empty list forgets the filter
	 * @return DataResponse<Http::STATUS_OK, list<array{field: string, operator: string, value: string}>, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_INTERNAL_SERVER_ERROR|Http::STATUS_NOT_FOUND, array{message: string}, array{}>
	 *
	 * 200: Filter kept
	 * 400: Invalid filter
	 * 404: Not found, also when the user has no access to the application
	 */
	#[NoAdminRequired]
	#[RequirePermission(permission: Application::PERMISSION_READ, type: 'context', idParam: 'contextId')]
	#[ApiRoute(verb: 'PUT', url: '/api/2/contexts/{contextId}/pages/{pageId}/filter', requirements: ['contextId' => '\d+', 'pageId' => '\d+'])]
	#[ApiRoute(verb: 'PUT', url: '/api/2/applications/{contextId}/pages/{pageId}/filter', requirements: ['contextId' => '\d+', 'pageId' => '\d+'], postfix: 'application')]
	public function updateFilter(int $contextId, int $pageId, ?array $filters = null): DataResponse {
		try {
			if ($filters === null) {
				throw new BadRequestError('The body needs filters, an empty list to forget the filter.');
			}
			return new DataResponse($this->pageFilterService->set($contextId, $pageId, $this->userId, $filters));
		} catch (BadRequestError $e) {
			return $this->handleBadRequestError($e);
		} catch (NotFoundError $e) {
			return $this->handleNotFoundError($e);
		} catch (\Exception $e) {
			return $this->handleError($e);
		}
	}

	/**
	 * [api v2] Get a page of an application with its widgets
	 *
	 * @param int $contextId ID of the application
	 * @param int $pageId ID of the page
	 * @return DataResponse<Http::STATUS_OK, TablesPage, array{}>|DataResponse<Http::STATUS_INTERNAL_SERVER_ERROR|Http::STATUS_NOT_FOUND, array{message: string}, array{}>
	 *
	 * 200: Page returned
	 * 404: Not found, also when the user has no access to the application or the page is limited to groups the user is in none of
	 */
	#[NoAdminRequired]
	#[RequirePermission(permission: Application::PERMISSION_READ, type: 'context', idParam: 'contextId')]
	#[ApiRoute(verb: 'GET', url: '/api/2/contexts/{contextId}/pages/{pageId}', requirements: ['contextId' => '\d+', 'pageId' => '\d+'])]
	#[ApiRoute(verb: 'GET', url: '/api/2/applications/{contextId}/pages/{pageId}', requirements: ['contextId' => '\d+', 'pageId' => '\d+'], postfix: 'application')]
	public function show(int $contextId, int $pageId): DataResponse {
		try {
			return new DataResponse($this->forViewer($contextId, $this->pageService->find($contextId, $pageId, $this->userId)));
		} catch (NotFoundError $e) {
			return $this->handleNotFoundError($e);
		} catch (Exception $e) {
			return $this->handleError($e);
		}
	}

	/**
	 * [api v2] Get a page of an application by its slug
	 *
	 * @param int $contextId ID of the application
	 * @param string $slug Slug of the page
	 * @return DataResponse<Http::STATUS_OK, TablesPage, array{}>|DataResponse<Http::STATUS_INTERNAL_SERVER_ERROR|Http::STATUS_NOT_FOUND, array{message: string}, array{}>
	 *
	 * 200: Page returned
	 * 404: Not found, also when the user has no access to the application or the page is limited to groups the user is in none of
	 */
	#[NoAdminRequired]
	#[RequirePermission(permission: Application::PERMISSION_READ, type: 'context', idParam: 'contextId')]
	#[ApiRoute(verb: 'GET', url: '/api/2/contexts/{contextId}/pages/{slug}', requirements: ['contextId' => '\d+', 'slug' => '[a-z][a-z0-9_]*'])]
	#[ApiRoute(verb: 'GET', url: '/api/2/applications/{contextId}/pages/{slug}', requirements: ['contextId' => '\d+', 'slug' => '[a-z][a-z0-9_]*'], postfix: 'application')]
	public function showBySlug(int $contextId, string $slug): DataResponse {
		try {
			return new DataResponse($this->forViewer($contextId, $this->pageService->findBySlug($contextId, $slug, $this->userId)));
		} catch (NotFoundError $e) {
			return $this->handleNotFoundError($e);
		} catch (Exception $e) {
			return $this->handleError($e);
		}
	}

	/**
	 * [api v2] Limit a page of an application to groups
	 *
	 * A member in none of the groups does not get the page; opening it answers 404. The
	 * groups never grant access to the data on the page. Managers always see every page.
	 *
	 * @param int $contextId ID of the application
	 * @param int $pageId ID of the page
	 * @param list<string>|null $groups Group ids; null or an empty list shows the page to everyone
	 * @return DataResponse<Http::STATUS_OK, TablesPage, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_INTERNAL_SERVER_ERROR, array{message: string}, array{}>
	 *
	 * 200: Groups stored
	 * 400: Not a list of existing group ids, or more than 50
	 * 403: No permissions
	 * 404: Not found
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 20, period: 60)]
	#[RequirePermission(permission: Application::PERMISSION_MANAGE, type: 'context', idParam: 'contextId')]
	#[ApiRoute(verb: 'PUT', url: '/api/2/contexts/{contextId}/pages/{pageId}/groups', requirements: ['contextId' => '\d+', 'pageId' => '\d+'])]
	#[ApiRoute(verb: 'PUT', url: '/api/2/applications/{contextId}/pages/{pageId}/groups', requirements: ['contextId' => '\d+', 'pageId' => '\d+'], postfix: 'application')]
	public function groups(int $contextId, int $pageId, ?array $groups = null): DataResponse {
		try {
			return new DataResponse($this->pageService->setGroups($contextId, $pageId, $groups, $this->userId));
		} catch (BadRequestError $e) {
			return $this->handleBadRequestError($e);
		} catch (NotFoundError $e) {
			return $this->handleNotFoundError($e);
		} catch (PermissionError $e) {
			return $this->handlePermissionError($e);
		} catch (Exception $e) {
			return $this->handleError($e);
		}
	}

	/**
	 * [api v2] Limit a widget of a page to groups
	 *
	 * A member in none of the groups does not get the widget, nor the widgets inside it.
	 * The groups never grant access to the data the widget shows.
	 *
	 * @param int $contextId ID of the application
	 * @param int $pageId ID of the page
	 * @param int $widgetId ID of the widget
	 * @param list<string>|null $groups Group ids; null or an empty list shows the widget to everyone
	 * @return DataResponse<Http::STATUS_OK, TablesPage, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_INTERNAL_SERVER_ERROR, array{message: string}, array{}>
	 *
	 * 200: Groups stored, the page returned with its widgets
	 * 400: Not a list of existing group ids, or more than 50
	 * 403: No permissions
	 * 404: Not found
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 20, period: 60)]
	#[RequirePermission(permission: Application::PERMISSION_MANAGE, type: 'context', idParam: 'contextId')]
	#[ApiRoute(verb: 'PUT', url: '/api/2/contexts/{contextId}/pages/{pageId}/widgets/{widgetId}/groups', requirements: ['contextId' => '\d+', 'pageId' => '\d+', 'widgetId' => '\d+'])]
	#[ApiRoute(verb: 'PUT', url: '/api/2/applications/{contextId}/pages/{pageId}/widgets/{widgetId}/groups', requirements: ['contextId' => '\d+', 'pageId' => '\d+', 'widgetId' => '\d+'], postfix: 'application')]
	public function widgetGroups(int $contextId, int $pageId, int $widgetId, ?array $groups = null): DataResponse {
		try {
			return new DataResponse($this->pageService->setWidgetGroups($contextId, $pageId, $widgetId, $groups, $this->userId));
		} catch (BadRequestError $e) {
			return $this->handleBadRequestError($e);
		} catch (NotFoundError $e) {
			return $this->handleNotFoundError($e);
		} catch (PermissionError $e) {
			return $this->handlePermissionError($e);
		} catch (Exception $e) {
			return $this->handleError($e);
		}
	}

	/**
	 * [api v2] Add a grid page or the settings page to an application
	 *
	 * @param int $contextId ID of the application
	 * @param string $title Title of the page
	 * @param string|null $slug Slug of the page, unique in the application and never changed; `page_<id>` when left out, a form reserved for automatic names
	 * @param string|null $icon Name of the icon shown with the title
	 * @param string|null $description Description of the page
	 * @param 'grid'|'settings' $pageType `grid` for a grid page, `settings` for the page that shows the settings of the application as a form (at most one)
	 * @return DataResponse<Http::STATUS_OK, TablesPage, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_INTERNAL_SERVER_ERROR, array{message: string}, array{}>
	 *
	 * 200: Page created
	 * 400: Invalid title, icon or description, an invalid or taken slug, or a second settings page
	 * 403: No permissions
	 * 404: Not found
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 20, period: 60)]
	#[RequirePermission(permission: Application::PERMISSION_MANAGE, type: 'context', idParam: 'contextId')]
	#[ApiRoute(verb: 'POST', url: '/api/2/contexts/{contextId}/pages', requirements: ['contextId' => '\d+'])]
	#[ApiRoute(verb: 'POST', url: '/api/2/applications/{contextId}/pages', requirements: ['contextId' => '\d+'], postfix: 'application')]
	public function createGridPage(int $contextId, string $title, ?string $slug = null, ?string $icon = null, ?string $description = null, string $pageType = Page::TYPE_GRID): DataResponse {
		try {
			return new DataResponse($this->pageService->createGridPage($contextId, $title, $slug, $icon, $description, $pageType));
		} catch (BadRequestError $e) {
			return $this->handleBadRequestError($e);
		} catch (NotFoundError $e) {
			return $this->handleNotFoundError($e);
		} catch (Exception $e) {
			return $this->handleError($e);
		}
	}

	/**
	 * [api v2] Add a detail page to an application
	 *
	 * A detail page shows one row of a table of the application. An application has at
	 * most one detail page per table.
	 *
	 * @param int $contextId ID of the application
	 * @param string $title Title of the page
	 * @param int $nodeRelId Node relation ID of the table in this application whose rows the page shows
	 * @param string|null $slug Slug of the page, unique in the application and never changed; `page_<id>` when left out, a form reserved for automatic names
	 * @param string|null $icon Name of the icon shown with the title
	 * @param string|null $description Description of the page
	 * @return DataResponse<Http::STATUS_OK, TablesPage, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_INTERNAL_SERVER_ERROR, array{message: string}, array{}>
	 *
	 * 200: Page created
	 * 400: Invalid title, icon or description, an invalid or taken slug, a node that is not a table of the application, or a table that already has a detail page
	 * 403: No permissions
	 * 404: Not found
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 20, period: 60)]
	#[RequirePermission(permission: Application::PERMISSION_MANAGE, type: 'context', idParam: 'contextId')]
	#[ApiRoute(verb: 'POST', url: '/api/2/contexts/{contextId}/detail-pages', requirements: ['contextId' => '\d+'])]
	#[ApiRoute(verb: 'POST', url: '/api/2/applications/{contextId}/detail-pages', requirements: ['contextId' => '\d+'], postfix: 'application')]
	public function createDetailPage(int $contextId, string $title, int $nodeRelId, ?string $slug = null, ?string $icon = null, ?string $description = null): DataResponse {
		try {
			return new DataResponse($this->pageService->createDetailPage($contextId, $title, $nodeRelId, $slug, $icon, $description));
		} catch (BadRequestError $e) {
			return $this->handleBadRequestError($e);
		} catch (NotFoundError $e) {
			return $this->handleNotFoundError($e);
		} catch (Exception $e) {
			return $this->handleError($e);
		}
	}

	/**
	 * [api v2] Add a form page to an application
	 *
	 * A form page creates one row of a table of the application. `form` lists the
	 * columns of that table it asks for, grouped into `steps` in the order they are shown,
	 * and `afterSubmit`: `confirm` to show `confirmation`, or `open` to open the new row.
	 * The row is created through the row routes of the table, which check the right to
	 * create rows there.
	 *
	 * @param int $contextId ID of the application
	 * @param string $title Title of the page
	 * @param int $nodeRelId Node relation ID of the table in this application the form creates rows in
	 * @param TablesFormConfig $form Steps and columns of the form
	 * @param string|null $slug Slug of the page, unique in the application and never changed; `page_<id>` when left out, a form reserved for automatic names
	 * @param string|null $icon Name of the icon shown with the title
	 * @param string|null $description Description of the page
	 * @return DataResponse<Http::STATUS_OK, TablesPage, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_INTERNAL_SERVER_ERROR, array{message: string}, array{}>
	 *
	 * 200: Page created
	 * 400: Invalid title, icon, description or form, an invalid or taken slug, a node that is not a table of the application, a column of another table, or a mandatory column left out
	 * 403: No permissions
	 * 404: Not found
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 20, period: 60)]
	#[RequirePermission(permission: Application::PERMISSION_MANAGE, type: 'context', idParam: 'contextId')]
	#[ApiRoute(verb: 'POST', url: '/api/2/contexts/{contextId}/form-pages', requirements: ['contextId' => '\d+'])]
	#[ApiRoute(verb: 'POST', url: '/api/2/applications/{contextId}/form-pages', requirements: ['contextId' => '\d+'], postfix: 'application')]
	public function createFormPage(int $contextId, string $title, int $nodeRelId, array $form, ?string $slug = null, ?string $icon = null, ?string $description = null): DataResponse {
		try {
			$formConfig = FormConfig::createFromInputArray($form);
		} catch (\InvalidArgumentException $e) {
			return new DataResponse(['message' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
		}
		try {
			return new DataResponse($this->pageService->createFormPage($contextId, $title, $nodeRelId, $formConfig, $slug, $icon, $description));
		} catch (BadRequestError $e) {
			return $this->handleBadRequestError($e);
		} catch (NotFoundError $e) {
			return $this->handleNotFoundError($e);
		} catch (Exception $e) {
			return $this->handleError($e);
		}
	}

	/**
	 * [api v2] Add a list page to an application
	 *
	 * A list page lists the rows of one table or view of the application, with list
	 * settings of its own, so one view can look different on two pages.
	 *
	 * @param int $contextId ID of the application
	 * @param string $title Title of the page
	 * @param int $nodeRelId Node relation ID of the table or view in this application whose rows the page lists
	 * @param string|null $slug Slug of the page, unique in the application and never changed; `page_<id>` when left out, a form reserved for automatic names
	 * @param string|null $icon Name of the icon shown with the title
	 * @param string|null $description Description of the page
	 * @return DataResponse<Http::STATUS_OK, TablesPage, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_INTERNAL_SERVER_ERROR, array{message: string}, array{}>
	 *
	 * 200: Page created
	 * 400: Invalid title, icon or description, an invalid or taken slug, or a node that is not a table or view of the application
	 * 403: No permissions
	 * 404: Not found
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 20, period: 60)]
	#[RequirePermission(permission: Application::PERMISSION_MANAGE, type: 'context', idParam: 'contextId')]
	#[ApiRoute(verb: 'POST', url: '/api/2/contexts/{contextId}/list-pages', requirements: ['contextId' => '\d+'])]
	#[ApiRoute(verb: 'POST', url: '/api/2/applications/{contextId}/list-pages', requirements: ['contextId' => '\d+'], postfix: 'application')]
	public function createListPage(int $contextId, string $title, int $nodeRelId, ?string $slug = null, ?string $icon = null, ?string $description = null): DataResponse {
		try {
			return new DataResponse($this->pageService->createListPage($contextId, $title, $nodeRelId, $slug, $icon, $description));
		} catch (BadRequestError $e) {
			return $this->handleBadRequestError($e);
		} catch (NotFoundError $e) {
			return $this->handleNotFoundError($e);
		} catch (Exception $e) {
			return $this->handleError($e);
		}
	}

	/**
	 * [api v2] Add a features and roadmap page to an application
	 *
	 * @param int $contextId ID of the application
	 * @param string $title Title of the page
	 * @param string|null $slug Slug of the page, unique in the application and never changed; `page_<id>` when left out, a form reserved for automatic names
	 * @param string|null $icon Name of the icon shown with the title
	 * @param string|null $description Description of the page
	 * @param array<string, mixed>|null $settings The lists `features` and `roadmap`, each entry with a title, a description and, for roadmap items, a status (inProgress, planned or done)
	 * @return DataResponse<Http::STATUS_OK, TablesPage, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_INTERNAL_SERVER_ERROR, array{message: string}, array{}>
	 *
	 * 200: Page created
	 * 400: Invalid title, icon, description or settings, or an invalid or taken slug
	 * 403: No permissions
	 * 404: Not found
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 20, period: 60)]
	#[RequirePermission(permission: Application::PERMISSION_MANAGE, type: 'context', idParam: 'contextId')]
	#[ApiRoute(verb: 'POST', url: '/api/2/applications/{contextId}/roadmap-pages', requirements: ['contextId' => '\d+'], postfix: 'application')]
	public function createRoadmapPage(int $contextId, string $title, ?string $slug = null, ?string $icon = null, ?string $description = null, ?array $settings = null): DataResponse {
		try {
			return new DataResponse($this->pageService->createRoadmapPage($contextId, $title, $slug, $icon, $description, $settings));
		} catch (BadRequestError $e) {
			return $this->handleBadRequestError($e);
		} catch (NotFoundError $e) {
			return $this->handleNotFoundError($e);
		} catch (Exception $e) {
			return $this->handleError($e);
		}
	}

	/**
	 * [api v2] Change a page or its widgets
	 *
	 * Fields left out keep their value; an empty icon or description removes it. A given
	 * `widgets` list replaces the widgets of the page, a grid page or the start page:
	 * listed widgets with an `id` are updated, others are added, and widgets not listed
	 * are deleted.
	 *
	 * A widget has a `type`, `gridX`, `gridY`, `gridWidth` and `gridHeight` on a grid of
	 * 12 columns, `settings` following the schema of its type, and optionally an `id`,
	 * `title`, `icon` and `description`. A data widget's `source` is `{nodeRelId}` of a
	 * table or view of this application, or null.
	 *
	 * A widget in a tab of a tabs widget names that tabs widget by `parentIndex`, its
	 * position in `widgets`, or by `parentId`, the `id` of a widget listed in the same
	 * request, so a page read from the API can be sent back as it is. `parentTab` is the
	 * `key` of the tab in the tabs widget's `tabs` setting. A widget in a tab is placed on
	 * the tab's own grid of 12 columns, with rows counted from the top of the tab. Tabs go
	 * one level deep: a tabs widget sits on the page itself and holds no tabs widget.
	 *
	 * The response lists the widgets of the page and of all its tabs in one list, ordered
	 * by row, so a widget can come before its tabs widget.
	 *
	 * @param int $contextId ID of the application
	 * @param int $pageId ID of the page
	 * @param string|null $title New title
	 * @param string|null $slug Slug of the page; it never changes, so only the current slug is accepted
	 * @param string|null $icon New icon name, empty to remove it
	 * @param string|null $description New description, empty to remove it
	 * @param list<TablesWidgetInput>|null $widgets All widgets of the page
	 * @param int|null $version The version of the page the widgets or settings were edited from, needed with either
	 * @param int|null $nodeRelId Node relation ID of the table in this application a detail page shows rows of or a form page creates rows in, or of the table or view a list page lists; only for detail, form and list pages. A list page bound again loses its list settings
	 * @param TablesFormConfig|null $form Steps and columns of a form page; only for form pages
	 * @param array<string, mixed>|null $settings All entries of a roadmap page: the lists `features` and `roadmap`, as for a new roadmap page
	 * @return DataResponse<Http::STATUS_OK, TablesPage, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_INTERNAL_SERVER_ERROR, array{message: string}, array{}>
	 *
	 * 200: Page updated
	 * 400: Invalid page field, widget or settings, settings for a page that is not a roadmap page, a widget file of a type it cannot show, a slug other than the one of the page, a widget id that is not on the page, too many widgets, or a table binding that is not allowed
	 * 403: No permissions
	 * 404: Not found
	 * 409: The page was saved by someone else since the given version
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 60, period: 60)]
	#[RequirePermission(permission: Application::PERMISSION_MANAGE, type: 'context', idParam: 'contextId')]
	#[ApiRoute(verb: 'PATCH', url: '/api/2/contexts/{contextId}/pages/{pageId}', requirements: ['contextId' => '\d+', 'pageId' => '\d+'])]
	#[ApiRoute(verb: 'PATCH', url: '/api/2/applications/{contextId}/pages/{pageId}', requirements: ['contextId' => '\d+', 'pageId' => '\d+'], postfix: 'application')]
	public function update(int $contextId, int $pageId, ?string $title = null, ?string $slug = null, ?string $icon = null, ?string $description = null, ?array $widgets = null, ?int $version = null, ?int $nodeRelId = null, ?array $form = null, ?array $settings = null): DataResponse {
		try {
			$formConfig = $form === null ? null : FormConfig::createFromInputArray($form);
		} catch (\InvalidArgumentException $e) {
			return new DataResponse(['message' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
		}
		try {
			if ($widgets !== null) {
				$this->widgetFileTypes->assertFileTypes($widgets, $this->userId);
			}
			return new DataResponse($this->pageService->update($contextId, $pageId, $title, $slug, $icon, $description, $widgets, $version, $nodeRelId, $formConfig, $settings));
		} catch (BadRequestError $e) {
			return $this->handleBadRequestError($e);
		} catch (ConflictError $e) {
			return $this->handleConflictError($e);
		} catch (NotFoundError $e) {
			return $this->handleNotFoundError($e);
		} catch (Exception $e) {
			return $this->handleError($e);
		}
	}

	/**
	 * [api v2] Set the sidebar tabs of a detail page
	 *
	 * Tabs that are not listed follow in the default order. An empty list restores the default sidebar.
	 *
	 * @param int $contextId ID of the application
	 * @param int $pageId ID of the detail page
	 * @param list<array{tab: string, visible?: bool, columnIds?: list<int>}> $tabs The tabs in the order the sidebar shows them; `columnIds` names the file or relation columns of the page's table a tab reads
	 * @return DataResponse<Http::STATUS_OK, list<TablesSidebarTab>, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_INTERNAL_SERVER_ERROR, array{message: string}, array{}>
	 *
	 * 200: The sidebar as the page shows it now
	 * 400: A tab or column does not fit the page
	 * 403: No permissions
	 * 404: Not found
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 20, period: 60)]
	#[RequirePermission(permission: Application::PERMISSION_MANAGE, type: 'context', idParam: 'contextId')]
	#[ApiRoute(verb: 'PUT', url: '/api/2/contexts/{contextId}/pages/{pageId}/sidebar', requirements: ['contextId' => '\d+', 'pageId' => '\d+'])]
	#[ApiRoute(verb: 'PUT', url: '/api/2/applications/{contextId}/pages/{pageId}/sidebar', requirements: ['contextId' => '\d+', 'pageId' => '\d+'], postfix: 'application')]
	public function updateSidebar(int $contextId, int $pageId, array $tabs = []): DataResponse {
		try {
			return new DataResponse($this->pageSidebarService->save($contextId, $pageId, $tabs, $this->userId));
		} catch (BadRequestError $e) {
			return $this->handleBadRequestError($e);
		} catch (PermissionError $e) {
			return $this->handlePermissionError($e);
		} catch (NotFoundError $e) {
			return $this->handleNotFoundError($e);
		} catch (\JsonException|Exception $e) {
			return $this->handleError($e);
		}
	}

	/**
	 * [api v2] Set the list settings of a list page
	 *
	 * The settings choose the columns the list shows, up to three sort rules, the columns
	 * offered as quick filters and whether a row opens its detail page. Every column must
	 * be one the page's table or view shows. Null or an empty object returns the page to
	 * the list of its table or view.
	 *
	 * @param int $contextId ID of the application
	 * @param int $pageId ID of the list page
	 * @param TablesPageList|null $listSettings The list settings, or null for the list of the table or view
	 * @return DataResponse<Http::STATUS_OK, TablesPage, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_INTERNAL_SERVER_ERROR, array{message: string}, array{}>
	 *
	 * 200: List settings saved
	 * 400: Not a list page, or invalid settings
	 * 403: No permissions
	 * 404: Not found
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 60, period: 60)]
	#[RequirePermission(permission: Application::PERMISSION_MANAGE, type: 'context', idParam: 'contextId')]
	#[ApiRoute(verb: 'PUT', url: '/api/2/contexts/{contextId}/pages/{pageId}/list', requirements: ['contextId' => '\d+', 'pageId' => '\d+'])]
	#[ApiRoute(verb: 'PUT', url: '/api/2/applications/{contextId}/pages/{pageId}/list', requirements: ['contextId' => '\d+', 'pageId' => '\d+'], postfix: 'application')]
	public function updateListSettings(int $contextId, int $pageId, ?array $listSettings = null): DataResponse {
		try {
			return new DataResponse($this->pageListService->setListSettings($contextId, $pageId, $listSettings, $this->userId));
		} catch (BadRequestError $e) {
			return $this->handleBadRequestError($e);
		} catch (PermissionError $e) {
			return $this->handlePermissionError($e);
		} catch (NotFoundError $e) {
			return $this->handleNotFoundError($e);
		} catch (Exception $e) {
			return $this->handleError($e);
		}
	}

	/**
	 * [api v2] Delete a page with its widgets
	 *
	 * The start page of an application cannot be deleted.
	 *
	 * @param int $contextId ID of the application
	 * @param int $pageId ID of the page
	 * @return DataResponse<Http::STATUS_OK, TablesPage, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_INTERNAL_SERVER_ERROR, array{message: string}, array{}>
	 *
	 * 200: Page deleted
	 * 400: The page is the start page
	 * 403: No permissions
	 * 404: Not found
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 20, period: 60)]
	#[RequirePermission(permission: Application::PERMISSION_MANAGE, type: 'context', idParam: 'contextId')]
	#[ApiRoute(verb: 'DELETE', url: '/api/2/contexts/{contextId}/pages/{pageId}', requirements: ['contextId' => '\d+', 'pageId' => '\d+'])]
	#[ApiRoute(verb: 'DELETE', url: '/api/2/applications/{contextId}/pages/{pageId}', requirements: ['contextId' => '\d+', 'pageId' => '\d+'], postfix: 'application')]
	public function destroy(int $contextId, int $pageId): DataResponse {
		try {
			return new DataResponse($this->pageService->delete($contextId, $pageId));
		} catch (BadRequestError $e) {
			return $this->handleBadRequestError($e);
		} catch (NotFoundError $e) {
			return $this->handleNotFoundError($e);
		} catch (Exception $e) {
			return $this->handleError($e);
		}
	}

	/**
	 * [api v2] Get the widget types a page can hold
	 *
	 * Every type carries the schema of its settings and whether it shows a table or view.
	 *
	 * @return DataResponse<Http::STATUS_OK, list<TablesWidgetType>, array{}>
	 *
	 * 200: Widget types returned
	 */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'GET', url: '/api/2/widget-types')]
	public function widgetTypes(): DataResponse {
		// a type without settings shows them as {}, the object the schema promises
		return new DataResponse(array_values(array_map(
			static fn (array $type): array => $type['settings'] === [] ? ['settings' => new \stdClass()] + $type : $type,
			$this->gridWidgetTypes->all(),
		)));
	}

	/**
	 * The page as this user may see it. Someone who cannot manage the application does not
	 * get a link to a table or view they cannot read, so its id and title stay hidden:
	 * a link widget is left out, a links widget loses that item. A manager gets every widget: a save replaces the widgets of a page, so a
	 * widget left out of what they loaded would be deleted by their next save.
	 *
	 * @psalm-param TablesPage $page
	 * @psalm-return TablesPage
	 */
	private function forViewer(int $contextId, array $page): array {
		if (!is_array($page['widgets'] ?? null) || $this->permissionsService->canManageContextById($contextId, $this->userId)) {
			return $page;
		}
		$widgets = [];
		foreach ($page['widgets'] as $widget) {
			if (!is_array($widget) || !is_array($widget['settings'] ?? null)) {
				$widgets[] = $widget;
				continue;
			}
			$type = $widget['type'] ?? null;
			$readable = GridWidgetTypes::mapLinks($widget['settings'], fn (array $link): array => $this->canOpen($link) ? $link : []);
			if ($type === GridWidgetTypes::TYPE_LINK && ($readable['link'] ?? []) === []) {
				continue;
			}
			$widget['settings'] = $readable;
			$widgets[] = $widget;
		}
		$page['widgets'] = $widgets;
		return $page;
	}

	/**
	 * @psalm-param TablesWidgetLink $link
	 */
	private function canOpen(array $link): bool {
		if (GridWidgetTypes::isBroken($link)) {
			return false;
		}
		if ($link['kind'] !== 'table' && $link['kind'] !== 'view') {
			return true;
		}
		return ctype_digit($link['target'])
			&& $this->permissionsService->canReadRowsByElementId((int)$link['target'], $link['kind'], $this->userId);
	}

	/**
	 * [api v2] List the tables and views a widget of the application may show
	 *
	 * Only the tables and views of the application the requesting person may read.
	 *
	 * @param int $contextId ID of the application
	 * @return DataResponse<Http::STATUS_OK, list<array{nodeRelId: int, type: 'table'|'view', id: int, title: string}>, array{}>|DataResponse<Http::STATUS_INTERNAL_SERVER_ERROR|Http::STATUS_NOT_FOUND|Http::STATUS_FORBIDDEN, array{message: string}, array{}>
	 *
	 * 200: Sources returned
	 * 403: No permissions
	 * 404: Not found
	 */
	#[NoAdminRequired]
	#[RequirePermission(permission: Application::PERMISSION_MANAGE, type: 'context', idParam: 'contextId')]
	#[ApiRoute(verb: 'GET', url: '/api/2/contexts/{contextId}/widget-sources', requirements: ['contextId' => '\d+'])]
	#[ApiRoute(verb: 'GET', url: '/api/2/applications/{contextId}/widget-sources', requirements: ['contextId' => '\d+'], postfix: 'application')]
	public function widgetSources(int $contextId): DataResponse {
		try {
			return new DataResponse($this->widgetSourceService->listSources($contextId, $this->userId));
		} catch (PermissionError $e) {
			return $this->handlePermissionError($e);
		} catch (DoesNotExistException $e) {
			return $this->handleNotFoundError(new NotFoundError($e->getMessage()));
		} catch (\Throwable $e) {
			return $this->handleError($e);
		}
	}

	/**
	 * [api v2] List the columns of one widget source
	 *
	 * @param int $contextId ID of the application
	 * @param int $nodeRelId the source, as listed by the widget sources
	 * @return DataResponse<Http::STATUS_OK, list<array{id: int, title: string, type: string, subtype: string}>, array{}>|DataResponse<Http::STATUS_INTERNAL_SERVER_ERROR|Http::STATUS_NOT_FOUND|Http::STATUS_FORBIDDEN, array{message: string}, array{}>
	 *
	 * 200: Columns returned, in the order the source shows them
	 * 403: No permissions
	 * 404: Not found, also when the source is not a readable table or view of the application
	 */
	#[NoAdminRequired]
	#[RequirePermission(permission: Application::PERMISSION_MANAGE, type: 'context', idParam: 'contextId')]
	#[ApiRoute(verb: 'GET', url: '/api/2/contexts/{contextId}/widget-sources/{nodeRelId}/columns', requirements: ['contextId' => '\d+', 'nodeRelId' => '\d+'])]
	#[ApiRoute(verb: 'GET', url: '/api/2/applications/{contextId}/widget-sources/{nodeRelId}/columns', requirements: ['contextId' => '\d+', 'nodeRelId' => '\d+'], postfix: 'application')]
	public function widgetSourceColumns(int $contextId, int $nodeRelId): DataResponse {
		try {
			return new DataResponse($this->widgetSourceService->listFields($contextId, $nodeRelId, $this->userId));
		} catch (PermissionError $e) {
			return $this->handlePermissionError($e);
		} catch (NotFoundError $e) {
			return $this->handleNotFoundError($e);
		} catch (DoesNotExistException $e) {
			return $this->handleNotFoundError(new NotFoundError($e->getMessage()));
		} catch (\Throwable $e) {
			return $this->handleError($e);
		}
	}
}
