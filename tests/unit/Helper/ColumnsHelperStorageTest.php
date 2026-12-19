<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Helper;

use OCA\Tables\Db\Column;
use OCA\Tables\Helper\ColumnsHelper;
use PHPUnit\Framework\TestCase;

class ColumnsHelperStorageTest extends TestCase {
	public function testJsonCellsLiveInTheTextTable(): void {
		$this->assertSame(Column::TYPE_TEXT, ColumnsHelper::storageType(Column::TYPE_JSON));
		$this->assertSame('tables_row_cells_text', ColumnsHelper::cellTable(Column::TYPE_JSON));
	}

	public function testOtherTypesKeepTheirOwnTable(): void {
		$this->assertSame('tables_row_cells_number', ColumnsHelper::cellTable(Column::TYPE_NUMBER));
		$this->assertSame('tables_row_cells_usergroup', ColumnsHelper::cellTable(Column::TYPE_USERGROUP));
	}

	public function testEachCellTableIsReadOnce(): void {
		$types = (new \ReflectionClass(ColumnsHelper::class))->getProperty('columns')->getDefaultValue();
		$tables = array_map(ColumnsHelper::cellTable(...), $types);
		$this->assertContains('tables_row_cells_text', $tables);
		$this->assertCount(count(array_unique(array_map(ColumnsHelper::storageType(...), $types))), array_unique($tables));
		$this->assertNotContains('tables_row_cells_json', $tables);
	}
}
