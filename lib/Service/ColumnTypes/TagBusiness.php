<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Service\ColumnTypes;

use OCA\Tables\Db\Column;
use OCA\Tables\Db\RowCellTag;
use OCA\Tables\Db\RowCellTagMapper;
use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Service\TagService;
use OCP\IUserSession;
use Psr\Log\LoggerInterface;

/**
 * Values of tag columns are lists of system tag ids.
 */
class TagBusiness extends SuperBusiness {
	public function __construct(
		LoggerInterface $logger,
		private readonly TagService $tagService,
		private readonly RowCellTagMapper $cellMapper,
		private readonly IUserSession $userSession,
	) {
		parent::__construct($logger);
	}

	/**
	 * Tags the cell already has may stay, even when the user could not assign them; every tag
	 * that is added or removed has to be one the user may assign, as core requires for files.
	 * Tags the user cannot see are not read and stay on the cell when it is written, so they are
	 * left out of the comparison.
	 *
	 * @throws BadRequestError
	 */
	public function validateValue(mixed $value, Column $column, string $userId, int $tableId, ?int $rowId): void {
		$tagIds = RowCellTag::idsOf($value);
		if ($tagIds === null) {
			throw new BadRequestError('Expected a list of tag ids.');
		}
		$current = $rowId === null ? [] : $this->currentTagIds($column, $rowId);
		$current = array_values(array_diff($current, $this->tagService->hiddenIds($current, $userId)));
		$changed = array_values(array_merge(array_diff($tagIds, $current), array_diff($current, $tagIds)));
		$this->tagService->assertAssignable($changed, $userId);
	}

	public function parseValue($value, Column $column): string|false {
		return json_encode(RowCellTag::idsOf($value) ?? []);
	}

	public function canBeParsed($value, Column $column): bool {
		return RowCellTag::idsOf($value) !== null;
	}

	/**
	 * Reads tag names, separated by commas or as a JSON list of names, as imports give them.
	 */
	public function canBeParsedDisplayValue($value, Column $column): bool {
		$names = $this->namesOf($value);
		return $names !== null && $this->tagService->canUseNames($names, $this->userId());
	}

	public function parseDisplayValue($value, Column $column): string|false {
		$names = $this->namesOf($value);
		$tagIds = $names === null ? null : $this->tagService->idsForNames($names, $this->userId(), true);
		return $tagIds === null ? false : json_encode($tagIds);
	}

	/**
	 * @return list<int>
	 */
	private function currentTagIds(Column $column, int $rowId): array {
		return array_map(
			static fn (RowCellTag $cell): int => (int)$cell->getValue(),
			$this->cellMapper->findAllByRowIdsAndColumnIds([$rowId], [$column->getId()]),
		);
	}

	/**
	 * The tag names of a display value, or null when it is not a list of names.
	 *
	 * @return list<string>|null
	 */
	private function namesOf(mixed $value): ?array {
		if ($value === null || trim((string)$value) === '') {
			return [];
		}
		$value = trim((string)$value);
		$names = str_starts_with($value, '[') ? json_decode($value, true) : explode(',', $value);
		if (!is_array($names)) {
			return null;
		}
		return array_values(array_filter(array_map(trim(...), array_filter($names, is_string(...))), static fn (string $name): bool => $name !== ''));
	}

	private function userId(): ?string {
		return $this->userSession->getUser()?->getUID();
	}
}
