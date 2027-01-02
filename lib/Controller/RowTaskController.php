<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Controller;

use OCA\Tables\AppInfo\Application;
use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Errors\InternalError;
use OCA\Tables\Errors\NotFoundError;
use OCA\Tables\Errors\PermissionError;
use OCA\Tables\Helper\ConversionHelper;
use OCA\Tables\Middleware\Attribute\RequirePermission;
use OCA\Tables\ResponseDefinitions;
use OCA\Tables\Service\RowTaskService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\ApiRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\IL10N;
use OCP\IRequest;
use Psr\Log\LoggerInterface;

/**
 * The tasks a row links to, as the tasks card of a detail page shows them.
 *
 * @psalm-import-type TablesRowTask from ResponseDefinitions
 */
class RowTaskController extends AOCSController {
	public function __construct(
		IRequest $request,
		LoggerInterface $logger,
		IL10N $n,
		string $userId,
		private readonly RowTaskService $rowTaskService,
	) {
		parent::__construct($request, $logger, $n, $userId);
	}

	/**
	 * [api v2] The open tasks linked from a row, by due date
	 *
	 * @param 'tables'|'views' $nodeCollection Whether the row is read through a table or a view
	 * @param int $nodeId The identifier of the table or view
	 * @param int $rowId The identifier of the row
	 * @return DataResponse<Http::STATUS_OK, list<TablesRowTask>, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_INTERNAL_SERVER_ERROR, array{message: string}, array{}>
	 *
	 * 200: Up to five tasks, overdue ones marked
	 * 400: Invalid request
	 * 403: No permissions
	 * 404: The row is not in this table or view
	 * 500: Internal error
	 */
	#[NoAdminRequired]
	#[RequirePermission(permission: Application::PERMISSION_READ, typeParam: 'nodeCollection')]
	#[ApiRoute(verb: 'GET', url: '/api/2/{nodeCollection}/{nodeId}/rows/{rowId}/tasks', requirements: ['nodeCollection' => '(tables|views)', 'nodeId' => '(\d+)', 'rowId' => '(\d+)'])]
	public function index(string $nodeCollection, int $nodeId, int $rowId): DataResponse {
		$isView = ConversionHelper::stringNodeType2Const($nodeCollection) === Application::NODE_TYPE_VIEW;
		try {
			return new DataResponse($this->rowTaskService->findForRow($rowId, $isView ? null : $nodeId, $isView ? $nodeId : null, $this->userId));
		} catch (BadRequestError $e) {
			return $this->handleBadRequestError($e);
		} catch (NotFoundError $e) {
			return $this->handleNotFoundError($e);
		} catch (PermissionError $e) {
			return $this->handlePermissionError($e);
		} catch (InternalError|\Exception $e) {
			return $this->handleError($e);
		}
	}
}
