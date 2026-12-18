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
 * Page settings: the settings of a page type other than a grid page (a links page's
 * cards, a files page's folder), as JSON in a nullable text column.
 */
#[AddColumn(table: 'tables_contexts_page', name: 'settings', type: ColumnType::TEXT, description: 'JSON settings of the page type, null for grid and start pages')]
class Version3000Date20261218094000 extends SimpleMigrationStep {
	#[Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		if (!$schema->hasTable('tables_contexts_page')) {
			return null;
		}
		$table = $schema->getTable('tables_contexts_page');
		if ($table->hasColumn('settings')) {
			return null;
		}
		// nullable and without a default: Oracle stores an empty string as null
		$table->addColumn('settings', Types::TEXT, ['notnull' => false]);
		return $schema;
	}
}
