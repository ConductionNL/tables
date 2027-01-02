<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Migration;

use OCA\Tables\Service\RowTagService;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use OCP\Migration\IRepairStep;
use OCP\SystemTag\ISystemTagObjectMapper;

/**
 * Takes the system tags off rows that no longer exist, left behind when a table was deleted.
 */
class RemoveOrphanedRowTags implements IRepairStep {
	private const PAGE_SIZE = 1000;

	public function __construct(
		private readonly IDBConnection $db,
		private readonly ISystemTagObjectMapper $objectMapper,
	) {
	}

	public function getName(): string {
		return 'Removing system tags of deleted rows';
	}

	public function run(IOutput $output): void {
		$removed = 0;
		$lastId = 0;
		while (true) {
			$mapped = $this->mappedRowIdsAfter($lastId);
			if ($mapped === []) {
				break;
			}
			$lastId = max($mapped);
			foreach (self::orphans($mapped, $this->existingRowIds($mapped)) as $rowId) {
				$tagIds = $this->objectMapper->getTagIdsForObjects([(string)$rowId], RowTagService::OBJECT_TYPE)[(string)$rowId] ?? [];
				if ($tagIds !== []) {
					$this->objectMapper->unassignTags((string)$rowId, RowTagService::OBJECT_TYPE, array_map('intval', $tagIds));
					$removed++;
				}
			}
		}
		$output->info('Removed the tags of ' . $removed . ' deleted rows');
	}

	/**
	 * The ids in $mapped that are not in $existing.
	 *
	 * @param list<int> $mapped row ids that carry a tag
	 * @param list<int> $existing row ids that still exist
	 * @return list<int>
	 */
	public static function orphans(array $mapped, array $existing): array {
		return array_values(array_diff($mapped, $existing));
	}

	/**
	 * The next page of row ids that carry a tag, ascending.
	 *
	 * @return list<int>
	 */
	private function mappedRowIdsAfter(int $lastId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->selectDistinct('objectid')
			->from('systemtag_object_mapping')
			->where($qb->expr()->eq('objecttype', $qb->createNamedParameter(RowTagService::OBJECT_TYPE)));
		$ids = [];
		$result = $qb->executeQuery();
		while (($id = $result->fetchOne()) !== false) {
			if ((int)$id > $lastId) {
				$ids[] = (int)$id;
			}
		}
		$result->closeCursor();
		sort($ids);
		return array_slice($ids, 0, self::PAGE_SIZE);
	}

	/**
	 * Which of the given ids are rows that still exist.
	 *
	 * @param list<int> $rowIds
	 * @return list<int>
	 */
	private function existingRowIds(array $rowIds): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('id')
			->from('tables_row_sleeves')
			->where($qb->expr()->in('id', $qb->createNamedParameter($rowIds, IQueryBuilder::PARAM_INT_ARRAY)));
		$result = $qb->executeQuery();
		$existing = array_map('intval', $result->fetchAll(\PDO::FETCH_COLUMN));
		$result->closeCursor();
		return $existing;
	}
}
