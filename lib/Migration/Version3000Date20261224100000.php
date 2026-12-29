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
 * Lets a page hold a form: its steps and columns as JSON text. Other pages leave it
 * empty, so the column stays nullable and existing pages need no backfill.
 */
#[AddColumn(table: 'tables_applications_page', name: 'form_config', type: ColumnType::TEXT, description: 'steps and columns of a form page, as JSON')]
class Version3000Date20261224100000 extends SimpleMigrationStep {
	private const TABLE = 'tables_applications_page';

	#[Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		if (!$schema->hasTable(self::TABLE)) {
			return null;
		}
		$table = $schema->getTable(self::TABLE);
		if ($table->hasColumn('form_config')) {
			return null;
		}
		$table->addColumn('form_config', Types::TEXT, ['notnull' => false, 'default' => null]);
		return $schema;
	}
}
