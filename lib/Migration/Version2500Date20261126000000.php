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
 * Gives the cells of the relation table a position, which orders the targets of a relation
 * that holds several. The column is nullable without a default, so that adding it does not
 * rewrite the existing rows; cells of relations with one target keep it null.
 */
class Version2500Date20261126000000 extends SimpleMigrationStep {
	private const TABLE = 'tables_row_cells_relation';
	private const COLUMN = 'position';

	#[Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		if (!$schema->hasTable(self::TABLE)) {
			return null;
		}
		$table = $schema->getTable(self::TABLE);
		if ($table->hasColumn(self::COLUMN)) {
			return null;
		}
		$table->addColumn(self::COLUMN, Types::INTEGER, [
			'notnull' => false,
			'default' => null,
			'comment' => 'Position of the target in a relation with several targets, null for other relations',
		]);
		return $schema;
	}
}
