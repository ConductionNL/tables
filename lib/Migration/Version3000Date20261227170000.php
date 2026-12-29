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

#[AddColumn(table: 'tables_applications_page', name: 'sidebar', type: ColumnType::TEXT, description: 'the sidebar tabs of a detail page as JSON')]
class Version3000Date20261227170000 extends SimpleMigrationStep {
	private const TABLE = 'tables_applications_page';

	#[Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$table = $schema->getTable(self::TABLE);
		if ($table->hasColumn('sidebar')) {
			return null;
		}
		$table->addColumn('sidebar', Types::TEXT, ['notnull' => false]);
		return $schema;
	}
}
