<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Service;

use OCA\Tables\BackgroundJob\CountFailingValues;
use OCA\Tables\Db\Column;
use OCA\Tables\Db\ColumnMapper;
use OCP\BackgroundJob\IJobList;
use OCP\DB\Exception;

/**
 * Stored values are kept when they no longer satisfy a column's criteria. How many of them fail is
 * counted by a background job, as reading every value of a large column takes too long for a
 * request. Until the job ran, the column's count is pending.
 */
class FailingValuesCounter {
	public function __construct(
		private readonly ColumnMapper $columnMapper,
		private readonly IJobList $jobList,
	) {
	}

	/**
	 * Clears the count of a column that is about to be stored with changed criteria. Call queue()
	 * once it is stored.
	 */
	public function markPending(Column $column): void {
		$column->setFailingValuesCount(null);
		$column->setFailingValuesCountPending(true);
		$column->setFailingValuesCountGeneration(($column->getFailingValuesCountGeneration() ?? 0) + 1);
	}

	public function queue(int $columnId): void {
		$this->jobList->add(CountFailingValues::class, ['columnId' => $columnId]);
	}

	/**
	 * Counts again for every column that uses the format, after the format was installed, deleted,
	 * enabled or disabled, or its rule changed.
	 *
	 * @throws Exception
	 */
	public function recountColumnsUsingFormat(string $type, string $technicalName): void {
		foreach ($this->columnMapper->markFailingValuesCountPendingForFormat($type, $technicalName) as $columnId) {
			$this->queue($columnId);
		}
	}
}
