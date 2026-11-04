<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Listener;

use OCA\Tables\BackgroundJob\ReindexTableJob;
use OCA\Tables\Event\RowAddedEvent;
use OCA\Tables\Event\RowDeletedEvent;
use OCA\Tables\Event\RowUpdatedEvent;
use OCA\Tables\Event\TableDeletedEvent;
use OCA\Tables\Service\SearchIndexService;
use OCP\BackgroundJob\IJobList;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use Psr\Log\LoggerInterface;

/**
 * Keeps the search index in step with every write. When indexing fails, the table is searched
 * without the index until a queued job rebuilt it, so a failure never hides rows or blocks a write.
 *
 * @template-implements IEventListener<Event>
 */
final class SearchIndexListener implements IEventListener {
	public function __construct(
		private readonly SearchIndexService $searchIndexService,
		private readonly IJobList $jobList,
		private readonly LoggerInterface $logger,
	) {
	}

	public function handle(Event $event): void {
		if ($event instanceof TableDeletedEvent) {
			$this->safely((int)$event->getTable()->getId(), fn () => $this->searchIndexService->deleteForTable((int)$event->getTable()->getId()), false);
			return;
		}
		if (!$event instanceof RowAddedEvent && !$event instanceof RowUpdatedEvent && !$event instanceof RowDeletedEvent) {
			return;
		}
		$row = $event->getRow();
		if ($event instanceof RowDeletedEvent) {
			$this->safely($row->tableId, fn () => $this->searchIndexService->deleteForRows([$row->rowId]));
			return;
		}
		$columnIds = array_map(static fn (array $cell): int => (int)$cell['columnId'], $row->values ?? []);
		$this->safely($row->tableId, fn () => $this->searchIndexService->indexRows($row->tableId, [$row->rowId], $columnIds));
	}

	private function safely(int $tableId, callable $update, bool $rebuildOnFailure = true): void {
		try {
			$update();
		} catch (\Throwable $e) {
			$this->logger->error('Could not update the search index of table ' . $tableId, ['exception' => $e]);
			if (!$rebuildOnFailure) {
				return;
			}
			try {
				$this->searchIndexService->deleteForTable($tableId);
				$this->jobList->add(ReindexTableJob::class, ['tableId' => $tableId]);
			} catch (\Throwable $e) {
				$this->logger->error('Could not queue rebuilding the search index of table ' . $tableId, ['exception' => $e]);
			}
		}
	}
}
