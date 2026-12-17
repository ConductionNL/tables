<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\JsonSchema;

use OCA\Tables\Db\RowSleeveMapper;
use OCA\Tables\Helper\InstanceTimezone;
use OCA\Tables\Service\RowObjectSerializer;
use OCP\IConfig;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * The rows of the fixture table as the object shape returns them are the file
 * tests/frontend/tableSchema.test.mjs validates against the exported schema of that table, so the
 * schema and the object shape cannot drift apart unnoticed.
 */
class TableSchemaRowsTest extends TestCase {
	private const ROWS_FILE = __DIR__ . '/../../formats/table-schema-rows.json';

	/**
	 * @return list<array<string, mixed>>
	 */
	protected function serializedRows(): array {
		$config = $this->createMock(IConfig::class);
		$config->method('getSystemValueString')->willReturn('Europe/Amsterdam');
		$rowSleeveMapper = $this->createMock(RowSleeveMapper::class);
		$rowSleeveMapper->method('findExistingIds')->willReturn([5 => true]);
		$serializer = new RowObjectSerializer($rowSleeveMapper, new InstanceTimezone($config), $this->createMock(LoggerInterface::class));
		return json_decode(json_encode($serializer->serializeAll(SchemaFixtures::rows()), JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);
	}

	public function testSerializesTheFixtureRowsAsCommitted(): void {
		$committed = json_decode((string)file_get_contents(self::ROWS_FILE), true, flags: JSON_THROW_ON_ERROR);

		$this->assertSame($committed, $this->serializedRows(), 'Update tests/formats/table-schema-rows.json when the object shape changes on purpose.');
	}

	public function testEveryRowHasItsMetadataAndAPropertyPerColumn(): void {
		foreach ($this->serializedRows() as $row) {
			$this->assertSame(['@self', ...array_map(static fn ($column): string => (string)$column->getTechnicalName(), SchemaFixtures::columns())], array_keys($row));
		}
	}
}
