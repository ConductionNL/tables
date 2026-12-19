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

#[CreateTable(table: 'tables_row_audit',
	columns: ['id', 'table_id', 'row_id', 'action', 'user_id', 'created_at', 'changes'],
	description: 'who changed which cells of a row and when')
]
#[AddIndex(table: 'tables_row_audit', type: IndexType::INDEX, description: 'row_id + created_at (tables_row_audit_rt)')]
#[AddIndex(table: 'tables_row_audit', type: IndexType::INDEX, description: 'table_id (tables_row_audit_t)')]
class Version3000Date20261218110000 extends SimpleMigrationStep {
	private const TABLE = 'tables_row_audit';

	#[Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		if ($schema->hasTable(self::TABLE)) {
			return null;
		}

		$table = $schema->createTable(self::TABLE);
		$table->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
		$table->addColumn('table_id', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
		$table->addColumn('row_id', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
		$table->addColumn('action', Types::STRING, ['notnull' => true, 'length' => 16]);
		$table->addColumn('user_id', Types::STRING, ['notnull' => false, 'length' => 64]);
		$table->addColumn('created_at', Types::DATETIME, ['notnull' => true]);
		$table->addColumn('changes', Types::TEXT, ['notnull' => false]);
		$table->setPrimaryKey(['id']);
		$table->addIndex(['row_id', 'created_at'], 'tables_row_audit_rt');
		$table->addIndex(['table_id'], 'tables_row_audit_t');
		return $schema;
	}
}
