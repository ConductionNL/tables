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
use Psr\Log\LoggerInterface;

/**
 * Builds the search index of the tables that do not have one yet, a few tables per run and in
 * the order of their ids, given as {"afterTableId": int} to continue from. The job queues itself
 * again as long as such tables remain. A table that fails is logged and skipped, so it never
 * holds up the others; it is searched without the index until occ tables:search:reindex ran.
 */
class SearchIndexBackfillJob extends QueuedJob {
	public const TABLES_PER_RUN = 5;
	/** A run starts no further table after this many seconds */
	public const SECONDS_PER_RUN = 300;

	public function __construct(
		ITimeFactory $time,
		private readonly SearchIndexMapper $mapper,
		private readonly SearchIndexService $searchIndexService,
		private readonly IJobList $jobList,
		private readonly LoggerInterface $logger,
	) {
		parent::__construct($time);
	}

	#[Override]
	protected function run($argument): void {
		$afterTableId = is_array($argument) ? (int)($argument['afterTableId'] ?? 0) : 0;
		$startedAt = $this->time->getTime();
		$tableIds = $this->mapper->findUnindexedTableIds(static::TABLES_PER_RUN + 1, $afterTableId);
		$done = 0;
		foreach (array_slice($tableIds, 0, static::TABLES_PER_RUN) as $tableId) {
			if ($done > 0 && $this->time->getTime() - $startedAt >= static::SECONDS_PER_RUN) {
				break;
			}
			try {
				$this->searchIndexService->reindexTable($tableId);
			} catch (\Throwable $e) {
				$this->logger->error('Could not build the search index of table ' . $tableId . '; it is searched without it', ['exception' => $e]);
			}
			$afterTableId = $tableId;
			$done++;
		}
		if ($done < count($tableIds)) {
			$this->jobList->add(self::class, ['afterTableId' => $afterTableId]);
		}
	}
}
