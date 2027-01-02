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
use OCA\Tables\Service\RowNoteService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\ApiRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\AppFramework\Http\DataResponse;
use OCP\Comments\IComment;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IUserManager;
use Psr\Log\LoggerInterface;

/**
 * Notes on a row, read through the table or view the row is opened from.
 */
class RowNoteController extends AOCSController {
	public function __construct(
		IRequest $request,
		LoggerInterface $logger,
		IL10N $n,
		string $userId,
		private readonly RowNoteService $rowNoteService,
		private readonly IUserManager $userManager,
	) {
		parent::__construct($request, $logger, $n, $userId);
	}

	/**
	 * List the notes of a row, newest first
	 *
	 * @param 'tables'|'views' $nodeCollection Whether the row is read through a table or a view
	 * @param int $nodeId Id of the table or view
	 * @param int $rowId Id of the row
	 * @param int $limit Notes to return, at most 100
	 * @param int $offset Notes to skip, to read the history of earlier notes
	 * @return DataResponse<Http::STATUS_OK, array{notes: list<array{id: int, message: string, actorId: string, actorDisplayName: string, createdAt: string, mine: bool}>, total: int}, array{}>|DataResponse<Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_INTERNAL_SERVER_ERROR, array{message: string}, array{}>
	 *
	 * 200: Notes of the row and how many it has in total
	 * 403: No permissions
	 * 404: Row not found
	 */
	#[NoAdminRequired]
	#[RequirePermission(permission: Application::PERMISSION_READ, typeParam: 'nodeCollection')]
	#[ApiRoute(verb: 'GET', url: '/api/2/{nodeCollection}/{nodeId}/rows/{rowId}/notes', requirements: ['nodeCollection' => '(tables|views)', 'nodeId' => '(\d+)', 'rowId' => '(\d+)'])]
	public function index(string $nodeCollection, int $nodeId, int $rowId, int $limit = RowNoteService::DEFAULT_LIMIT, int $offset = 0): DataResponse {
		[$tableId, $viewId] = $this->splitNode($nodeCollection, $nodeId);
		try {
			$notes = $this->rowNoteService->findForRow($rowId, $tableId, $viewId, $this->userId, $limit, $offset);
			return new DataResponse([
				'notes' => array_map($this->present(...), $notes),
				'total' => $this->rowNoteService->countForRow($rowId, $tableId, $viewId, $this->userId),
			]);
		} catch (PermissionError $e) {
			return $this->handlePermissionError($e);
		} catch (NotFoundError $e) {
			return $this->handleNotFoundError($e);
		} catch (InternalError|\Exception $e) {
			return $this->handleError($e);
		}
	}

	/**
	 * Add a note to a row
	 *
	 * @param 'tables'|'views' $nodeCollection Whether the row is read through a table or a view
	 * @param int $nodeId Id of the table or view
	 * @param int $rowId Id of the row
	 * @param string $message Text of the note
	 * @return DataResponse<Http::STATUS_OK, array{id: int, message: string, actorId: string, actorDisplayName: string, createdAt: string, mine: bool}, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_INTERNAL_SERVER_ERROR, array{message: string}, array{}>
	 *
	 * 200: The new note
	 * 400: The note is empty or too long
	 * 403: No permissions
	 * 404: Row not found
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 20, period: 60)]
	#[RequirePermission(permission: Application::PERMISSION_UPDATE, typeParam: 'nodeCollection')]
	#[ApiRoute(verb: 'POST', url: '/api/2/{nodeCollection}/{nodeId}/rows/{rowId}/notes', requirements: ['nodeCollection' => '(tables|views)', 'nodeId' => '(\d+)', 'rowId' => '(\d+)'])]
	public function create(string $nodeCollection, int $nodeId, int $rowId, string $message): DataResponse {
		[$tableId, $viewId] = $this->splitNode($nodeCollection, $nodeId);
		try {
			return new DataResponse($this->present($this->rowNoteService->add($rowId, $tableId, $viewId, $message, $this->userId)));
		} catch (BadRequestError $e) {
			return $this->handleBadRequestError($e);
		} catch (PermissionError $e) {
			return $this->handlePermissionError($e);
		} catch (NotFoundError $e) {
			return $this->handleNotFoundError($e);
		} catch (InternalError|\Exception $e) {
			return $this->handleError($e);
		}
	}

	/**
	 * Delete a note of a row, only by its author
	 *
	 * @param 'tables'|'views' $nodeCollection Whether the row is read through a table or a view
	 * @param int $nodeId Id of the table or view
	 * @param int $rowId Id of the row
	 * @param int $noteId Id of the note
	 * @return DataResponse<Http::STATUS_OK, array{deleted: true}, array{}>|DataResponse<Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_INTERNAL_SERVER_ERROR, array{message: string}, array{}>
	 *
	 * 200: The note was deleted
	 * 403: Not the author of the note
	 * 404: Row or note not found
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 20, period: 60)]
	#[RequirePermission(permission: Application::PERMISSION_READ, typeParam: 'nodeCollection')]
	#[ApiRoute(verb: 'DELETE', url: '/api/2/{nodeCollection}/{nodeId}/rows/{rowId}/notes/{noteId}', requirements: ['nodeCollection' => '(tables|views)', 'nodeId' => '(\d+)', 'rowId' => '(\d+)', 'noteId' => '(\d+)'])]
	public function destroy(string $nodeCollection, int $nodeId, int $rowId, int $noteId): DataResponse {
		[$tableId, $viewId] = $this->splitNode($nodeCollection, $nodeId);
		try {
			$this->rowNoteService->delete($rowId, $tableId, $viewId, $noteId, $this->userId);
			return new DataResponse(['deleted' => true]);
		} catch (PermissionError $e) {
			return $this->handlePermissionError($e);
		} catch (NotFoundError $e) {
			return $this->handleNotFoundError($e);
		} catch (InternalError|\Exception $e) {
			return $this->handleError($e);
		}
	}

	/**
	 * @return array{id: int, message: string, actorId: string, actorDisplayName: string, createdAt: string, mine: bool}
	 */
	private function present(IComment $comment): array {
		$actorId = $comment->getActorId();
		return [
			'id' => (int)$comment->getId(),
			'message' => $comment->getMessage(),
			'actorId' => $actorId,
			'actorDisplayName' => $this->userManager->getDisplayName($actorId) ?? $actorId,
			'createdAt' => $comment->getCreationDateTime()->format(\DateTimeInterface::ATOM),
			'mine' => $comment->getActorType() === 'users' && $actorId === $this->userId,
		];
	}

	/**
	 * @return array{0: ?int, 1: ?int} table id and view id
	 */
	private function splitNode(string $nodeCollection, int $nodeId): array {
		return ConversionHelper::stringNodeType2Const($nodeCollection) === Application::NODE_TYPE_VIEW
			? [null, $nodeId]
			: [$nodeId, null];
	}
}
