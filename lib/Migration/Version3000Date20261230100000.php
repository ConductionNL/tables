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
 * Renames tables_context_settings, added after the other application tables were renamed,
 * to tables_applications_settings, the same way Version3000Date20261218000000 renamed those.
 */
class Version3000Date20261230100000 extends SimpleMigrationStep {

	public function __construct(
		private readonly IDBConnection $connection,
		private readonly IConfig $config,
	) {
	}

	#[Override]
	public function preSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
		TableRenames::inDatabase($this->connection, $output, ApplicationTables::SETTINGS_RENAMED_FROM);
	}

	#[Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$prefix = $this->config->getSystemValueString('dbtableprefix', 'oc_');
		return TableRenames::inSchema($schema, $prefix, ApplicationTables::SETTINGS_RENAMED_FROM) ? $schema : null;
	}
}
