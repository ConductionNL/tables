<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Db;

use OCA\Tables\Db\RowCellMapperSuper;
use OCA\Tables\Db\RowCellTextMapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\Server;
use PHPUnit\Framework\TestCase;

/**
 * Reading every stored value of a column in chunks, against the database.
 */
class RowCellMapperSuperRawValuesTest extends TestCase {
	private const COLUMN_ID = 987654321;

	private IDBConnection $db;

	protected function setUp(): void {
		$this->db = Server::get(IDBConnection::class);
		$this->deleteCells();
	}

	protected function tearDown(): void {
		$this->deleteCells();
	}

	public function testReadsEveryCellOnceAcrossChunksAlsoWhenARowHasSeveralCells(): void {
		$expected = [];
		$cellsCount = RowCellMapperSuper::RAW_VALUES_CHUNK_SIZE * 2 + 3;
		$this->db->beginTransaction();
		for ($i = 0; $i < $cellsCount; $i++) {
			$value = 'value ' . $i;
			$this->insertCell(intdiv($i, 3) + 1, $value);
			$expected[] = $value;
		}
		$this->db->commit();

		$values = [];
		foreach (Server::get(RowCellTextMapper::class)->findRawValuesForColumn(self::COLUMN_ID) as $cell) {
			$values[] = $cell['value'];
		}

		sort($expected);
		sort($values);
		$this->assertSame($expected, $values);
	}

	private function insertCell(int $rowId, string $value): void {
		$qb = $this->db->getQueryBuilder();
		$qb->insert('tables_row_cells_text')
			->values([
				'column_id' => $qb->createNamedParameter(self::COLUMN_ID, IQueryBuilder::PARAM_INT),
				'row_id' => $qb->createNamedParameter($rowId, IQueryBuilder::PARAM_INT),
				'value' => $qb->createNamedParameter($value),
				'last_edit_at' => $qb->createNamedParameter('2026-12-29 10:00:00'),
				'last_edit_by' => $qb->createNamedParameter('admin'),
			])
			->executeStatement();
	}

	private function deleteCells(): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete('tables_row_cells_text')
			->where($qb->expr()->eq('column_id', $qb->createNamedParameter(self::COLUMN_ID, IQueryBuilder::PARAM_INT)))
			->executeStatement();
	}
}
