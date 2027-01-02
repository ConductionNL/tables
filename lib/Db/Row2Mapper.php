<?php

/**
 * SPDX-FileCopyrightText: 2023 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Db;

use DateTime;
use DateTimeImmutable;
use OCA\Tables\AppInfo\Application;
use OCA\Tables\Constants\UsergroupType;
use OCA\Tables\Errors\InternalError;
use OCA\Tables\Errors\NotFoundError;
use OCA\Tables\Helper\ColumnsHelper;
use OCA\Tables\Helper\UserHelper;
use OCA\Tables\Model\RowSearch;
use OCA\Tables\Service\PermissionsService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\MultipleObjectsReturnedException;
use OCP\AppFramework\Db\TTransactional;
use OCP\DB\Exception;
use OCP\DB\IResult;
use OCP\DB\QueryBuilder\ICompositeExpression;
use OCP\DB\QueryBuilder\IParameter;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\DB\QueryBuilder\IQueryFunction;
use OCP\IDBConnection;
use OCP\Server;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use Psr\Log\LoggerInterface;
use Throwable;

class Row2Mapper {
	use TTransactional;

	public function __construct(
		private ?string $userId,
		private IDBConnection $db,
		private LoggerInterface $logger,
		protected UserHelper $userHelper,
		private RowSleeveMapper $rowSleeveMapper,
		private ColumnsHelper $columnsHelper,
		protected ColumnMapper $columnMapper,
		private ViewMapper $viewMapper,
		private PermissionsService $permissionsService,
		private SearchIndexMapper $searchIndexMapper,
	) {
	}

	public function importSleeve(RowSleeve $sleeve, ?string $archivedUuid): RowSleeve {
		return $this->rowSleeveMapper->insertImported($sleeve, $archivedUuid);
	}

	/**
	 * Deletes the row, its cells and the relation cells of other rows that point at it.
	 *
	 * @param Row2 $row
	 * @return Row2
	 * @throws Exception
	 */
	public function delete(Row2 $row): Row2 {
		$this->db->beginTransaction();
		try {
			foreach ($this->columnsHelper->columns as $columnType) {
				$this->getCellMapperFromType($columnType)->deleteAllForRow($row->getId());
			}
			$this->getRelationCellMapper()->deleteAllPointingToRow($row->getId());
			$this->rowSleeveMapper->deleteById($row->getId());
			$this->deleteRowLocks('row_id', $row->getId());
			$this->db->commit();
		} catch (Throwable $e) {
			$this->db->rollBack();
			$this->logger->error($e->getMessage(), ['exception' => $e]);
			throw new Exception(static::class . ' - ' . __FUNCTION__ . ': ' . $e->getMessage());
		}

		return $row;
	}

	/**
	 * @throws InternalError
	 */
	private function getRelationCellMapper(): RowCellRelationMapper {
		$cellMapper = $this->getCellMapperFromType(Column::TYPE_RELATION);
		if (!$cellMapper instanceof RowCellRelationMapper) {
			throw new InternalError(static::class . ' - ' . __FUNCTION__ . ': no relation cell mapper');
		}
		return $cellMapper;
	}

	/**
	 * @param int $id
	 * @param Column[] $columns
	 * @return Row2
	 * @throws InternalError
	 * @throws NotFoundError
	 */
	public function find(int $id, array $columns): Row2 {
		$columnIdsArray = array_map(fn (Column $column) => $column->getId(), $columns);
		$rows = $this->getRows([$id], $columnIdsArray);

		if (count($rows) === 1) {
			return $rows[0];
		}

		if (count($rows) === 0) {
			$e = new Exception('Wanted row not found.');
			$this->logger->error($e->getMessage(), ['exception' => $e]);
			throw new NotFoundError(static::class . ' - ' . __FUNCTION__ . ': ' . $e->getMessage());
		}

		$e = new Exception('Too many results for one wanted row.');
		$this->logger->error($e->getMessage(), ['exception' => $e]);
		throw new InternalError(static::class . ' - ' . __FUNCTION__ . ': ' . $e->getMessage());
	}

	/**
	 * A row with its metadata and without values, for a row read without columns.
	 *
	 * @throws InternalError
	 * @throws NotFoundError
	 */
	public function findWithoutValues(int $id): Row2 {
		try {
			return $this->rowFromSleeve($this->rowSleeveMapper->find($id));
		} catch (DoesNotExistException) {
			throw new NotFoundError('Row not found.');
		} catch (MultipleObjectsReturnedException|Exception $e) {
			$this->logger->error($e->getMessage(), ['exception' => $e]);
			throw new InternalError(static::class . ' - ' . __FUNCTION__ . ': ' . $e->getMessage());
		}
	}

	/**
	 * @throws InternalError
	 */
	public function findNextId(int $offsetId = -1): ?int {
		try {
			$rowSleeve = $this->rowSleeveMapper->findNext($offsetId);
		} catch (MultipleObjectsReturnedException|Exception $e) {
			$this->logger->error($e->getMessage(), ['exception' => $e]);
			throw new InternalError(static::class . ' - ' . __FUNCTION__ . ': ' . $e->getMessage());
		} catch (DoesNotExistException) {
			return null;
		}
		return $rowSleeve->getId();
	}

	/**
	 * @throws DoesNotExistException
	 * @throws MultipleObjectsReturnedException
	 * @throws Exception
	 */
	public function getTableIdForRow(int $rowId): ?int {
		$rowSleeve = $this->rowSleeveMapper->find($rowId);
		return $rowSleeve->getTableId();
	}

	public function setUserId(string $userId): void {
		$this->userId = $userId;
	}

	/**
	 * @param RowSearch|null $search the search the rows have to match as well as the filter
	 * @return int[]
	 * @throws InternalError
	 */
	private function getWantedRowIds(string $userId, int $tableId, ?array $filter = null, ?array $sort = null, ?int $limit = null, ?int $offset = null, ?RowSearch $search = null, ?int $viewId = null): array {
		$qb = $this->db->getQueryBuilder();

		$qb->select('sleeves.id')
			->from('tables_row_sleeves', 'sleeves')
			->where($qb->expr()->eq('table_id', $qb->createNamedParameter($tableId, IQueryBuilder::PARAM_INT)));

		if ($filter) {
			$this->addFilterToQuery($qb, $filter, $userId, $viewId);
		}
		if ($search !== null) {
			$this->addSearchToQuery($qb, $tableId, $search);
		}

		$this->addSortQueryForMultipleSleeveFinder($qb, 'sleeves', $sort, $userId);
		// Tie-breaker: without a total order the database may return rows in a
		// different order for every LIMIT/OFFSET, so pages overlap and skip rows.
		$qb->addOrderBy('sleeves.id', 'ASC');

		$qb->groupBy('sleeves.id');

		if ($limit !== null) {
			$qb->setMaxResults($limit);
		}
		if ($offset !== null) {
			$qb->setFirstResult($offset);
		}

		try {
			$result = $this->db->executeQuery($qb->getSQL(), $qb->getParameters(), $qb->getParameterTypes());
		} catch (Exception $e) {
			$this->logger->error($e->getMessage(), ['exception' => $e]);
			throw new InternalError(static::class . ' - ' . __FUNCTION__ . ': ' . $e->getMessage(), );
		}

		return array_map(fn (array $item) => $item['id'], $result->fetchAllAssociative());
	}

	/**
	 * @param int[] $showColumnIds
	 * @param int $tableId
	 * @param int|null $limit
	 * @param int|null $offset
	 * @param array|null $filter
	 * @param array|null $sort
	 * @param string|null $userId
	 * @param RowSearch|null $search the search the rows have to match as well as the filter
	 * @param int|null $viewId the view the filter belongs to, named in the log when the filter is invalid
	 * @return Row2[]
	 * @throws InternalError
	 */
	public function findAll(array $showColumnIds, int $tableId, ?int $limit = null, ?int $offset = null, ?array $filter = null, ?array $sort = null, ?string $userId = null, ?RowSearch $search = null, ?int $viewId = null): array {
		try {
			$this->columnMapper->preloadColumns($showColumnIds, [...($filter ?? []), ...$this->searchFilterGroups($search)], $sort);

			$wantedRowIdsArray = $this->getWantedRowIds($userId, $tableId, $filter, $sort, $limit, $offset, $search, $viewId);

			// Get rows without SQL sorting
			$rows = $this->getRows($wantedRowIdsArray, $showColumnIds);

			// Sort rows in PHP to preserve the order from getWantedRowIds
			return $this->sortRowsByIds($rows, $wantedRowIdsArray);
		} catch (DoesNotExistException $e) {
			$this->logger->error($e->getMessage(), ['exception' => $e]);
			throw new InternalError(static::class . ' - ' . __FUNCTION__ . ': ' . $e->getMessage());
		}
	}

	/**
	 * The rows with these ids, with the values of these columns.
	 *
	 * @param list<int> $rowIds
	 * @param list<int> $columnIds
	 * @return Row2[]
	 * @throws InternalError
	 */
	public function findByIds(array $rowIds, array $columnIds): array {
		$this->columnMapper->preloadColumns($columnIds);
		return $this->getRows($rowIds, $columnIds);
	}

	/**
	 * The rows of a table that match a filter and a search, in the order of the sort, with their
	 * metadata and without values. Unlike findAll(), this also finds the rows when there
	 * are no columns to load.
	 *
	 * @param array|null $filter a list of OR groups, each a list of filters that must all match
	 * @param array|null $sort
	 * @param RowSearch|null $search the search the rows have to match as well as the filter
	 * @return Row2[]
	 * @throws InternalError
	 */
	public function findAllWithoutValues(int $tableId, string $userId, ?int $limit = null, ?int $offset = null, ?array $filter = null, ?array $sort = null, ?RowSearch $search = null): array {
		try {
			$this->columnMapper->preloadColumns([], [...($filter ?? []), ...$this->searchFilterGroups($search)], $sort);
			$wantedRowIds = $this->getWantedRowIds($userId, $tableId, $filter, $sort, $limit, $offset, $search);

			$rows = [];
			foreach (array_chunk($wantedRowIds, Application::MAX_IN_PARAMETERS) as $rowIdChunk) {
				foreach ($this->rowSleeveMapper->findMultiple($rowIdChunk) as $sleeve) {
					$rows[] = $this->rowFromSleeve($sleeve);
				}
			}
			return $this->sortRowsByIds($rows, $wantedRowIds);
		} catch (DoesNotExistException|Exception $e) {
			$this->logger->error($e->getMessage(), ['exception' => $e]);
			throw new InternalError(static::class . ' - ' . __FUNCTION__ . ': ' . $e->getMessage());
		}
	}

	/**
	 * @param array $rowIds
	 * @param array $columnIds
	 * @return Row2[]
	 * @throws InternalError
	 */
	private function getRows(array $rowIds, array $columnIds): array {
		if (empty($rowIds) || empty($columnIds)) {
			return [];
		}

		$allRows = [];
		foreach (array_chunk($rowIds, Application::MAX_IN_PARAMETERS) as $rowIdChunk) {
			$allRows[] = $this->getRowsChunk($rowIdChunk, $columnIds);
		}
		return array_merge(...$allRows);
	}

	/**
	 * @param array $rowIds
	 * @param array $columnIds
	 * @return Row2[]
	 * @throws InternalError
	 */
	private function getRowsChunk(array $rowIds, array $columnIds): array {
		$qb = $this->db->getQueryBuilder();

		$qbSqlForColumnTypes = null;
		// one select per cell table: json cells share the text table
		foreach (array_unique(array_map(ColumnsHelper::storageType(...), $this->columnsHelper->columns)) as $columnType) {
			$qbTmp = $this->db->getQueryBuilder();
			$qbTmp->select('row_id', 'column_id', 'last_edit_at', 'last_edit_by')
				->selectAlias($qb->expr()->castColumn('value', IQueryBuilder::PARAM_STR), 'value');

			// This is not ideal but I cannot think of a good way to abstract this away into the mapper right now
			// Ideally we dynamically construct this query depending on what additional selects the column type requires
			// however the union requires us to match the exact number of selects for each column type
			if ($columnType === Column::TYPE_USERGROUP) {
				$qbTmp->selectAlias($qb->expr()->castColumn('value_type', IQueryBuilder::PARAM_STR), 'value_type');
			} else {
				$qbTmp->selectAlias($qbTmp->createFunction('NULL'), 'value_type');
			}
			if ($this->getCellMapperFromType($columnType) instanceof IPositionedRowCellMapper) {
				$qbTmp->addSelect('position');
			} else {
				$qbTmp->selectAlias($qbTmp->createFunction('NULL'), 'position');
			}

			$qbTmp
				->from('tables_row_cells_' . $columnType)
				->where($qb->expr()->in('column_id', $qb->createNamedParameter($columnIds, IQueryBuilder::PARAM_INT_ARRAY, ':columnIds')))
				->andWhere($qb->expr()->in('row_id', $qb->createNamedParameter($rowIds, IQueryBuilder::PARAM_INT_ARRAY, ':rowsIds')));

			if ($qbSqlForColumnTypes) {
				$qbSqlForColumnTypes .= ' UNION ALL ' . $qbTmp->getSQL() . ' ';
			} else {
				$qbSqlForColumnTypes = '(' . $qbTmp->getSQL();
			}
		}
		$qbSqlForColumnTypes .= ')';

		$qb->select('row_id', 'column_id', 'created_by', 'created_at', 't1.last_edit_by', 't1.last_edit_at', 'value', 'table_id')
			// Also should be more generic (see above)
			->addSelect('value_type', 'position')
			->from($qb->createFunction($qbSqlForColumnTypes), 't1')
			->innerJoin('t1', 'tables_row_sleeves', 'rs', 'rs.id = t1.row_id');

		try {
			$result = $qb->executeQuery();
		} catch (Exception $e) {
			$this->logger->error($e->getMessage(), ['exception' => $e]);
			throw new InternalError(static::class . ' - ' . __FUNCTION__ . ': ' . $e->getMessage(), );
		}

		try {
			$sleeves = $this->rowSleeveMapper->findMultiple($rowIds);
		} catch (Exception $e) {
			$this->logger->error($e->getMessage(), ['exception' => $e]);
			throw new InternalError(static::class . ' - ' . __FUNCTION__ . ': ' . $e->getMessage());
		}

		return $this->parseEntities($result, $sleeves);
	}

	/**
	 * @throws InternalError
	 */
	private function addFilterToQuery(IQueryBuilder $qb, array $filters, string $userId, ?int $viewId, ?int $rowId = null): void {
		// A malformed stored filter must never broaden access to a shared view.
		if (!ColumnsHelper::areFilterValuesValid($filters)) {
			if ($viewId !== null) {
				$this->logger->warning('View {viewId} has an invalid filter and will return no rows', ['viewId' => $viewId]);
			}
			$qb->andWhere('1 = 0');
			return;
		}
		if (count($filters) > 0) {
			$qb->andWhere($this->getFilterCondition($qb, $filters, $userId, $rowId));
		}
	}

	/**
	 * Puts the conditions of a filter of OR groups and of a search on `sleeves.id`, as the rows
	 * listing does, so that a query over the rows of a table under the alias sleeves selects
	 * the same rows.
	 *
	 * @param int[] $columnIds the columns the filter may refer to
	 * @param RowSearch|null $search the search the rows have to match as well as the filter
	 * @throws InternalError
	 */
	public function addRowFilter(IQueryBuilder $qb, int $tableId, array $columnIds, array $filter, string $userId, ?RowSearch $search = null): void {
		if ($filter === [] && $search === null) {
			return;
		}
		$this->columnMapper->preloadColumns($columnIds, [...$filter, ...$this->searchFilterGroups($search)]);
		if ($filter !== []) {
			$this->addFilterToQuery($qb, $filter, $userId, null);
		}
		if ($search !== null) {
			$this->addSearchToQuery($qb, $tableId, $search);
		}
	}

	/**
	 * The condition on `sleeves.id` that a valid filter of OR groups puts on a query, with its
	 * placeholders resolved for the user and its parameters created on $qb.
	 *
	 * @throws InternalError
	 */
	private function getFilterCondition(IQueryBuilder $qb, array $filters, string $userId, ?int $rowId = null): ICompositeExpression {
		// TODO move this into service
		$this->replacePlaceholderValues($filters, $userId);

		$rowIdParameter = $rowId !== null ? $qb->createNamedParameter($rowId, IQueryBuilder::PARAM_INT) : null;
		return $qb->expr()->orX(...$this->getFilterGroups($qb, $filters, $rowIdParameter));
	}

	/**
	 * A row matches a search when every token is in the search index for one of the columns and,
	 * when the search has a phrase, the phrase is in one of its cells or every token is in one of
	 * its user and group cells. A search without tokens is the phrase alone: one group of
	 * conditions, of which a row has to match one.
	 *
	 * @throws InternalError
	 */
	private function addSearchToQuery(IQueryBuilder $qb, int $tableId, RowSearch $search): void {
		foreach ($search->tokens as $token) {
			$qb->andWhere($this->rowHasToken($qb, $tableId, $token, $search->columnIds));
		}
		if ($search->phraseFilters === null) {
			return;
		}
		$alternatives = [];
		if ($search->phraseFilters !== []) {
			$alternatives[] = $qb->expr()->orX(...$this->getFilterGroups($qb, array_map(static fn (array $filter): array => [$filter], $search->phraseFilters)));
		}
		if ($search->phraseExemptColumnIds !== []) {
			$alternatives[] = $qb->expr()->andX(...array_map(
				fn (string $token) => $this->rowHasToken($qb, $tableId, $token, $search->phraseExemptColumnIds),
				$search->tokens,
			));
		}
		$qb->andWhere($qb->expr()->orX(...$alternatives));
	}

	/**
	 * The phrase filters of a search as filter groups, for the columns to preload.
	 *
	 * @return list<list<array>>
	 */
	private function searchFilterGroups(?RowSearch $search): array {
		return array_map(static fn (array $filter): array => [$filter], $search?->phraseFilters ?? []);
	}

	/**
	 * @param list<int> $columnIds
	 */
	private function rowHasToken(IQueryBuilder $qb, int $tableId, string $token, array $columnIds): string {
		$subQuery = $this->db->getQueryBuilder();
		$subQuery->select('si.row_id')
			->from(SearchIndexMapper::TABLE, 'si')
			->where($subQuery->expr()->eq('si.table_id', $qb->createNamedParameter($tableId, IQueryBuilder::PARAM_INT)))
			->andWhere($subQuery->expr()->eq('si.token', $qb->createNamedParameter($token)))
			->andWhere($subQuery->expr()->in('si.column_id', $qb->createNamedParameter($columnIds, IQueryBuilder::PARAM_INT_ARRAY)));
		return $qb->expr()->in('sleeves.id', $qb->createFunction($subQuery->getSQL()));
	}

	/**
	 * This method is passed to RowSleeveMapper::findMultiple() when the rows need sorting. The RowSleeveMapper does not have
	 * knowledge about the column information, as they reside in this class, and the mapper is called from here.
	 *
	 * @throws InternalError
	 */
	private function addSortQueryForMultipleSleeveFinder(IQueryBuilder $qb, string $sleevesAlias, ?array $sort, string $userId): void {
		if ($sort === null) {
			return;
		}

		$i = 1;
		foreach ($sort as $sortData) {
			if (!in_array($sortData['mode'], ['ASC', 'DESC'])) {
				continue;
			}
			try {
				$column = $sortData['columnId'] > 0 ? $this->columnMapper->find($sortData['columnId']) : null;
			} catch (DoesNotExistException) {
				$this->logger->debug('No column found to build filter with for id ' . $sortData['columnId']);
				continue;
			}
			// the elements of an array cell and the targets of a relation with several give no single value to sort by
			if ($column !== null && $column->holdsList()) {
				continue;
			}

			// if is normal column
			if ($sortData['columnId'] >= 0) {
				$valueTable = ColumnsHelper::cellTable($column->getType());
				$alias = 'sort' . $i;
				$qb->leftJoin($sleevesAlias, $valueTable, $alias,
					$qb->expr()->andX(
						$qb->expr()->eq($sleevesAlias . '.id', $alias . '.row_id'),
						$qb->expr()->eq($alias . '.column_id', $qb->createNamedParameter($sortData['columnId']))
					)
				);
				if ($column->getType() === Column::TYPE_TAG) {
					// tags sort by name; their cells store the id of the system tag. Only tags
					// everyone sees count, so the order tells nothing about the names of others
					$qb->leftJoin($alias, 'systemtag', $alias . 'tag', $qb->expr()->andX(
						$qb->expr()->eq($alias . '.value', $alias . 'tag.id'),
						$qb->expr()->eq($alias . 'tag.visibility', $qb->createNamedParameter(1, IQueryBuilder::PARAM_INT)),
					));
					$tagName = $qb->func()->max($alias . 'tag.name');
					// a row without a tag sorts as the lowest value on every database:
					// MySQL puts NULL first, PostgreSQL last, when sorting ascending
					$qb->addOrderBy($qb->createFunction('CASE WHEN ' . $tagName . ' IS NULL THEN 0 ELSE 1 END'), $sortData['mode']);
					$qb->addOrderBy($tagName, $sortData['mode']);
				} else {
					$sortValue = $column->getType() === Column::TYPE_RELATION
						? $this->joinRelationLabel($qb, $alias, $column, $userId)
						: $alias . '.value';
					$qb->addOrderBy($qb->func()->max($sortValue), $sortData['mode']);
				}
			} elseif (Column::isValidMetaTypeId($sortData['columnId'])) {
				$fieldName = match ($sortData['columnId']) {
					Column::TYPE_META_ID => 'id',
					Column::TYPE_META_CREATED_BY => 'created_by',
					Column::TYPE_META_CREATED_AT => 'created_at',
					Column::TYPE_META_UPDATED_BY => 'last_edit_by',
					Column::TYPE_META_UPDATED_AT => 'last_edit_at',
					default => null,
				};

				if ($fieldName === null) {
					// Can happen, when–
					// … a new meta column was introduced, but not considered here
					// … a meta column was removed and existing sort rules are not being adapted
					// those case are being ignored, but would require developer attention
					$this->logger->error('No meta column (ID: {columnId}) found for sorting id', [
						'columnId' => $sortData['columnId'],
					]);
					continue;
				}

				$qb->addOrderBy($qb->func()->max($sleevesAlias . '.' . $fieldName), $sortData['mode']);
			}
			$i++;
		}
	}

	/**
	 * Joins the cell of the label column of the target row to the joined relation cell, and
	 * returns the value to sort by: the label as its column stores it, so a relation sorts
	 * as its target table sorts on the label column (selections by option id, usergroups by
	 * the highest user, group or team id). A row without a target, or whose target no longer
	 * exists or has no label, sorts as an empty cell. Without a label column, or when the
	 * labels of the target may not be read, it is the target row id: the labels are read
	 * with the same permission as RelationService shows them, as the user who set the
	 * target or else as the requesting user.
	 *
	 * For a target view only the labels of rows inside the view count, by its filter with
	 * the placeholders resolved for the user, and only when the view shows the label column:
	 * a target outside the view sorts as an empty cell, so the order reveals nothing about
	 * the rows the view hides.
	 *
	 * @throws InternalError
	 */
	private function joinRelationLabel(IQueryBuilder $qb, string $relationAlias, Column $relationColumn, string $userId): string {
		$settings = $relationColumn->getCustomSettingsArray();
		$labelColumnId = $settings[Column::RELATION_LABEL_COLUMN] ?? null;
		try {
			$labelColumn = is_numeric($labelColumnId) ? $this->columnMapper->find((int)$labelColumnId) : null;
		} catch (DoesNotExistException) {
			$labelColumn = null;
		}
		if ($labelColumn === null) {
			return $relationAlias . '.value';
		}
		$relationType = (string)($settings[Column::RELATION_TYPE] ?? '');
		$targetId = $settings[Column::RELATION_TARGET_ID] ?? null;
		$targetSetBy = (string)($settings[Column::RELATION_TARGET_SET_BY] ?? '');
		if (!is_numeric($targetId)
			|| !$this->permissionsService->canReadRelationTarget($relationType, (int)$targetId, $targetSetBy !== '' ? $targetSetBy : $userId)) {
			return $relationAlias . '.value';
		}

		$labelAlias = $relationAlias . '_label';
		$joinConditions = [
			$qb->expr()->eq($relationAlias . '.value', $labelAlias . '.row_id'),
			$qb->expr()->eq($labelAlias . '.column_id', $qb->createNamedParameter($labelColumn->getId(), IQueryBuilder::PARAM_INT)),
		];
		if ($relationType === Column::RELATION_TYPE_VIEW) {
			$joinConditions[] = $this->getTargetViewCondition($qb, $labelAlias . '.row_id', $targetId, $labelColumn, $userId);
		}
		$qb->leftJoin($relationAlias, ColumnsHelper::cellTable($labelColumn->getType()), $labelAlias, $qb->expr()->andX(...$joinConditions));
		return $labelAlias . '.value';
	}

	/**
	 * The condition that the row is inside the target view: in its table and matching its
	 * filter. A view that does not exist, that does not show the label column, or whose
	 * filter is malformed, holds no row for the sort.
	 *
	 * @throws InternalError
	 */
	private function getTargetViewCondition(IQueryBuilder $qb, string $rowIdColumn, mixed $viewId, Column $labelColumn, string $userId): string {
		try {
			$view = is_numeric($viewId) ? $this->viewMapper->find((int)$viewId) : null;
		} catch (DoesNotExistException) {
			$view = null;
		} catch (MultipleObjectsReturnedException|Exception $e) {
			$this->logger->error($e->getMessage(), ['exception' => $e]);
			throw new InternalError(static::class . ' - ' . __FUNCTION__ . ': ' . $e->getMessage());
		}
		if ($view === null || !in_array($labelColumn->getId(), $view->getColumnIds(), true)) {
			// row ids are never null, so no label cell joins
			return $qb->expr()->isNull($rowIdColumn);
		}

		$rowsInView = $this->db->getQueryBuilder();
		$rowsInView->select('sleeves.id')
			->from('tables_row_sleeves', 'sleeves')
			->where($qb->expr()->eq('sleeves.table_id', $qb->createNamedParameter($view->getTableId(), IQueryBuilder::PARAM_INT)));
		$filter = $view->getFilterArray();
		// A malformed stored filter must never broaden access to a shared view.
		if (!ColumnsHelper::areFilterValuesValid($filter)) {
			$this->logger->warning('View {viewId} has an invalid filter and will return no rows', ['viewId' => $view->getId()]);
			return $qb->expr()->isNull($rowIdColumn);
		}
		if ($filter !== []) {
			$rowsInView->andWhere($this->getFilterCondition($qb, $filter, $userId));
		}
		return $qb->expr()->in($rowIdColumn, $qb->createFunction($rowsInView->getSQL()));
	}

	/**
	 * Resolves the placeholders (@me, @selection-id-…) of view filters. A filter marked
	 * literal, from a request or a search, compares its value as given.
	 */
	private function replacePlaceholderValues(array &$filters, string $userId): void {
		foreach ($filters as &$filterGroup) {
			foreach ($filterGroup as &$filter) {
				if (is_array($filter['value']) || ($filter['literal'] ?? false)) {
					continue;
				}
				if (str_starts_with((string)$filter['value'], '@')) {
					$columnId = (int)($filter['columnId'] ?? 0);
					$column = $columnId > 0 ? $this->columnMapper->find($columnId) : null;
					$filter['value'] = $this->columnsHelper->resolveSearchValue($filter['value'], $userId, $column);
				}
			}
		}
	}

	/**
	 * @throws InternalError
	 */
	private function getFilterGroups(IQueryBuilder $qb, array $filters, ?IParameter $rowIdParameter = null): array {
		$filterGroups = [];
		foreach ($filters as $filterGroup) {
			$filterGroups[] = $qb->expr()->andX(...$this->getFilter($qb, $filterGroup, $rowIdParameter));
		}
		return $filterGroups;
	}

	/**
	 * @throws InternalError
	 */
	private function getFilter(IQueryBuilder $qb, array $filterGroup, ?IParameter $rowIdParameter = null): array {
		$filterExpressions = [];
		foreach ($filterGroup as $filter) {
			$columnId = $filter['columnId'];
			try {
				$column = $columnId > 0 ? $this->columnMapper->find($columnId) : null;
			} catch (DoesNotExistException) {
				$column = null;
			}
			// Fail if the filter is for a column that is not in the list and no meta column
			if ($column === null && $columnId > 0) {
				throw new InternalError('No column found to build filter with for id ' . $columnId);
			}

			// if is normal column
			if ($columnId >= 0) {
				$sql = $qb->expr()->in(
					'sleeves.id',
					$qb->createFunction($this->getFilterExpression($qb, $column, $filter['operator'], $filter['value'], $rowIdParameter, $filter['literal'] ?? false)->getSQL())
				);

				// if is meta data column
			} elseif ($columnId < 0) {
				$sql = $qb->expr()->in(
					'sleeves.id',
					$qb->createFunction($this->getMetaFilterExpression($qb, $columnId, $filter['operator'], $filter['value'], $rowIdParameter)->getSQL())
				);

				// if column id is unknown
			} else {
				$e = new Exception('Needed column (' . $columnId . ') not found.');
				$this->logger->error($e->getMessage(), ['exception' => $e]);
				throw new InternalError(static::class . ' - ' . __FUNCTION__ . ': ' . $e->getMessage());
			}
			$filterExpressions[] = $sql;
		}
		return $filterExpressions;
	}

	/**
	 * @param bool $literal whether the filter compares its value as given (a request
	 *                      filter) rather than a resolved view filter placeholder
	 * @throws InternalError
	 */
	private function getFilterExpression(IQueryBuilder $qb, Column $column, string $operator, string|array $value, ?IParameter $rowIdParameter = null, bool $literal = false): IQueryBuilder {
		if ($column->holdsList()) {
			return $this->getArrayFilterExpression($qb, $column, $operator, $value, $rowIdParameter);
		}
		$paramType = $this->getColumnDbParamType($column);
		try {
			$value = $this->getCellMapper($column)->filterValueToQueryParam($column, $value);
		} catch (DoesNotExistException $e) {
			$this->logger->error('Cannot filter, because the column does not exist', ['exception' => $e]);
			throw new InternalError(static::class . '::' . __FUNCTION__ . ': Cannot filter, because the column does not exist');
		}

		// We try to match the requested value against the default before building the query
		// so we know if we shall include rows that have no entry in the column_TYPE tables upfront
		$defaultValue = $this->getFormattedDefaultValue($column);

		// The usergroup "is (not) equal" check reads the cells in its own subqueries
		$isUsergroupEqualityFilter = is_array($value)
			&& $column->getType() === Column::TYPE_USERGROUP
			&& in_array($operator, ['is-equal', 'is-not-equal'], true);
		$isLiteralUsergroupEqualityFilter = $literal
			&& !is_array($value)
			&& $column->getType() === Column::TYPE_USERGROUP
			&& in_array($operator, ['is-equal', 'is-not-equal'], true);
		$isLink = $column->getType() === Column::TYPE_TEXT && $column->getSubtype() === Column::SUBTYPE_TEXT_LINK;

		$qb2 = $this->db->getQueryBuilder();
		$qb2->selectAlias('sl.id', 'row_id')
			->from('tables_row_sleeves', 'sl');
		if (!$isUsergroupEqualityFilter && !$isLiteralUsergroupEqualityFilter) {
			$qb2->leftJoin('sl', ColumnsHelper::cellTable($column->getType()), 'v', $qb->expr()->andX(
				$qb->expr()->eq('sl.id', 'v.row_id'),
				$qb->expr()->eq('v.column_id', $qb->createNamedParameter($column->getId(), IQueryBuilder::PARAM_INT)),
			));
		}
		$qb2->where(
			$qb->expr()->eq('sl.table_id', $qb->createNamedParameter($column->getTableId(), IQueryBuilder::PARAM_INT))
		);
		if ($rowIdParameter !== null) {
			$qb2->andWhere($qb->expr()->eq('sl.id', $rowIdParameter));
		}

		if ($column->getType() === Column::TYPE_TAG) {
			return $this->getTagFilterExpression($qb, $qb2, $column, $operator, $value);
		}

		switch ($operator) {
			case 'begins-with':
				$includeDefault = str_starts_with((string)($defaultValue ?? ''), (string)$value);
				$parameter = $qb->createNamedParameter($this->db->escapeLikeParameter($value) . '%', $paramType);
				$filterExpression = $isLink
					? $this->getLinkMatchExpression($qb, static fn ($part): string => $qb->expr()->iLike($part, $parameter))
					: $qb->expr()->iLike('value', $parameter);
				break;
			case 'ends-with':
				$includeDefault = str_ends_with((string)($defaultValue ?? ''), (string)$value);
				$parameter = $qb->createNamedParameter('%' . $this->db->escapeLikeParameter($value), $paramType);
				$filterExpression = $isLink
					? $this->getLinkMatchExpression($qb, static fn ($part): string => $qb->expr()->iLike($part, $parameter))
					: $qb->expr()->iLike('value', $parameter);
				break;
			case 'contains':
				$filterExpressions = [];
				if (is_array($value) && $column->getType() === Column::TYPE_USERGROUP) {
					$filterExpressions[] = $qb2->expr()->andX(
						$qb->expr()->eq('value', $qb->createNamedParameter($value[UsergroupType::USER])),
						$qb->expr()->eq('value_type', $qb->createNamedParameter(UsergroupType::USER, IQueryBuilder::PARAM_INT))
					);
					if (!empty($value[UsergroupType::GROUP])) {
						$filterExpressions[] = $qb2->expr()->andX(
							$qb->expr()->in('value', $qb->createNamedParameter($value[UsergroupType::GROUP], IQueryBuilder::PARAM_STR_ARRAY)),
							$qb->expr()->eq('value_type', $qb->createNamedParameter(UsergroupType::GROUP, IQueryBuilder::PARAM_INT))
						);
					}
					if (!empty($value[UsergroupType::CIRCLE])) {
						$filterExpressions[] = $qb2->expr()->andX(
							$qb->expr()->in('value', $qb->createNamedParameter($value[UsergroupType::CIRCLE], IQueryBuilder::PARAM_STR_ARRAY)),
							$qb->expr()->eq('value_type', $qb->createNamedParameter(UsergroupType::CIRCLE, IQueryBuilder::PARAM_INT))
						);
					}
					$filterExpression = $qb2->expr()->orX(...$filterExpressions);
					$includeDefault = false;

					break;
				}

				$includeDefault = str_contains((string)($defaultValue ?? ''), (string)$value);
				if ($column->getType() === 'selection' && $column->getSubtype() === 'multi') {
					$value = str_replace(['"', '\''], '', $value);
					$filterExpression = $qb2->expr()->orX(
						$qb->expr()->iLike('value', $qb->createNamedParameter('[' . $this->db->escapeLikeParameter($value) . ']')),
						$qb->expr()->iLike('value', $qb->createNamedParameter('[' . $this->db->escapeLikeParameter($value) . ',%')),
						$qb->expr()->iLike('value', $qb->createNamedParameter('%,' . $this->db->escapeLikeParameter($value) . ']%')),
						$qb->expr()->iLike('value', $qb->createNamedParameter('%,' . $this->db->escapeLikeParameter($value) . ',%'))
					);
					break;
				}
				$parameter = $qb->createNamedParameter('%' . $this->db->escapeLikeParameter($value) . '%', $paramType);
				$filterExpression = $isLink
					? $this->getLinkMatchExpression($qb, static fn ($part): string => $qb->expr()->iLike($part, $parameter))
					: $qb->expr()->iLike('value', $parameter);
				break;
			case 'contains-item':
				$filterItems = $this->getFilterItems($value);
				$filterExpressions = [];
				$includeDefault = false;
				foreach ($filterItems as $filterItem) {
					if ($column->getType() === 'selection' && $column->getSubtype() === 'multi') {
						$filterItem = str_replace(['"', '\''], '', $filterItem);
						$filterExpressions[] = $qb2->expr()->orX(
							$qb->expr()->iLike('value', $qb->createNamedParameter('[' . $this->db->escapeLikeParameter($filterItem) . ']')),
							$qb->expr()->iLike('value', $qb->createNamedParameter('[' . $this->db->escapeLikeParameter($filterItem) . ',%')),
							$qb->expr()->iLike('value', $qb->createNamedParameter('%,' . $this->db->escapeLikeParameter($filterItem) . ']%')),
							$qb->expr()->iLike('value', $qb->createNamedParameter('%,' . $this->db->escapeLikeParameter($filterItem) . ',%'))
						);
						$includeDefault = $includeDefault || str_contains((string)($defaultValue ?? ''), $filterItem);
					} elseif ($column->getType() === Column::TYPE_USERGROUP) {
						$filterExpressions[] = $qb->expr()->eq('value', $qb->createNamedParameter($filterItem, $paramType));
						$includeDefault = $includeDefault || in_array($filterItem, $this->getUsergroupDefaultIds($column), true);
					} else {
						$filterExpressions[] = $qb->expr()->eq('value', $qb->createNamedParameter($filterItem, $paramType));
						$includeDefault = $includeDefault || ((string)($defaultValue ?? '') === (string)$filterItem);
					}
				}
				$filterExpression = $qb2->expr()->orX(...$filterExpressions);
				break;
			case 'does-not-contain':
				if (is_array($value) && $column->getType() === Column::TYPE_USERGROUP) {
					$filterExpressions = [];
					$filterExpressions[] = $qb2->expr()->andX(
						$qb->expr()->eq('value', $qb->createNamedParameter($value[UsergroupType::USER])),
						$qb->expr()->eq('value_type', $qb->createNamedParameter(UsergroupType::USER, IQueryBuilder::PARAM_INT))
					);
					if (!empty($value[UsergroupType::GROUP])) {
						$filterExpressions[] = $qb2->expr()->andX(
							$qb->expr()->in('value', $qb->createNamedParameter($value[UsergroupType::GROUP], IQueryBuilder::PARAM_STR_ARRAY)),
							$qb->expr()->eq('value_type', $qb->createNamedParameter(UsergroupType::GROUP, IQueryBuilder::PARAM_INT))
						);
					}
					if (!empty($value[UsergroupType::CIRCLE])) {
						$filterExpressions[] = $qb2->expr()->andX(
							$qb->expr()->in('value', $qb->createNamedParameter($value[UsergroupType::CIRCLE], IQueryBuilder::PARAM_STR_ARRAY)),
							$qb->expr()->eq('value_type', $qb->createNamedParameter(UsergroupType::CIRCLE, IQueryBuilder::PARAM_INT))
						);
					}

					$qb2->andWhere($qb2->expr()->orX(...$filterExpressions));

					$emptyRowsQuery = $this->db->getQueryBuilder()
						->selectAlias('sl3.id', 'row_id')
						->from('tables_row_sleeves', 'sl3')
						->where(
							$qb->expr()->eq('sl3.table_id', $qb->createNamedParameter($column->getTableId(), IQueryBuilder::PARAM_INT))
						)
						->andWhere(
							$qb->expr()->notIn('sl3.id', $qb->createFunction($qb2->getSQL()))
						);
					if ($rowIdParameter !== null) {
						$emptyRowsQuery->andWhere($qb->expr()->eq('sl3.id', $rowIdParameter));
					}
					return $emptyRowsQuery;
				}
				if ($literal && !is_array($value) && $column->getType() === Column::TYPE_USERGROUP) {
					return $this->getUsergroupDoesNotContainQuery($qb, $column, (string)$value, $rowIdParameter);
				}
				$includeDefault = !str_contains((string)($defaultValue ?? ''), (string)$value);
				if ($column->getType() === 'selection' && $column->getSubtype() === 'multi') {
					$value = str_replace(['"', '\''], '', $value);
					$filterExpression = $qb2->expr()->andX(
						$this->notILike($qb, 'value', $qb->createNamedParameter('[' . $this->db->escapeLikeParameter($value) . ']')),
						$this->notILike($qb, 'value', $qb->createNamedParameter('[' . $this->db->escapeLikeParameter($value) . ',%')),
						$this->notILike($qb, 'value', $qb->createNamedParameter('%,' . $this->db->escapeLikeParameter($value) . ']%')),
						$this->notILike($qb, 'value', $qb->createNamedParameter('%,' . $this->db->escapeLikeParameter($value) . ',%'))
					);
					break;
				}
				$parameter = $qb->createNamedParameter('%' . $this->db->escapeLikeParameter($value) . '%', $paramType);
				$filterExpression = $isLink
					? $this->getLinkMismatchExpression($qb, static fn ($part): string => $qb->expr()->iLike($part, $parameter))
					: $this->notILike($qb, 'value', $parameter);
				break;
			case 'is-equal':
				if ($isLiteralUsergroupEqualityFilter) {
					$includeDefault = false;
					$filterExpression = $this->getUsergroupIsOnlyValueExpression($qb, $column, (string)$value);
					break;
				}
				if ($isUsergroupEqualityFilter) {
					$includeDefault = false;
					$filterExpression = $this->getUsergroupIsOnlyUserExpression($qb, $column, $value[UsergroupType::USER]);
					break;
				}
				$includeDefault = $defaultValue === $value;
				if ($column->getType() === 'selection' && $column->getSubtype() === 'multi') {
					$value = str_replace(['"', '\''], '', $value);
					$filterExpression = $qb->expr()->eq('value', $qb->createNamedParameter('[' . $this->db->escapeLikeParameter($value) . ']', $paramType));
					break;
				}
				$parameter = $qb->createNamedParameter($value, $paramType);
				$filterExpression = $isLink
					? $this->getLinkMatchExpression($qb, static fn ($part): string => $qb->expr()->eq($part, $parameter))
					: $qb->expr()->eq('value', $parameter);
				break;
			case 'is-not-equal':
				if ($isLiteralUsergroupEqualityFilter) {
					$includeDefault = false;
					$filterExpression = 'NOT (' . $this->getUsergroupIsOnlyValueExpression($qb, $column, (string)$value) . ')';
					break;
				}
				if ($isUsergroupEqualityFilter) {
					$includeDefault = false;
					$filterExpression = 'NOT (' . $this->getUsergroupIsOnlyUserExpression($qb, $column, $value[UsergroupType::USER]) . ')';
					break;
				}
				// A row without a cell holds the default, so it is not equal to the value when the
				// default differs from it. A column without a default keeps such rows out.
				$includeDefault = $defaultValue !== null && $defaultValue !== '' && $defaultValue !== $value;
				if ($column->getType() === 'selection' && $column->getSubtype() === 'multi') {
					$value = str_replace(['"', '\''], '', $value);
					$filterExpression = $qb->expr()->neq('value', $qb->createNamedParameter('[' . $this->db->escapeLikeParameter($value) . ']', $paramType));
					break;
				}
				$parameter = $qb->createNamedParameter($value, $paramType);
				$filterExpression = $isLink
					? $this->getLinkMismatchExpression($qb, static fn ($part): string => $qb->expr()->eq($part, $parameter))
					: $qb->expr()->neq('value', $parameter);
				break;
			case 'is-greater-than':
				$includeDefault = $column->getNumberDefault() > (float)$value;
				$filterExpression = $qb->expr()->gt('value', $qb->createNamedParameter($value, $paramType));
				break;
			case 'is-greater-than-or-equal':
				$includeDefault = $column->getNumberDefault() >= (float)$value;
				$filterExpression = $qb->expr()->gte('value', $qb->createNamedParameter($value, $paramType));
				break;
			case 'is-lower-than':
				$includeDefault = $column->getNumberDefault() < (float)$value;
				$filterExpression = $qb->expr()->lt('value', $qb->createNamedParameter($value, $paramType));
				break;
			case 'is-lower-than-or-equal':
				$includeDefault = $column->getNumberDefault() <= (float)$value;
				$filterExpression = $qb->expr()->lte('value', $qb->createNamedParameter($value, $paramType));
				break;
			case 'is-empty':
				$includeDefault = empty($defaultValue);
				if ($column->getType() === Column::TYPE_TEXT) {
					$filterExpression = $qb2->expr()->orX(
						$qb->expr()->isNull('value'),
						$qb->expr()->eq('value', $qb->createNamedParameter('', $paramType))
					);
				} elseif ($column->getType() === 'selection' && $column->getSubtype() === 'multi') {
					$filterExpression = $qb2->expr()->orX(
						$qb->expr()->isNull('value'),
						$qb->expr()->eq('value', $qb->createNamedParameter('[]', $paramType))
					);
				} else {
					$filterExpression = $qb->expr()->isNull('value');
				}
				break;
			case 'is-not-empty':
				$includeDefault = !empty($defaultValue);
				if ($column->getType() === Column::TYPE_TEXT) {
					$filterExpression = $qb2->expr()->andX(
						$qb->expr()->isNotNull('value'),
						$qb->expr()->neq('value', $qb->createNamedParameter('', $paramType))
					);
				} elseif ($column->getType() === 'selection' && $column->getSubtype() === 'multi') {
					$filterExpression = $qb2->expr()->andX(
						$qb->expr()->isNotNull('value'),
						$qb->expr()->neq('value', $qb->createNamedParameter('[]', $paramType))
					);
				} else {
					$filterExpression = $qb->expr()->isNotNull('value');
				}
				break;
			default:
				throw new InternalError('Operator ' . $operator . ' is not supported.');
		}

		return $qb2->andWhere(
			$qb->expr()->orX(
				...array_values(array_filter([
					$filterExpression,
					$includeDefault ? $qb->expr()->isNull('value') : null
				])),
			),
		);
	}

	/**
	 * A tag cell has one row per tag, so a row has a tag when one of its rows holds it, and lacks
	 * it when none does. Request filters are checked before; a stored view filter whose value is
	 * not a tag id, or whose operator tags do not have, matches no row instead of failing every
	 * read of the view. A cell is empty when it has no tag the user can see.
	 *
	 * @throws InternalError
	 */
	private function getTagFilterExpression(IQueryBuilder $qb, IQueryBuilder $qb2, Column $column, string $operator, mixed $value): IQueryBuilder {
		if (in_array($operator, ['is-empty', 'is-not-empty'], true)) {
			$cellMapper = $this->getCellMapper($column);
			$hidden = $cellMapper instanceof RowCellTagMapper ? $cellMapper->hiddenTagIds() : [];
			$hasTag = $hidden === []
				? $qb->expr()->isNotNull('value')
				: $qb->expr()->notIn('value', $qb->createNamedParameter($hidden, IQueryBuilder::PARAM_INT_ARRAY));
			$isPositive = $operator === 'is-not-empty';
		} else {
			$tagIds = is_numeric($value) ? [(int)$value] : RowCellTag::idsOf($value);
			$isPositive = in_array($operator, ['contains', 'contains-item', 'is-equal'], true);
			if ($tagIds === null || $tagIds === [] || (!$isPositive && !in_array($operator, ['does-not-contain', 'is-not-equal'], true))) {
				// no tag has id 0
				$tagIds = [0];
				$isPositive = true;
			}
			$hasTag = $qb->expr()->in('value', $qb->createNamedParameter($tagIds, IQueryBuilder::PARAM_INT_ARRAY));
		}
		if ($isPositive) {
			return $qb2->andWhere($hasTag);
		}
		$qb2->andWhere($hasTag);
		return $this->db->getQueryBuilder()
			->selectAlias('sl3.id', 'row_id')
			->from('tables_row_sleeves', 'sl3')
			->where($qb->expr()->eq('sl3.table_id', $qb->createNamedParameter($column->getTableId(), IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->notIn('sl3.id', $qb->createFunction($qb2->getSQL())));
	}

	/**
	 * The items of a contains-item filter: a list, or a JSON list, of values or of option
	 * objects (e.g. from the UI), as strings; a value that is no list is the only item.
	 *
	 * @return list<string>
	 */
	private function getFilterItems(string|array $value): array {
		$filterItems = $value;
		if (!is_array($filterItems)) {
			$filterItems = json_decode($filterItems, true) ?? null;
			if (is_string($filterItems)) {
				$filterItems = json_decode($filterItems, true) ?? null;
			}
			if (!is_array($filterItems) || $filterItems === []) {
				$filterItems = [(string)$value];
			}
		}

		return array_values(array_map(static function ($filterItem) {
			if (is_array($filterItem) && isset($filterItem['id'])) {
				return (string)$filterItem['id'];
			}
			if (is_object($filterItem) && isset($filterItem->id)) {
				return (string)$filterItem->id;
			}
			return (string)$filterItem;
		}, $filterItems));
	}

	/**
	 * The rows whose array cell matches: a row matches when any of its elements does, and for
	 * does-not-contain and is-not-equal when none of its elements contains or equals the
	 * value. is-empty matches rows without elements, is-not-empty rows with at least one. A
	 * relation with several targets contains a row id when it is one of its targets, and a
	 * stored does-not-contain or is-not-equal on it matches no row.
	 *
	 * @throws InternalError
	 */
	private function getArrayFilterExpression(IQueryBuilder $qb, Column $column, string $operator, string|array $value, ?IParameter $rowIdParameter): IQueryBuilder {
		$elementColumn = $column->getElementColumn();
		$paramType = $this->getColumnDbParamType($elementColumn);

		$matchingRows = $this->db->getQueryBuilder();
		$matchingRows->select('v.row_id')
			->from('tables_row_cells_' . $column->getStorageType(), 'v')
			->where($qb->expr()->eq('v.column_id', $qb->createNamedParameter($column->getId(), IQueryBuilder::PARAM_INT)));
		if ($rowIdParameter !== null) {
			$matchingRows->andWhere($qb->expr()->eq('v.row_id', $rowIdParameter));
		}

		$isNegated = in_array($operator, ['does-not-contain', 'is-not-equal', 'is-empty'], true);
		if ($column->isMultiRelation() && $isNegated && $operator !== 'is-empty') {
			return $matchingRows->andWhere('1 = 0');
		}
		$elementOperator = match ($operator) {
			'does-not-contain' => 'contains',
			'is-not-equal' => 'is-equal',
			default => $operator,
		};
		// a target is a row id, which a relation contains when it is one of its targets
		if ($column->isMultiRelation() && $elementOperator === 'contains') {
			$elementOperator = 'is-equal';
		}
		if (!in_array($elementOperator, ['is-empty', 'is-not-empty'], true)) {
			$matchingRows->andWhere($this->getElementFilterExpression($qb, $elementOperator, $value, $paramType));
		}
		if (!$isNegated) {
			return $matchingRows;
		}

		$otherRows = $this->db->getQueryBuilder();
		$otherRows->selectAlias('sl.id', 'row_id')
			->from('tables_row_sleeves', 'sl')
			->where($qb->expr()->eq('sl.table_id', $qb->createNamedParameter($column->getTableId(), IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->notIn('sl.id', $qb->createFunction($matchingRows->getSQL())));
		if ($rowIdParameter !== null) {
			$otherRows->andWhere($qb->expr()->eq('sl.id', $rowIdParameter));
		}
		return $otherRows;
	}

	/**
	 * The condition one element of an array cell has to meet.
	 *
	 * @throws InternalError
	 */
	private function getElementFilterExpression(IQueryBuilder $qb, string $operator, string|array $value, int $paramType): string|ICompositeExpression {
		if ($operator === 'contains-item') {
			return $qb->expr()->orX(...array_map(
				fn (string $filterItem): string => $qb->expr()->eq('v.value', $qb->createNamedParameter($filterItem, $paramType)),
				$this->getFilterItems($value),
			));
		}
		if (is_array($value)) {
			throw new InternalError('Operator ' . $operator . ' does not compare an array cell with a list.');
		}
		return match ($operator) {
			'begins-with' => $qb->expr()->iLike('v.value', $qb->createNamedParameter($this->db->escapeLikeParameter($value) . '%', $paramType)),
			'ends-with' => $qb->expr()->iLike('v.value', $qb->createNamedParameter('%' . $this->db->escapeLikeParameter($value), $paramType)),
			'contains' => $qb->expr()->iLike('v.value', $qb->createNamedParameter('%' . $this->db->escapeLikeParameter($value) . '%', $paramType)),
			'is-equal' => $qb->expr()->eq('v.value', $qb->createNamedParameter($value, $paramType)),
			'is-greater-than' => $qb->expr()->gt('v.value', $qb->createNamedParameter($value, $paramType)),
			'is-greater-than-or-equal' => $qb->expr()->gte('v.value', $qb->createNamedParameter($value, $paramType)),
			'is-lower-than' => $qb->expr()->lt('v.value', $qb->createNamedParameter($value, $paramType)),
			'is-lower-than-or-equal' => $qb->expr()->lte('v.value', $qb->createNamedParameter($value, $paramType)),
			default => throw new InternalError('Operator ' . $operator . ' is not supported.'),
		};
	}

	/**
	 * Matches a row (`sl.id`) whose usergroup cell holds the given user and nothing
	 * else, as the client-side "is equal" filter does. A row without a stored cell
	 * matches when the column default is that user alone.
	 *
	 * The subqueries are correlated with the row so they use the (column_id, row_id)
	 * index; PostgreSQL cannot turn a NOT IN over all cells of the column into an anti-join.
	 */
	private function getUsergroupIsOnlyUserExpression(IQueryBuilder $qb, Column $column, string $userId): string {
		$columnIdParameter = $qb->createNamedParameter($column->getId(), IQueryBuilder::PARAM_INT);
		$userIdParameter = $qb->createNamedParameter($userId);
		$userTypeParameter = $qb->createNamedParameter(UsergroupType::USER, IQueryBuilder::PARAM_INT);

		$otherEntriesQuery = $this->db->getQueryBuilder()
			->select('ugo.row_id')
			->from('tables_row_cells_usergroup', 'ugo')
			->where($qb->expr()->eq('ugo.column_id', $columnIdParameter))
			->andWhere($qb->expr()->eq('ugo.row_id', 'sl.id'))
			->andWhere($qb->expr()->orX(
				$qb->expr()->neq('ugo.value', $userIdParameter),
				$qb->expr()->neq('ugo.value_type', $userTypeParameter),
			));
		$hasNoOtherEntry = 'NOT EXISTS (' . $otherEntriesQuery->getSQL() . ')';

		$default = $column->getUsergroupDefaultArray();
		$isDefaultOnlyUser = count($default) === 1
			&& ($default[0]['id'] ?? null) === $userId
			&& ($default[0]['type'] ?? null) === UsergroupType::USER;
		if ($isDefaultOnlyUser) {
			return $hasNoOtherEntry;
		}

		$userEntryQuery = $this->db->getQueryBuilder()
			->select('ugu.row_id')
			->from('tables_row_cells_usergroup', 'ugu')
			->where($qb->expr()->eq('ugu.column_id', $columnIdParameter))
			->andWhere($qb->expr()->eq('ugu.row_id', 'sl.id'))
			->andWhere($qb->expr()->eq('ugu.value', $userIdParameter))
			->andWhere($qb->expr()->eq('ugu.value_type', $userTypeParameter));
		return 'EXISTS (' . $userEntryQuery->getSQL() . ') AND ' . $hasNoOtherEntry;
	}

	/**
	 * The rows of the column's table without a usergroup entry whose value contains the
	 * given text. A row without a stored cell is one of them unless an entry of the
	 * column default contains the text.
	 */
	private function getUsergroupDoesNotContainQuery(IQueryBuilder $qb, Column $column, string $value, ?IParameter $rowIdParameter): IQueryBuilder {
		$columnIdParameter = $qb->createNamedParameter($column->getId(), IQueryBuilder::PARAM_INT);
		$matchingEntryQuery = $this->db->getQueryBuilder()
			->select('ugm.row_id')
			->from('tables_row_cells_usergroup', 'ugm')
			->where($qb->expr()->eq('ugm.column_id', $columnIdParameter))
			->andWhere($qb->expr()->eq('ugm.row_id', 'sl.id'))
			->andWhere($qb->expr()->iLike('ugm.value', $qb->createNamedParameter('%' . $this->db->escapeLikeParameter($value) . '%')));

		$rowsQuery = $this->db->getQueryBuilder()
			->selectAlias('sl.id', 'row_id')
			->from('tables_row_sleeves', 'sl')
			->where($qb->expr()->eq('sl.table_id', $qb->createNamedParameter($column->getTableId(), IQueryBuilder::PARAM_INT)))
			->andWhere('NOT EXISTS (' . $matchingEntryQuery->getSQL() . ')');
		if ($rowIdParameter !== null) {
			$rowsQuery->andWhere($qb->expr()->eq('sl.id', $rowIdParameter));
		}

		$defaultContainsValue = array_filter(
			$this->getUsergroupDefaultIds($column),
			static fn (string $id): bool => mb_stripos($id, $value) !== false,
		) !== [];
		if ($defaultContainsValue) {
			$anyEntryQuery = $this->db->getQueryBuilder()
				->select('uga.row_id')
				->from('tables_row_cells_usergroup', 'uga')
				->where($qb->expr()->eq('uga.column_id', $columnIdParameter))
				->andWhere($qb->expr()->eq('uga.row_id', 'sl.id'));
			$rowsQuery->andWhere('EXISTS (' . $anyEntryQuery->getSQL() . ')');
		}
		return $rowsQuery;
	}

	/**
	 * @return list<string> the ids of the entries of the column default
	 */
	private function getUsergroupDefaultIds(Column $column): array {
		return array_values(array_map(
			static fn (array $entry): string => (string)($entry['id'] ?? ''),
			array_filter($column->getUsergroupDefaultArray(), is_array(...)),
		));
	}

	/**
	 * Matches a row (`sl.id`) whose usergroup cell holds exactly one entry, with the
	 * given value, whether that entry is a user, a group or a team. A row without a
	 * stored cell matches when the column default is exactly one entry with that value.
	 *
	 * Like getUsergroupIsOnlyUserExpression, the subqueries are correlated with the row
	 * so they use the (column_id, row_id) index.
	 */
	private function getUsergroupIsOnlyValueExpression(IQueryBuilder $qb, Column $column, string $value): string {
		$columnIdParameter = $qb->createNamedParameter($column->getId(), IQueryBuilder::PARAM_INT);

		$otherEntriesQuery = $this->db->getQueryBuilder()
			->select('ugo.row_id')
			->from('tables_row_cells_usergroup', 'ugo')
			->where($qb->expr()->eq('ugo.column_id', $columnIdParameter))
			->andWhere($qb->expr()->eq('ugo.row_id', 'sl.id'))
			->andWhere($qb->expr()->neq('ugo.id', 'ugv.id'));
		$onlyEntryQuery = $this->db->getQueryBuilder()
			->select('ugv.row_id')
			->from('tables_row_cells_usergroup', 'ugv')
			->where($qb->expr()->eq('ugv.column_id', $columnIdParameter))
			->andWhere($qb->expr()->eq('ugv.row_id', 'sl.id'))
			->andWhere($qb->expr()->eq('ugv.value', $qb->createNamedParameter($value)))
			->andWhere('NOT EXISTS (' . $otherEntriesQuery->getSQL() . ')');
		$holdsOnlyValue = 'EXISTS (' . $onlyEntryQuery->getSQL() . ')';

		$default = $column->getUsergroupDefaultArray();
		$isDefaultOnlyValue = count($default) === 1 && (string)($default[0]['id'] ?? '') === $value;
		if (!$isDefaultOnlyValue) {
			return $holdsOnlyValue;
		}

		$anyEntryQuery = $this->db->getQueryBuilder()
			->select('uga.row_id')
			->from('tables_row_cells_usergroup', 'uga')
			->where($qb->expr()->eq('uga.column_id', $columnIdParameter))
			->andWhere($qb->expr()->eq('uga.row_id', 'sl.id'));
		return '(' . $holdsOnlyValue . ' OR NOT EXISTS (' . $anyEntryQuery->getSQL() . '))';
	}

	/**
	 * @throws InternalError
	 */
	private function getMetaFilterExpression(IQueryBuilder $qb, int $columnId, string $operator, string $value, ?IParameter $rowIdParameter = null): IQueryBuilder {
		$qb2 = $this->db->getQueryBuilder();
		$qb2->select('id');
		$qb2->from('tables_row_sleeves');

		match ($columnId) {
			Column::TYPE_META_ID => $qb2->where($this->getSqlOperator($operator, $qb, 'id', (int)$value, IQueryBuilder::PARAM_INT)),
			Column::TYPE_META_CREATED_BY => $qb2->where($this->getSqlOperator($operator, $qb, 'created_by', $value, IQueryBuilder::PARAM_STR)),
			Column::TYPE_META_CREATED_AT => $qb2->where($this->getSqlOperator($operator, $qb, 'created_at', new DateTimeImmutable($value), IQueryBuilder::PARAM_DATE)),
			Column::TYPE_META_UPDATED_BY => $qb2->where($this->getSqlOperator($operator, $qb, 'last_edit_by', $value, IQueryBuilder::PARAM_STR)),
			Column::TYPE_META_UPDATED_AT => $qb2->where($this->getSqlOperator($operator, $qb, 'last_edit_at', new DateTimeImmutable($value), IQueryBuilder::PARAM_DATE)),
			default => $qb2,
		};
		if ($rowIdParameter !== null) {
			$qb2->andWhere($qb->expr()->eq('id', $rowIdParameter));
		}
		return $qb2;
	}

	/**
	 * Matches a stored link cell whose title or URL matches. A link is stored as JSON
	 * ({"title": …, "value": …, "providerId": …}); a value that is not a JSON object is a
	 * plain URL, as older versions stored it, and is compared as a whole.
	 *
	 * @param callable(IQueryFunction): string $matches the comparison of one part
	 */
	private function getLinkMatchExpression(IQueryBuilder $qb, callable $matches): string {
		$value = $qb->getColumnName('value', 'v');
		$isObject = match ($this->db->getDatabaseProvider()) {
			IDBConnection::PLATFORM_POSTGRES => $value . " LIKE '{%'",
			IDBConnection::PLATFORM_SQLITE => 'CASE WHEN json_valid(' . $value . ') THEN json_type(' . $value . ") END = 'object'",
			IDBConnection::PLATFORM_ORACLE => $value . ' IS JSON',
			default => 'CASE WHEN JSON_VALID(' . $value . ') THEN JSON_TYPE(' . $value . ") END = 'OBJECT'",
		};
		$object = 'CASE WHEN ' . $isObject . ' THEN ' . $value . ' END';
		$parts = [];
		foreach (['title', 'value'] as $key) {
			$parts[] = match ($this->db->getDatabaseProvider()) {
				IDBConnection::PLATFORM_POSTGRES => 'CAST(' . $object . " AS json) ->> '" . $key . "'",
				IDBConnection::PLATFORM_SQLITE => 'json_extract(' . $object . ", '$." . $key . "')",
				IDBConnection::PLATFORM_ORACLE => 'JSON_VALUE(' . $value . ", '$." . $key . "')",
				// in the character set of the connection, which the case-insensitive comparison expects
				default => 'CONVERT(JSON_UNQUOTE(JSON_EXTRACT(' . $object . ", '$." . $key . "')) USING " . ($this->db->supports4ByteText() ? 'utf8mb4' : 'utf8') . ')',
			};
		}
		$parts[] = 'CASE WHEN ' . $isObject . ' THEN NULL ELSE ' . $value . ' END';

		return '(' . implode(' OR ', array_map(
			static fn (string $part): string => '((' . $part . ') IS NOT NULL AND ' . $matches($qb->createFunction('(' . $part . ')')) . ')',
			$parts,
		)) . ')';
	}

	/**
	 * Matches a stored link cell whose title and URL both do not match.
	 *
	 * @param callable(IQueryFunction): string $matches the comparison of one part
	 */
	private function getLinkMismatchExpression(IQueryBuilder $qb, callable $matches): string {
		return '(' . $qb->getColumnName('value', 'v') . ' IS NOT NULL AND NOT ' . $this->getLinkMatchExpression($qb, $matches) . ')';
	}

	/**
	 * Helper method to use notILike if available, otherwise fall back to not(iLike(...))
	 */
	private function notILike(IQueryBuilder $qb, string $column, \OCP\DB\QueryBuilder\IParameter $parameter): string {
		$expr = $qb->expr();
		// Nextcloud v35 introduced shortcut method
		if (method_exists($expr, 'notILike')) {
			return $expr->notILike($column, $parameter);
		}

		return 'NOT (' . $expr->iLike($column, $parameter) . ')';
	}

	/**
	 * @param string $operator
	 * @param IQueryBuilder $qb
	 * @param string $columnName
	 * @param mixed $value
	 * @param mixed $paramType
	 * @return string
	 * @throws InternalError
	 */
	private function getSqlOperator(string $operator, IQueryBuilder $qb, string $columnName, $value, $paramType): string {
		return match ($operator) {
			'begins-with' => $qb->expr()->iLike($columnName, $qb->createNamedParameter($this->db->escapeLikeParameter($value) . '%', $paramType)),
			'ends-with' => $qb->expr()->iLike($columnName, $qb->createNamedParameter('%' . $this->db->escapeLikeParameter($value), $paramType)),
			'contains' => $qb->expr()->iLike($columnName, $qb->createNamedParameter('%' . $this->db->escapeLikeParameter($value) . '%', $paramType)),
			'does-not-contain' => $this->notILike($qb, $columnName, $qb->createNamedParameter('%' . $this->db->escapeLikeParameter($value) . '%', $paramType)),
			'is-equal' => $qb->expr()->eq($columnName, $qb->createNamedParameter($value, $paramType)),
			'is-not-equal' => $qb->expr()->neq($columnName, $qb->createNamedParameter($value, $paramType)),
			'is-greater-than' => $qb->expr()->gt($columnName, $qb->createNamedParameter($value, $paramType)),
			'is-greater-than-or-equal' => $qb->expr()->gte($columnName, $qb->createNamedParameter($value, $paramType)),
			'is-lower-than' => $qb->expr()->lt($columnName, $qb->createNamedParameter($value, $paramType)),
			'is-lower-than-or-equal' => $qb->expr()->lte($columnName, $qb->createNamedParameter($value, $paramType)),
			'is-empty' => $qb->expr()->isNull($columnName),
			'is-not-empty' => $qb->expr()->isNotNull($columnName),
			default => throw new InternalError('Operator ' . $operator . ' is not supported.'),
		};
	}

	/**
	 * @param IResult $result
	 * @param RowSleeve[] $sleeves
	 * @return Row2[]
	 * @throws InternalError
	 */
	private function parseEntities(IResult $result, array $sleeves): array {
		$rows = [];
		foreach ($sleeves as $sleeve) {
			$rows[$sleeve->getId()] = $this->rowFromSleeve($sleeve);
		}

		$rowValues = [];
		$columns = [];
		$cellMappers = [];
		$elementColumns = [];
		$elementPositions = [];

		while ($rowData = $result->fetchAssociative()) {
			$rowId = $rowData['row_id'] ?? null;
			if ($rowId === null || !isset($rows[$rowId])) {
				break;
			}

			$columnId = $rowData['column_id'];
			$column = $columns[$columnId] ??= $this->columnMapper->find($columnId);
			$mapper = $cellMappers[$columnId] ??= $this->getCellMapper($column);
			if ($column->holdsList()) {
				$elementColumns[$columnId] ??= $column->getElementColumn();
				$element = $mapper->formatRowData($elementColumns[$columnId], $rowData);
				// the targets of a relation are row ids
				$rowValues[$rowId][$columnId][] = $column->isMultiRelation() ? (int)$element : $element;
				$elementPositions[$rowId][$columnId][] = (int)$rowData['position'];
				continue;
			}
			$value = $mapper->formatRowData($column, $rowData);
			if ($value === null && $column->getType() === Column::TYPE_TAG) {
				// a tag the user cannot see
				continue;
			}
			if ($mapper->hasMultipleValues()) {
				$rowValues[$rowId][$columnId][] = $value;
			} else {
				$rowValues[$rowId][$columnId] = $value;
			}
		}

		// the elements of an array cell, and the targets of a relation, are read in their order
		foreach ($elementPositions as $rowId => $positionsByColumn) {
			foreach ($positionsByColumn as $columnId => $positions) {
				array_multisort($positions, SORT_NUMERIC, $rowValues[$rowId][$columnId]);
			}
		}

		foreach ($rows as $rowId => $row) {
			foreach ($rowValues[$rowId] ?? [] as $columnId => $value) {
				$row->addCell($columnId, $value);
			}
			unset($rowValues[$rowId]);
		}

		return array_values($rows);
	}

	private function rowFromSleeve(RowSleeve $sleeve): Row2 {
		$row = new Row2();
		$row->setId($sleeve->getId());
		$row->setUuid($sleeve->getUuid());
		$row->setCreatedBy($sleeve->getCreatedBy());
		$row->setCreatedAt($sleeve->getCreatedAt());
		$row->setLastEditBy($sleeve->getLastEditBy());
		$row->setLastEditAt($sleeve->getLastEditAt());
		$row->setTableId($sleeve->getTableId());
		return $row;
	}

	/**
	 * @throws InternalError
	 */
	public function isRowInViewPresent(int $rowId, View $view, string $userId): bool {
		$filter = $view->getFilterArray();

		$qb = $this->db->getQueryBuilder();
		$qb->select('sleeves.id')
			->from('tables_row_sleeves', 'sleeves')
			->where($qb->expr()->eq('sleeves.id', $qb->createNamedParameter($rowId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('sleeves.table_id', $qb->createNamedParameter($view->getTableId(), IQueryBuilder::PARAM_INT)))
			->setMaxResults(1);

		if ($filter) {
			$this->addFilterToQuery($qb, $filter, $userId, $view->getId(), $rowId);
		}

		try {
			$result = $qb->executeQuery();
			$found = $result->fetchOne() !== false;
			$result->closeCursor();
			return $found;
		} catch (Exception $e) {
			$this->logger->error($e->getMessage(), ['exception' => $e]);
			throw new InternalError(static::class . ' - ' . __FUNCTION__ . ': ' . $e->getMessage());
		}
	}

	/**
	 * The ids among the given ones of the rows in the view: in its table and matching its
	 * filter, as isRowInViewPresent() decides for one row.
	 *
	 * @param int[] $rowIds
	 * @return list<int>
	 * @throws InternalError
	 */
	public function findIdsInView(array $rowIds, View $view, string $userId): array {
		return $this->findIdsAmong($rowIds, $view->getTableId(), $view->getFilterArray(), $userId, $view->getId());
	}

	/**
	 * The ids among the given ones of the rows in the table.
	 *
	 * @param int[] $rowIds
	 * @return list<int>
	 * @throws InternalError
	 */
	public function findIdsInTable(array $rowIds, int $tableId): array {
		return $this->findIdsAmong($rowIds, $tableId, [], '');
	}

	/**
	 * @param int[] $rowIds
	 * @param int|null $viewId the view the filter belongs to, to log an invalid stored filter
	 * @return list<int>
	 * @throws InternalError
	 */
	private function findIdsAmong(array $rowIds, int $tableId, array $filter, string $userId, ?int $viewId = null): array {
		if ($rowIds === []) {
			return [];
		}
		$qb = $this->db->getQueryBuilder();
		$qb->select('sleeves.id')
			->from('tables_row_sleeves', 'sleeves')
			->where($qb->expr()->eq('sleeves.table_id', $qb->createNamedParameter($tableId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->in('sleeves.id', $qb->createParameter('chunk')));
		if ($filter) {
			$this->addFilterToQuery($qb, $filter, $userId, $viewId);
		}

		$foundIds = [];
		try {
			foreach (array_chunk(array_values(array_unique($rowIds)), Application::MAX_IN_PARAMETERS) as $chunk) {
				$qb->setParameter('chunk', $chunk, IQueryBuilder::PARAM_INT_ARRAY);
				$result = $qb->executeQuery();
				$chunkIds = [];
				while (($rowId = $result->fetchOne()) !== false) {
					$chunkIds[] = (int)$rowId;
				}
				$result->closeCursor();
				$foundIds[] = $chunkIds;
			}
		} catch (Exception $e) {
			$this->logger->error($e->getMessage(), ['exception' => $e]);
			throw new InternalError(static::class . ' - ' . __FUNCTION__ . ': ' . $e->getMessage());
		}
		return array_merge(...$foundIds);
	}

	/**
	 * @param array<string> $userIds
	 * @return list<string>
	 */
	public function filterUsersSeeingRow(int $rowId, View $view, array $userIds): array {
		$userIds = array_values($userIds);
		if ($userIds === []) {
			return [];
		}

		try {
			$filter = $view->getFilterArray();
			if ($filter === []) {
				return $userIds;
			}

			if (!$this->isFilterUserDependent($filter)) {
				return $this->isRowInViewPresent($rowId, $view, $userIds[0]) ? $userIds : [];
			}

			// one query per user, only for filters with user placeholders
			return array_values(array_filter(
				$userIds,
				fn (string $userId): bool => $this->isRowInViewPresent($rowId, $view, $userId),
			));
		} catch (\Throwable $e) {
			$this->logger->error('Could not evaluate visibility of row ' . $rowId . ' in view ' . $view->getId(), ['exception' => $e]);
			return [];
		}
	}

	private function isFilterUserDependent(array $filter): bool {
		foreach ($filter as $filterGroup) {
			foreach ($filterGroup as $filterItem) {
				$value = $filterItem['value'] ?? null;
				if (is_string($value) && $this->columnsHelper->isUserDependentPlaceholder($value)) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * @param Row2 $row
	 * @param string|null $userId
	 * @return Row2
	 * @throws InternalError
	 * @throws Exception
	 */
	public function insert(Row2 $row, ?string $userId = null): Row2 {
		if ($userId) {
			$this->userId = $userId;
		}
		if ($row->getId()) {
			// if row has an id from migration or import etc.
			$rowSleeve = $this->createRowSleeveFromExistingData($row->getId(), $row->getTableId(), $row->getCreatedAt(), $row->getCreatedBy(), $row->getLastEditBy(), $row->getLastEditAt());
		} else {
			// create a new row sleeve to get a new rowId
			$rowSleeve = $this->createNewRowSleeve($row->getTableId());
			$row->setId($rowSleeve->getId());
		}

		$row->setUuid($rowSleeve->getUuid());
		$this->copyMetaData($rowSleeve, $row, true);

		// write all cells to its db-table
		foreach ($row->getData() as $cell) {
			$this->insertCell($rowSleeve->getId(), $cell['columnId'], $cell['value'], $rowSleeve->getLastEditAt(), $rowSleeve->getLastEditBy());
		}
		$this->addUsergroupDisplayNames($row, $row->getData());

		$this->presentWrittenCells($row);
		return $row;
	}

	/**
	 * @param Row2 $row
	 * @param string|null $userId
	 * @return Row2
	 * @throws InternalError
	 */
	public function update(Row2 $row, ?string $userId = null): Row2 {
		if ($userId) {
			$this->userId = $userId;
		}
		$changedCells = $row->getChangedCells();
		// if nothing has changed
		if (count($changedCells) === 0) {
			return $row;
		}

		// update meta data for sleeve
		try {
			$sleeve = $this->rowSleeveMapper->find($row->getId());
			$this->updateMetaData($sleeve);
			$this->rowSleeveMapper->update($sleeve);
			$this->copyMetaData($sleeve, $row, false);
		} catch (DoesNotExistException|MultipleObjectsReturnedException|Exception $e) {
			$this->logger->error($e->getMessage(), ['exception' => $e]);
			throw new InternalError(static::class . ' - ' . __FUNCTION__ . ': ' . $e->getMessage());
		}

		$this->columnMapper->preloadColumns(array_column($changedCells, 'columnId'));

		// write all changed cells to its db-table
		foreach ($changedCells as $cell) {
			$this->insertOrUpdateCell($sleeve->getId(), $cell['columnId'], $cell['value']);
		}
		$this->addUsergroupDisplayNames($row, $changedCells);

		$this->presentWrittenCells($row);
		return $row;
	}

	/**
	 * Gives the tag and file cells of the written row the shape a read gives them. The row's
	 * columns are looked up once, in one findAll() call, rather than once per cell and presenter.
	 *
	 * @throws InternalError
	 */
	private function presentWrittenCells(Row2 $row): void {
		$columnIds = array_values(array_unique(array_map(static fn (array $cell): int => (int)$cell['columnId'], $row->getData())));
		if ($columnIds === []) {
			return;
		}
		try {
			$columns = [];
			foreach ($this->columnMapper->findAll($columnIds) as $column) {
				$columns[$column->getId()] = $column;
			}
		} catch (Exception $e) {
			throw new InternalError(static::class . ' - ' . __FUNCTION__ . ': ' . $e->getMessage(), 0, $e);
		}
		$this->presentTagCells($row, $columns);
		$this->presentFileCells($row, $columns);
	}

	/**
	 * Tag cells are written as tag ids; the written row returns them as they are read, with
	 * their names.
	 *
	 * @param array<int, Column> $columns The row's columns by id.
	 * @throws InternalError
	 */
	private function presentTagCells(Row2 $row, array $columns): void {
		foreach ($row->getData() as $cell) {
			$column = $columns[(int)$cell['columnId']] ?? null;
			if ($column === null || $column->getType() !== Column::TYPE_TAG) {
				continue;
			}
			$cellMapper = $this->getCellMapper($column);
			$row->presentCellValue($column->getId(), array_values(array_filter(array_map(
				static fn (int $tagId): mixed => $cellMapper->formatRowData($column, ['value' => $tagId]),
				RowCellTag::idsOf($cell['value']) ?? [],
			), static fn (mixed $tag): bool => $tag !== null)));
		}
	}

	/**
	 * Gives the file cells of the returned row object the shape a read gives them,
	 * {id, name, mimetype}, instead of the stored node id, so a client shows the file name
	 * right after the write. A file the user cannot read reads as {accessible: false}, as on a read.
	 *
	 * @param array<int, Column> $columns The row's columns by id.
	 * @throws InternalError
	 */
	private function presentFileCells(Row2 $row, array $columns): void {
		foreach ($row->getData() as $cell) {
			$column = $columns[(int)$cell['columnId']] ?? null;
			if ($column === null || $column->getType() !== Column::TYPE_FILE) {
				continue;
			}
			$nodeId = RowCellFile::idOf($cell['value']);
			$row->presentCellValue($column->getId(), is_int($nodeId)
				? $this->getCellMapper($column)->formatRowData($column, ['value' => $nodeId])
				: null);
		}
	}

	/**
	 * Adds display names to the given usergroup cells of the returned row object, as find() does.
	 * Display names are resolved from the stored ids and never written to the database.
	 *
	 * @param list<array{columnId: int, value: mixed}> $cells
	 * @throws InternalError
	 */
	private function addUsergroupDisplayNames(Row2 $row, array $cells): void {
		foreach ($cells as $cell) {
			if (!is_array($cell['value'])) {
				continue;
			}
			$column = $this->columnMapper->find($cell['columnId']);
			if ($column->getType() !== Column::TYPE_USERGROUP) {
				continue;
			}
			$cellMapper = $this->getCellMapper($column);
			$row->insertOrUpdateCell([
				'columnId' => $cell['columnId'],
				'value' => array_map(
					static fn (array $item): array => $cellMapper->formatRowData($column, ['value' => $item['id'], 'value_type' => $item['type']]),
					$cell['value'],
				),
			]);
		}
	}

	/**
	 * @throws Exception
	 */
	private function createNewRowSleeve(int $tableId): RowSleeve {
		$rowSleeve = new RowSleeve();
		$rowSleeve->setTableId($tableId);
		$this->updateMetaData($rowSleeve, true);
		return $this->rowSleeveMapper->insert($rowSleeve);
	}

	/**
	 * @throws Exception
	 */
	private function createRowSleeveFromExistingData(int $id, int $tableId, string $createdAt, string $createdBy, string $lastEditBy, string $lastEditAt): RowSleeve {
		$rowSleeve = new RowSleeve();
		$rowSleeve->setId($id);
		$rowSleeve->setTableId($tableId);
		$rowSleeve->setCreatedBy($createdBy);
		$rowSleeve->setCreatedAt($createdAt);
		$rowSleeve->setLastEditBy($lastEditBy);
		$rowSleeve->setLastEditAt($lastEditAt);
		return $this->rowSleeveMapper->insert($rowSleeve);
	}

	/**
	 * Gives the returned row the metadata of its sleeve as it is stored.
	 */
	private function copyMetaData(RowSleeve $sleeve, Row2 $row, bool $withCreate): void {
		if ($withCreate) {
			$row->setCreatedBy((string)$sleeve->getCreatedBy());
			$row->setCreatedAt((string)$sleeve->getCreatedAt());
		}
		$row->setLastEditBy((string)$sleeve->getLastEditBy());
		$row->setLastEditAt((string)$sleeve->getLastEditAt());
	}

	/**
	 * Updates the last_edit_by and last_edit_at data
	 * optional adds the created_by and created_at data
	 *
	 * @param RowSleeve|RowCellSuper $entity
	 * @param bool $setCreate
	 * @param string|null $lastEditAt
	 * @param string|null $lastEditBy
	 * @return void
	 */
	private function updateMetaData($entity, bool $setCreate = false, ?string $lastEditAt = null, ?string $lastEditBy = null): void {
		$time = new DateTime();
		if ($setCreate) {
			$entity->setCreatedBy($this->userId);
			$entity->setCreatedAt($time->format('Y-m-d H:i:s'));
		}
		$entity->setLastEditBy($lastEditBy ?: $this->userId);
		$entity->setLastEditAt($lastEditAt ?: $time->format('Y-m-d H:i:s'));
	}

	/**
	 * Insert a cell to its specific db-table
	 *
	 * @throws InternalError
	 */
	private function insertCell(int $rowId, int $columnId, $value, ?string $lastEditAt = null, ?string $lastEditBy = null): void {
		try {
			$column = $this->columnMapper->find($columnId);
		} catch (DoesNotExistException $e) {
			$this->logger->error('Can not insert cell, because the given column-id is not known', ['exception' => $e]);
			throw new InternalError(static::class . ' - ' . __FUNCTION__ . ': ' . $e->getMessage());
		}

		// insert new cell
		$cellMapper = $this->getCellMapper($column);
		if ($column->holdsList()) {
			$this->insertElements($cellMapper, $column, $rowId, $value, $lastEditAt, $lastEditBy);
			return;
		}

		try {
			$cellClassName = 'OCA\Tables\Db\RowCell' . ucfirst($column->getType());
			if ($cellMapper->hasMultipleValues()) {
				foreach ($value as $val) {
					/** @var RowCellSuper $cell */
					$cell = new $cellClassName();
					$cell->setRowIdWrapper($rowId);
					$cell->setColumnIdWrapper($columnId);
					$this->updateMetaData($cell, false, $lastEditAt, $lastEditBy);
					$cellMapper->applyDataToEntity($column, $cell, $val);
					$cellMapper->insert($cell);
				}
			} else {
				/** @var RowCellSuper $cell */
				$cell = new $cellClassName();
				$cell->setRowIdWrapper($rowId);
				$cell->setColumnIdWrapper($columnId);
				$this->updateMetaData($cell, false, $lastEditAt, $lastEditBy);
				$cellMapper->applyDataToEntity($column, $cell, $value);
				$cellMapper->insert($cell);
			}
		} catch (Exception $e) {
			$this->logger->error($e->getMessage(), ['exception' => $e]);
			throw new InternalError('Failed to insert column: ' . $e->getMessage(), 0, $e);
		}
	}

	/**
	 * Inserts the elements of an array cell, or the targets of a relation with several, with
	 * their positions.
	 *
	 * @throws InternalError
	 */
	private function insertElements(RowCellMapperSuper $cellMapper, Column $column, int $rowId, mixed $elements, ?string $lastEditAt, ?string $lastEditBy): void {
		if (!$cellMapper instanceof IPositionedRowCellMapper) {
			throw new InternalError('The cells of column ' . $column->getId() . ' cannot hold array elements.');
		}
		try {
			$cellMapper->insertElements(
				$column->getElementColumn(),
				$rowId,
				is_array($elements) ? array_values($elements) : [],
				$lastEditAt ?: (new DateTime())->format('Y-m-d H:i:s'),
				$lastEditBy ?: (string)$this->userId,
			);
		} catch (Exception $e) {
			$this->logger->error($e->getMessage(), ['exception' => $e]);
			throw new InternalError('Failed to insert column: ' . $e->getMessage(), 0, $e);
		}
	}

	/**
	 * @param RowCellSuper $cell
	 * @param RowCellMapperSuper $mapper
	 * @param mixed $value the value should be parsed to the correct format within the row service
	 * @param Column $column
	 * @throws InternalError
	 */
	private function updateCell(RowCellSuper $cell, RowCellMapperSuper $mapper, $value, Column $column): void {
		$this->getCellMapper($column)->applyDataToEntity($column, $cell, $value);
		$this->updateMetaData($cell);
		$mapper->updateWrapper($cell);
	}

	/**
	 * @throws InternalError
	 */
	private function insertOrUpdateCell(int $rowId, int $columnId, $value): void {
		$column = $this->columnMapper->find($columnId);
		$cellMapper = $this->getCellMapper($column);
		try {
			if ($column->holdsList() || $cellMapper->hasMultipleValues()) {
				$this->atomic(function () use ($cellMapper, $rowId, $columnId, $value): void {
					// Cells with several values, such as usergroups, arrays and relations with several targets, are a row per value:
					// we need to delete all previous cells for this row and column, otherwise we get duplicates
					$cellMapper->deleteAllForColumnAndRow($columnId, $rowId);
					$this->insertCell($rowId, $columnId, $value);
				}, $this->db);
			} else {
				$cell = $cellMapper->findByRowAndColumn($rowId, $columnId);
				$this->updateCell($cell, $cellMapper, $value, $column);
			}
		} catch (DoesNotExistException) {
			$this->insertCell($rowId, $columnId, $value);
		} catch (MultipleObjectsReturnedException|Exception $e) {
			$this->logger->error($e->getMessage(), ['exception' => $e]);
			throw new InternalError(static::class . ' - ' . __FUNCTION__ . ': ' . $e->getMessage());
		}
	}

	/**
	 * How many cells of an array column hold more than the given number of elements.
	 *
	 * @throws Exception
	 */
	public function countCellsWithMoreElementsThan(Column $column, int $maxItems): int {
		$qb = $this->db->getQueryBuilder();
		$qb->select('row_id')
			->from('tables_row_cells_' . $column->getStorageType())
			->where($qb->expr()->eq('column_id', $qb->createNamedParameter($column->getId(), IQueryBuilder::PARAM_INT)))
			->groupBy('row_id')
			->having($qb->expr()->gt($qb->func()->count('*'), $qb->createNamedParameter($maxItems, IQueryBuilder::PARAM_INT)));

		$result = $qb->executeQuery();
		try {
			$count = 0;
			while ($result->fetchAssociative() !== false) {
				$count++;
			}
			return $count;
		} finally {
			$result->closeCursor();
		}
	}

	/**
	 * The node ids the file cells of a row hold, by column id, as they are stored rather
	 * than as the current user reads them.
	 *
	 * @return array<int, int|null>
	 * @throws InternalError
	 */
	public function findStoredFileIds(int $rowId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('column_id', 'value')
			->from('tables_row_cells_file')
			->where($qb->expr()->eq('row_id', $qb->createNamedParameter($rowId, IQueryBuilder::PARAM_INT)));
		$ids = [];
		try {
			$result = $qb->executeQuery();
			try {
				while ($cell = $result->fetchAssociative()) {
					$ids[(int)$cell['column_id']] = $cell['value'] === null ? null : (int)$cell['value'];
				}
			} finally {
				$result->closeCursor();
			}
		} catch (Exception $e) {
			throw new InternalError(static::class . ' - ' . __FUNCTION__ . ': ' . $e->getMessage(), 0, $e);
		}
		return $ids;
	}

	/**
	 * The stored values of a column as the API returns them, read one at a time.
	 *
	 * @return \Generator<int, mixed>
	 * @throws Exception
	 * @throws InternalError
	 */
	public function findStoredValues(Column $column): \Generator {
		$cellMapper = $this->getCellMapper($column);
		$valueColumn = $column->holdsList() ? $column->getElementColumn() : $column;
		foreach ($cellMapper->findRawValuesForColumn($column->getId()) as $cell) {
			yield $cellMapper->formatRowData($valueColumn, $cell);
		}
	}

	private function getCellMapper(Column $column): RowCellMapperSuper {
		return $this->getCellMapperFromType($column->getStorageType());
	}

	private function getCellMapperFromType(string $columnType): RowCellMapperSuper {
		$cellMapperClassName = 'OCA\Tables\Db\RowCell' . ucfirst($columnType) . 'Mapper';
		/** @var RowCellMapperSuper $cellMapper */
		try {
			return Server::get($cellMapperClassName);
		} catch (NotFoundExceptionInterface|ContainerExceptionInterface $e) {
			$this->logger->error($e->getMessage(), ['exception' => $e]);
			throw new InternalError(static::class . ' - ' . __FUNCTION__ . ': ' . $e->getMessage());
		}
	}

	/**
	 * @throws InternalError
	 */
	private function getColumnDbParamType(Column $column): int {
		return $this->getCellMapper($column)->getDbParamType();
	}

	/**
	 * @throws InternalError
	 */
	public function deleteDataForColumn(Column $column): void {
		try {
			$this->getCellMapper($column)->deleteAllForColumn($column->getId());
			$this->searchIndexMapper->deleteForColumn($column->getId());
		} catch (Exception $e) {
			$this->logger->error($e->getMessage(), ['exception' => $e]);
			throw new InternalError(static::class . ' - ' . __FUNCTION__ . ': ' . $e->getMessage());
		}
	}

	/**
	 * Deletes the rows of the table, their cells and the relation cells of other rows that
	 * point at them.
	 *
	 * @param int $tableId
	 * @param Column[] $columns
	 * @return void
	 */
	public function deleteAllForTable(int $tableId, array $columns): void {
		foreach ($columns as $column) {
			try {
				$this->deleteDataForColumn($column);
			} catch (InternalError $e) {
				$this->logger->error($e->getMessage(), ['exception' => $e]);
			}
		}
		try {
			$this->getRelationCellMapper()->deleteAllPointingToTable($tableId);
		} catch (InternalError|Exception $e) {
			$this->logger->error($e->getMessage(), ['exception' => $e]);
		}
		try {
			$this->rowSleeveMapper->deleteAllForTable($tableId);
			$this->deleteRowLocks('table_id', $tableId);
		} catch (Exception $e) {
			$this->logger->error($e->getMessage(), ['exception' => $e]);
		}
	}

	/**
	 * Removes the edit locks of one row or of every row of a table, inside the caller's
	 * transaction.
	 *
	 * @param 'row_id'|'table_id' $key
	 * @throws Exception
	 */
	private function deleteRowLocks(string $key, int $id): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete(RowLockMapper::TABLE)
			->where($qb->expr()->eq($key, $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
		$qb->executeStatement();
	}

	public function countRowsForTable(int $tableId): int {
		return $this->rowSleeveMapper->countRows($tableId);
	}

	/**
	 * @param int[] $tableIds
	 * @return array<int, int>
	 */
	public function countRowsForTables(array $tableIds): array {
		return $this->rowSleeveMapper->countRowsByTableIds($tableIds);
	}

	/**
	 * @param View $view
	 * @param string $userId
	 * @return int
	 */
	public function countRowsForView(View $view, string $userId): int {
		try {
			return $this->countRows($view->getTableId(), $view->getColumnsArray(), $view->getFilterArray(), $userId);
		} catch (InternalError $e) {
			$this->logger->error($e->getMessage(), ['exception' => $e]);
			return 0;
		}
	}

	/**
	 * Counts the rows of a table that match a filter.
	 *
	 * @param int[] $columnIds the columns the filter may refer to
	 * @param array $filter a list of OR groups, each a list of filters that must all match
	 * @param RowSearch|null $search the search the rows have to match as well as the filter
	 * @throws InternalError
	 */
	public function countRows(int $tableId, array $columnIds, array $filter, string $userId, ?RowSearch $search = null): int {
		if ($filter === [] && $search === null) {
			return $this->countRowsForTable($tableId);
		}

		try {
			$this->columnMapper->preloadColumns($columnIds, [...$filter, ...$this->searchFilterGroups($search)]);

			$qb = $this->db->getQueryBuilder();
			$qb->select($qb->func()->count('*', 'counter'))
				->from('tables_row_sleeves', 'sleeves')
				->where($qb->expr()->eq('table_id', $qb->createNamedParameter($tableId, IQueryBuilder::PARAM_INT)));
			if ($filter !== []) {
				$this->addFilterToQuery($qb, $filter, $userId, null);
			}
			if ($search !== null) {
				$this->addSearchToQuery($qb, $tableId, $search);
			}

			$result = $this->db->executeQuery($qb->getSQL(), $qb->getParameters(), $qb->getParameterTypes());
			$count = (int)$result->fetchOne();
			$result->closeCursor();
			return $count;
		} catch (Exception $e) {
			$this->logger->error($e->getMessage(), ['exception' => $e]);
			throw new InternalError(static::class . ' - ' . __FUNCTION__ . ': ' . $e->getMessage());
		}
	}

	private function getFormattedDefaultValue(Column $column) {
		$defaultValue = null;
		$defaultValue = match ($column->getType()) {
			Column::TYPE_SELECTION => $this->getCellMapper($column)->filterValueToQueryParam($column, $column->getSelectionDefault()),
			Column::TYPE_DATETIME => $this->getCellMapper($column)->filterValueToQueryParam($column, $column->getDatetimeDefault()),
			Column::TYPE_NUMBER => $this->getCellMapper($column)->filterValueToQueryParam($column, $column->getNumberDefault()),
			Column::TYPE_TEXT => $this->getCellMapper($column)->filterValueToQueryParam($column, $column->getTextDefault()),
			Column::TYPE_USERGROUP => $this->getCellMapper($column)->filterValueToQueryParam($column, $column->getUsergroupDefault()),
			default => $defaultValue,
		};
		return $defaultValue;
	}

	/**
	 * Sort rows array by the order specified in wantedRowIds
	 * @param Row2[] $rows
	 * @param int[] $wantedRowIds
	 * @return Row2[]
	 */
	private function sortRowsByIds(array $rows, array $wantedRowIds): array {
		// Create a map of row ID to row object for quick lookup
		$rowMap = [];
		foreach ($rows as $row) {
			$rowMap[$row->getId()] = $row;
		}

		// Build sorted array in the order specified by wantedRowIds
		$sortedRows = [];
		foreach ($wantedRowIds as $rowId) {
			if (isset($rowMap[$rowId])) {
				$sortedRows[] = $rowMap[$rowId];
			}
		}

		return $sortedRows;
	}
}
