<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Controller;

use OCA\Tables\AppInfo\Application;
use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Errors\NotFoundError;
use OCA\Tables\Errors\PermissionError;
use OCA\Tables\Middleware\Attribute\RequirePermission;
use OCA\Tables\ResponseDefinitions;
use OCA\Tables\Service\PageActionService;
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
 */
class PageActionController extends AOCSController {
	public function __construct(
		IRequest $request,
		LoggerInterface $logger,
		IL10N $n,
		string $userId,
		private readonly PageActionService $pageActionService,
		private readonly PageService $pageService,
	) {
		parent::__construct($request, $logger, $n, $userId);
	}

	/**
	 * [api v2] Set the actions of a page
	 *
	 * Replaces the buttons of a page. Kinds: open_page opens a page of the same application,
	 * settings {page: slug}; set_value writes one cell of the row the page is opened with,
	 * settings {nodeRelId, columnId, value}; create_row adds a row to a table or view of the
	 * application, settings {nodeRelId, values: [{columnId, value}], page: slug or null}, and
	 * opens it on that page when one is named. Running an action goes through the page and
	 * rows routes, so their checks apply.
	 *
	 * @param int $contextId ID of the application
	 * @param int $pageId ID of the page
	 * @param list<array{id: string, label: string, icon: ?string, kind: string, settings: array<string, mixed>}>|null $actions The actions; null or an empty list removes them
	 * @return DataResponse<Http::STATUS_OK, TablesPage, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_INTERNAL_SERVER_ERROR, array{message: string}, array{}>
	 *
	 * 200: Actions stored, the page returned with them
	 * 400: Invalid actions, an unknown kind or a page that is not in the application
	 * 403: No permissions
	 * 404: Not found
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 30, period: 60)]
	#[RequirePermission(permission: Application::PERMISSION_MANAGE, type: 'context', idParam: 'contextId')]
	#[ApiRoute(verb: 'PUT', url: '/api/2/contexts/{contextId}/pages/{pageId}/actions', requirements: ['contextId' => '\d+', 'pageId' => '\d+'])]
	public function update(int $contextId, int $pageId, ?array $actions = null): DataResponse {
		try {
			$this->pageActionService->setActions($contextId, $pageId, $actions, $this->userId);
			return new DataResponse($this->pageService->find($contextId, $pageId));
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
	 * [api v2] Set the actions of a widget
	 *
	 * Replaces the buttons of a widget on a page. The kinds and their settings are those of
	 * the actions of a page.
	 *
	 * @param int $contextId ID of the application
	 * @param int $pageId ID of the page
	 * @param int $widgetId ID of the widget
	 * @param list<array{id: string, label: string, icon: ?string, kind: string, settings: array<string, mixed>}>|null $actions The actions; null or an empty list removes them
	 * @return DataResponse<Http::STATUS_OK, TablesPage, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_INTERNAL_SERVER_ERROR, array{message: string}, array{}>
	 *
	 * 200: Actions stored, the page returned with its widgets
	 * 400: Invalid actions, an unknown kind or a page that is not in the application
	 * 403: No permissions
	 * 404: Not found
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 30, period: 60)]
	#[RequirePermission(permission: Application::PERMISSION_MANAGE, type: 'context', idParam: 'contextId')]
	#[ApiRoute(verb: 'PUT', url: '/api/2/contexts/{contextId}/pages/{pageId}/widgets/{widgetId}/actions', requirements: ['contextId' => '\d+', 'pageId' => '\d+', 'widgetId' => '\d+'])]
	public function updateWidget(int $contextId, int $pageId, int $widgetId, ?array $actions = null): DataResponse {
		try {
			$this->pageActionService->setWidgetActions($contextId, $pageId, $widgetId, $actions, $this->userId);
			return new DataResponse($this->pageService->find($contextId, $pageId));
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
}
