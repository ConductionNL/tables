<?php

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Service\ColumnTypes;

use OCA\Tables\Db\Column;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class JsonSchemaCheckTest extends TestCase {

	private JsonSchemaCheck $check;

	public function setUp(): void {
		$this->check = new JsonSchemaCheck();
	}

	private function columnWithSchema(array $schema): Column {
		$column = new Column();
		$column->setCustomSettings(json_encode([JsonSchemaCheck::SETTINGS_KEY => $schema]));
		return $column;
	}

	public function testAnObjectSchemaIsUsable(): void {
		self::assertNull($this->check->fragmentProblem(['type' => 'object', 'required' => ['a']]));
		self::assertNull($this->check->fragmentProblem([]));
	}

	public function testAListOrAScalarIsNotASchema(): void {
		self::assertSame('must be a JSON object', $this->check->fragmentProblem(['a', 'b']));
		self::assertSame('must be a JSON object', $this->check->fragmentProblem('object'));
	}

	public function testASchemaWithAWrongKeywordValueIsRefused(): void {
		self::assertNotNull($this->check->fragmentProblem(['type' => 'nonsense']));
		self::assertNotNull($this->check->fragmentProblem(['minLength' => 'three']));
	}

	public function testASchemaOverTheLimitIsRefused(): void {
		$problem = $this->check->fragmentProblem(['description' => str_repeat('x', JsonSchemaCheck::MAX_BYTES)]);
		self::assertSame('holds more than ' . JsonSchemaCheck::MAX_BYTES . ' bytes', $problem);
	}

	public function testAMatchingValuePasses(): void {
		$column = $this->columnWithSchema(['type' => 'object', 'required' => ['a'], 'properties' => ['a' => ['type' => 'integer']]]);
		self::assertNull($this->check->valueProblem('{"a":1,"b":[true]}', $column));
	}

	public function testAMissingRequiredKeyNamesTheProblem(): void {
		$column = $this->columnWithSchema(['type' => 'object', 'required' => ['a']]);
		$problem = $this->check->valueProblem('{"b":1}', $column);
		self::assertNotNull($problem);
		self::assertStringStartsWith('/: ', $problem);
		self::assertStringContainsString('a', $problem);
	}

	public function testAWrongNestedTypeNamesItsPath(): void {
		$column = $this->columnWithSchema(['type' => 'object', 'properties' => ['a' => ['type' => 'integer']]]);
		$problem = $this->check->valueProblem('{"a":"one"}', $column);
		self::assertNotNull($problem);
		self::assertStringStartsWith('/a: ', $problem);
	}

	public function testAScalarSchemaChecksAScalarValue(): void {
		$column = $this->columnWithSchema(['type' => 'number', 'maximum' => 10]);
		self::assertNull($this->check->valueProblem('7', $column));
		self::assertNotNull($this->check->valueProblem('11', $column));
	}

	public function testAColumnWithoutASchemaAcceptsAnyJson(): void {
		self::assertNull($this->check->valueProblem('[1,"two",null]', new Column()));
	}

	public static function nestedUnusableSchemas(): array {
		return [
			'a wrong type under properties' => [['type' => 'object', 'properties' => ['a' => ['type' => 'nonsense']]]],
			'a wrong keyword under items' => [['type' => 'array', 'items' => ['minLength' => 'three']]],
			'a wrong keyword in a definition' => [['$defs' => ['a' => ['type' => 'nonsense']]]],
			'a wrong keyword in anyOf' => [['anyOf' => [['type' => 'string'], ['maximum' => 'ten']]]],
			'a wrong keyword under not' => [['not' => ['type' => 'nonsense']]],
			'an outside reference under properties' => [['properties' => ['a' => ['$ref' => 'https://example.com/s.json']]]],
			'a file reference in a definition' => [['$defs' => ['a' => ['$ref' => 'file:///etc/passwd']]]],
			'a reference to a missing definition' => [['properties' => ['a' => ['$ref' => '#/$defs/missing']]]],
		];
	}

	#[DataProvider('nestedUnusableSchemas')]
	public function testANestedUnusableSchemaIsRefused(array $schema): void {
		self::assertNotNull($this->check->fragmentProblem($schema));
	}

	public function testDataThatLooksLikeASchemaIsNotCheckedAsOne(): void {
		self::assertNull($this->check->fragmentProblem(['enum' => [['type' => 'nonsense']], 'default' => ['type' => 'nonsense']]));
		self::assertNull($this->check->fragmentProblem(['properties' => ['a' => ['$ref' => '#/$defs/b']], '$defs' => ['b' => ['type' => 'integer']]]));
	}

	public function testAStoredSchemaThatIsNotUsableRefusesEveryValue(): void {
		$column = $this->columnWithSchema(['type' => 'object', 'properties' => ['a' => ['type' => 'nonsense']]]);
		$problem = $this->check->valueProblem('{"a":1}', $column);
		self::assertNotNull($problem);
		self::assertStringStartsWith('the JSON Schema of the column is not usable', $problem);

		$column = new Column();
		$column->setCustomSettings(json_encode([JsonSchemaCheck::SETTINGS_KEY => ['not', 'an', 'object']]));
		self::assertNotNull($this->check->valueProblem('{}', $column));
	}

	public function testOnlyReferencesInsideTheFragmentResolve(): void {
		self::assertSame(
			'Unresolved reference: https://example.com/schema.json#',
			$this->check->fragmentProblem(['$ref' => 'https://example.com/schema.json'])
		);
		self::assertNull($this->check->fragmentProblem(['$ref' => '#/$defs/a', '$defs' => ['a' => ['type' => 'string']]]));
	}
}
