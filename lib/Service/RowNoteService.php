<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Service;

use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Errors\InternalError;
use OCA\Tables\Errors\NotFoundError;
use OCA\Tables\Errors\PermissionError;
use OCP\Comments\IComment;
use OCP\Comments\ICommentsManager;
use OCP\Comments\MessageTooLongException;
use OCP\Comments\NotFoundException;

/**
 * Notes on a row: Nextcloud comments under the object type `tables_row`.
 */
class RowNoteService {
	public const OBJECT_TYPE = 'tables_row';
	public const DEFAULT_LIMIT = 20;
	public const MAX_LIMIT = 100;

	public function __construct(
		private readonly ICommentsManager $commentsManager,
		private readonly RowService $rowService,
		private readonly PermissionsService $permissionsService,
	) {
	}

	/**
	 * The notes of a row, newest first. Anyone who may read the row may read them.
	 *
	 * @return list<IComment>
	 * @throws NotFoundError
	 * @throws PermissionError
	 * @throws InternalError
	 */
	public function findForRow(int $rowId, ?int $tableId, ?int $viewId, string $userId, int $limit = self::DEFAULT_LIMIT, int $offset = 0): array {
		$this->rowService->findInNode($rowId, $tableId, $viewId, $userId);
		$limit = max(1, min($limit, self::MAX_LIMIT));
		return array_values($this->commentsManager->getForObject(self::OBJECT_TYPE, (string)$rowId, $limit, max(0, $offset)));
	}

	/**
	 * How many notes a row has, so a reader can tell whether more history exists.
	 *
	 * @throws NotFoundError
	 * @throws PermissionError
	 * @throws InternalError
	 */
	public function countForRow(int $rowId, ?int $tableId, ?int $viewId, string $userId): int {
		$this->rowService->findInNode($rowId, $tableId, $viewId, $userId);
		return $this->commentsManager->getNumberOfCommentsForObject(self::OBJECT_TYPE, (string)$rowId);
	}

	/**
	 * Adds a note. Needs the right to edit the row.
	 *
	 * @throws BadRequestError
	 * @throws NotFoundError
	 * @throws PermissionError
	 * @throws InternalError
	 */
	public function add(int $rowId, ?int $tableId, ?int $viewId, string $message, string $userId): IComment {
		$this->assertCanEdit($rowId, $tableId, $viewId, $userId);
		$message = trim($message);
		if ($message === '') {
			throw new BadRequestError('A note cannot be empty.');
		}
		try {
			$comment = $this->commentsManager->create('users', $userId, self::OBJECT_TYPE, (string)$rowId);
			$comment->setMessage($message);
			$comment->setVerb('comment');
			$this->commentsManager->save($comment);
		} catch (MessageTooLongException $e) {
			throw new BadRequestError('This note is too long.');
		}
		return $comment;
	}

	/**
	 * Deletes a note of this row. Only its author may delete it.
	 *
	 * @throws NotFoundError
	 * @throws PermissionError
	 * @throws InternalError
	 */
	public function delete(int $rowId, ?int $tableId, ?int $viewId, int $noteId, string $userId): void {
		$this->rowService->findInNode($rowId, $tableId, $viewId, $userId);
		try {
			$comment = $this->commentsManager->get((string)$noteId);
		} catch (NotFoundException $e) {
			throw new NotFoundError('This note does not exist.');
		}
		if ($comment->getObjectType() !== self::OBJECT_TYPE || $comment->getObjectId() !== (string)$rowId) {
			throw new NotFoundError('This note does not exist.');
		}
		if ($comment->getActorType() !== 'users' || $comment->getActorId() !== $userId) {
			throw new PermissionError('Only the author of a note can delete it.');
		}
		$this->commentsManager->delete((string)$noteId);
	}

	/**
	 * Removes every note of a row that was deleted.
	 */
	public function removeAll(int $rowId): void {
		$this->commentsManager->deleteCommentsAtObject(self::OBJECT_TYPE, (string)$rowId);
	}

	private function assertCanEdit(int $rowId, ?int $tableId, ?int $viewId, string $userId): void {
		$this->rowService->findInNode($rowId, $tableId, $viewId, $userId);
		$canUpdate = $viewId !== null
			? $this->permissionsService->canUpdateRowsByViewId($viewId, $userId)
			: $this->permissionsService->canUpdateRowsByTableId((int)$tableId, $userId);
		if (!$canUpdate) {
			throw new PermissionError('Notes on this row can only be added by someone who may edit it.');
		}
	}
}
