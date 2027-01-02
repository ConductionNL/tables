<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Migration;

use OC\DB\SchemaWrapper;
use OCA\Tables\Migration\Version3000Date20261215012300;
use OCA\Tables\Tests\Unit\Database\DatabaseTestCase;
use OCP\DB\ISchemaWrapper;
use OCP\Migration\IOutput;

/**
 * The relation cell table gets a nullable position without a default, so that the column is
 * added without rewriting the cells of existing relations, which keep it null.
 */
class RelationTargetPositionMigrationTest extends DatabaseTestCase {
	public function testTheRelationCellTableHasANullablePositionWithoutDefault(): void {
		$table = $this->schema()->getTable('tables_row_cells_relation');

		$this->assertTrue($table->hasColumn('position'));
		$position = $table->getColumn('position');
		$this->assertFalse($position->getNotnull());
		$this->assertNull($position->getDefault());
	}

	public function testTheMigrationChangesNothingWhenThePositionExists(): void {
		$migration = new Version3000Date20261215012300();
		$schema = $this->schema();

		$this->assertSame($schema, $migration->changeSchema($this->createMock(IOutput::class), static fn (): ISchemaWrapper => $schema, []));
	}

	private function schema(): ISchemaWrapper {
		return new SchemaWrapper($this->getConnection());
	}
}
