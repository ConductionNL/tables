<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\JsonSchema;

use OCA\Tables\Db\Column;
use OCA\Tables\Db\FormatMapper;
use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Formats\FormatPackReader;
use OCA\Tables\Formats\FormatRuleEvaluator;
use OCA\Tables\JsonSchema\TableSchemaExporter;
use OCA\Tables\JsonSchema\TableSchemaParser;
use OCA\Tables\Service\FormatService;
use OCP\IL10N;
use PHPUnit\Framework\TestCase;

/**
 * An array column is a JSON Schema array whose items describe one element as a column of the
 * element type, so an export imports back as the same array column.
 */
class TableSchemaArrayColumnTest extends TestCase {
	private TableSchemaExporter $exporter;
	private TableSchemaParser $parser;

	protected function setUp(): void {
		$this->exporter = new TableSchemaExporter($this->createMock(FormatService::class));
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(static fn (string $text, array $parameters = []): string => vsprintf($text, $parameters));
		$this->parser = new TableSchemaParser(new FormatPackReader(new FormatRuleEvaluator(), $this->createMock(FormatMapper::class), $l10n), $l10n);
	}

	private function arrayColumn(int $id, string $technicalName, string $subtype, array $customSettings = []): Column {
		$column = new Column();
		$column->setId($id);
		$column->setTitle(ucfirst($technicalName));
		$column->setTechnicalName($technicalName);
		$column->setType(Column::TYPE_ARRAY);
		$column->setSubtype($subtype);
		$column->setCustomSettings(json_encode($customSettings));
		return $column;
	}

	/**
	 * @return array<string, array<string, mixed>> the exported properties, by name
	 */
	private function export(Column ...$columns): array {
		$schema = $this->exporter->export(SchemaFixtures::table(), $columns, SchemaFixtures::SCHEMA_URL);
		return json_decode(json_encode($schema['properties']), true);
	}

	public function testAnArrayOfTextExportsItsElementsAsItems(): void {
		$emails = $this->arrayColumn(1, 'emails', 'text-line', [Column::ARRAY_MAX_ITEMS => 5]);
		$emails->setFormat('email');
		$emails->setTextMaxLength(80);

		$property = $this->export($emails)['emails'];

		$this->assertSame(['array', 'null'], $property['type'], 'not mandatory');
		$this->assertSame(5, $property['maxItems']);
		$this->assertSame(['type' => 'string', 'maxLength' => 80, 'format' => 'email', 'x-tables-format' => 'email', 'x-tables-broken' => true], $property['items']);
		$this->assertSame([Column::TYPE_ARRAY, 'text-line'], [$property['x-tables-type'], $property['x-tables-subtype']]);
		$this->assertSame([Column::ARRAY_MAX_ITEMS => 5], $property['x-tables-custom-settings']);
	}

	public function testAnArrayOfNumbersAndOfDatesExportTheirElementType(): void {
		$scores = $this->arrayColumn(1, 'scores', 'number');
		$scores->setNumberDecimals(1);
		$scores->setNumberMin(0.5);
		$scores->setNumberMax(9.5);

		$properties = $this->export($scores, $this->arrayColumn(2, 'days', 'datetime-date'));

		$this->assertSame(['type' => 'number', 'minimum' => 0.5, 'maximum' => 9.5, 'x-tables-decimals' => 1], $properties['scores']['items']);
		$this->assertSame(Column::ARRAY_DEFAULT_MAX_ITEMS, $properties['scores']['maxItems']);
		$this->assertSame(['type' => 'string', 'format' => 'date'], $properties['days']['items']);
	}

	public function testAnExportImportsBackAsTheSameArrayColumns(): void {
		$emails = $this->arrayColumn(1, 'emails', 'text-line', [Column::ARRAY_MAX_ITEMS => 5]);
		$emails->setFormat('email');
		$emails->setTextMaxLength(80);
		$scores = $this->arrayColumn(2, 'scores', 'number');
		$scores->setNumberDecimals(1);
		$scores->setNumberMin(0.5);
		$scores->setNumberMax(9.5);

		$parsed = $this->parser->parse(['type' => 'object', 'properties' => $this->export($emails, $scores, $this->arrayColumn(3, 'times', 'datetime-time'))]);

		$columns = array_column($parsed->columns, null, 'technicalName');
		$this->assertSame([Column::TYPE_ARRAY, 'text-line', 'email', 80], [$columns['emails']['type'], $columns['emails']['subtype'], $columns['emails']['format'], $columns['emails']['textMaxLength']]);
		$this->assertSame([Column::ARRAY_MAX_ITEMS => 5], $columns['emails']['customSettings']);
		$this->assertSame([Column::TYPE_ARRAY, 'number', 1, 0.5, 9.5], [$columns['scores']['type'], $columns['scores']['subtype'], $columns['scores']['numberDecimals'], $columns['scores']['numberMin'], $columns['scores']['numberMax']]);
		$this->assertSame([Column::TYPE_ARRAY, 'datetime-time'], [$columns['times']['type'], $columns['times']['subtype']]);
	}

