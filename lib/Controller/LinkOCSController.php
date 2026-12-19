<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Controller;

use OCA\Tables\AppInfo\Application;
use OCA\Tables\Db\Link;
use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Errors\InternalError;
use OCA\Tables\Errors\NotFoundError;
use OCA\Tables\Errors\PermissionError;
use OCA\Tables\Helper\ConversionHelper;
use OCA\Tables\Middleware\Attribute\RequirePermission;
use OCA\Tables\ResponseDefinitions;
use OCA\Tables\Service\LinkService;
use OCA\Tables\Service\RowService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\ApiRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\IL10N;
use OCP\IRequest;
use Psr\Log\LoggerInterface;

/**
 * The links of a row to objects in other apps. A row is reached through the table or
 * view it is read in, so a row the node does not show is not found.
 *
 * @psalm-import-type TablesLink from ResponseDefinitions
 */
class LinkOCSController extends AOCSController {
	public function __construct(
		IRequest $request,
		LoggerInterface $logger,
		IL10N $n,
		string $userId,
		private readonly RowService $rowService,
		private readonly LinkService $linkService,
	) {
		parent::__construct($request, $logger, $n, $userId);
	}

	/**
	 * [api v2] List the links of a row
	 *
	 * @param 'tables'|'views' $nodeCollection Indicates whether the row is read in a table or a view
	 * @param int $nodeId The identifier of the table or view
	 * @param int $rowId The identifier of the row
	 * @return DataResponse<Http::STATUS_OK, list<TablesLink>, array{}>|DataResponse<Http::STATUS_FORBIDDEN|Http::STATUS_BAD_REQUEST|Http::STATUS_NOT_FOUND|Http::STATUS_INTERNAL_SERVER_ERROR, array{message: string}, array{}>
	 *
	 * 200: Links returned
	 * 400: Invalid request parameters
	 * 403: No permissions
	 * 404: The row is not in this table or view
	 * 500: Internal error
	 */
	#[NoAdminRequired]
	#[RequirePermission(permission: Application::PERMISSION_READ, typeParam: 'nodeCollection')]
	#[ApiRoute(verb: 'GET', url: '/api/2/{nodeCollection}/{nodeId}/rows/{rowId}/links', requirements: ['nodeCollection' => '(tables|views)', 'nodeId' => '(\d+)', 'rowId' => '(\d+)'])]
	public function getRowLinks(string $nodeCollection, int $nodeId, int $rowId): DataResponse {
		try {
			$this->assertRowInNode($nodeCollection, $nodeId, $rowId);
			$links = $this->linkService->findForRow($rowId, $this->userId);
			return new DataResponse(array_values(array_map(static fn (Link $link): array => $link->jsonSerialize(), $links)));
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
	 * [api v2] Count the links of a row
	 *
	 * The count follows the same rule as the list: a link the list does not show is not counted.
	 *
	 * @param 'tables'|'views' $nodeCollection Indicates whether the row is read in a table or a view
	 * @param int $nodeId The identifier of the table or view
	 * @param int $rowId The identifier of the row
	 * @return DataResponse<Http::STATUS_OK, array{count: non-negative-int}, array{}>|DataResponse<Http::STATUS_FORBIDDEN|Http::STATUS_BAD_REQUEST|Http::STATUS_NOT_FOUND|Http::STATUS_INTERNAL_SERVER_ERROR, array{message: string}, array{}>
	 *
	 * 200: Number of links returned
	 * 400: Invalid request parameters
	 * 403: No permissions
	 * 404: The row is not in this table or view
	 * 500: Internal error
	 */
	#[NoAdminRequired]
	#[RequirePermission(permission: Application::PERMISSION_READ, typeParam: 'nodeCollection')]
	#[ApiRoute(verb: 'GET', url: '/api/2/{nodeCollection}/{nodeId}/rows/{rowId}/links/count', requirements: ['nodeCollection' => '(tables|views)', 'nodeId' => '(\d+)', 'rowId' => '(\d+)'])]
	public function countRowLinks(string $nodeCollection, int $nodeId, int $rowId): DataResponse {
		try {
			$this->assertRowInNode($nodeCollection, $nodeId, $rowId);
			return new DataResponse(['count' => max(0, $this->linkService->countForRow($rowId, $this->userId))]);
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
	 * [api v2] List the rows that link to an object
	 *
	 * Lists the links that point at the object from rows the user may open, for
	 * example to show on a file which rows it belongs with.
	 *
	 * @param string $targetType The type of the object, for example file, deck-card, mail-message or tables_row
	 * @param string $targetId The identifier of the object within its type
	 * @return DataResponse<Http::STATUS_OK, list<TablesLink>, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_NOT_FOUND|Http::STATUS_INTERNAL_SERVER_ERROR, array{message: string}, array{}>
	 *
	 * 200: Links returned, only those from rows the user may open
	 * 400: Invalid request parameters
	 * 404: The object does not exist or the user may not open it
	 * 500: Internal error
	 */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'GET', url: '/api/2/links')]
	public function getLinksToObject(string $targetType, string $targetId): DataResponse {
		try {
			$links = $this->linkService->findToObject($targetType, $targetId, $this->userId);
			return new DataResponse(array_values(array_map(static fn (Link $link): array => $link->jsonSerialize(), $links)));
		} catch (BadRequestError $e) {
			return $this->handleBadRequestError($e);
		} catch (NotFoundError $e) {
			return $this->handleNotFoundError($e);
		} catch (InternalError|\Exception $e) {
			return $this->handleError($e);
		}
	}

	/**
	 * [api v2] Link a row to an object
	 *
	 * @param 'tables'|'views' $nodeCollection Indicates whether the row is read in a table or a view
	 * @param int $nodeId The identifier of the table or view
	 * @param int $rowId The identifier of the row
	 * @param string $targetType The type of the linked object, as the collaboration resources name it, for example file, deck-card, mail-message or tables_row; leave empty when giving a url
	 * @param string $targetId The identifier of the linked object within its type; leave empty when giving a url
	 * @param 'related'|'correspondence'|'attachment'|'parent' $linkType The role of the link
	 * @param string|null $note An optional note of at most 1000 characters
	 * @param string|null $url A URL of this instance that opens the object (a row, a table, an application or a file), used when no target type and id are given
	 * @return DataResponse<Http::STATUS_OK, TablesLink, array{}>|DataResponse<Http::STATUS_FORBIDDEN|Http::STATUS_BAD_REQUEST|Http::STATUS_NOT_FOUND|Http::STATUS_INTERNAL_SERVER_ERROR, array{message: string}, array{}>
	 *
	 * 200: Link created
	 * 400: Invalid request parameters, a URL that names no object Tables can link, or the object is already linked to the row in this role
	 * 403: No permissions
	 * 404: The row is not in this table or view, or the object to link does not exist or cannot be opened by the user
	 * 500: Internal error
	 */
	#[NoAdminRequired]
	#[RequirePermission(permission: Application::PERMISSION_UPDATE, typeParam: 'nodeCollection')]
	#[ApiRoute(verb: 'POST', url: '/api/2/{nodeCollection}/{nodeId}/rows/{rowId}/links', requirements: ['nodeCollection' => '(tables|views)', 'nodeId' => '(\d+)', 'rowId' => '(\d+)'])]
	public function createRowLink(string $nodeCollection, int $nodeId, int $rowId, string $targetType = '', string $targetId = '', string $linkType = Link::TYPE_RELATED, ?string $note = null, ?string $url = null): DataResponse {
		try {
			$this->assertRowInNode($nodeCollection, $nodeId, $rowId);
			$link = $url !== null && $targetType === '' && $targetId === ''
				? $this->linkService->createForRowFromUrl($rowId, $url, $linkType, $note, $this->userId)
				: $this->linkService->createForRow($rowId, $targetType, $targetId, $linkType, $note, $this->userId);
			return new DataResponse($link->jsonSerialize());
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
	 * Change the note of a link of a row
	 *
	 * @param 'tables'|'views' $nodeCollection Indicates whether the row is read in a table or a view
	 * @param int $nodeId The identifier of the table or view
	 * @param int $rowId The identifier of the row
	 * @param int $linkId The identifier of the link
	 * @param string|null $note The new note, at most 1000 characters; null or empty removes it
	 * @return DataResponse<Http::STATUS_OK, TablesLink, array{}>|DataResponse<Http::STATUS_FORBIDDEN|Http::STATUS_BAD_REQUEST|Http::STATUS_NOT_FOUND|Http::STATUS_INTERNAL_SERVER_ERROR, array{message: string}, array{}>
	 *
	 * 200: Note changed, the link returned
	 * 400: Invalid request parameters
	 * 403: No permissions
	 * 404: The row is not in this table or view, or the link does not start at this row
	 * 500: Internal error
	 */
	#[NoAdminRequired]
	#[RequirePermission(permission: Application::PERMISSION_UPDATE, typeParam: 'nodeCollection')]
	#[ApiRoute(verb: 'PUT', url: '/api/2/{nodeCollection}/{nodeId}/rows/{rowId}/links/{linkId}', requirements: ['nodeCollection' => '(tables|views)', 'nodeId' => '(\d+)', 'rowId' => '(\d+)', 'linkId' => '(\d+)'])]
	public function updateRowLinkNote(string $nodeCollection, int $nodeId, int $rowId, int $linkId, ?string $note = null): DataResponse {
		try {
			$this->assertRowInNode($nodeCollection, $nodeId, $rowId);
			return new DataResponse($this->linkService->changeNote($linkId, $note, $this->userId, $rowId)->jsonSerialize());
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
	 * [api v2] Remove a link of a row
	 *
	 * @param 'tables'|'views' $nodeCollection Indicates whether the row is read in a table or a view
	 * @param int $nodeId The identifier of the table or view
	 * @param int $rowId The identifier of the row
	 * @param int $linkId The identifier of the link
	 * @return DataResponse<Http::STATUS_OK, TablesLink, array{}>|DataResponse<Http::STATUS_FORBIDDEN|Http::STATUS_BAD_REQUEST|Http::STATUS_NOT_FOUND|Http::STATUS_INTERNAL_SERVER_ERROR, array{message: string}, array{}>
	 *
	 * 200: Link removed, the removed link returned
	 * 400: Invalid request parameters
	 * 403: No permissions
	 * 404: The row is not in this table or view, or the link does not start at this row
	 * 500: Internal error
	 */
	#[NoAdminRequired]
	#[RequirePermission(permission: Application::PERMISSION_UPDATE, typeParam: 'nodeCollection')]
	#[ApiRoute(verb: 'DELETE', url: '/api/2/{nodeCollection}/{nodeId}/rows/{rowId}/links/{linkId}', requirements: ['nodeCollection' => '(tables|views)', 'nodeId' => '(\d+)', 'rowId' => '(\d+)', 'linkId' => '(\d+)'])]
	public function deleteRowLink(string $nodeCollection, int $nodeId, int $rowId, int $linkId): DataResponse {
		try {
			$this->assertRowInNode($nodeCollection, $nodeId, $rowId);
			return new DataResponse($this->linkService->delete($linkId, $this->userId, $rowId)->jsonSerialize());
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
	 * @throws NotFoundError When the node does not show the row.
	 * @throws PermissionError
	 * @throws InternalError
	 */
	private function assertRowInNode(string $nodeCollection, int $nodeId, int $rowId): void {
		$nodeType = ConversionHelper::stringNodeType2Const($nodeCollection);
		$tableId = $nodeType === Application::NODE_TYPE_TABLE ? $nodeId : null;
		$viewId = $nodeType === Application::NODE_TYPE_VIEW ? $nodeId : null;
		$this->rowService->findInNode($rowId, $tableId, $viewId, $this->userId);
	}
}
