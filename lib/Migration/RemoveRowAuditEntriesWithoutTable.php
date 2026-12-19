<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Migration;

use OCA\Tables\Db\RowAuditEntryMapper;
use OCP\IAppConfig;
use OCP\Migration\IOutput;
use OCP\Migration\IRepairStep;

/**
 * Removes once the row audit entries of tables that no longer exist.
 */
class RemoveRowAuditEntriesWithoutTable implements IRepairStep {
	private const DONE_KEY = 'row_audit_orphans_removed';

	public function __construct(
		private readonly RowAuditEntryMapper $mapper,
		private readonly IAppConfig $appConfig,
	) {
	}

	public function getName(): string {
		return 'Remove row audit entries of deleted tables';
	}

	public function run(IOutput $output): void {
		if ($this->appConfig->getValueBool('tables', self::DONE_KEY)) {
			return;
		}
		$removed = $this->mapper->deleteWithoutTable();
		$this->appConfig->setValueBool('tables', self::DONE_KEY, true);
		$output->info(sprintf('%d row audit entries of deleted tables removed.', $removed));
	}
}
