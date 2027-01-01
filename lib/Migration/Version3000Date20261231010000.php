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
 * Lets a page be bound to a table or view of its application and carry settings: the node
 * relation it lists the rows of, and a JSON text with its columns, default sort and page
 * size. Both are empty for the pages that exist, so nothing is backfilled.
 *
 * Adds each column and the index only when missing, so running it again changes nothing.
 */
#[AddColumn(table: 'tables_contexts_page', name: 'node_rel_id', type: ColumnType::BIGINT, description: 'node relation of the table or view an index page lists')]
#[AddColumn(table: 'tables_contexts_page', name: 'settings', type: ColumnType::TEXT, description: 'JSON text with the columns, default sort and page size of an index page')]
#[AddIndex(table: 'tables_contexts_page', type: IndexType::INDEX)]
class Version3000Date20261231010000 extends SimpleMigrationStep {
	private const TABLE = 'tables_contexts_page';

	#[Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$table = $schema->getTable(self::TABLE);

		if (!$table->hasColumn('node_rel_id')) {
			$table->addColumn('node_rel_id', Types::BIGINT, ['notnull' => false]);
		}
		if (!$table->hasColumn('settings')) {
			$table->addColumn('settings', Types::TEXT, ['notnull' => false]);
		}
		if (!$table->hasIndex('tables_ctx_page_node_rel')) {
			$table->addIndex(['node_rel_id'], 'tables_ctx_page_node_rel');
		}

		return $schema;
	}
}
