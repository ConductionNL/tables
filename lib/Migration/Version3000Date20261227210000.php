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
 * How a table or view page lists its rows, as JSON text. Null is the view's own list, so
 * existing pages need no backfill and the column stays nullable.
 */
#[AddColumn(table: 'tables_applications_page', name: 'list_settings', type: ColumnType::TEXT, description: 'list settings of a table or view page, JSON; null for the view\'s own list')]
class Version3000Date20261227210000 extends SimpleMigrationStep {
	private const TABLE = 'tables_applications_page';

	#[Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		if (!$schema->hasTable(self::TABLE)) {
			return null;
		}
		$table = $schema->getTable(self::TABLE);
		if ($table->hasColumn('list_settings')) {
			return null;
		}
		$table->addColumn('list_settings', Types::TEXT, ['notnull' => false]);
		return $schema;
	}
}
