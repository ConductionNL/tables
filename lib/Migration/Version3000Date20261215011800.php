<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Migration;

use Closure;
use OCA\Tables\BackgroundJob\SearchIndexBackfillJob;
use OCP\BackgroundJob\IJobList;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\Attributes\AddIndex;
use OCP\Migration\Attributes\CreateTable;
use OCP\Migration\Attributes\IndexType;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;
use Override;

/**
 * Adds the search index of row cells. Existing tables are indexed by a background job, so the
 * upgrade does not wait for it; until then they are searched without the index.
 *
 * Development builds ran this step as Version2500Date20261104000000; it creates the tables and
 * indexes only when they are missing, so it changes nothing there. It queues the background
 * job there again, which skips the tables already in the index.
 */
#[CreateTable(table: 'tables_search_index',
	columns: ['id', 'table_id', 'row_id', 'column_id', 'token'],
	description: 'search index of row cells: one row per word prefix (token) of a cell',
	notes: ['existing tables are indexed by a background job'])
]
#[AddIndex(table: 'tables_search_index', type: IndexType::INDEX, description: 'table_id + token + row_id + column_id (tables_search_index_trc)')]
#[AddIndex(table: 'tables_search_index', type: IndexType::INDEX, description: 'row_id (tables_search_index_r)')]
#[AddIndex(table: 'tables_search_index', type: IndexType::INDEX, description: 'column_id (tables_search_index_c)')]
#[CreateTable(table: 'tables_search_indexed',
	columns: ['table_id'],
	description: 'tables whose rows are all in the search index')
]
class Version3000Date20261215011800 extends SimpleMigrationStep {
	private const INDEX_TABLE = 'tables_search_index';
	private const STATE_TABLE = 'tables_search_indexed';

	public function __construct(
		private readonly IJobList $jobList,
	) {
	}

	#[Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		if ($schema->hasTable(self::INDEX_TABLE)) {
			$table = $schema->getTable(self::INDEX_TABLE);
		} else {
			$table = $schema->createTable(self::INDEX_TABLE);
			$table->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true]);
			$table->addColumn('table_id', Types::INTEGER, ['notnull' => true]);
			$table->addColumn('row_id', Types::INTEGER, ['notnull' => true]);
			$table->addColumn('column_id', Types::INTEGER, ['notnull' => true]);
			$table->addColumn('token', Types::STRING, [
				'notnull' => true,
				// 20 characters of up to 4 bytes each: Oracle counts the length of a column in bytes
				'length' => 80,
				'comment' => 'Lower-cased, accent-folded word prefix of up to 20 characters',
			]);
			$table->setPrimaryKey(['id']);
		}
		// covers searches whichever side the planner starts from: a token's rows, or a row's token
		if (!$table->hasIndex('tables_search_index_trc')) {
			$table->addIndex(['table_id', 'token', 'row_id', 'column_id'], 'tables_search_index_trc');
		}
		if (!$table->hasIndex('tables_search_index_r')) {
			$table->addIndex(['row_id'], 'tables_search_index_r');
		}
		if (!$table->hasIndex('tables_search_index_c')) {
			$table->addIndex(['column_id'], 'tables_search_index_c');
		}

		if (!$schema->hasTable(self::STATE_TABLE)) {
			$table = $schema->createTable(self::STATE_TABLE);
			$table->addColumn('table_id', Types::INTEGER, [
				'notnull' => true,
				'comment' => 'A table whose rows are all in the search index',
			]);
			$table->setPrimaryKey(['table_id']);
		}

		return $schema;
	}

	#[Override]
	public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
		$this->jobList->add(SearchIndexBackfillJob::class);
	}
}
