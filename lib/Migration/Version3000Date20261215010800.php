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
use OCP\Migration\Attributes\ColumnType;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;
use Override;

/**
 * Lets text line and plain number columns name the format their values are checked against.
 *
 * Development builds ran this step as Version2500Date20261020000001; it adds
 * the column only when it is missing, so it does nothing there.
 */
#[AddColumn(table: 'tables_columns', name: 'format', type: ColumnType::STRING, description: 'technical name of the format in tables_formats the values are checked against, empty for none')]
class Version3000Date20261215010800 extends SimpleMigrationStep {
	private const TABLE = 'tables_columns';
	private const COLUMN = 'format';

	#[Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$table = $schema->getTable(self::TABLE);
		if ($table->hasColumn(self::COLUMN)) {
			return $schema;
		}

		$table->addColumn(self::COLUMN, Types::STRING, [
			'notnull' => false,
			'default' => null,
			'length' => 64,
			'comment' => 'Technical name of the format in tables_formats',
		]);

		return $schema;
	}
}