	public function testMaxItemsLimitsTheElementsWithoutCustomSettings(): void {
		$parsed = $this->parser->parse(['type' => 'object', 'properties' => [
			'tags' => ['type' => 'array', 'items' => ['type' => 'string'], 'maxItems' => 3, 'x-tables-type' => 'array', 'x-tables-subtype' => 'text-line'],
		]]);

		$this->assertSame([Column::ARRAY_MAX_ITEMS => 3], $parsed->columns[0]['customSettings']);
	}

	public function testTheFormatDefinitionOfTheElementsIsRead(): void {
		$definition = ['technicalName' => 'xx.code', 'label' => 'Code', 'type' => 'text', 'version' => '1.0.0', 'example' => '1234', 'rule' => ['match' => [['var' => 'value'], '^[0-9]+$']]];

		$parsed = $this->parser->parse(['type' => 'object', 'properties' => [
			'codes' => ['type' => 'array', 'items' => ['type' => 'string', 'x-tables-format' => 'xx.code', 'x-tables-format-definition' => $definition], 'x-tables-type' => 'array', 'x-tables-subtype' => 'text-line'],
		]]);

		$this->assertSame('xx.code', $parsed->columns[0]['format']);
		$this->assertSame(['xx.code'], array_keys($parsed->formatDefinitions));
	}

	/**
	 * @return array<string, array{array<string, mixed>, string}>
	 */
	public static function refusedArrays(): array {
		return [
			'an unknown element type' => [['type' => 'array', 'x-tables-type' => 'array', 'x-tables-subtype' => 'selection'], 'The property codes has the subtype selection, which columns of type array do not have.'],
			'a format on dates' => [['type' => 'array', 'items' => ['type' => 'string', 'x-tables-format' => 'email'], 'x-tables-type' => 'array', 'x-tables-subtype' => 'datetime-date'], 'The property codes has a format, which only text line and plain number columns and arrays of them can have.'],
			'items that are no schema' => [['type' => 'array', 'items' => 'string', 'x-tables-type' => 'array', 'x-tables-subtype' => 'text-line'], 'The items of the property codes are not the schema of one element.'],
			'items as a tuple' => [['type' => 'array', 'items' => [['type' => 'string']], 'x-tables-type' => 'array', 'x-tables-subtype' => 'text-line'], 'The items of the property codes are not the schema of one element.'],
			'a maxItems that is no whole number' => [['type' => 'array', 'items' => ['type' => 'string'], 'maxItems' => '5', 'x-tables-type' => 'array', 'x-tables-subtype' => 'text-line'], 'The property codes has a maxItems that is not a whole number.'],
			'more elements than an array can hold' => [['type' => 'array', 'items' => ['type' => 'string'], 'maxItems' => 5000, 'x-tables-type' => 'array', 'x-tables-subtype' => 'text-line'], 'The property codes can hold from 1 to 1000 elements.'],
			'no elements' => [['type' => 'array', 'items' => ['type' => 'string'], 'maxItems' => 0, 'x-tables-type' => 'array', 'x-tables-subtype' => 'text-line'], 'The property codes can hold from 1 to 1000 elements.'],
			'a limit in the custom settings above the most' => [['type' => 'array', 'items' => ['type' => 'number'], 'x-tables-custom-settings' => [Column::ARRAY_MAX_ITEMS => 1001], 'x-tables-type' => 'array', 'x-tables-subtype' => 'number'], 'The property codes can hold from 1 to 1000 elements.'],
			'a default of the elements' => [['type' => 'array', 'items' => ['type' => 'string', 'default' => 'x'], 'x-tables-type' => 'array', 'x-tables-subtype' => 'text-line'], 'The property codes is an array, whose elements have no default.'],
			'a number default of the elements' => [['type' => 'array', 'items' => ['type' => 'number', 'default' => 3], 'x-tables-type' => 'array', 'x-tables-subtype' => 'number'], 'The property codes is an array, whose elements have no default.'],
		];
	}

	/**
	 * @dataProvider refusedArrays
	 * @param array<string, mixed> $property
	 */
	public function testAnArrayTheColumnCannotHoldIsRefused(array $property, string $message): void {
		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage($message);

		$this->parser->parse(['type' => 'object', 'properties' => ['codes' => $property]]);
	}
}
