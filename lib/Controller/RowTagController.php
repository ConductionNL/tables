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
use OCA\Tables\Service\RowTagService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\ApiRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\AppFramework\Http\DataResponse;
use OCP\IL10N;
use OCP\IRequest;
use OCP\SystemTag\ISystemTag;
use Psr\Log\LoggerInterface;

/**
 * The system tags on a row, as the tags card of a detail page shows them.
 *
 * @psalm-import-type TablesTag from ResponseDefinitions
 */
class RowTagController extends AOCSController {
	public function __construct(
		IRequest $request,
		LoggerInterface $logger,
		IL10N $n,
		string $userId,
		private readonly RowTagService $rowTagService,
	) {
		parent::__construct($request, $logger, $n, $userId);
	}

	/**
	 * [api v2] The tags of a row that the user can see
	 *
	 * @param 'tables'|'views' $nodeCollection Whether the row is read through a table or a view
	 * @param int $nodeId The identifier of the table or view
	 * @param int $rowId The identifier of the row
	 * @return DataResponse<Http::STATUS_OK, list<TablesTag>, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_INTERNAL_SERVER_ERROR, array{message: string}, array{}>
	 *
	 * 200: Tags returned, ordered by name
	 * 400: Invalid request
	 * 403: No permissions
	 * 404: The row is not in this table or view
	 * 500: Internal error
	 */
	#[NoAdminRequired]
	#[RequirePermission(permission: Application::PERMISSION_READ, typeParam: 'nodeCollection')]
	#[ApiRoute(verb: 'GET', url: '/api/2/{nodeCollection}/{nodeId}/rows/{rowId}/tags', requirements: ['nodeCollection' => '(tables|views)', 'nodeId' => '(\d+)', 'rowId' => '(\d+)'])]
	public function index(string $nodeCollection, int $nodeId, int $rowId): DataResponse {
		[$tableId, $viewId] = $this->splitNode($nodeCollection, $nodeId);
		return $this->respond(fn (): array => $this->rowTagService->findForRow($rowId, $tableId, $viewId, $this->userId));
	}

	/**
	 * [api v2] Put a tag on a row
	 *
	 * @param 'tables'|'views' $nodeCollection Whether the row is edited through a table or a view
	 * @param int $nodeId The identifier of the table or view
	 * @param int $rowId The identifier of the row
	 * @param int $tagId The identifier of the system tag; one that is already on the row stays
	 * @return DataResponse<Http::STATUS_OK, list<TablesTag>, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_INTERNAL_SERVER_ERROR, array{message: string}, array{}>
	 *
	 * 200: The tags of the row afterwards
	 * 400: No such tag, or one the user may not assign
	 * 403: No permissions to edit the row
	 * 404: The row is not in this table or view
	 * 500: Internal error
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 20, period: 60)]
	#[RequirePermission(permission: Application::PERMISSION_UPDATE, typeParam: 'nodeCollection')]
	#[ApiRoute(verb: 'PUT', url: '/api/2/{nodeCollection}/{nodeId}/rows/{rowId}/tags/{tagId}', requirements: ['nodeCollection' => '(tables|views)', 'nodeId' => '(\d+)', 'rowId' => '(\d+)', 'tagId' => '(\d+)'])]
	public function assign(string $nodeCollection, int $nodeId, int $rowId, int $tagId): DataResponse {
		[$tableId, $viewId] = $this->splitNode($nodeCollection, $nodeId);
		return $this->respond(fn (): array => $this->rowTagService->assign($rowId, $tableId, $viewId, $tagId, $this->userId));
	}

	/**
	 * [api v2] Take a tag off a row
	 *
	 * @param 'tables'|'views' $nodeCollection Whether the row is edited through a table or a view
	 * @param int $nodeId The identifier of the table or view
	 * @param int $rowId The identifier of the row
	 * @param int $tagId The identifier of the system tag; one that is not on the row is no error
	 * @return DataResponse<Http::STATUS_OK, list<TablesTag>, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_INTERNAL_SERVER_ERROR, array{message: string}, array{}>
	 *
	 * 200: The tags of the row afterwards
	 * 400: No such tag, or one the user may not assign
	 * 403: No permissions to edit the row
	 * 404: The row is not in this table or view
	 * 500: Internal error
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 20, period: 60)]
	#[RequirePermission(permission: Application::PERMISSION_UPDATE, typeParam: 'nodeCollection')]
	#[ApiRoute(verb: 'DELETE', url: '/api/2/{nodeCollection}/{nodeId}/rows/{rowId}/tags/{tagId}', requirements: ['nodeCollection' => '(tables|views)', 'nodeId' => '(\d+)', 'rowId' => '(\d+)', 'tagId' => '(\d+)'])]
	public function unassign(string $nodeCollection, int $nodeId, int $rowId, int $tagId): DataResponse {
		[$tableId, $viewId] = $this->splitNode($nodeCollection, $nodeId);
		return $this->respond(fn (): array => $this->rowTagService->unassign($rowId, $tableId, $viewId, $tagId, $this->userId));
	}

	/**
	 * @param callable(): list<ISystemTag> $action
	 * @return DataResponse<Http::STATUS_OK, list<TablesTag>, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_INTERNAL_SERVER_ERROR, array{message: string}, array{}>
	 */
	private function respond(callable $action): DataResponse {
		try {
			return new DataResponse(array_map(
				static fn (ISystemTag $tag): array => ['id' => (int)$tag->getId(), 'name' => $tag->getName()],
				$action(),
			));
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

	/**
	 * @return array{0: int|null, 1: int|null} the table id and the view id, one of them null
	 */
	private function splitNode(string $nodeCollection, int $nodeId): array {
		return ConversionHelper::stringNodeType2Const($nodeCollection) === Application::NODE_TYPE_VIEW
			? [null, $nodeId]
			: [$nodeId, null];
	}
}
