<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Migration;

use OCA\Tables\Service\PageListService;
use OCP\Migration\IOutput;
use OCP\Migration\IRepairStep;

/**
 * Takes columns that a list page's table or view no longer shows out of its stored list
 * settings, and clears settings that can no longer be read.
 */
class RepairListPageSettings implements IRepairStep {
	public function __construct(
		private readonly PageListService $pageListService,
	) {
	}

	public function getName(): string {
		return 'Repair the list settings of list pages';
	}

	public function run(IOutput $output): void {
		$repaired = $this->pageListService->repairStoredSettings();
		$output->info(sprintf('%d list pages had their list settings repaired.', $repaired));
	}
}
