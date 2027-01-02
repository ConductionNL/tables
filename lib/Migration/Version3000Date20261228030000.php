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
 * Adds the style of a widget: its background and border as theme colour names, stored as JSON.
 */
#[AddColumn(table: 'tables_applications_widget', name: 'style', type: ColumnType::TEXT, description: 'background and border of the widget, as theme colour names')]
class Version3000Date20261228030000 extends SimpleMigrationStep {
	#[Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		if (!$schema->hasTable('tables_applications_widget')) {
			return null;
		}
		$table = $schema->getTable('tables_applications_widget');
		if ($table->hasColumn('style')) {
			return null;
		}
		$table->addColumn('style', Types::TEXT, ['notnull' => false]);
		return $schema;
	}
}
