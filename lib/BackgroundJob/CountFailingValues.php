<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\BackgroundJob;

use OCA\Tables\Db\ColumnMapper;
use OCA\Tables\Service\FormatService;
use OCA\Tables\Service\FormatValueValidator;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\QueuedJob;
use Psr\Log\LoggerInterface;

/**
 * Counts how many stored values of a column fail its criteria, and stores the count on the column.
 * The count is a snapshot: values written later have to satisfy the criteria, so it can only drop
 * until the criteria or the format change again, which queues a new count.
 *
 * The count is only stored while the column still has the criteria it was counted against and was
 * not marked pending again, as it is when its format changes: the job reads the column's pending
 * generation when it starts, and the store only applies while it is unchanged. Otherwise a newer
 * count is queued and the column stays pending for it. A failure to count is logged and leaves the
 * column without a count.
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
		} catch (\Exception $e) {
			$this->logger->error('Could not count the values of column ' . $columnId . ' that fail its criteria', ['exception' => $e]);
			$count = null;
		}
		$this->columnMapper->storeFailingValuesCount($column, $count);
	}
}
