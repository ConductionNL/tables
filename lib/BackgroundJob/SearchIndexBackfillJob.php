<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\BackgroundJob;

use OCA\Tables\Db\SearchIndexMapper;
use OCA\Tables\Service\SearchIndexService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use OCP\BackgroundJob\QueuedJob;
use Override;

/**
 * Builds the search index of the tables that do not have one yet, a few tables per run. The job
 * queues itself again as long as such tables remain.
 */
class SearchIndexBackfillJob extends QueuedJob {
	public const TABLES_PER_RUN = 5;

	public function __construct(
		ITimeFactory $time,
		private readonly SearchIndexMapper $mapper,
		private readonly SearchIndexService $searchIndexService,
		private readonly IJobList $jobList,
	) {
		parent::__construct($time);
	}

	#[Override]
	protected function run($argument): void {
		try {
			$tableIds = $this->mapper->findUnindexedTableIds(static::TABLES_PER_RUN + 1);
			foreach (array_slice($tableIds, 0, static::TABLES_PER_RUN) as $tableId) {
				$this->searchIndexService->reindexTable($tableId);
			}
		} catch (\Throwable $e) {
			$this->jobList->add(self::class);
			throw $e;
		}
		if (count($tableIds) > static::TABLES_PER_RUN) {
			$this->jobList->add(self::class);
		}
	}
}
