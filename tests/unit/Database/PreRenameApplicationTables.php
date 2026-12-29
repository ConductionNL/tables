<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Database;

use OCA\Tables\Db\ApplicationTables;

/**
 * Gives a test of a migration from before the application tables were renamed
 * the table names that migration was written for, and restores them afterwards.
 */
trait PreRenameApplicationTables {
	/** @var array<string, string> new name, keyed by the old name it was given back */
	private array $tablesRenamedBack = [];

	protected function useTableNamesBeforeTheRename(): void {
		foreach (ApplicationTables::RENAMED_FROM as $oldName => $newName) {
			if (!$this->connectionAdapter->tableExists($oldName) && $this->connectionAdapter->tableExists($newName)) {
				$this->renameTable($newName, $oldName);
				$this->tablesRenamedBack[$oldName] = $newName;
			}
		}
	}

	protected function restoreRenamedTables(): void {
		foreach ($this->tablesRenamedBack as $oldName => $newName) {
			$this->renameTable($oldName, $newName);
		}
		$this->tablesRenamedBack = [];
	}

	private function renameTable(string $from, string $to): void {
		$queryBuilder = $this->connectionAdapter->getQueryBuilder();
		$this->connectionAdapter->executeStatement(sprintf('ALTER TABLE %s RENAME TO %s', $queryBuilder->getTableName($from), $queryBuilder->getTableName($to)));
	}
}
