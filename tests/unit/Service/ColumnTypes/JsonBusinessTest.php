<?php

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Service\ColumnTypes;

use OCA\Tables\Db\Column;
use OCA\Tables\Errors\BadRequestError;
use OCP\IL10N;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class JsonBusinessTest extends TestCase {

	private JsonBusiness $business;
	private Column $column;

	public function setUp(): void {
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnArgument(0);
		$this->business = new JsonBusiness($this->createMock(LoggerInterface::class), $l10n);
		$this->column = new Column();
		$this->column->setTitle('Config');
	}

	public function testJsonTextAndJsonValuesAreAccepted(): void {
		foreach (['{"a":1}', '[1,2]', '"text"', '3', 'null', ['a' => [1, 2]], [1, 2], 3, true] as $value) {
			self::assertTrue($this->business->canBeParsed($value, $this->column));
			$this->business->validateValue($value, $this->column, 'alice', 1, null);
		}
	}

	public function testTextThatIsNotJsonIsRefused(): void {
		self::assertFalse($this->business->canBeParsed('{"a":', $this->column));

		$this->expectException(BadRequestError::class);
		$this->business->validateValue('{"a":', $this->column, 'alice', 1, null);
	}

	public function testAnImportedCellKeepsItsJsonText(): void {
		// The import reads a cell as display value, parses it and decodes the result into the row data.
		foreach (['{"a":1,"b":[true]}', '[1,2]', '"text"'] as $cell) {
			self::assertTrue($this->business->canBeParsedDisplayValue($cell, $this->column));
			$value = json_decode($this->business->parseDisplayValue($cell, $this->column));
			self::assertSame($cell, $value);
			$this->business->validateValue($value, $this->column, 'alice', 1, null);
		}
	}

	public function testAnImportedNumberCellStaysANumber(): void {
		// A spreadsheet reader hands a numeric cell over as a number, not as text.
		$value = json_decode($this->business->parseDisplayValue(42, $this->column));
		self::assertSame(42, $value);
		$this->business->validateValue($value, $this->column, 'alice', 1, null);
	}

	public function testAnImportedCellThatIsNotJsonIsAParsingError(): void {
		foreach (['{"a":', 'plain words'] as $cell) {
			self::assertFalse($this->business->canBeParsedDisplayValue($cell, $this->column), $cell);
		}
	}

	public function testAValueOverTheLimitIsRefused(): void {
		$this->business->validateValue('"' . str_repeat('a', JsonBusiness::MAX_BYTES - 2) . '"', $this->column, 'alice', 1, null);

		$this->expectException(BadRequestError::class);
		$this->business->validateValue('"' . str_repeat('a', JsonBusiness::MAX_BYTES - 1) . '"', $this->column, 'alice', 1, null);
	}

	public function testAValueThatBreaksTheColumnSchemaIsRefused(): void {
		$this->column->setCustomSettings(json_encode([JsonSchemaCheck::SETTINGS_KEY => ['type' => 'object', 'required' => ['a']]]));
		$this->business->validateSchema(['a' => 1], $this->column);

		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage('Column "Config" does not match its JSON Schema: /: ');
		$this->business->validateSchema(['b' => 1], $this->column);
	}

	public static function emptyCells(): array {
		return ['null' => [null], 'empty text' => [''], 'blank text' => ['  ']];
	}

	#[DataProvider('emptyCells')]
	public function testAnEmptyCellIsValidAndClearsTheValue(mixed $value): void {
		self::assertTrue($this->business->canBeParsed($value, $this->column));
		self::assertSame('null', $this->business->parseValue($value, $this->column));
		$this->business->validateValue($value, $this->column, 'alice', 1, null);
		$this->business->validateSchema($value, $this->column);

		$this->column->setCustomSettings(json_encode([JsonSchemaCheck::SETTINGS_KEY => ['type' => 'object', 'required' => ['a']]]));
		$this->business->validateValue($value, $this->column, 'alice', 1, null);
		$this->business->validateSchema($value, $this->column);
	}

	public function testAnEmptyImportedCellIsNotAParsingError(): void {
		self::assertTrue($this->business->canBeParsedDisplayValue('', $this->column));
		self::assertNull(json_decode($this->business->parseDisplayValue('', $this->column)));
	}

	public function testAColumnWhoseStoredSchemaIsNotUsableRefusesAValueWithA400(): void {
		$this->column->setCustomSettings(json_encode([JsonSchemaCheck::SETTINGS_KEY => ['type' => 'object', 'properties' => ['a' => ['type' => 'nonsense']]]]));

		$this->expectException(BadRequestError::class);
		$this->business->validateSchema(['a' => 1], $this->column);
	}
}
