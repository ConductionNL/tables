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
 * Lets a widget of a page be limited to groups: a JSON list of group ids in a text column, NULL
 * for everyone, so existing widgets need no backfill.
 */
#[AddColumn(table: 'tables_applications_widget', name: 'visible_groups', type: ColumnType::TEXT, description: 'groups that see the widget as a JSON list, NULL for everyone')]
class Version3000Date20261219020000 extends SimpleMigrationStep {
	private const TABLE = 'tables_applications_widget';
	private const COLUMN = 'visible_groups';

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
