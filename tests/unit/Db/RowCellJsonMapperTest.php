<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Db;

use OCA\Tables\Db\Column;
use OCA\Tables\Db\RowCellJson;
use OCA\Tables\Db\RowCellJsonMapper;
use OCP\IDBConnection;
use PHPUnit\Framework\TestCase;

class RowCellJsonMapperTest extends TestCase {
	private RowCellJsonMapper $mapper;

	protected function setUp(): void {
		$this->mapper = new RowCellJsonMapper($this->createMock(IDBConnection::class));
	}

	public function testJsonTextIsStoredAsGiven(): void {
		$cell = new RowCellJson();
		$this->mapper->applyDataToEntity(new Column(), $cell, '{"a": 1}');
		$this->assertSame('{"a": 1}', $cell->getValue());
	}

	public function testAJsonValueIsStoredAsItsJsonText(): void {
		$cell = new RowCellJson();
		$this->mapper->applyDataToEntity(new Column(), $cell, ['nested' => ['x' => 2], 'url' => 'https://a/b', 'name' => 'Zoë']);
		$this->assertSame('{"nested":{"x":2},"url":"https://a/b","name":"Zoë"}', $cell->getValue());
	}

	public function testNoValueStaysEmpty(): void {
		$cell = new RowCellJson();
		$this->mapper->applyDataToEntity(new Column(), $cell, null);
		$this->assertNull($cell->getValue());
	}
}
