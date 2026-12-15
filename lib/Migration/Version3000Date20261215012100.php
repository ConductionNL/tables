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
 * Gives the cells of the text, number and datetime tables a position, which orders the
 * elements of an array cell. The column is nullable without a default, so that adding it
 * does not rewrite the existing rows; cells of other columns keep it null.
 *
 * Development builds ran this step as Version2500Date20261125000000; it adds
 * the column only to the tables that miss it, so it does nothing there.
 */
#[AddColumn(table: 'tables_row_cells_text', name: 'position', type: ColumnType::INTEGER, description: 'position of the element in an array cell, empty for other cells')]
#[AddColumn(table: 'tables_row_cells_number', name: 'position', type: ColumnType::INTEGER, description: 'position of the element in an array cell, empty for other cells')]
#[AddColumn(table: 'tables_row_cells_datetime', name: 'position', type: ColumnType::INTEGER, description: 'position of the element in an array cell, empty for other cells')]
class Version3000Date20261215012100 extends SimpleMigrationStep {
	public const CELL_TABLES = ['tables_row_cells_text', 'tables_row_cells_number', 'tables_row_cells_datetime'];
	private const COLUMN = 'position';

	#[Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		foreach (self::CELL_TABLES as $tableName) {
			if (!$schema->hasTable($tableName)) {
				continue;
			}
			$table = $schema->getTable($tableName);
			if ($table->hasColumn(self::COLUMN)) {
				continue;
			}
			$table->addColumn(self::COLUMN, Types::INTEGER, [
				'notnull' => false,
				'default' => null,
				'comment' => 'Position of the element in an array cell, null for other cells',
			]);
		}
		return $schema;
	}
}
