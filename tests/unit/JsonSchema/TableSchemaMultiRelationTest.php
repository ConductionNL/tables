<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\JsonSchema;

use OCA\Tables\Db\Column;
use OCA\Tables\Db\FormatMapper;
use OCA\Tables\Formats\FormatPackReader;
use OCA\Tables\Formats\FormatRuleEvaluator;
use OCA\Tables\JsonSchema\TableSchemaExporter;
use OCA\Tables\JsonSchema\TableSchemaParser;
use OCA\Tables\Service\FormatService;
use OCP\IL10N;
use PHPUnit\Framework\TestCase;

/**
 * A relation with several targets is a list of unique row ids in JSON Schema, a relation with one
 * target a row id, as the object shape reads and writes them; the import takes the number of targets from that, so an export imports back as
 * it was and an export made before relations could hold several targets imports as one target.
 */
class TableSchemaMultiRelationTest extends TestCase {
	private const EXPORT_FILE = __DIR__ . '/../../formats/table-schema-export.json';
	private const TARGET = [
		'type' => 'table',
		'uuid' => '0192a6e4-0000-7000-8000-000000000003',
		'labelColumn' => ['uuid' => '0192a6e4-0000-7000-8000-000000000012', 'technicalName' => 'full_name'],
	];

	private TableSchemaExporter $exporter;
	private TableSchemaParser $parser;

	protected function setUp(): void {
		$this->exporter = new TableSchemaExporter($this->createMock(FormatService::class));
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(static fn (string $text, array $parameters = []): string => vsprintf($text, $parameters));
		$this->parser = new TableSchemaParser(new FormatPackReader(new FormatRuleEvaluator(), $this->createMock(FormatMapper::class), $l10n), $l10n);
	}

	private function relation(int $id, string $technicalName, bool $multiple): Column {
		$column = new Column();
		$column->setId($id);
		$column->setTitle(ucfirst($technicalName));
		$column->setTechnicalName($technicalName);
		$column->setType(Column::TYPE_RELATION);
		$column->setSubtype('');
		$settings = ['relationType' => 'table', 'targetId' => 3, 'labelColumn' => 12, 'targetSetBy' => 'alice', 'width' => 200];
		$column->setCustomSettings(json_encode($settings + ($multiple ? [Column::RELATION_MULTIPLE_ITEMS => true] : [])));
		return $column;
	}

	/**
	 * @return array<string, array<string, mixed>> the exported properties, by name
	 */
	private function export(Column ...$columns): array {
		$targets = [];
		foreach ($columns as $column) {
			$targets[$column->getId()] = self::TARGET;
		}
		$schema = $this->exporter->export(SchemaFixtures::table(), $columns, SchemaFixtures::SCHEMA_URL, $targets);
		return json_decode(json_encode($schema['properties']), true);
	}

	public function testSeveralTargetsExportAsAListOfUniqueRowIds(): void {
		$parents = $this->export($this->relation(1, 'parents', true))['parents'];

		$this->assertSame(['array', 'null'], $parents['type'], 'not mandatory');
		$this->assertSame(['type' => 'integer'], $parents['items']);
		$this->assertTrue($parents['uniqueItems']);
		$this->assertSame(Column::ARRAY_DEFAULT_MAX_ITEMS, $parents['maxItems']);
		$this->assertSame(self::TARGET, $parents['x-tables-relation-target']);
		$this->assertSame(['width' => 200, Column::RELATION_MULTIPLE_ITEMS => true, Column::RELATION_ON_DELETE => 'unlink', Column::RELATION_ON_TARGET_DELETE => 'unlink'], $parents['x-tables-custom-settings']);
	}

