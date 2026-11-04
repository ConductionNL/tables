<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\BackgroundJob;

use OCA\Tables\Service\SearchIndexService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\QueuedJob;
use Override;

/**
 * Rebuilds the search index of one column, given as {"tableId": int, "columnId": int}, after its
 * selection labels or its type changed. Until it ran, searches find the column's old labels.
 */
class ReindexColumnJob extends QueuedJob {
	public function __construct(
		ITimeFactory $time,
		private readonly SearchIndexService $searchIndexService,
	) {
		parent::__construct($time);
	}

	#[Override]
	protected function run($argument): void {
		$tableId = is_array($argument) ? (int)($argument['tableId'] ?? 0) : 0;
		$columnId = is_array($argument) ? (int)($argument['columnId'] ?? 0) : 0;
		if ($tableId > 0 && $columnId > 0) {
			$this->searchIndexService->reindexColumn($tableId, $columnId);
		}
	}
}
