<?php

/**
 * SPDX-FileCopyrightText: 2021 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Db;

use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\MultipleObjectsReturnedException;
use OCP\AppFramework\Db\QBMapper;
use OCP\Cache\CappedMemoryCache;
use OCP\DB\Exception;
use OCP\DB\QueryBuilder\ICompositeExpression;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use Psr\Log\LoggerInterface;

/** @template-extends QBMapper<Column> */
class ColumnMapper extends QBMapper {
	protected string $table = 'tables_columns';
	private readonly CappedMemoryCache $cacheColumn;

	public function __construct(
		IDBConnection $db,
		private readonly LoggerInterface $logger,
	) {
		parent::__construct($db, $this->table, Column::class);
		$this->cacheColumn = new CappedMemoryCache();
	}

	/**
	 * @param int $id Column ID
	 *
	 * @return Column
	 * @throws DoesNotExistException
	 * @throws Exception
	 * @throws MultipleObjectsReturnedException
	 */
	public function find(int $id): Column {
		$key = $this->getCacheKey($id);
		if ($this->cacheColumn->hasKey($key)) {
			return $this->cacheColumn->get($key);
		}

		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->table)
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
		$result = $this->findEntity($qb);
		$this->cacheColumn->set($key, $result);
		return $result;
	}

	/**
	 * @param array<int> $id Column IDs
	 *
	 * @return Column[]
	 * @throws Exception
	 */
	public function findAll(array $id): array {
		$result = [];
		$missingIds = [];

		// Check cache first
		foreach ($id as $columnId) {
			$key = $this->getCacheKey($columnId);
			if ($this->cacheColumn->hasKey($key)) {
				$result[] = $this->cacheColumn->get($key);
			} else {
				$missingIds[] = $columnId;
			}
		}

		// If we have missing IDs, fetch them from database
		if (!empty($missingIds)) {
			$qb = $this->db->getQueryBuilder();
			$qb->select('*')
				->from($this->table)
				->where($qb->expr()->in('id', $qb->createNamedParameter($missingIds, IQueryBuilder::PARAM_INT_ARRAY)));
			$dbResults = $this->findEntities($qb);

			// Cache the new results
			foreach ($dbResults as $column) {
				$this->cacheColumn->set($this->getCacheKey($column->getId()), $column);
				$result[] = $column;
			}
		}

		return $result;
	}

	/**
	 * @param integer $tableId
	 * @return array
	 * @throws Exception
	 */
	public function findAllByTable(int $tableId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->table)
			->where($qb->expr()->eq('table_id', $qb->createNamedParameter($tableId)));

		$dbResults = $this->findEntities($qb);

		$result = [];
		// Cache the new results
		foreach ($dbResults as $column) {
			$key = $this->getCacheKey($column->getId());
			if (!$this->cacheColumn->hasKey($key)) {
				$this->cacheColumn->set($key, $column);
			}
			$result[] = $column;
		}
		return $result;
	}

	/**
	 * @param integer $tableID
	 * @return array
	 * @throws Exception
	 */
	public function findAllIdsByTable(int $tableID): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('id')
			->from($this->table)
			->where($qb->expr()->eq('table_id', $qb->createNamedParameter($tableID)));
		$result = $qb->executeQuery();
		$ids = [];
		while ($row = $result->fetchAssociative()) {
			$ids[] = $row['id'];
		}
		return $ids;
	}

	/**
	 * @param array $neededColumnIds
	 * @return array<string> Array with key = columnId and value = [column-type]-[column-subtype]
	 * @throws Exception
	 */

	public function getColumnTypes(array $neededColumnIds): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('id', 'type', 'subtype')
			->from($this->table)
			->where('id IN (:columnIds)')
			->setParameter('columnIds', $neededColumnIds, IQueryBuilder::PARAM_INT_ARRAY);

		// Initialise return array with column types of the meta columns: id, created_by, created_at, last_edit_by, last_edit_at
		$out = [
			Column::TYPE_META_ID => 'number',
			Column::TYPE_META_CREATED_BY => 'text-line',
			Column::TYPE_META_CREATED_AT => 'datetime',
			Column::TYPE_META_UPDATED_BY => 'text-line',
			Column::TYPE_META_UPDATED_AT => 'datetime',
		];
		$result = $qb->executeQuery();
		try {
			while ($row = $result->fetchAssociative()) {
				$out[$row['id']] = $row['type'] . ($row['subtype'] ? '-' . $row['subtype']: '');
			}
		} finally {
			$result->closeCursor();
		}
		return $out;
	}

	/**
	 * @param int $tableId
	 * @return int
	 */
	public function countColumns(int $tableId): int {
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('*', 'counter'));
		$qb->from($this->table);
		$qb->where(
			$qb->expr()->eq('table_id', $qb->createNamedParameter($tableId))
		);

		try {
			$result = $this->findOneQuery($qb);
			return (int)$result['counter'];
		} catch (DoesNotExistException|MultipleObjectsReturnedException|Exception $e) {
			$this->logger->warning('Exception occurred: ' . $e->getMessage() . ' Returning 0.');
			return 0;
		}
	}

	/**
	 * Preloads columns data in bulk to optimize caching and reduce database queries.
	 * This method efficiently loads column data for a given set of columns, filters, and sorts
	 * by fetching all required data in a single database operation.
	 */
	public function preloadColumns(array $columns, ?array $filters = null, ?array $sorts = null): void {
		$columnIds = $columns;
		if (!is_null($sorts) && count($sorts) > 0) {
			$columnIds = [...$columns, ...array_column($sorts, 'columnId')];
		}
		if (!is_null($filters) && count($filters) > 0) {
			foreach ($filters as $filterGroup) {
				array_push($columnIds, ...array_column($filterGroup, 'columnId'));
			}
		}

		$this->findAll(array_unique($columnIds));
	}

	private function getCacheKey(int $id): string {
		return 'column_' . $id;
	}

	/**
	 * @param int[] $tableIds
	 *
	 * @return Column[]
	 */
	public function findAllByTableIds(array $tableIds): array {
		if (empty($tableIds)) {
			return [];
		}

		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->table)
			->where($qb->expr()->in('table_id', $qb->createNamedParameter($tableIds, IQueryBuilder::PARAM_INT_ARRAY)));

		return $this->findEntities($qb);
	}

	/**
	 * The columns that have this format, in every table: columns of the format's type and array
	 * columns whose elements are of that type.
	 *
	 * @return Column[]
	 * @throws Exception
	 */
	public function findAllUsingFormat(string $type, string $technicalName): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->table)
			->where($this->usesFormat($qb, $type, $technicalName));

		return $this->findEntities($qb);
	}

	/**
	 * How many columns have this format, in every table.
	 *
	 * @throws Exception
	 */
	public function countUsingFormat(string $type, string $technicalName): int {
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('id', 'columns_count'))
			->from($this->table)
			->where($this->usesFormat($qb, $type, $technicalName));

		$result = $qb->executeQuery();
		try {
			return (int)$result->fetchOne();
		} finally {
			$result->closeCursor();
		}
	}

	public function findByUuid(string $uuid): ?Column {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->table)
			->where($qb->expr()->eq('uuid', $qb->createNamedParameter($uuid)));
		return $this->findEntity($qb);
	}

	/**
	 * Every relation column of the instance. Their targets are kept in the custom settings,
	 * so the caller picks the relations that point at a table from these.
	 *
	 * @return Column[]
	 * @throws Exception
	 */
	public function findAllRelations(): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->table)
			->where($qb->expr()->eq('type', $qb->createNamedParameter(Column::TYPE_RELATION)));
		return $this->findEntities($qb);
	}

	/**
	 * Reads the column from the database, past the cache, for processes such as background jobs
	 * that outlive a request.
	 *
	 * @throws DoesNotExistException
	 * @throws MultipleObjectsReturnedException
	 * @throws Exception
	 */
	public function findUncached(int $id): Column {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->table)
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
		return $this->findEntity($qb);
	}

	/**
	 * Clears the failing-values count of every column of this type, or array column with elements
	 * of this type, that uses the format, marks it pending and raises its generation, so a count
	 * that is still running for it is not stored.
	 *
	 * The columns are marked before they are listed: a column that starts using the format in
	 * between marks itself, and one that stops using it is still counted once more.
	 *
	 * @return list<int> the ids of those columns
	 * @throws Exception
	 */
	public function markFailingValuesCountPendingForFormat(string $type, string $technicalName): array {
		$update = $this->db->getQueryBuilder();
		$generation = $update->getColumnName('failing_values_count_generation');
		$update->update($this->table)
			->set('failing_values_count', $update->createNamedParameter(null, IQueryBuilder::PARAM_NULL))
			->set('failing_values_count_pending', $update->createNamedParameter(true, IQueryBuilder::PARAM_BOOL))
			->set('failing_values_count_generation', $update->createFunction('COALESCE(' . $generation . ', 0) + 1'))
			->where($this->usesFormat($update, $type, $technicalName));
		$update->executeStatement();

		$qb = $this->db->getQueryBuilder();
		$qb->select('id')
			->from($this->table)
			->where($this->usesFormat($qb, $type, $technicalName));
		$result = $qb->executeQuery();
		$ids = [];
		try {
			while (($id = $result->fetchOne()) !== false) {
				$ids[] = (int)$id;
			}
		} finally {
			$result->closeCursor();
		}
		return $ids;
	}

	/**
	 * Stores the failing-values count of a column and clears its pending mark, but only while the
	 * column still checks its values the way it did when they were counted: its type, subtype,
	 * format and allowed pattern are unchanged, and it was not marked pending again (for a change of
	 * its format) since. Otherwise a newer count is queued and the column stays pending.
	 *
	 * @throws Exception
	 */
	public function storeFailingValuesCount(Column $countedColumn, ?int $count): void {
		$qb = $this->db->getQueryBuilder();
		$qb->update($this->table)
			->set('failing_values_count', $count === null
				? $qb->createNamedParameter(null, IQueryBuilder::PARAM_NULL)
				: $qb->createNamedParameter($count, IQueryBuilder::PARAM_INT))
			->set('failing_values_count_pending', $qb->createNamedParameter(false, IQueryBuilder::PARAM_BOOL))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($countedColumn->getId(), IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('type', $qb->createNamedParameter($countedColumn->getType())));
		foreach ([
			'subtype' => $countedColumn->getSubtype(),
			'format' => $countedColumn->getFormat(),
			'text_allowed_pattern' => $countedColumn->getTextAllowedPattern(),
			'failing_values_count_generation' => $countedColumn->getFailingValuesCountGeneration(),
		] as $field => $value) {
			$qb->andWhere($value === null
				? $qb->expr()->isNull($field)
				: $qb->expr()->eq($field, $qb->createNamedParameter($value, is_int($value) ? IQueryBuilder::PARAM_INT : IQueryBuilder::PARAM_STR)));
		}
		$qb->executeStatement();
	}

	/**
	 * The condition for the columns that use the format: columns of the format's type and array
	 * columns whose elements are of that type.
	 */
	private function usesFormat(IQueryBuilder $qb, string $type, string $technicalName): ICompositeExpression {
		$elementSubtypes = array_keys(array_filter(
			Column::ARRAY_ELEMENT_TYPES,
			static fn (array $elementType): bool => $elementType[0] === $type,
		));
		$ofType = $qb->expr()->eq('type', $qb->createNamedParameter($type));
		return $qb->expr()->andX(
			$qb->expr()->eq('format', $qb->createNamedParameter($technicalName)),
			$elementSubtypes === [] ? $ofType : $qb->expr()->orX(
				$ofType,
				$qb->expr()->andX(
					$qb->expr()->eq('type', $qb->createNamedParameter(Column::TYPE_ARRAY)),
					$qb->expr()->in('subtype', $qb->createNamedParameter($elementSubtypes, IQueryBuilder::PARAM_STR_ARRAY)),
				),
			),
		);
	}
}
