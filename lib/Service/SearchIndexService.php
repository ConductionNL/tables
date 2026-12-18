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
	/** Tokens held in memory before they are written, as long rich text cells have many */
	private const ENTRY_BATCH_SIZE = 10_000;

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
	 * Rows are indexed in chunks, each in its own transaction.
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
		foreach (array_chunk($rowIds, self::ROW_CHUNK_SIZE) as $chunk) {
			$this->indexChunk($tableId, $chunk, $columns, $searchableIds);
		}
	}

	/**
	 * Rebuilds the index of a table and marks it as indexed. The table is searched without the
	 * index while this runs. Each chunk of rows loses its old tokens and gets its new ones in one
	 * transaction, so a row written meanwhile never keeps the tokens of its old values.
	 *
	 * @throws Exception
	 * @throws InternalError
	 */
	public function reindexTable(int $tableId): void {
		$this->mapper->unmarkIndexed($tableId);
		$columns = array_values(array_filter($this->columnMapper->findAllByTable($tableId), self::isSearchable(...)));
		$afterRowId = 0;
		while (($rowIds = $this->mapper->findRowIdsAfter($tableId, $afterRowId, self::ROW_CHUNK_SIZE)) !== []) {
			// the tokens of every column go, also of columns that are no longer searchable
			$this->indexChunk($tableId, $rowIds, $columns, null);
			$afterRowId = $rowIds[count($rowIds) - 1];
		}
		// tokens of rows whose delete did not reach the index; reads first, so only they are locked
		while (($orphanRowIds = $this->mapper->findOrphanRowIds($tableId, self::ROW_CHUNK_SIZE)) !== []) {
			$this->mapper->deleteForRows($orphanRowIds);
		}
		$this->mapper->markIndexed($tableId);
	}

	/**
	 * Rebuilds the tokens of one column, after its type or its selection labels changed. The
	 * column keeps its old tokens until its rows get their new ones, chunk by chunk.
	 *
	 * @throws Exception
	 * @throws InternalError
	 */
	public function reindexColumn(int $tableId, int $columnId): void {
		$column = null;
		foreach ($this->columnMapper->findAllByTable($tableId) as $candidate) {
			if ($candidate->getId() === $columnId) {
				$column = $candidate;
			}
		}
		if ($column === null || !self::isSearchable($column)) {
			$this->mapper->deleteForColumn($columnId);
			return;
		}
		$afterRowId = 0;
		while (($rowIds = $this->mapper->findRowIdsAfter($tableId, $afterRowId, self::ROW_CHUNK_SIZE)) !== []) {
			$this->indexChunk($tableId, $rowIds, [$column], [$columnId]);
			$afterRowId = $rowIds[count($rowIds) - 1];
		}
	}

	/**
	 * Rebuilds the tokens of the user and group cells that hold this user, group or team, after
	 * its display name changed.
	 *
	 * @throws Exception
	 * @throws InternalError
	 */
	public function reindexUsergroupCells(int $valueType, string $id): void {
		$cellsByTable = [];
		foreach ($this->mapper->findUsergroupCells($valueType, $id) as $cell) {
			$cellsByTable[$cell['tableId']]['rowIds'][$cell['rowId']] = $cell['rowId'];
			$cellsByTable[$cell['tableId']]['columnIds'][$cell['columnId']] = $cell['columnId'];
		}
		foreach ($cellsByTable as $tableId => $cells) {
			$this->indexRows($tableId, array_values($cells['rowIds']), array_values($cells['columnIds']));
		}
	}

	/**
	 * @param list<int> $rowIds
	 * @param list<Column> $columns the searchable columns to index
	 * @param list<int>|null $deleteColumnIds the columns whose old tokens go, or null for all
	 * @throws Exception
	 * @throws InternalError
	 */
	private function indexChunk(int $tableId, array $rowIds, array $columns, ?array $deleteColumnIds): void {
		$columnIds = array_map(static fn (Column $column): int => $column->getId(), $columns);
		$this->db->beginTransaction();
		try {
			$this->mapper->deleteForRows($rowIds, $deleteColumnIds);
			if ($columnIds !== []) {
				$entries = [];
				foreach ($this->row2Mapper->findByIds($rowIds, $columnIds) as $row) {
					array_push($entries, ...$this->entriesOf($tableId, $row, $columns));
					if (count($entries) >= self::ENTRY_BATCH_SIZE) {
						$this->mapper->insert($entries);
						$entries = [];
					}
				}
				$this->mapper->insert($entries);
			}
			$this->db->commit();
		} catch (\Throwable $e) {
			// not only database errors: a request must never go on inside a transaction left open
			$this->db->rollBack();
			throw $e;
		}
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
	 * Lets the table be searched without the index, until it is rebuilt.
	 *
	 * @throws Exception
	 */
	public function unmarkIndexed(int $tableId): void {
		$this->mapper->unmarkIndexed($tableId);
	}

	/**
	 * @throws Exception
	 */
	public function isIndexed(int $tableId): bool {
		return $this->mapper->isIndexed($tableId);
	}

	/**
	 * The tokens to look up for a search in a table, or null when the table is to be searched
	 * without the index: it is not indexed yet, the search has no word the index can find, or it
	 * is in a script written without spaces, whose words the index does not know.
	 *
	 * @return non-empty-list<string>|null
	 * @throws Exception
	 */
	public function queryTokensFor(int $tableId, string $search): ?array {
		$tokens = $this->tokenizer->queryTokens($search);
		if ($tokens === [] || SearchTokenizer::hasUnspacedScript($search) || !$this->mapper->isIndexed($tableId)) {
			return null;
		}
		return $tokens;
	}

	/**
	 * Whether the tokens of a search leave out some of its words, so the rows they find also
	 * have to hold the search as a phrase.
	 */
	public function searchNeedsPhrase(string $search): bool {
		return $this->tokenizer->dropsWords($search);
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

	/**
	 * What the tokens of a column depend on besides its cells: its type and its selection labels.
	 */
	public static function indexedTextSignature(Column $column): string {
		$labels = [];
		if ($column->getType() === Column::TYPE_SELECTION) {
			foreach ($column->getSelectionOptionsArray() ?? [] as $option) {
				$labels[(int)$option['id']] = (string)$option['label'];
			}
			ksort($labels);
		}
		return json_encode([$column->getType(), $column->getSubtype(), $labels], JSON_THROW_ON_ERROR);
	}

	public static function isSearchable(Column $column): bool {
		return match ($column->getType()) {
			Column::TYPE_TEXT, Column::TYPE_USERGROUP => true,
			Column::TYPE_SELECTION => $column->getSubtype() !== Column::SUBTYPE_SELECTION_CHECK,
			default => false,
		};
	}

	/**
	 * @param Column[] $columns
	 * @return list<array{tableId: int, rowId: int, columnId: int, token: string}>
	 */
	private function entriesOf(int $tableId, Row2 $row, array $columns): array {
		$columnsById = [];
		foreach ($columns as $column) {
			if (self::isSearchable($column)) {
				$columnsById[$column->getId()] = $column;
			}
		}
		$entries = [];
		foreach ($row->getData() ?? [] as $cell) {
			$column = $columnsById[$cell['columnId']] ?? null;
			if ($column === null) {
				continue;
			}
			foreach ($this->tokenizer->indexTokens($this->textOf($column, $cell['value'])) as $token) {
				$entries[] = ['tableId' => $tableId, 'rowId' => (int)$row->getId(), 'columnId' => $column->getId(), 'token' => $token];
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
