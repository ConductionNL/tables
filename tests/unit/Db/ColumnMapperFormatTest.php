<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Db;

use OCA\Tables\Db\Column;
use OCA\Tables\Db\ColumnMapper;
use OCA\Tables\Tests\Unit\Database\DatabaseTestCase;
use Psr\Log\LoggerInterface;

/**
 * A format applies to the columns of its type and to array columns whose elements are of that
 * type, so those are the columns that use it.
 */
class ColumnMapperFormatTest extends DatabaseTestCase {
	private ColumnMapper $mapper;
	/** @var array<string, int> column ids by technical name */
	private array $columnIds = [];

	protected function setUp(): void {
		parent::setUp();
		$this->cleanupTablesData();
		$this->mapper = new ColumnMapper($this->connectionAdapter, $this->createMock(LoggerInterface::class));

		$tableId = $this->createTestTable(['title' => 'Format test'])['id'];
		foreach ([
			'email' => [Column::TYPE_TEXT, Column::SUBTYPE_TEXT_LINE, 'email'],
			'emails' => [Column::TYPE_ARRAY, 'text-line', 'email'],
			'other_emails' => [Column::TYPE_ARRAY, 'text-line', 'url'],
			'amount' => [Column::TYPE_NUMBER, '', 'email'],
			'amounts' => [Column::TYPE_ARRAY, 'number', 'email'],
		] as $technicalName => [$type, $subtype, $format]) {
			$this->columnIds[$technicalName] = $this->createTestColumn($tableId, ['title' => $technicalName, 'type' => $type, 'subtype' => $subtype, 'format' => $format])['id'];
		}
	}

	protected function tearDown(): void {
		$this->cleanupTablesData();
		parent::tearDown();
	}

	/**
	 * @return list<int>
	 */
	private function idsOf(string ...$technicalNames): array {
		return array_map(fn (string $technicalName): int => $this->columnIds[$technicalName], $technicalNames);
	}

	public function testATextFormatIsUsedByTextLinesAndArraysOfThem(): void {
		$columns = $this->mapper->findAllUsingFormat(Column::TYPE_TEXT, 'email');

		$this->assertEqualsCanonicalizing($this->idsOf('email', 'emails'), array_map(static fn (Column $column): int => $column->getId(), $columns));
	}

	public function testANumberFormatIsUsedByNumbersAndArraysOfThem(): void {
		$columns = $this->mapper->findAllUsingFormat(Column::TYPE_NUMBER, 'email');

		$this->assertEqualsCanonicalizing($this->idsOf('amount', 'amounts'), array_map(static fn (Column $column): int => $column->getId(), $columns));
	}

	public function testCountsTheColumnsAndArraysUsingAFormat(): void {
		$this->assertSame(2, $this->mapper->countUsingFormat(Column::TYPE_TEXT, 'email'));
		$this->assertSame(2, $this->mapper->countUsingFormat(Column::TYPE_NUMBER, 'email'));
		$this->assertSame(1, $this->mapper->countUsingFormat(Column::TYPE_TEXT, 'url'));
	}

	public function testMarksTheColumnsAndArraysUsingAFormatPending(): void {
		$ids = $this->mapper->markFailingValuesCountPendingForFormat(Column::TYPE_TEXT, 'email');

		$this->assertEqualsCanonicalizing($this->idsOf('email', 'emails'), $ids);
	}
}
