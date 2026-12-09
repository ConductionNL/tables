<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Db;

use OCP\DB\Exception;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\IUserSession;
use OCP\SystemTag\ISystemTag;
use OCP\SystemTag\ISystemTagManager;

/**
 * Cells of tag columns, stored as one row per system tag.
 *
 * Tags the current user cannot see are not read, and stay on a cell that is written. Without
 * a user, and on a public link whoever is logged in, only tags everyone sees are read.
 *
 * @template-extends RowCellMapperSuper<RowCellTag, int, array{id: int, name: string}|null>
 */
class RowCellTagMapper extends RowCellMapperSuper {
	use RowCellBulkFetchTrait;

	protected string $table = 'tables_row_cells_tag';

	/** @var array<int, ISystemTag>|null tags by id, loaded once per request */
	private ?array $tags = null;
	/** @var array<int, true> ids that were not tags when the tags were last loaded */
	private array $missingTagIds = [];
	/** @var array<string, array<int, bool>> whether a tag can be seen, by user id and tag id */
	private array $visible = [];
	/** whether tags are read as without a user, as on a public link, whoever is logged in */
	private bool $isPublicContext = false;

	public function __construct(
		IDBConnection $db,
		private readonly ISystemTagManager $tagManager,
		private readonly IUserSession $userSession,
	) {
		parent::__construct($db, $this->table, RowCellTag::class);
	}

	/**
	 * A tag with its name, as usergroup cells carry their display name, or null for a tag the
	 * current user cannot see.
	 *
	 * @return array{id: int, name: string}|null
	 */
	public function formatRowData(Column $column, array $row): ?array {
		$tagId = (int)$row['value'];
		$tag = $this->tag($tagId);
		if ($tag !== null && !$this->canSee($tag)) {
			return null;
		}
		return ['id' => $tagId, 'name' => $tag?->getName() ?? (string)$tagId];
	}

	/**
	 * Removes the tags of a cell before it is written again, except those the current user cannot
	 * see: the user could not have kept them.
	 *
	 * @throws Exception
	 */
	public function deleteAllForColumnAndRow(int $columnId, int $rowId): void {
		$hidden = [];
		foreach ($this->findAllByRowIdsAndColumnIds([$rowId], [$columnId]) as $cell) {
			$tag = $this->tag((int)$cell->getValue());
			if ($tag !== null && !$this->canSee($tag)) {
				$hidden[] = (int)$cell->getValue();
			}
		}
		if ($hidden === []) {
			parent::deleteAllForColumnAndRow($columnId, $rowId);
			return;
		}
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->table)
			->where($qb->expr()->eq('column_id', $qb->createNamedParameter($columnId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('row_id', $qb->createNamedParameter($rowId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->notIn('value', $qb->createNamedParameter($hidden, IQueryBuilder::PARAM_INT_ARRAY)));
		$qb->executeStatement();
	}

	/**
	 * Tags are read as on a public link: only tags everyone sees, also for a user who is logged in.
	 */
	public function setPublicContext(): void {
		$this->isPublicContext = true;
	}

	/**
	 * The ids of the tags the current user cannot see.
	 *
	 * @return list<int>
	 */
	public function hiddenTagIds(): array {
		// loaded again, as a tag may have been created since
		$this->tags = null;
		$this->missingTagIds = [];
		$this->tag(0);
		$hidden = [];
		foreach ($this->tags ?? [] as $tag) {
			if (!$this->canSee($tag)) {
				$hidden[] = (int)$tag->getId();
			}
		}
		return $hidden;
	}

	private function tag(int $tagId): ?ISystemTag {
		if ($this->tags === null || (!isset($this->tags[$tagId]) && !isset($this->missingTagIds[$tagId]))) {
			// a tag created after the tags were loaded, as imports do, is picked up by loading again
			$this->tags = [];
			foreach ($this->tagManager->getAllTags() as $tag) {
				$this->tags[(int)$tag->getId()] = $tag;
			}
			if (!isset($this->tags[$tagId])) {
				$this->missingTagIds[$tagId] = true;
			}
		}
		return $this->tags[$tagId] ?? null;
	}

	private function canSee(ISystemTag $tag): bool {
		$user = $this->isPublicContext ? null : $this->userSession->getUser();
		return $this->visible[$user?->getUID() ?? ''][(int)$tag->getId()] ??= $this->tagManager->canUserSeeTag($tag, $user);
	}

	public function filterValueToQueryParam(Column $column, mixed $value): mixed {
		return is_numeric($value) ? (int)$value : $value;
	}

	public function applyDataToEntity(Column $column, RowCellSuper $cell, $data): void {
		$cell->setValue((int)$data);
	}

	public function getDbParamType() {
		return IQueryBuilder::PARAM_INT;
	}

	public function hasMultipleValues(): bool {
		return true;
	}

	/**
	 * Removes a system tag from every tag cell, as when it is deleted.
	 *
	 * @throws Exception
	 */
	public function deleteAllForTag(int $tagId): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->table)
			->where($qb->expr()->eq('value', $qb->createNamedParameter($tagId, IQueryBuilder::PARAM_INT)));
		$qb->executeStatement();
	}
}
