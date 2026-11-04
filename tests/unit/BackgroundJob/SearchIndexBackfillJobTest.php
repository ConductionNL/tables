<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\BackgroundJob;

use OCA\Tables\BackgroundJob\SearchIndexBackfillJob;
use OCA\Tables\Db\SearchIndexMapper;
use OCA\Tables\Service\SearchIndexService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use PHPUnit\Framework\TestCase;

class SearchIndexBackfillJobTest extends TestCase {
	public function testIndexesAFewTablesAndQueuesItselfWhileMoreRemain(): void {
		$tableIds = range(1, SearchIndexBackfillJob::TABLES_PER_RUN + 1);
		$this->assertJobRun($tableIds, SearchIndexBackfillJob::TABLES_PER_RUN, true);
	}

	public function testStopsWhenNoTableIsLeft(): void {
		$this->assertJobRun([1, 2], 2, false);
	}

	/**
	 * @param list<int> $unindexed
	 */
	private function assertJobRun(array $unindexed, int $expectedReindexed, bool $expectedRequeued): void {
		$mapper = $this->createMock(SearchIndexMapper::class);
		$mapper->method('findUnindexedTableIds')->willReturn($unindexed);
		$service = $this->createMock(SearchIndexService::class);
		$service->expects($this->exactly($expectedReindexed))->method('reindexTable');
		$jobList = $this->createMock(IJobList::class);
		$jobList->expects($expectedRequeued ? $this->once() : $this->never())->method('add')->with(SearchIndexBackfillJob::class);

		$job = new SearchIndexBackfillJob($this->createMock(ITimeFactory::class), $mapper, $service, $jobList);
		$method = new \ReflectionMethod($job, 'run');
		$method->invoke($job, null);
	}
}
