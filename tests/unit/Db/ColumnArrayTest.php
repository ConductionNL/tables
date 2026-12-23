<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Db;

use OCA\Tables\Db\Column;
use PHPUnit\Framework\TestCase;
use ValueError;

class ColumnArrayTest extends TestCase {
	/**
	 * @return array<string, array{string, string, string}>
	 */
	public static function elementTypeProvider(): array {
		return [
			'text lines' => ['text-line', Column::TYPE_TEXT, Column::SUBTYPE_TEXT_LINE],
			'numbers' => ['number', Column::TYPE_NUMBER, ''],
			'datetimes' => ['datetime', Column::TYPE_DATETIME, ''],
			'dates' => ['datetime-date', Column::TYPE_DATETIME, Column::SUBTYPE_DATETIME_DATE],
			'times' => ['datetime-time', Column::TYPE_DATETIME, Column::SUBTYPE_DATETIME_TIME],
		];
	}

	/**
	 * @dataProvider elementTypeProvider
	 */
	public function testAnArrayIsStoredAsItsElementType(string $subtype, string $elementType, string $elementSubtype): void {
		$column = $this->arrayColumn($subtype);

		$elementColumn = $column->getElementColumn();

		$this->assertSame($elementType, $column->getStorageType());
		$this->assertSame($elementType, Column::storageTypeOf(Column::TYPE_ARRAY, $subtype));
		$this->assertSame($elementType, $elementColumn->getType());
		$this->assertSame($elementSubtype, $elementColumn->getSubtype());
		$this->assertSame(Column::TYPE_ARRAY, $column->getType());
		$this->assertSame(7, $elementColumn->getId());
		$this->assertSame('email', $elementColumn->getFormat());
	}

	public function testOtherColumnsAreStoredAsTheirType(): void {
		$column = new Column();
		$column->setType(Column::TYPE_USERGROUP);

		$this->assertFalse($column->isArrayColumn());
		$this->assertSame(Column::TYPE_USERGROUP, $column->getStorageType());
		$this->expectException(ValueError::class);
		$column->getElementColumn();
	}

	public function testTheStorageTypeOfATypeAndSubtype(): void {
		$this->assertSame(Column::TYPE_TEXT, Column::storageTypeOf(Column::TYPE_TEXT, Column::SUBTYPE_TEXT_LINE));
		$this->assertSame(Column::TYPE_RELATION, Column::storageTypeOf(Column::TYPE_RELATION, ''));
		$this->assertNull(Column::storageTypeOf(Column::TYPE_ARRAY, 'selection'));
	}

	public function testAnElementIsNotCheckedForUniqueness(): void {
		$column = $this->arrayColumn('text-line');
		$column->setTextUnique(true);

		$this->assertFalse($column->getElementColumn()->getTextUnique());
	}

	public function testAnArrayOfAnUnknownElementTypeHasNoElementColumn(): void {
		$this->expectException(ValueError::class);
		$this->arrayColumn('text-rich')->getElementColumn();
	}

	public function testAnArrayAcceptsAFormatWhenItsElementsDo(): void {
		$this->assertTrue(Column::acceptsFormat(Column::TYPE_ARRAY, 'text-line'));
		$this->assertTrue(Column::acceptsFormat(Column::TYPE_ARRAY, 'number'));
		$this->assertFalse(Column::acceptsFormat(Column::TYPE_ARRAY, 'datetime'));
		$this->assertFalse(Column::acceptsFormat(Column::TYPE_ARRAY, 'text-long'));
		$this->assertFalse(Column::supportsFormats(Column::TYPE_ARRAY));
	}

	public function testAnArrayHoldsOneHundredElementsUnlessConfigured(): void {
		$column = $this->arrayColumn('number');
		$this->assertSame(100, $column->getArrayMaxItems());

		$column->setCustomSettings(json_encode([Column::ARRAY_MAX_ITEMS => 3]));
		$this->assertSame(3, $column->getArrayMaxItems());
	}

	private function arrayColumn(string $subtype): Column {
		$column = new Column();
		$column->setId(7);
		$column->setType(Column::TYPE_ARRAY);
		$column->setSubtype($subtype);
		$column->setFormat('email');
		return $column;
	}
}