	public function testOneTargetExportsAsARowId(): void {
		$owner = $this->export($this->relation(1, 'owner', false))['owner'];

		$this->assertSame(['integer', 'null'], $owner['type']);
		$this->assertArrayNotHasKey('format', $owner);
		$this->assertArrayNotHasKey('items', $owner);
		$this->assertSame(['width' => 200, Column::RELATION_ON_DELETE => 'unlink', Column::RELATION_ON_TARGET_DELETE => 'unlink'], $owner['x-tables-custom-settings']);
	}

	public function testAnExportImportsBackWithTheNumberOfTargetsAndTheirTarget(): void {
		$properties = $this->export($this->relation(1, 'parents', true), $this->relation(2, 'owner', false));

		$parsed = $this->parser->parse(['type' => 'object', 'properties' => $properties]);

		$columns = array_column($parsed->columns, null, 'technicalName');
		$this->assertSame(['width' => 200, Column::RELATION_ON_DELETE => 'unlink', Column::RELATION_ON_TARGET_DELETE => 'unlink', Column::RELATION_MULTIPLE_ITEMS => true, 'relationTarget' => self::TARGET], $columns['parents']['customSettings']);
		$this->assertSame(['width' => 200, Column::RELATION_ON_DELETE => 'unlink', Column::RELATION_ON_TARGET_DELETE => 'unlink', 'relationTarget' => self::TARGET], $columns['owner']['customSettings']);
		$this->assertSame([Column::TYPE_RELATION, Column::TYPE_RELATION], [$columns['parents']['type'], $columns['owner']['type']]);
	}

	public function testAnExportFromBeforeSeveralTargetsImportsAsOneTarget(): void {
		$parsed = $this->parser->parse(json_decode((string)file_get_contents(self::EXPORT_FILE), true, flags: JSON_THROW_ON_ERROR));

		$contact = array_column($parsed->columns, null, 'technicalName')['contact'];
		$this->assertArrayNotHasKey(Column::RELATION_MULTIPLE_ITEMS, $contact['customSettings']);
	}

	public function testTheJsonTypeDecidesOverTheCustomSettings(): void {
		$parsed = $this->parser->parse(['type' => 'object', 'properties' => [
			'owner' => ['type' => 'integer', 'x-tables-type' => 'relation', 'x-tables-custom-settings' => [Column::RELATION_MULTIPLE_ITEMS => true]],
			'parents' => ['type' => ['array', 'null'], 'items' => ['type' => 'integer'], 'x-tables-type' => 'relation'],
		]]);

		// without x-tables-relation-target the schema states no target, so an import keeps the one a column has
		$this->assertSame([], $parsed->columns[0]['customSettings']);
		$this->assertSame([Column::RELATION_MULTIPLE_ITEMS => true], $parsed->columns[1]['customSettings']);
	}

	public function testATargetReferenceMakesARelationInASchemaWithoutTablesTypes(): void {
		$parsed = $this->parser->parse(['type' => 'object', 'properties' => [
			'owner' => ['type' => 'integer', 'x-tables-relation-target' => self::TARGET],
			'parents' => ['type' => 'array', 'items' => ['type' => 'integer'], 'x-tables-relation-target' => self::TARGET],
		]]);

		$this->assertSame([Column::TYPE_RELATION, ''], [$parsed->columns[0]['type'], $parsed->columns[0]['subtype']]);
		$this->assertSame(['relationTarget' => self::TARGET], $parsed->columns[0]['customSettings']);
		$this->assertSame(Column::TYPE_RELATION, $parsed->columns[1]['type']);
		$this->assertSame([Column::RELATION_MULTIPLE_ITEMS => true, 'relationTarget' => self::TARGET], $parsed->columns[1]['customSettings']);
	}

	public function testATargetReferenceOnTextIsNoRelation(): void {
		$parsed = $this->parser->parse(['type' => 'object', 'properties' => [
			'owner' => ['type' => 'string', 'x-tables-relation-target' => self::TARGET],
		]]);

		$this->assertSame(Column::TYPE_TEXT, $parsed->columns[0]['type']);
	}
}
