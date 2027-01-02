<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Migration;

use Doctrine\DBAL\Schema\Schema;
use OC\DB\SchemaWrapper;
use OCA\Tables\Db\ApplicationTables;
use OCA\Tables\Migration\Version3000Date20261230100000;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use PHPUnit\Framework\TestCase;

class Version3000Date20261230100000Test extends TestCase {

	/**
	 * @param array<string, bool> $existing table name => exists
	 * @return list<string> the statements the step ran
	 */
	private function statementsFor(array $existing, string $provider = 'mysql'): array {
		$statements = [];
		$connection = $this->createMock(IDBConnection::class);
		$connection->method('tableExists')->willReturnCallback(static fn (string $table): bool => $existing[$table] ?? false);
		$queryBuilder = $this->createMock(IQueryBuilder::class);
		$queryBuilder->method('getTableName')->willReturnCallback(static fn (string $table): string => '*PREFIX*' . $table);
		$connection->method('getDatabaseProvider')->willReturn($provider);
		$connection->method('getQueryBuilder')->willReturn($queryBuilder);
		$connection->method('executeStatement')->willReturnCallback(static function (string $sql) use (&$statements): int {
			$statements[] = $sql;
			return 0;
		});

		$step = new Version3000Date20261230100000($connection, $this->createMock(IConfig::class));
		$step->preSchemaChange($this->createMock(IOutput::class), static fn () => null, []);
		return $statements;
	}

	public function testRenamesTheSettingsTable(): void {
		$this->assertSame(
			['ALTER TABLE *PREFIX*tables_context_settings RENAME TO *PREFIX*tables_applications_settings'],
			$this->statementsFor(['tables_context_settings' => true]),
		);
	}

	public function testOnPostgreSqlTheIdSequenceIsRenamedWithTheTable(): void {
		$this->assertSame(
			[
				'ALTER TABLE *PREFIX*tables_context_settings RENAME TO *PREFIX*tables_applications_settings',
				'ALTER SEQUENCE IF EXISTS *PREFIX*tables_context_settings_id_seq RENAME TO *PREFIX*tables_applications_settings_id_seq',
			],
			$this->statementsFor(['tables_context_settings' => true], IDBConnection::PLATFORM_POSTGRES),
		);
	}

	public function testRunningItAgainChangesNothing(): void {
		$this->assertSame([], $this->statementsFor([ApplicationTables::SETTINGS => true], IDBConnection::PLATFORM_POSTGRES));
		$this->assertSame([], $this->statementsFor([ApplicationTables::SETTINGS => true]));
		$this->assertSame([], $this->statementsFor(['tables_context_settings' => true, ApplicationTables::SETTINGS => true]));
	}

	public function testNoTableNameContainsContext(): void {
		foreach ((new \ReflectionClass(ApplicationTables::class))->getConstants() as $name => $value) {
			if (is_string($value)) {
				$this->assertStringNotContainsString('context', $value, $name);
			}
		}
	}

	public function testChangeSchemaRenamesTheTableOfAReplayedSchema(): void {
		$doctrine = new Schema();
		$doctrine->createTable('oc_tables_context_settings')->addColumn('id', 'integer');
		$schema = $this->createMock(SchemaWrapper::class);
		$schema->method('getWrappedSchema')->willReturn($doctrine);
		$schema->method('hasTable')->willReturnCallback(static fn (string $name): bool => $doctrine->hasTable('oc_' . $name));
		$config = $this->createMock(IConfig::class);
		$config->method('getSystemValueString')->willReturn('oc_');

		$step = new Version3000Date20261230100000($this->createMock(IDBConnection::class), $config);

		$this->assertSame($schema, $step->changeSchema($this->createMock(IOutput::class), static fn () => $schema, []));
		$this->assertTrue($doctrine->hasTable('oc_tables_applications_settings'));
		$this->assertFalse($doctrine->hasTable('oc_tables_context_settings'));
	}
}
