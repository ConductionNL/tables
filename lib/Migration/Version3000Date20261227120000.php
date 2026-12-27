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
 * Gives a widget of a page a list of actions: a JSON list in a text column, NULL for
 * none, so existing widgets need no backfill. Nothing filters or sorts on it.
 */
#[AddColumn(table: 'tables_contexts_widget', name: 'actions', type: ColumnType::TEXT, description: 'actions of the widget as a JSON list, NULL for none')]
class Version3000Date20261227120000 extends SimpleMigrationStep {
	private const TABLE = 'tables_contexts_widget';
	private const COLUMN = 'actions';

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
		$table->addColumn(self::COLUMN, Types::TEXT, ['notnull' => false, 'default' => null]);
		return $schema;
	}
}
