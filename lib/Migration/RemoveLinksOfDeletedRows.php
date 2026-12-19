<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Migration;

use OCA\Tables\Db\Link;
use OCA\Tables\Db\RowSleeveMapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IAppConfig;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use OCP\Migration\IRepairStep;

/**
 * Removes, once, the links whose row end no longer exists: links left over
 * from rows deleted before row deletes removed their links.
 */
class RemoveLinksOfDeletedRows implements IRepairStep {
	public const DONE_KEY = 'links_of_deleted_rows_removed';
	private const BATCH = 500;

	public function __construct(
		private readonly IDBConnection $db,
		private readonly RowSleeveMapper $rowSleeveMapper,
		private readonly IAppConfig $appConfig,
	) {
	}

	public function getName(): string {
		return 'Remove links of rows that no longer exist';
	}

	public function run(IOutput $output): void {
		if ($this->appConfig->getValueBool('tables', self::DONE_KEY)) {
			return;
		}
		if (!$this->db->tableExists('tables_links')) {
			return;
		}

		$removed = 0;
		$lastId = 0;
		do {
			$batch = $this->nextBatch($lastId);
			if ($batch === []) {
				break;
			}
			$lastId = (int)array_key_last($batch);

			$rowIds = [];
			foreach ($batch as $ends) {
				foreach ($ends as $rowId) {
					$rowIds[] = $rowId;
				}
			}
			$existing = $this->rowSleeveMapper->findExistingIds($rowIds);

			$orphans = [];
			foreach ($batch as $linkId => $ends) {
				foreach ($ends as $rowId) {
					if (!isset($existing[$rowId])) {
						$orphans[] = $linkId;
						break;
					}
				}
			}
			if ($orphans !== []) {
				$qb = $this->db->getQueryBuilder();
				$qb->delete('tables_links')
					->where($qb->expr()->in('id', $qb->createNamedParameter($orphans, IQueryBuilder::PARAM_INT_ARRAY)));
				$removed += $qb->executeStatement();
			}
		} while (true);

		$this->appConfig->setValueBool('tables', self::DONE_KEY, true);
		$output->info(sprintf('%d links of rows that no longer exist were removed.', $removed));
	}

	/**
	 * The next links with a row at either end, after a link id.
	 *
	 * @return array<int, list<int>> link id => the row ids at its ends
	 */
	private function nextBatch(int $afterId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('id', 'source_type', 'source_id', 'target_type', 'target_id')
			->from('tables_links')
			->where($qb->expr()->gt('id', $qb->createNamedParameter($afterId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->orX(
				$qb->expr()->eq('source_type', $qb->createNamedParameter(Link::ROW_OBJECT)),
				$qb->expr()->eq('target_type', $qb->createNamedParameter(Link::ROW_OBJECT)),
			))
			->orderBy('id', 'ASC')
			->setMaxResults(self::BATCH);

		$batch = [];
		$result = $qb->executeQuery();
		while ($row = $result->fetch()) {
			$ends = [];
			if ($row['source_type'] === Link::ROW_OBJECT) {
				$ends[] = (int)$row['source_id'];
			}
			if ($row['target_type'] === Link::ROW_OBJECT) {
				$ends[] = (int)$row['target_id'];
			}
			$batch[(int)$row['id']] = $ends;
		}
		$result->closeCursor();
		return $batch;
	}
}
