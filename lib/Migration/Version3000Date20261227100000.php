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
 * Adds the slug a table has inside one application, so a manifest export names the table
 * as it was imported instead of deriving a slug from its title.
 *
 * Adds the column only when it is missing, so running it again changes nothing.
 */
#[AddColumn(table: 'tables_contexts_rel_context_node', name: 'slug', type: ColumnType::STRING, description: 'slug of the node inside the application, null until a manifest import sets it')]
class Version3000Date20261227100000 extends SimpleMigrationStep {
	private const TABLE = 'tables_contexts_rel_context_node';

	#[Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		if (!$schema->hasTable(self::TABLE)) {
			return null;
		}
		$table = $schema->getTable(self::TABLE);
		if ($table->hasColumn('slug')) {
			return null;
		}
		$table->addColumn('slug', Types::STRING, [
			'notnull' => false,
			'length' => 64,
			'default' => null,
		]);

		return $schema;
	}
}
