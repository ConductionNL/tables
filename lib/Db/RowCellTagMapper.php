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
use OCP\SystemTag\ISystemTagManager;

/**
 * Cells of tag columns, stored as one row per system tag.
 *
 * @template-extends RowCellMapperSuper<RowCellTag, int, array{id: int, name: string}>
 */
class RowCellTagMapper extends RowCellMapperSuper {
	use RowCellBulkFetchTrait;

	protected string $table = 'tables_row_cells_tag';

	/** @var array<int, string>|null tag names by id, loaded once per request */
	private ?array $tagNames = null;
	/** @var array<int, true> ids that were not tags when the names were last loaded */
	private array $missingTagIds = [];

	public function __construct(
		IDBConnection $db,
		private readonly ISystemTagManager $tagManager,
	) {
		parent::__construct($db, $this->table, RowCellTag::class);
	}

	/**
	 * A tag with its name, as usergroup cells carry their display name.
	 *
	 * @return array{id: int, name: string}
	 */
	public function formatRowData(Column $column, array $row): array {
		$tagId = (int)$row['value'];
		if ($this->tagNames === null || (!isset($this->tagNames[$tagId]) && !isset($this->missingTagIds[$tagId]))) {
			// a tag created after the names were loaded, as imports do, is picked up by loading again
			$this->tagNames = [];
			foreach ($this->tagManager->getAllTags() as $tag) {
				$this->tagNames[(int)$tag->getId()] = $tag->getName();
			}
			if (!isset($this->tagNames[$tagId])) {
				$this->missingTagIds[$tagId] = true;
			}
		}
		return ['id' => $tagId, 'name' => $this->tagNames[$tagId] ?? (string)$tagId];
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
