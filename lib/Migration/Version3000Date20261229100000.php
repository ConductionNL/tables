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
use OCP\Migration\Attributes\AddIndex;
use OCP\Migration\Attributes\ColumnType;
use OCP\Migration\Attributes\IndexType;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;
use Override;

/**
 * Lets a page show one row of a table: a detail page names the table node of its
 * application it reads from. Other pages leave it empty, so the column stays nullable
 * and existing pages need no backfill.
 */
#[AddColumn(table: 'tables_applications_page', name: 'node_rel_id', type: ColumnType::INTEGER, description: 'table node of the application a detail page shows a row of')]
#[AddIndex(table: 'tables_applications_page', type: IndexType::INDEX, description: 'node_rel_id (tables_ctx_page_nr): clearing the binding when the node goes')]
class Version3000Date20261229100000 extends SimpleMigrationStep {
	private const TABLE = 'tables_applications_page';

	#[Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		if (!$schema->hasTable(self::TABLE)) {
			return null;
		}
		$table = $schema->getTable(self::TABLE);
		$changed = false;
		if (!$table->hasColumn('node_rel_id')) {
			$table->addColumn('node_rel_id', Types::INTEGER, ['notnull' => false, 'default' => null]);
			$changed = true;
		}
		if (!$table->hasIndex('tables_ctx_page_nr')) {
			$table->addIndex(['node_rel_id'], 'tables_ctx_page_nr');
			$changed = true;
		}
		return $changed ? $schema : null;
	}
}
