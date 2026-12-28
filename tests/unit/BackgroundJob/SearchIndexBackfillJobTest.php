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
use Psr\Log\LoggerInterface;

class SearchIndexBackfillJobTest extends TestCase {
	public function testIndexesAFewTablesAndQueuesItselfWhileMoreRemain(): void {
		$tableIds = range(1, SearchIndexBackfillJob::TABLES_PER_RUN + 1);
		$this->assertJobRun($tableIds, SearchIndexBackfillJob::TABLES_PER_RUN, ['afterTableId' => SearchIndexBackfillJob::TABLES_PER_RUN]);
	}

	public function testStopsWhenNoTableIsLeft(): void {
		$this->assertJobRun([1, 2], 2, null);
	}

	public function testContinuesAfterTheLastTableOfThePreviousRun(): void {
		$mapper = $this->createMock(SearchIndexMapper::class);
		$mapper->expects($this->once())->method('findUnindexedTableIds')->with(SearchIndexBackfillJob::TABLES_PER_RUN + 1, 7)->willReturn([]);

		$this->runJob($mapper, $this->createMock(SearchIndexService::class), $this->createMock(IJobList::class), ['afterTableId' => 7]);
	}

	public function testATableThatFailsIsSkippedAndTheOthersAreStillIndexed(): void {
		$mapper = $this->createMock(SearchIndexMapper::class);
		$mapper->method('findUnindexedTableIds')->willReturn([3, 4]);
		$service = $this->createMock(SearchIndexService::class);
		$indexed = [];
		$service->method('reindexTable')->willReturnCallback(function (int $tableId) use (&$indexed): void {
			if ($tableId === 3) {
				throw new \RuntimeException('broken table');
			}
			$indexed[] = $tableId;
		});
		$jobList = $this->createMock(IJobList::class);
		$jobList->expects($this->never())->method('add');

		$this->runJob($mapper, $service, $jobList, null);

		$this->assertSame([4], $indexed);
	}

	public function testARunStartsNoFurtherTableOnceItsTimeIsUp(): void {
		$mapper = $this->createMock(SearchIndexMapper::class);
		$mapper->method('findUnindexedTableIds')->willReturn([3, 4, 5]);
		$service = $this->createMock(SearchIndexService::class);
		$service->expects($this->once())->method('reindexTable')->with(3);
		$jobList = $this->createMock(IJobList::class);
		$jobList->expects($this->once())->method('add')->with(SearchIndexBackfillJob::class, ['afterTableId' => 3]);
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getTime')->willReturnOnConsecutiveCalls(1000, 1000 + SearchIndexBackfillJob::SECONDS_PER_RUN);

		$this->runJob($mapper, $service, $jobList, null, $time);
	}

	/**
	 * @param list<int> $unindexed
	 * @param array{afterTableId: int}|null $expectedRequeue
	 */
	private function assertJobRun(array $unindexed, int $expectedReindexed, ?array $expectedRequeue): void {
		$mapper = $this->createMock(SearchIndexMapper::class);
		$mapper->method('findUnindexedTableIds')->willReturn($unindexed);
		$service = $this->createMock(SearchIndexService::class);
		$service->expects($this->exactly($expectedReindexed))->method('reindexTable');
		$jobList = $this->createMock(IJobList::class);
		if ($expectedRequeue === null) {
			$jobList->expects($this->never())->method('add');
		} else {
			$jobList->expects($this->once())->method('add')->with(SearchIndexBackfillJob::class, $expectedRequeue);
		}

		$this->runJob($mapper, $service, $jobList, null);
	}

	private function runJob(SearchIndexMapper $mapper, SearchIndexService $service, IJobList $jobList, ?array $argument, ?ITimeFactory $time = null): void {
		$job = new SearchIndexBackfillJob($time ?? $this->createMock(ITimeFactory::class), $mapper, $service, $jobList, $this->createMock(LoggerInterface::class));
		$method = new \ReflectionMethod($job, 'run');
		$method->invoke($job, $argument);
	}
}
