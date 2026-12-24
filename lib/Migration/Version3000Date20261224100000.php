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
use OCP\Migration\Attributes\AddIndex;
use OCP\Migration\Attributes\CreateTable;
use OCP\Migration\Attributes\IndexType;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;
use Override;

/**
 * Adds the cells of file columns: one row per row and column, holding a Files node id.
 *
 * Creates the table and its index only when they are missing, so running it again changes
 * nothing.
 */
#[CreateTable(table: 'tables_row_cells_file',
	columns: ['id', 'column_id', 'row_id', 'value', 'last_edit_at', 'last_edit_by'],
	description: 'cells of file columns; value is the id of a node in Files')
]
#[AddIndex(table: 'tables_row_cells_file', type: IndexType::INDEX, description: 'column_id + row_id (tables_row_cells_file_cr)')]
class Version3000Date20261224100000 extends SimpleMigrationStep {
	private const TABLE = 'tables_row_cells_file';

	#[Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		if ($schema->hasTable(self::TABLE)) {
			$table = $schema->getTable(self::TABLE);
		} else {
			$table = $schema->createTable(self::TABLE);
			$table->addColumn('id', Types::INTEGER, [
				'autoincrement' => true,
				'notnull' => true,
			]);
			$table->addColumn('column_id', Types::INTEGER, ['notnull' => true]);
			$table->addColumn('row_id', Types::INTEGER, ['notnull' => true]);
			$table->addColumn('value', Types::BIGINT, [
				'notnull' => false,
				'comment' => 'Id of the node in Files',
			]);
			$table->addColumn('last_edit_at', Types::DATETIME, ['notnull' => true]);
			$table->addColumn('last_edit_by', Types::STRING, ['notnull' => true, 'length' => 64]);
			$table->setPrimaryKey(['id']);
		}
		if (!$table->hasIndex('tables_row_cells_file_cr')) {
			$table->addIndex(['column_id', 'row_id'], 'tables_row_cells_file_cr');
		}

		return $schema;
	}
}
