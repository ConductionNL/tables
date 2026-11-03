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
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;
use Override;

/**
 * Adds the cells of tag columns: one row per row, column and system tag.
 */
class Version2500Date20261103000000 extends SimpleMigrationStep {
	private const TABLE = 'tables_row_cells_tag';

	#[Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		if ($schema->hasTable(self::TABLE)) {
			return null;
		}

		$table = $schema->createTable(self::TABLE);
		$table->addColumn('id', Types::INTEGER, [
			'autoincrement' => true,
			'notnull' => true,
		]);
		$table->addColumn('column_id', Types::INTEGER, ['notnull' => true]);
		$table->addColumn('row_id', Types::INTEGER, ['notnull' => true]);
		$table->addColumn('value', Types::INTEGER, [
			'notnull' => false,
			'comment' => 'Id of the system tag',
		]);
		$table->addColumn('last_edit_at', Types::DATETIME, ['notnull' => true]);
		$table->addColumn('last_edit_by', Types::STRING, ['notnull' => true, 'length' => 64]);
		$table->setPrimaryKey(['id']);
		$table->addIndex(['column_id', 'row_id'], 'tables_row_cells_tag_cr');
		// serves filters on a tag in a column, and removing a deleted tag from every column
		$table->addIndex(['value', 'column_id'], 'tables_row_cells_tag_vc');

		return $schema;
	}
}
