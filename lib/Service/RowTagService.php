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
use OCP\SystemTag\ISystemTag;
use OCP\SystemTag\ISystemTagObjectMapper;

/**
 * The Nextcloud system tags put on a row itself, as Files puts them on a file. They are not
 * cell values: a tag column holds tags that are data of the table, these tag the row for the
 * people who work with it.
 */
class RowTagService {
	public const OBJECT_TYPE = 'tables_row';

	public function __construct(
		private readonly ISystemTagObjectMapper $objectMapper,
		private readonly TagService $tagService,
		private readonly RowService $rowService,
		private readonly PermissionsService $permissionsService,
	) {
	}

	/**
	 * The tags of a row that the user can see, ordered by name.
	 *
	 * @return list<ISystemTag>
	 * @throws NotFoundError|PermissionError|InternalError when the row is not in the table or view, or the user may not read it
	 * @throws BadRequestError
	 */
	public function findForRow(int $rowId, ?int $tableId, ?int $viewId, string $userId): array {
		$this->rowService->findInNode($rowId, $tableId, $viewId, $userId);
		$tagIds = array_map('intval', $this->objectMapper->getTagIdsForObjects([(string)$rowId], self::OBJECT_TYPE)[(string)$rowId] ?? []);
		$visible = array_values(array_diff($tagIds, $this->tagService->hiddenIds($tagIds, $userId)));
		$tags = array_values($this->tagService->findByIds($visible, $userId));
		usort($tags, static fn (ISystemTag $a, ISystemTag $b): int => strcasecmp($a->getName(), $b->getName()));
		return $tags;
	}

	/**
	 * Puts a tag on a row; a tag that is already on it stays.
	 *
	 * @return list<ISystemTag> the tags of the row afterwards
	 * @throws NotFoundError|PermissionError|InternalError|BadRequestError when the user may not edit the row or not assign the tag
	 */
	public function assign(int $rowId, ?int $tableId, ?int $viewId, int $tagId, string $userId): array {
		$this->assertCanEdit($rowId, $tableId, $viewId, $userId);
		$this->tagService->assertAssignable([$tagId], $userId);
		$this->objectMapper->assignTags((string)$rowId, self::OBJECT_TYPE, [$tagId]);
		return $this->findForRow($rowId, $tableId, $viewId, $userId);
	}

	/**
	 * Takes a tag off a row; a tag that is not on it is no error.
	 *
	 * @return list<ISystemTag> the tags of the row afterwards
	 * @throws NotFoundError|PermissionError|InternalError|BadRequestError when the user may not edit the row or not assign the tag
	 */
	public function unassign(int $rowId, ?int $tableId, ?int $viewId, int $tagId, string $userId): array {
		$this->assertCanEdit($rowId, $tableId, $viewId, $userId);
		$this->tagService->assertAssignable([$tagId], $userId);
		$this->objectMapper->unassignTags((string)$rowId, self::OBJECT_TYPE, [$tagId]);
		return $this->findForRow($rowId, $tableId, $viewId, $userId);
	}

	/**
	 * Removes every tag of a row, for when the row is deleted.
	 */
	public function removeAll(int $rowId): void {
		$tagIds = $this->objectMapper->getTagIdsForObjects([(string)$rowId], self::OBJECT_TYPE)[(string)$rowId] ?? [];
		if ($tagIds !== []) {
			$this->objectMapper->unassignTags((string)$rowId, self::OBJECT_TYPE, array_map('intval', $tagIds));
		}
	}

	/**
	 * @throws NotFoundError|PermissionError|InternalError
	 */
	private function assertCanEdit(int $rowId, ?int $tableId, ?int $viewId, string $userId): void {
		$this->rowService->findInNode($rowId, $tableId, $viewId, $userId);
		$canUpdate = $viewId !== null
			? $this->permissionsService->canUpdateRowsByViewId($viewId, $userId)
			: $this->permissionsService->canUpdateRowsByTableId((int)$tableId, $userId);
		if (!$canUpdate) {
			throw new PermissionError('Tags on this row can only be changed by someone who may edit it.');
		}
	}
}
