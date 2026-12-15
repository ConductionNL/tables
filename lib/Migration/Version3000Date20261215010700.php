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
 * Adds the format definitions that text line and plain number columns can have. The core
 * formats are seeded by the SeedCoreFormats repair step.
 *
 * Development builds ran this step as Version2500Date20261020000000; it creates
 * the table only when it is missing, so it does nothing there.
 */
#[CreateTable(table: 'tables_formats',
	columns: ['id', 'technical_name', 'label', 'example', 'type', 'rule', 'enabled', 'version', 'created_at', 'created_by', 'updated_at', 'updated_by'],
	description: 'format definitions that text line and plain number columns can refer to',
	notes: ['the core formats are seeded by the SeedCoreFormats repair step'])
]
#[AddIndex(table: 'tables_formats', type: IndexType::UNIQUE, description: 'technical_name (tables_formats_name_uniq)')]
class Version3000Date20261215010700 extends SimpleMigrationStep {
	private const TABLE = 'tables_formats';
	private const INDEX_TECHNICAL_NAME = 'tables_formats_name_uniq';

	#[Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		if ($schema->hasTable(self::TABLE)) {
			return $schema;
		}

		$table = $schema->createTable(self::TABLE);
		$table->addColumn('id', Types::BIGINT, [
			'autoincrement' => true,
			'notnull' => true,
		]);
		$table->addColumn('technical_name', Types::STRING, [
			'notnull' => true,
			'length' => 64,
			'comment' => 'Name a column refers to by its format, unique across all formats',
		]);
		$table->addColumn('label', Types::STRING, [
			'notnull' => true,
			'length' => 255,
		]);
		$table->addColumn('example', Types::STRING, [
			'notnull' => false,
			'default' => null,
			'length' => 255,
		]);
		$table->addColumn('type', Types::STRING, [
			'notnull' => true,
			'length' => 64,
			'comment' => 'Column type the format applies to',
		]);
		$table->addColumn('rule', Types::TEXT, [
			'notnull' => true,
			'comment' => 'JSON Logic rule that a value has to satisfy',
		]);
		$table->addColumn('enabled', Types::BOOLEAN, [
			'notnull' => false,
			'default' => true,
		]);
		$table->addColumn('version', Types::STRING, [
			'notnull' => true,
			'length' => 32,
		]);
		$table->addColumn('created_at', Types::DATETIME, [
			'notnull' => true,
		]);
		$table->addColumn('created_by', Types::STRING, [
			'notnull' => false,
			'default' => null,
			'length' => 64,
			'comment' => 'Null for formats shipped with the app',
		]);
		$table->addColumn('updated_at', Types::DATETIME, [
			'notnull' => true,
		]);
		$table->addColumn('updated_by', Types::STRING, [
			'notnull' => false,
			'default' => null,
			'length' => 64,
		]);
		$table->setPrimaryKey(['id']);
		$table->addUniqueIndex(['technical_name'], self::INDEX_TECHNICAL_NAME);

		return $schema;
	}
}
