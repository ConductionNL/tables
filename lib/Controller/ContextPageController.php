<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Controller;

use OCA\Tables\AppInfo\Application;
use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Errors\ConflictError;
use OCA\Tables\Errors\NotFoundError;
use OCA\Tables\Middleware\Attribute\RequirePermission;
use OCA\Tables\Model\FormConfig;
use OCA\Tables\ResponseDefinitions;
use OCA\Tables\Service\GridWidgetTypes;
use OCA\Tables\Service\PageService;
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
 * @psalm-import-type TablesFormConfig from ResponseDefinitions
 * @psalm-import-type TablesWidgetType from ResponseDefinitions
 * @psalm-import-type TablesWidgetInput from ResponseDefinitions
 */
class ContextPageController extends AOCSController {
	public function __construct(
		IRequest $request,
		LoggerInterface $logger,
		IL10N $n,
		string $userId,
		private readonly PageService $pageService,
		private readonly GridWidgetTypes $gridWidgetTypes,
	) {
		parent::__construct($request, $logger, $n, $userId);
	}

	/**
	 * [api v2] Get a page of an application with its widgets
	 *
	 * @param int $contextId ID of the application
	 * @param int $pageId ID of the page
	 * @return DataResponse<Http::STATUS_OK, TablesPage, array{}>|DataResponse<Http::STATUS_INTERNAL_SERVER_ERROR|Http::STATUS_NOT_FOUND, array{message: string}, array{}>
	 *
	 * 200: Page returned
	 * 404: Not found, also when the user has no access to the application
	 */
	#[NoAdminRequired]
	#[RequirePermission(permission: Application::PERMISSION_READ, type: 'context', idParam: 'contextId')]
	#[ApiRoute(verb: 'GET', url: '/api/2/contexts/{contextId}/pages/{pageId}', requirements: ['contextId' => '\d+', 'pageId' => '\d+'])]
	public function show(int $contextId, int $pageId): DataResponse {
		try {
			return new DataResponse($this->pageService->find($contextId, $pageId));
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
	 * 404: Not found, also when the user has no access to the application
	 */
	#[NoAdminRequired]
	#[RequirePermission(permission: Application::PERMISSION_READ, type: 'context', idParam: 'contextId')]
	#[ApiRoute(verb: 'GET', url: '/api/2/contexts/{contextId}/pages/{slug}', requirements: ['contextId' => '\d+', 'slug' => '[a-z][a-z0-9_]*'])]
	public function showBySlug(int $contextId, string $slug): DataResponse {
		try {
			return new DataResponse($this->pageService->findBySlug($contextId, $slug));
		} catch (NotFoundError $e) {
			return $this->handleNotFoundError($e);
		} catch (Exception $e) {
			return $this->handleError($e);
		}
	}

	/**
	 * [api v2] Add a grid page to an application
	 *
	 * @param int $contextId ID of the application
	 * @param string $title Title of the page
	 * @param string|null $slug Slug of the page, unique in the application and never changed; `page_<id>` when left out, a form reserved for automatic names
	 * @param string|null $icon Name of the icon shown with the title
	 * @param string|null $description Description of the page
	 * @return DataResponse<Http::STATUS_OK, TablesPage, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_INTERNAL_SERVER_ERROR, array{message: string}, array{}>
	 *
	 * 200: Page created
	 * 400: Invalid title, icon or description, or an invalid or taken slug
	 * 403: No permissions
	 * 404: Not found
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 20, period: 60)]
	#[RequirePermission(permission: Application::PERMISSION_MANAGE, type: 'context', idParam: 'contextId')]
	#[ApiRoute(verb: 'POST', url: '/api/2/contexts/{contextId}/pages', requirements: ['contextId' => '\d+'])]
	public function createGridPage(int $contextId, string $title, ?string $slug = null, ?string $icon = null, ?string $description = null): DataResponse {
		try {
			return new DataResponse($this->pageService->createGridPage($contextId, $title, $slug, $icon, $description));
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
	 * @param int|null $version The version of the page the widgets were edited from, needed with widgets
	 * @param int|null $nodeRelId Node relation ID of the table in this application a detail page shows rows of, or a form page creates rows in; only for detail and form pages
	 * @param TablesFormConfig|null $form Steps and columns of a form page; only for form pages
	 * @return DataResponse<Http::STATUS_OK, TablesPage, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_INTERNAL_SERVER_ERROR, array{message: string}, array{}>
	 *
	 * 200: Page updated
	 * 400: Invalid page field or widget, a slug other than the one of the page, a widget id that is not on the page, too many widgets, or a table binding that is not allowed
	 * 403: No permissions
	 * 404: Not found
	 * 409: The page was saved by someone else since the given version
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 60, period: 60)]
	#[RequirePermission(permission: Application::PERMISSION_MANAGE, type: 'context', idParam: 'contextId')]
	#[ApiRoute(verb: 'PATCH', url: '/api/2/contexts/{contextId}/pages/{pageId}', requirements: ['contextId' => '\d+', 'pageId' => '\d+'])]
	public function update(int $contextId, int $pageId, ?string $title = null, ?string $slug = null, ?string $icon = null, ?string $description = null, ?array $widgets = null, ?int $version = null, ?int $nodeRelId = null, ?array $form = null): DataResponse {
		try {
			$formConfig = $form === null ? null : FormConfig::createFromInputArray($form);
		} catch (\InvalidArgumentException $e) {
			return new DataResponse(['message' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
		}
		try {
			return new DataResponse($this->pageService->update($contextId, $pageId, $title, $slug, $icon, $description, $widgets, $version, $nodeRelId, $formConfig));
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
}
