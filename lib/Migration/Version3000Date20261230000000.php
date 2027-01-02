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
use OCP\DB\Types;
use OCP\Migration\Attributes\AddColumn;
use OCP\Migration\Attributes\ColumnType;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;
use Override;

/**
 * Adds the `settings` column to the pages of an application: JSON in a text column that the
 * page types with settings (features and roadmap first) store their entries in.
 *
 * The column is nullable without a default, so Oracle treats an empty value as null. It is
 * added only when missing, so running it again changes nothing.
 */
#[AddColumn(table: ApplicationTables::PAGE, name: 'settings', type: ColumnType::TEXT)]
class Version3000Date20261230000000 extends SimpleMigrationStep {
	#[Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		if (!$schema->hasTable(ApplicationTables::PAGE)) {
			return null;
		}
		$table = $schema->getTable(ApplicationTables::PAGE);
		if ($table->hasColumn('settings')) {
			return null;
		}
		$table->addColumn('settings', Types::TEXT, [
			'notnull' => false,
		]);
		return $schema;
	}
}
