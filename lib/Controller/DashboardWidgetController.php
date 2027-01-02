<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Controller;

use OCA\Tables\Errors\NotFoundError;
use OCA\Tables\Service\DashboardWidgetService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\ApiRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\IL10N;
use OCP\IRequest;
use Psr\Log\LoggerInterface;

class DashboardWidgetController extends AOCSController {
	public function __construct(
		IRequest $request,
		LoggerInterface $logger,
		IL10N $n,
		string $userId,
		private readonly DashboardWidgetService $dashboardWidgetService,
	) {
		parent::__construct($request, $logger, $n, $userId);
	}

	/**
	 * [api v2] List the Nextcloud Dashboard widgets a page can show
	 *
	 * @return DataResponse<Http::STATUS_OK, list<array{id: string, title: string, iconClass: string, url: string|null}>, array{}>|DataResponse<Http::STATUS_INTERNAL_SERVER_ERROR, array{message: string}, array{}>
	 *
	 * 200: Widgets returned
	 */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'GET', url: '/api/2/dashboard-widgets')]
	public function index(): DataResponse {
		try {
			return new DataResponse($this->dashboardWidgetService->findAll());
		} catch (\Throwable $e) {
			return $this->handleError($e);
		}
	}

	/**
	 * [api v2] Get the items of a Nextcloud Dashboard widget for the current user
	 *
	 * @param string $widgetId Id of the Dashboard widget
	 * @param int $limit Most items to return
	 * @return DataResponse<Http::STATUS_OK, list<array{title: string, subtitle: string, link: string, iconUrl: string, sinceId: string}>, array{}>|DataResponse<Http::STATUS_INTERNAL_SERVER_ERROR|Http::STATUS_NOT_FOUND, array{message: string}, array{}>
	 *
	 * 200: Items returned
	 * 404: No widget with this id can be shown
	 */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'GET', url: '/api/2/dashboard-widgets/{widgetId}/items', requirements: ['widgetId' => '[A-Za-z0-9_.-]+'])]
	public function items(string $widgetId, int $limit = 7): DataResponse {
		try {
			return new DataResponse($this->dashboardWidgetService->findItems($widgetId, $this->userId, $limit));
		} catch (NotFoundError $e) {
			return $this->handleNotFoundError($e);
		} catch (\Throwable $e) {
			return $this->handleError($e);
		}
	}
}
