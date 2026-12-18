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
 * Adds the links between a Tables object and another object, found from both ends.
 *
 * Creates the table and its indexes only when they are missing, so running it again changes nothing.
 */
#[CreateTable(table: 'tables_links',
	columns: ['id', 'source_type', 'source_id', 'source_hash', 'target_type', 'target_id', 'target_hash', 'link_type', 'note', 'summary', 'created_by', 'created_at'],
	description: 'links between a row, table or application and another object')
]
#[AddIndex(table: 'tables_links', type: IndexType::UNIQUE, description: 'source_hash + target_hash + link_type (tables_links_edge)')]
#[AddIndex(table: 'tables_links', type: IndexType::INDEX, description: 'target_hash (tables_links_target)')]
class Version3000Date20261218090000 extends SimpleMigrationStep {
	private const TABLE = 'tables_links';

	#[Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		if ($schema->hasTable(self::TABLE)) {
			$table = $schema->getTable(self::TABLE);
		} else {
			$table = $schema->createTable(self::TABLE);
			$table->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true]);
			foreach (['source', 'target'] as $end) {
				$table->addColumn($end . '_type', Types::STRING, ['notnull' => true, 'length' => 64]);
				// a mail's Message-ID can be long, so the id is text and lookups use its hash
				$table->addColumn($end . '_id', Types::TEXT, ['notnull' => true]);
				$table->addColumn($end . '_hash', Types::STRING, [
					'notnull' => true,
					'length' => 40,
					'comment' => 'sha1 of the object type and id',
				]);
			}
			$table->addColumn('link_type', Types::STRING, ['notnull' => true, 'length' => 32]);
			$table->addColumn('note', Types::TEXT, ['notnull' => false]);
			$table->addColumn('summary', Types::TEXT, [
				'notnull' => false,
				'comment' => 'JSON: the title fields of the target, copied when the link is made',
			]);
			$table->addColumn('created_by', Types::STRING, ['notnull' => true, 'length' => 64]);
			$table->addColumn('created_at', Types::DATETIME, ['notnull' => true]);
			$table->setPrimaryKey(['id']);
		}
		// also serves the lookups from the source end
		if (!$table->hasIndex('tables_links_edge')) {
			$table->addUniqueIndex(['source_hash', 'target_hash', 'link_type'], 'tables_links_edge');
		}
		if (!$table->hasIndex('tables_links_target')) {
			$table->addIndex(['target_hash'], 'tables_links_target');
		}

		return $schema;
	}
}
