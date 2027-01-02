<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\BackgroundJob;

use OCA\Tables\Db\Column;
use OCA\Tables\Db\ColumnMapper;
use OCA\Tables\Service\FormatService;
use OCA\Tables\Service\FormatValueValidator;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\QueuedJob;
use Psr\Log\LoggerInterface;

/**
 * Counts how many stored values of a column fail its criteria, and stores the count on the column:
 * the values (the elements of an array) that fail the format, plus for an array column the cells
 * that hold more elements than its limit allows. The count is a snapshot: values written later have
 * to satisfy the criteria, so it can only drop until the criteria or the format change again, which
 * queues a new count.
 *
 * The count is only stored while the column still has the criteria it was counted against and was
 * not marked pending again, as it is when its format changes: the job reads the column's pending
 * generation when it starts, and the store only applies while it is unchanged. Otherwise a newer
 * count is queued and the column stays pending for it. A failure of either count is logged and
 * leaves the column without a count, as the other alone would be too low.
 */
class CountFailingValues extends QueuedJob {
	public function __construct(
		ITimeFactory $time,
		private readonly ColumnMapper $columnMapper,
		private readonly FormatService $formatService,
		private readonly FormatValueValidator $formatValueValidator,
		private readonly LoggerInterface $logger,
	) {
		parent::__construct($time);
	}

	/**
	 * @param array{columnId?: int} $argument
	 */
	#[\Override]
	protected function run($argument): void {
		$columnId = (int)($argument['columnId'] ?? 0);
		try {
			$column = $this->columnMapper->findUncached($columnId);
		} catch (DoesNotExistException) {
			return;
		}
		if ($column->getFailingValuesCountPending() !== true) {
			return;
		}

		// formats may have changed since an earlier job of this process read them
		$this->formatService->forgetEnabledFormats();
		try {
			$count = $this->formatValueValidator->countFailingValues($column);
			if ($column->isArrayColumn()) {
				$count = ($count ?? 0) + $this->formatValueValidator->countCellsOverTheLimit($column);
			}
		} catch (\Exception $e) {
			$this->logger->error('Could not count the values of column ' . $columnId . ' that fail its criteria', ['exception' => $e]);
			$count = null;
		}
		if ($column->isArrayColumn() && $this->limitChanged($column)) {
			return;
		}
		$this->columnMapper->storeFailingValuesCount($column, $count);
	}

	/**
	 * The limit of an array lives in the custom settings, which the store does not compare, so it
	 * is read again: a changed limit has queued a newer count, which stores its own.
	 */
	private function limitChanged(Column $countedColumn): bool {
		try {
			return $this->columnMapper->findUncached($countedColumn->getId())->getArrayMaxItems() !== $countedColumn->getArrayMaxItems();
		} catch (DoesNotExistException) {
			return true;
		}
	}
}
