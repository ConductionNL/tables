<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Listener;

use OCA\Tables\BackgroundJob\ReindexTableJob;
use OCA\Tables\Db\Row2;
use OCA\Tables\Db\Table;
use OCA\Tables\Event\RowAddedEvent;
use OCA\Tables\Event\RowDeletedEvent;
use OCA\Tables\Event\RowUpdatedEvent;
use OCA\Tables\Event\TableDeletedEvent;
use OCA\Tables\Listener\SearchIndexListener;
use OCA\Tables\Service\SearchIndexService;
use OCP\BackgroundJob\IJobList;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class SearchIndexListenerTest extends TestCase {
	private SearchIndexService&MockObject $searchIndexService;
	private IJobList&MockObject $jobList;
	private SearchIndexListener $listener;

	protected function setUp(): void {
		$this->searchIndexService = $this->createMock(SearchIndexService::class);
		$this->jobList = $this->createMock(IJobList::class);
		$this->listener = new SearchIndexListener($this->searchIndexService, $this->jobList, $this->createMock(LoggerInterface::class));
	}

	public function testIndexesTheWrittenColumnsOfAnAddedRow(): void {
		$this->searchIndexService->expects($this->once())->method('indexRows')->with(3, [12], [7, 8]);

		$this->listener->handle(new RowAddedEvent($this->row()));
	}

	public function testIndexesTheWrittenColumnsOfAnUpdatedRow(): void {
		$this->searchIndexService->expects($this->once())->method('indexRows')->with(3, [12], [7, 8]);

		$this->listener->handle(new RowUpdatedEvent($this->row(), []));
	}

	public function testRemovesTheTokensOfADeletedRow(): void {
		$this->searchIndexService->expects($this->once())->method('deleteForRows')->with([12]);

		$this->listener->handle(new RowDeletedEvent($this->row(), []));
	}

	public function testRemovesTheIndexOfADeletedTable(): void {
		$table = new Table();
		$table->setId(3);
		$this->searchIndexService->expects($this->once())->method('deleteForTable')->with(3);

		$this->listener->handle(new TableDeletedEvent($table));
	}

	public function testAFailedUpdateLetsTheTableBeSearchedWithoutTheIndexUntilItIsRebuilt(): void {
		$this->searchIndexService->method('indexRows')->willThrowException(new \RuntimeException('database gone'));
		$this->searchIndexService->expects($this->once())->method('unmarkIndexed')->with(3);
		$this->searchIndexService->expects($this->never())->method('deleteForTable');
		$this->jobList->expects($this->once())->method('add')->with(ReindexTableJob::class, ['tableId' => 3]);

		$this->listener->handle(new RowAddedEvent($this->row()));
	}

	public function testTheRebuildIsQueuedEvenWhenTheTableCannotBeUnmarked(): void {
		$this->searchIndexService->method('indexRows')->willThrowException(new \RuntimeException('lock wait timeout'));
		$this->searchIndexService->method('unmarkIndexed')->willThrowException(new \RuntimeException('lock wait timeout'));
		$this->jobList->expects($this->once())->method('add')->with(ReindexTableJob::class, ['tableId' => 3]);

		$this->listener->handle(new RowAddedEvent($this->row()));
	}

	private function row(): Row2 {
		$row = new Row2();
		$row->setId(12);
		$row->setTableId(3);
		$row->setData([['columnId' => 7, 'value' => 'Café'], ['columnId' => 8, 'value' => 1]]);
		return $row;
	}
}
