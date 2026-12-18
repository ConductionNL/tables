<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Migration;

use Closure;
use OCA\Tables\Db\ApplicationTables;
use OCP\DB\ISchemaWrapper;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;
use Override;

/**
 * Renames the tables of applications from tables_contexts_* to tables_applications_*.
 *
 * Each table is renamed in its own statement and keeps its rows, ids, indexes and columns,
 * so shares, navigation entries and links to an application stay valid. A table that is
 * already renamed, or that does not exist, is skipped, so running it again changes nothing.
 *
 * The rename itself runs as SQL before the schema change. changeSchema() repeats it on the
 * schema it is given, for callers that build the expected schema by replaying migrations
 * (occ db:schema:check): there the old tables are still in the schema and must be renamed too.
 * On a real upgrade the tables are renamed by then and changeSchema() changes nothing.
 */
class Version3000Date20261218000000 extends SimpleMigrationStep {

	public function __construct(
		private readonly IDBConnection $connection,
		private readonly IConfig $config,
	) {
	}

	#[Override]
	public function preSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
		foreach (ApplicationTables::RENAMED_FROM as $oldName => $newName) {
			if (!$this->connection->tableExists($oldName)) {
				continue;
			}
			if ($this->connection->tableExists($newName)) {
				$output->warning(sprintf('Both %s and %s exist; %s is left as it is.', $oldName, $newName, $oldName));
				continue;
			}
			$this->connection->executeStatement(sprintf(
				'ALTER TABLE %s RENAME TO %s',
				$this->connection->getQueryBuilder()->getTableName($oldName),
				$this->connection->getQueryBuilder()->getTableName($newName),
			));
			$output->info(sprintf('Renamed %s to %s.', $oldName, $newName));
		}
	}

	#[Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		if (!method_exists($schema, 'getWrappedSchema')) {
			return null;
		}

		$prefix = $this->config->getSystemValueString('dbtableprefix', 'oc_');
		$changed = false;
		foreach (ApplicationTables::RENAMED_FROM as $oldName => $newName) {
			if ($schema->hasTable($oldName) && !$schema->hasTable($newName)) {
				$schema->getWrappedSchema()->renameTable($prefix . $oldName, $prefix . $newName);
				$changed = true;
			}
		}

		return $changed ? $schema : null;
	}
}
