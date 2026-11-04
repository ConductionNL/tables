<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Service;

use OCA\Tables\Db\Column;
use OCA\Tables\Db\ColumnMapper;
use OCA\Tables\Db\Row2;
use OCA\Tables\Db\Row2Mapper;
use OCA\Tables\Db\SearchIndexMapper;
use OCA\Tables\Errors\InternalError;
use OCA\Tables\Search\SearchTokenizer;
use OCP\DB\Exception;
use OCP\IDBConnection;

/**
 * Keeps the search index of row cells. It covers the text of text cells (rich text without its
 * markup, links by title and URL), the labels of selections and the display names in user and
 * group cells; relations are left out, so a change to a target row never touches the index.
 */
class SearchIndexService {
	private const ROW_CHUNK_SIZE = 500;

	public function __construct(
		private readonly SearchIndexMapper $mapper,
		private readonly SearchTokenizer $tokenizer,
		private readonly ColumnMapper $columnMapper,
		private readonly Row2Mapper $row2Mapper,
		private readonly IDBConnection $db,
	) {
	}

	/**
	 * Replaces the tokens of these rows with those of their stored values, for the given
	 * columns or all of them; values are read back, so user and group cells carry display names.
	 *
	 * @param list<int> $rowIds
	 * @param list<int>|null $columnIds
	 * @throws Exception
	 * @throws InternalError
	 */
	public function indexRows(int $tableId, array $rowIds, ?array $columnIds = null): void {
		$columns = array_values(array_filter(
			$this->columnMapper->findAllByTable($tableId),
			static fn (Column $column): bool => self::isSearchable($column) && ($columnIds === null || in_array($column->getId(), $columnIds, true)),
		));
		if ($rowIds === [] || $columns === []) {
			return;
		}
		$searchableIds = array_map(static fn (Column $column): int => $column->getId(), $columns);
		$this->db->beginTransaction();
		try {
			$this->mapper->deleteForRows($rowIds, $searchableIds);
			foreach (array_chunk($rowIds, self::ROW_CHUNK_SIZE) as $chunk) {
				$this->mapper->insert($this->entriesOf($tableId, $this->row2Mapper->findByIds($chunk, $searchableIds), $columns));
			}
			$this->db->commit();
		} catch (Exception|InternalError $e) {
			$this->db->rollBack();
			throw $e;
		}
	}

	/**
	 * Rebuilds the index of a table and marks it as indexed. Searches use the index of a table
	 * only once it is marked, so they keep working while this runs.
	 *
	 * @throws Exception
	 * @throws InternalError
	 */
	public function reindexTable(int $tableId): void {
		$this->mapper->deleteForTable($tableId);
		$columns = array_values(array_filter($this->columnMapper->findAllByTable($tableId), self::isSearchable(...)));
		$columnIds = array_map(static fn (Column $column): int => $column->getId(), $columns);
		if ($columnIds !== []) {
			$afterRowId = 0;
			while (($rowIds = $this->mapper->findRowIdsAfter($tableId, $afterRowId, self::ROW_CHUNK_SIZE)) !== []) {
				$this->mapper->insert($this->entriesOf($tableId, $this->row2Mapper->findByIds($rowIds, $columnIds), $columns));
				$afterRowId = $rowIds[count($rowIds) - 1];
			}
		}
		$this->mapper->markIndexed($tableId);
	}

	/**
	 * A new table has no rows, so its index is complete from the start.
	 *
	 * @throws Exception
	 */
	public function markEmptyTableIndexed(int $tableId): void {
		$this->mapper->markIndexed($tableId);
	}

	/**
	 * @throws Exception
	 */
	public function isIndexed(int $tableId): bool {
		return $this->mapper->isIndexed($tableId);
	}

	/**
	 * The tokens to look up for a search in a table, or null when the table is to be searched
	 * without the index: it is not indexed yet, or the search has no word the index can find.
	 *
	 * @return non-empty-list<string>|null
	 * @throws Exception
	 */
	public function queryTokensFor(int $tableId, string $search): ?array {
		$tokens = $this->tokenizer->queryTokens($search);
		if ($tokens === [] || !$this->mapper->isIndexed($tableId)) {
			return null;
		}
		return $tokens;
	}

	/**
	 * @throws Exception
	 */
	public function deleteForTable(int $tableId): void {
		$this->mapper->deleteForTable($tableId);
	}

	/**
	 * @param list<int> $rowIds
	 * @throws Exception
	 */
	public function deleteForRows(array $rowIds): void {
		$this->mapper->deleteForRows($rowIds);
	}

	public static function isSearchable(Column $column): bool {
		return match ($column->getType()) {
			Column::TYPE_TEXT, Column::TYPE_USERGROUP => true,
			Column::TYPE_SELECTION => $column->getSubtype() !== Column::SUBTYPE_SELECTION_CHECK,
			default => false,
		};
	}

	/**
	 * @param Row2[] $rows
	 * @param Column[] $columns
	 * @return list<array{tableId: int, rowId: int, columnId: int, token: string}>
	 */
	private function entriesOf(int $tableId, array $rows, array $columns): array {
		$columnsById = [];
		foreach ($columns as $column) {
			if (self::isSearchable($column)) {
				$columnsById[$column->getId()] = $column;
			}
		}
		$entries = [];
		foreach ($rows as $row) {
			foreach ($row->getData() ?? [] as $cell) {
				$column = $columnsById[$cell['columnId']] ?? null;
				if ($column === null) {
					continue;
				}
				foreach ($this->tokenizer->indexTokens($this->textOf($column, $cell['value'])) as $token) {
					$entries[] = ['tableId' => $tableId, 'rowId' => (int)$row->getId(), 'columnId' => $column->getId(), 'token' => $token];
				}
			}
		}
		return $entries;
	}

	/**
	 * The text a cell is found by, from its value as rows read it.
	 */
	private function textOf(Column $column, mixed $value): string {
		if ($value === null || $value === '' || $value === []) {
			return '';
		}
		return match ($column->getType()) {
			Column::TYPE_TEXT => match ($column->getSubtype()) {
				'rich' => html_entity_decode(strip_tags(str_replace('<', ' <', (string)$value))),
				Column::SUBTYPE_TEXT_LINK => self::linkText((string)$value),
				default => (string)$value,
			},
			Column::TYPE_SELECTION => self::selectionText($column, $value),
			Column::TYPE_USERGROUP => implode(' ', array_map(
				static fn (mixed $entry): string => is_array($entry) ? (string)($entry['displayName'] ?? $entry['id'] ?? '') : '',
				is_array($value) ? $value : [],
			)),
			default => '',
		};
	}

	/**
	 * Links are stored as JSON with a title and the URL as value; older ones as a plain URL.
	 */
	private static function linkText(string $value): string {
		$link = json_decode($value, true);
		if (!is_array($link)) {
			return $value;
		}
		return trim((string)($link['title'] ?? '') . ' ' . (string)($link['value'] ?? ''));
	}

	private static function selectionText(Column $column, mixed $value): string {
		$optionIds = array_map(intval(...), is_array($value) ? $value : [$value]);
		$labels = [];
		foreach ($column->getSelectionOptionsArray() ?? [] as $option) {
			if (in_array((int)$option['id'], $optionIds, true)) {
				$labels[] = (string)$option['label'];
			}
		}
		return implode(' ', $labels);
	}
}
