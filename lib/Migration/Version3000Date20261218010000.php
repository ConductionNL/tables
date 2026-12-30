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
 * Numbers each time a column's failing values are marked to be counted again, so a count that ran
 * while the column was marked once more is not stored as final.
 *
 * Adds the column only when it is missing, so running it again changes nothing.
 */
#[AddColumn(table: 'tables_columns', name: 'failing_values_count_generation', type: ColumnType::INTEGER, description: 'raised each time the failing values are marked to be counted again')]
class Version3000Date20261218010000 extends SimpleMigrationStep {
	private const TABLE = 'tables_columns';
	private const COLUMN = 'failing_values_count_generation';

	#[Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$table = $schema->getTable(self::TABLE);
		if ($table->hasColumn(self::COLUMN)) {
			return $schema;
		}

		$table->addColumn(self::COLUMN, Types::INTEGER, [
			'notnull' => false,
			'default' => 0,
			'comment' => 'Raised each time the failing values are to be counted again',
		]);

		return $schema;
	}
}
