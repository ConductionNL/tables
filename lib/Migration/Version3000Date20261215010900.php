<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\Attributes\AddColumn;
use OCP\Migration\Attributes\ColumnType;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;
use Override;

/**
 * Stores how many values of a column fail its format, as a background job counts them after a
 * change of the column's criteria or of its format, and whether such a count is still pending.
 *
 * Adds each column only when it is missing, so running it again changes nothing.
 */
#[AddColumn(table: 'tables_columns', name: 'failing_values_count', type: ColumnType::INTEGER, description: 'how many stored values failed the format when they were last counted, empty when not counted')]
#[AddColumn(table: 'tables_columns', name: 'failing_values_count_pending', type: ColumnType::BOOLEAN, description: 'whether a background job is still to count the failing values')]
class Version3000Date20261215010900 extends SimpleMigrationStep {
	private const TABLE = 'tables_columns';

	#[Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$table = $schema->getTable(self::TABLE);

		if (!$table->hasColumn('failing_values_count')) {
			$table->addColumn('failing_values_count', Types::INTEGER, [
				'notnull' => false,
				'default' => null,
				'comment' => 'Stored values that failed the format when last counted',
			]);
		}
		if (!$table->hasColumn('failing_values_count_pending')) {
			$table->addColumn('failing_values_count_pending', Types::BOOLEAN, [
				'notnull' => false,
				'default' => false,
				'comment' => 'Whether the failing values are still to be counted',
			]);
		}

		return $schema;
	}
}
