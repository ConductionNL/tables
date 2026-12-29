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
 * Adds the settings of an application: one record per application with the declared schema and
 * the values, both JSON in text columns.
 */
#[CreateTable(table: 'tables_context_settings',
	columns: ['id', 'context_id', 'settings_schema', 'setting_values', 'last_edit_by'],
	description: 'settings of an application, set by its managers')
]
#[AddIndex(table: 'tables_context_settings', type: IndexType::UNIQUE, description: 'context_id (tables_ctx_settings_ctx)')]
class Version3000Date20261218110000 extends SimpleMigrationStep {
	private const TABLE = 'tables_context_settings';

	#[Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		if ($schema->hasTable(self::TABLE)) {
			return null;
		}

		$table = $schema->createTable(self::TABLE);
		$table->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true]);
		$table->addColumn('context_id', Types::INTEGER, ['notnull' => true]);
		$table->addColumn('settings_schema', Types::TEXT, ['notnull' => false]);
		$table->addColumn('setting_values', Types::TEXT, ['notnull' => false]);
		$table->addColumn('last_edit_by', Types::STRING, ['notnull' => false, 'length' => 64]);
		$table->setPrimaryKey(['id']);
		$table->addUniqueIndex(['context_id'], 'tables_ctx_settings_ctx');
		return $schema;
	}
}
