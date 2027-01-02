<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Migration;

use OC\DB\SchemaWrapper;
use OCA\Tables\Migration\Version3000Date20261215012100;
use OCA\Tables\Tests\Unit\Database\DatabaseTestCase;
use OCP\DB\ISchemaWrapper;
use OCP\Migration\IOutput;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The text, number and datetime cell tables get a nullable position without a default, so
 * that the column is added without rewriting the rows; the selection and usergroup cell
 * tables get none.
 */
class ArrayElementPositionMigrationTest extends DatabaseTestCase {
	/**
	 * @return array<string, array{string}>
	 */
	public static function positionedTablesProvider(): array {
		return [
			'text' => ['tables_row_cells_text'],
			'number' => ['tables_row_cells_number'],
			'datetime' => ['tables_row_cells_datetime'],
		];
	}

	#[DataProvider('positionedTablesProvider')]
	public function testTheCellTableHasANullablePositionWithoutDefault(string $tableName): void {
		$table = $this->schema()->getTable($tableName);

		$this->assertTrue($table->hasColumn('position'));
		$position = $table->getColumn('position');
		$this->assertFalse($position->getNotnull());
		$this->assertNull($position->getDefault());
	}

	public function testOtherCellTablesHaveNoPosition(): void {
		foreach (['tables_row_cells_selection', 'tables_row_cells_usergroup'] as $tableName) {
			$this->assertFalse($this->schema()->getTable($tableName)->hasColumn('position'), $tableName);
		}
	}

	public function testTheMigrationChangesNothingWhenThePositionExists(): void {
		$migration = new Version3000Date20261215012100();
		$schema = $this->schema();

		$this->assertSame($schema, $migration->changeSchema($this->createMock(IOutput::class), static fn (): ISchemaWrapper => $schema, []));
	}

	private function schema(): ISchemaWrapper {
		return new SchemaWrapper($this->getConnection());
	}
}
