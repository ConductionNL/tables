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

#[CreateTable(table: 'tables_app_templates',
	columns: ['id', 'name', 'owner_id', 'created_at', 'instance_wide', 'manifest'],
	description: 'applications saved as templates: the manifest as JSON text, with name, owner, creation time and the instance-wide flag for listing')
]
#[AddIndex(table: 'tables_app_templates', type: IndexType::INDEX, description: 'owner_id + created_at (tables_app_tpl_owner)')]
class Version3000Date20261219073000 extends SimpleMigrationStep {
	private const TABLE = 'tables_app_templates';

	#[Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		if ($schema->hasTable(self::TABLE)) {
			return null;
		}
		$table = $schema->createTable(self::TABLE);
		$table->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true]);
		$table->addColumn('name', Types::STRING, ['notnull' => true, 'length' => 200]);
		$table->addColumn('owner_id', Types::STRING, ['notnull' => true, 'length' => 64]);
		$table->addColumn('created_at', Types::BIGINT, ['notnull' => true, 'default' => 0]);
		$table->addColumn('instance_wide', Types::BOOLEAN, ['notnull' => false, 'default' => false]);
		$table->addColumn('manifest', Types::TEXT, ['notnull' => false]);
		$table->setPrimaryKey(['id']);
		$table->addIndex(['owner_id', 'created_at'], 'tables_app_tpl_owner');
		return $schema;
	}
}
