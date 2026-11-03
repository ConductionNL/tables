<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Db;

use OCA\Tables\Db\Column;
use OCA\Tables\Db\RowCellTagMapper;
use OCP\IDBConnection;
use OCP\SystemTag\ISystemTag;
use OCP\SystemTag\ISystemTagManager;
use PHPUnit\Framework\TestCase;

class RowCellTagMapperTest extends TestCase {
	public function testATagCellCarriesTheTagNameLoadedAgainOnlyForAnUnknownTag(): void {
		$tag = $this->createMock(ISystemTag::class);
		$tag->method('getId')->willReturn('7');
		$tag->method('getName')->willReturn('Urgent');
		$tagManager = $this->createMock(ISystemTagManager::class);
		$tagManager->expects($this->exactly(2))->method('getAllTags')->willReturn([7 => $tag]);
		$mapper = new RowCellTagMapper($this->createMock(IDBConnection::class), $tagManager);
		$column = new Column();

		$this->assertSame(['id' => 7, 'name' => 'Urgent'], $mapper->formatRowData($column, ['value' => '7']));
		$this->assertSame(['id' => 7, 'name' => 'Urgent'], $mapper->formatRowData($column, ['value' => 7]));
		$this->assertSame(['id' => 8, 'name' => '8'], $mapper->formatRowData($column, ['value' => 8]), 'a tag that is gone shows its id');
		$this->assertSame(['id' => 8, 'name' => '8'], $mapper->formatRowData($column, ['value' => 8]), 'and is looked for only once');
	}
}
