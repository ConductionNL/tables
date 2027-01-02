<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Migration;

use OCP\DB\ISchemaWrapper;
use OCP\IDBConnection;
use OCP\Migration\IOutput;

/**
 * Renames database tables in a migration while keeping their rows, ids and indexes.
 *
 * Nextcloud's schema migrations cannot rename a table: a changed name becomes a drop and a
 * create. So the rename runs as SQL before the schema change, and is repeated on the schema a
 * migration is given, for callers that build the expected schema by replaying migrations
 * (occ db:schema:check). A table that is already renamed, or that does not exist, is skipped.
 */
final class TableRenames {
	private function __construct() {
	}

	/**
	 * Renames each table with one ALTER TABLE statement.
	 *
	 * @param array<string, string> $renames new name by old name, without the table prefix
	 */
	public static function inDatabase(IDBConnection $connection, IOutput $output, array $renames): void {
		foreach ($renames as $oldName => $newName) {
			if (!$connection->tableExists($oldName)) {
				continue;
			}
			if ($connection->tableExists($newName)) {
				$output->warning(sprintf('Both %s and %s exist; %s is left as it is.', $oldName, $newName, $oldName));
				continue;
			}
			$connection->executeStatement(sprintf(
				'ALTER TABLE %s RENAME TO %s',
				$connection->getQueryBuilder()->getTableName($oldName),
				$connection->getQueryBuilder()->getTableName($newName),
			));
			self::renameSequence($connection, $oldName, $newName);
			$output->info(sprintf('Renamed %s to %s.', $oldName, $newName));
		}
	}

	/**
	 * On PostgreSQL a table keeps the sequence of its id column under the old name; renames it to match.
	 */
	private static function renameSequence(IDBConnection $connection, string $oldName, string $newName): void {
		if ($connection->getDatabaseProvider() !== IDBConnection::PLATFORM_POSTGRES) {
			return;
		}
		$connection->executeStatement(sprintf(
			'ALTER SEQUENCE IF EXISTS %s_id_seq RENAME TO %s_id_seq',
			$connection->getQueryBuilder()->getTableName($oldName),
			$connection->getQueryBuilder()->getTableName($newName),
		));
	}

	/**
	 * Renames the tables in a replayed schema; returns whether it changed.
	 *
	 * @param array<string, string> $renames new name by old name, without the table prefix
	 */
	public static function inSchema(ISchemaWrapper $schema, string $prefix, array $renames): bool {
		if (!method_exists($schema, 'getWrappedSchema')) {
			return false;
		}
		$changed = false;
		foreach ($renames as $oldName => $newName) {
			if ($schema->hasTable($oldName) && !$schema->hasTable($newName)) {
				$schema->getWrappedSchema()->renameTable($prefix . $oldName, $prefix . $newName);
				$changed = true;
			}
		}
		return $changed;
	}
}
