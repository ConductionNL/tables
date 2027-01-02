<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Service;

use OCA\Tables\Db\Row2;
use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Errors\NotFoundError;
use OCA\Tables\Errors\PermissionError;
use OCA\Tables\Service\PermissionsService;
use OCA\Tables\Service\RowNoteService;
use OCA\Tables\Service\RowService;
use OCP\Comments\IComment;
use OCP\Comments\ICommentsManager;
use OCP\Comments\NotFoundException;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class RowNoteServiceTest extends TestCase {
	private ICommentsManager&MockObject $commentsManager;
	private RowService&MockObject $rowService;
	private PermissionsService&MockObject $permissionsService;
	private RowNoteService $service;

	protected function setUp(): void {
		$this->commentsManager = $this->createMock(ICommentsManager::class);
		$this->rowService = $this->createMock(RowService::class);
		$this->rowService->method('findInNode')->willReturnCallback(function (int $rowId): Row2 {
			if ($rowId !== 7) {
				throw new NotFoundError('no row');
			}
			return new Row2();
		});
		$this->permissionsService = $this->createMock(PermissionsService::class);
		$this->service = new RowNoteService($this->commentsManager, $this->rowService, $this->permissionsService);
	}

	private function note(string $objectId, string $actorId, string $objectType = RowNoteService::OBJECT_TYPE): IComment&MockObject {
		$comment = $this->createMock(IComment::class);
		$comment->method('getObjectType')->willReturn($objectType);
		$comment->method('getObjectId')->willReturn($objectId);
		$comment->method('getActorType')->willReturn('users');
		$comment->method('getActorId')->willReturn($actorId);
		return $comment;
	}

	public function testReaderListsNotesOfTheRowWithTheGivenPage(): void {
		$notes = [$this->note('7', 'alice')];
		$this->commentsManager->expects(self::once())->method('getForObject')
			->with(RowNoteService::OBJECT_TYPE, '7', 5, 10)->willReturn($notes);

		self::assertSame($notes, $this->service->findForRow(7, 5, null, 'reader', 5, 10));
	}

	public function testLimitIsClampedToTheMaximum(): void {
		$this->commentsManager->expects(self::once())->method('getForObject')
			->with(RowNoteService::OBJECT_TYPE, '7', RowNoteService::MAX_LIMIT, 0)->willReturn([]);

		$this->service->findForRow(7, 5, null, 'reader', 5000, -3);
	}

	public function testNotesOfARowOfAnotherNodeAreNotFound(): void {
		$this->commentsManager->expects(self::never())->method('getForObject');
		$this->expectException(NotFoundError::class);

		$this->service->findForRow(8, 5, null, 'reader');
	}

	public function testCountComesFromTheCommentsManager(): void {
		$this->commentsManager->method('getNumberOfCommentsForObject')->with(RowNoteService::OBJECT_TYPE, '7')->willReturn(12);

		self::assertSame(12, $this->service->countForRow(7, 5, null, 'reader'));
	}

	public function testReaderWhoMayNotEditCannotAddANote(): void {
		$this->permissionsService->method('canUpdateRowsByTableId')->with(5, 'reader')->willReturn(false);
		$this->commentsManager->expects(self::never())->method('save');
		$this->expectException(PermissionError::class);

		$this->service->add(7, 5, null, 'hello', 'reader');
	}

	public function testViewEditRightDecidesForAViewRow(): void {
		$this->permissionsService->expects(self::once())->method('canUpdateRowsByViewId')->with(9, 'alice')->willReturn(false);
		$this->expectException(PermissionError::class);

		$this->service->add(7, null, 9, 'hello', 'alice');
	}

	public function testEditorAddsATrimmedNoteAsAComment(): void {
		$this->permissionsService->method('canUpdateRowsByTableId')->willReturn(true);
		$comment = $this->createMock(IComment::class);
		$this->commentsManager->expects(self::once())->method('create')
			->with('users', 'alice', RowNoteService::OBJECT_TYPE, '7')->willReturn($comment);
		$comment->expects(self::once())->method('setMessage')->with('phone call');
		$comment->expects(self::once())->method('setVerb')->with('comment');
		$this->commentsManager->expects(self::once())->method('save')->with($comment);

		self::assertSame($comment, $this->service->add(7, 5, null, "  phone call \n", 'alice'));
	}

	public function testAnEmptyNoteIsRefusedBeforeAnythingIsWritten(): void {
		$this->permissionsService->method('canUpdateRowsByTableId')->willReturn(true);
		$this->commentsManager->expects(self::never())->method('create');
		$this->expectException(BadRequestError::class);

		$this->service->add(7, 5, null, "   \n", 'alice');
	}

	public function testAuthorDeletesTheirOwnNote(): void {
		$this->commentsManager->method('get')->with('31')->willReturn($this->note('7', 'alice'));
		$this->commentsManager->expects(self::once())->method('delete')->with('31');

		$this->service->delete(7, 5, null, 31, 'alice');
	}

	public function testAnotherUserCannotDeleteTheNote(): void {
		$this->commentsManager->method('get')->willReturn($this->note('7', 'alice'));
		$this->commentsManager->expects(self::never())->method('delete');
		$this->expectException(PermissionError::class);

		$this->service->delete(7, 5, null, 31, 'bob');
	}

	public function testANoteOfAnotherRowIsNotFound(): void {
		$this->commentsManager->method('get')->willReturn($this->note('8', 'alice'));
		$this->commentsManager->expects(self::never())->method('delete');
		$this->expectException(NotFoundError::class);

		$this->service->delete(7, 5, null, 31, 'alice');
	}

	public function testACommentOfAnotherObjectTypeIsNotFound(): void {
		$this->commentsManager->method('get')->willReturn($this->note('7', 'alice', 'files'));
		$this->commentsManager->expects(self::never())->method('delete');
		$this->expectException(NotFoundError::class);

		$this->service->delete(7, 5, null, 31, 'alice');
	}

	public function testAMissingNoteIsNotFound(): void {
		$this->commentsManager->method('get')->willThrowException(new NotFoundException());
		$this->expectException(NotFoundError::class);

		$this->service->delete(7, 5, null, 99, 'alice');
	}

	public function testRemoveAllDeletesTheNotesOfTheRow(): void {
		$this->commentsManager->expects(self::once())->method('deleteCommentsAtObject')->with(RowNoteService::OBJECT_TYPE, '7');

		$this->service->removeAll(7);
	}
}
