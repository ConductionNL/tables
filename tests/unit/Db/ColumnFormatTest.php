<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Db;

use OCA\Tables\Db\Column;
use OCA\Tables\Dto\Column as ColumnDto;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ColumnFormatTest extends TestCase {
	/**
	 * @return array<string, array{string, string, bool}>
	 */
	public static function subtypeProvider(): array {
		return [
			'text line' => [Column::TYPE_TEXT, Column::SUBTYPE_TEXT_LINE, true],
			'long text' => [Column::TYPE_TEXT, 'long', false],
			'rich text' => [Column::TYPE_TEXT, 'rich', false],
			'link' => [Column::TYPE_TEXT, Column::SUBTYPE_TEXT_LINK, false],
			'plain number' => [Column::TYPE_NUMBER, '', true],
			'stars' => [Column::TYPE_NUMBER, 'stars', false],
			'progress' => [Column::TYPE_NUMBER, 'progress', false],
			'selection' => [Column::TYPE_SELECTION, '', false],
			'date' => [Column::TYPE_DATETIME, Column::SUBTYPE_DATETIME_DATE, false],
			'usergroup' => [Column::TYPE_USERGROUP, '', false],
		];
	}

	#[DataProvider('subtypeProvider')]
	public function testOnlyTextLinesAndPlainNumbersAcceptAFormat(string $type, string $subtype, bool $accepts): void {
		$this->assertSame($accepts, Column::acceptsFormat($type, $subtype));
	}

	public function testFormatIsTakenFromTheDto(): void {
		$column = Column::fromDto(new ColumnDto(type: Column::TYPE_TEXT, subtype: Column::SUBTYPE_TEXT_LINE, format: 'email'));

		$this->assertSame('email', $column->getFormat());
		$this->assertSame('email', $column->jsonSerialize()['format']);
	}

	public function testAnEmptyFormatInTheDtoMeansNone(): void {
		$column = Column::fromDto(new ColumnDto(type: Column::TYPE_TEXT, subtype: Column::SUBTYPE_TEXT_LINE, format: ''));

		$this->assertNull($column->getFormat());
		$this->assertNull($column->jsonSerialize()['format']);
	}

	public function testASchemeColumnWithoutAFormatRemovesTheFormat(): void {
		$this->assertSame('', ColumnDto::createFromSchemeColumn(['type' => Column::TYPE_TEXT, 'format' => null])->getFormat());
	}

	public function testASchemeColumnKeepsItsFormat(): void {
		$this->assertSame('email', ColumnDto::createFromSchemeColumn(['type' => Column::TYPE_TEXT, 'format' => 'email'])->getFormat());
	}

	public function testASchemeWrittenBeforeFormatsLeavesTheFormatAsItIs(): void {
		$this->assertNull(ColumnDto::createFromSchemeColumn(['type' => Column::TYPE_TEXT])->getFormat());
	}
}
