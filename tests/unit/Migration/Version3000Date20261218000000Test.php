<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Migration;

use OCA\Tables\Db\ApplicationTables;
use OCA\Tables\Migration\Version3000Date20261218000000;
use Doctrine\DBAL\Schema\Schema;
use OC\DB\SchemaWrapper;
use OCP\DB\ISchemaWrapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use PHPUnit\Framework\TestCase;

class Version3000Date20261218000000Test extends TestCase {

	/**
	 * @param array<string, bool> $existing table name => exists
	 * @return list<string> the statements the step ran
	 */
	private function statementsFor(array $existing): array {
		$statements = [];
		$connection = $this->createMock(IDBConnection::class);
		$connection->method('tableExists')->willReturnCallback(static fn (string $table): bool => $existing[$table] ?? false);
		$queryBuilder = $this->createMock(IQueryBuilder::class);
		$queryBuilder->method('getTableName')->willReturnCallback(static fn (string $table): string => '*PREFIX*' . $table);
		$connection->method('getQueryBuilder')->willReturn($queryBuilder);
		$connection->method('executeStatement')->willReturnCallback(static function (string $sql) use (&$statements): int {
			$statements[] = $sql;
			return 0;
		});

		$step = new Version3000Date20261218000000($connection, $this->createMock(IConfig::class));
		$step->preSchemaChange($this->createMock(IOutput::class), static fn () => null, []);
		return $statements;
	}

	public function testRenamesEveryOldTableInItsOwnStatement(): void {
		$statements = $this->statementsFor(array_fill_keys(array_keys(ApplicationTables::RENAMED_FROM), true));

		$this->assertCount(7, $statements);
		$this->assertContains('ALTER TABLE *PREFIX*tables_contexts_context RENAME TO *PREFIX*tables_applications_application', $statements);
		$this->assertContains('ALTER TABLE *PREFIX*tables_contexts_rel_context_node RENAME TO *PREFIX*tables_applications_rel_application_node', $statements);
	}

	public function testSkipsTablesAlreadyRenamed(): void {
		$this->assertSame([], $this->statementsFor(array_fill_keys(array_values(ApplicationTables::RENAMED_FROM), true)));
	}

	public function testLeavesAnOldTableWhenTheNewOneAlreadyExists(): void {
		$statements = $this->statementsFor([
			'tables_contexts_page' => true,
			ApplicationTables::PAGE => true,
			'tables_contexts_widget' => true,
		]);

		$this->assertSame(['ALTER TABLE *PREFIX*tables_contexts_widget RENAME TO *PREFIX*tables_applications_widget'], $statements);
	}

	public function testNewNamesFitTheLengthNextcloudAllows(): void {
		foreach (ApplicationTables::RENAMED_FROM as $newName) {
			// 63 characters including a prefix of up to 10 (oc_ is 3)
			$this->assertLessThanOrEqual(53, strlen($newName), $newName);
		}
	}

	public function testChangeSchemaRenamesTheOldTablesOfAReplayedSchema(): void {
		$doctrine = new Schema();
		$doctrine->createTable('oc_tables_contexts_context')->addColumn('id', 'integer');
		$doctrine->createTable('oc_tables_applications_page')->addColumn('id', 'integer');
		$schema = $this->createMock(SchemaWrapper::class);
		$schema->method('getWrappedSchema')->willReturn($doctrine);
		$schema->method('hasTable')->willReturnCallback(static fn (string $name): bool => $doctrine->hasTable('oc_' . $name));
		$config = $this->createMock(IConfig::class);
		$config->method('getSystemValueString')->with('dbtableprefix', 'oc_')->willReturn('oc_');

		$step = new Version3000Date20261218000000($this->createMock(IDBConnection::class), $config);
		$result = $step->changeSchema($this->createMock(IOutput::class), static fn () => $schema, []);

		$this->assertSame($schema, $result);
		$this->assertTrue($doctrine->hasTable('oc_tables_applications_application'));
		$this->assertFalse($doctrine->hasTable('oc_tables_contexts_context'));
		$this->assertTrue($doctrine->hasTable('oc_tables_applications_page'));
	}

	public function testChangeSchemaChangesNothingOnALiveSchema(): void {
		$schema = $this->createMock(ISchemaWrapper::class);
		$step = new Version3000Date20261218000000($this->createMock(IDBConnection::class), $this->createMock(IConfig::class));

		$this->assertNull($step->changeSchema($this->createMock(IOutput::class), static fn () => $schema, []));
	}
}
