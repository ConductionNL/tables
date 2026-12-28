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
 * Rebuilds the search index of the user and group cells holding one user, group or team, given
 * as {"type": int, "id": string}, after its display name changed.
 */
class ReindexUsergroupCellsJob extends QueuedJob {
	public function __construct(
		ITimeFactory $time,
		private readonly SearchIndexService $searchIndexService,
	) {
		parent::__construct($time);
	}

	#[Override]
	protected function run($argument): void {
		if (!is_array($argument) || !is_int($argument['type'] ?? null) || !is_string($argument['id'] ?? null)) {
			return;
		}
		$this->searchIndexService->reindexUsergroupCells($argument['type'], $argument['id']);
	}
}
