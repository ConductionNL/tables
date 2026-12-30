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
use OCA\Tables\Service\RowService;
use OCA\Tables\Service\RowTagService;
use OCA\Tables\Service\TagService;
use OCP\SystemTag\ISystemTag;
use OCP\SystemTag\ISystemTagObjectMapper;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class RowTagServiceTest extends TestCase {
	private ISystemTagObjectMapper&MockObject $objectMapper;
	private TagService&MockObject $tagService;
	private RowService&MockObject $rowService;
	private PermissionsService&MockObject $permissionsService;
	private RowTagService $service;
	/** @var array<int, ISystemTag> */
	private array $tags = [];
	/** @var list<int> tag ids on row 7 */
	private array $onRow = [];

	protected function setUp(): void {
		$this->objectMapper = $this->createMock(ISystemTagObjectMapper::class);
		$this->objectMapper->method('getTagIdsForObjects')->willReturnCallback(
			fn (array $ids, string $type): array => $type === RowTagService::OBJECT_TYPE && $ids === ['7'] ? ['7' => array_map('strval', $this->onRow)] : [],
		);
		$this->tagService = $this->createMock(TagService::class);
		$this->tagService->method('hiddenIds')->willReturnCallback(fn (array $ids): array => array_values(array_intersect($ids, [3])));
		$this->tagService->method('findByIds')->willReturnCallback(fn (array $ids): array => array_map(fn (int $id): ISystemTag => $this->tags[$id], $ids));
		$this->rowService = $this->createMock(RowService::class);
		$this->rowService->method('findInNode')->willReturnCallback(function (int $rowId): Row2 {
			if ($rowId !== 7) {
				throw new NotFoundError('no row');
			}
			return new Row2();
		});
		$this->permissionsService = $this->createMock(PermissionsService::class);
		$this->service = new RowTagService($this->objectMapper, $this->tagService, $this->rowService, $this->permissionsService);
		foreach ([1 => 'urgent', 2 => 'Appeal', 3 => 'board only'] as $id => $name) {
			$tag = $this->createMock(ISystemTag::class);
			$tag->method('getId')->willReturn((string)$id);
			$tag->method('getName')->willReturn($name);
			$this->tags[$id] = $tag;
		}
	}

	public function testFindForRowSkipsHiddenTagsAndSortsByName(): void {
		$this->onRow = [1, 2, 3];

		$names = array_map(static fn (ISystemTag $tag): string => $tag->getName(), $this->service->findForRow(7, 5, null, 'alice'));

		self::assertSame(['Appeal', 'urgent'], $names);
	}

	public function testFindForRowOfAnotherNodeIsNotFound(): void {
		$this->expectException(NotFoundError::class);

		$this->service->findForRow(8, 5, null, 'alice');
	}

	public function testAssignByAnEditorPutsTheTagOnTheRow(): void {
		$this->permissionsService->method('canUpdateRowsByTableId')->with(5, 'alice')->willReturn(true);
		$this->objectMapper->expects(self::once())->method('assignTags')->with('7', RowTagService::OBJECT_TYPE, [2]);

		$this->service->assign(7, 5, null, 2, 'alice');
	}

	public function testAssignThroughAViewChecksTheView(): void {
		$this->permissionsService->expects(self::never())->method('canUpdateRowsByTableId');
		$this->permissionsService->method('canUpdateRowsByViewId')->with(9, 'alice')->willReturn(true);
		$this->objectMapper->expects(self::once())->method('assignTags');

		$this->service->assign(7, null, 9, 2, 'alice');
	}

	public function testAssignByAReaderIsRefusedBeforeAnythingIsWritten(): void {
		$this->permissionsService->method('canUpdateRowsByTableId')->willReturn(false);
		$this->objectMapper->expects(self::never())->method('assignTags');
		$this->expectException(PermissionError::class);

		$this->service->assign(7, 5, null, 2, 'reader');
	}

	public function testUnassignByAReaderIsRefused(): void {
		$this->permissionsService->method('canUpdateRowsByTableId')->willReturn(false);
		$this->objectMapper->expects(self::never())->method('unassignTags');
		$this->expectException(PermissionError::class);

		$this->service->unassign(7, 5, null, 1, 'reader');
	}

	public function testATagTheUserMayNotAssignIsRefused(): void {
		$this->permissionsService->method('canUpdateRowsByTableId')->willReturn(true);
		$this->tagService->method('assertAssignable')->willThrowException(new BadRequestError('The tag board only cannot be assigned.'));
		$this->objectMapper->expects(self::never())->method('assignTags');
		$this->expectException(BadRequestError::class);

		$this->service->assign(7, 5, null, 3, 'alice');
	}

	public function testUnassignTakesTheTagOff(): void {
		$this->permissionsService->method('canUpdateRowsByTableId')->willReturn(true);
		$this->objectMapper->expects(self::once())->method('unassignTags')->with('7', RowTagService::OBJECT_TYPE, [1]);

		$this->service->unassign(7, 5, null, 1, 'alice');
	}

	public function testRemoveAllTakesEveryTagOff(): void {
		$this->onRow = [1, 3];
		$this->objectMapper->expects(self::once())->method('unassignTags')->with('7', RowTagService::OBJECT_TYPE, [1, 3]);

		$this->service->removeAll(7);
	}

	public function testRemoveAllWithoutTagsWritesNothing(): void {
		$this->objectMapper->expects(self::never())->method('unassignTags');

		$this->service->removeAll(7);
	}
}
