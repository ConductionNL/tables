<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Migration;

use OCA\Tables\Db\Column;
use OCA\Tables\Db\ColumnMapper;
use OCA\Tables\Db\Page;
use OCA\Tables\Db\PageMapper;
use OCA\Tables\Migration\RemoveDeletedColumnsFromPageSidebars;
use OCP\IAppConfig;
use OCP\Migration\IOutput;
use PHPUnit\Framework\TestCase;

class RemoveDeletedColumnsFromPageSidebarsTest extends TestCase {
	private static function column(int $id): Column {
		$column = new Column();
		$column->setId($id);
		return $column;
	}

	public function testDeletedColumnsLeaveEverySidebarOnce(): void {
		$stale = new Page();
		$stale->setSidebarList([['tab' => 'files', 'visible' => true, 'columnIds' => [11, 99]], ['tab' => 'relations', 'visible' => false, 'columnIds' => [98]]]);
		$current = new Page();
		$current->setSidebarList([['tab' => 'relations', 'visible' => true, 'columnIds' => [12]]]);
		$pageMapper = $this->createMock(PageMapper::class);
		$pageMapper->expects($this->once())->method('findWithSidebar')->willReturn([$stale, $current]);
		$pageMapper->expects($this->once())->method('update')->with($stale)->willReturnArgument(0);
		$columnMapper = $this->createMock(ColumnMapper::class);
		$columnMapper->method('findAll')->willReturnCallback(static fn (array $ids): array => array_map(self::column(...), array_values(array_intersect($ids, [11, 12]))));
		$done = false;
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getValueBool')->willReturnCallback(static function () use (&$done): bool {
			return $done;
		});
		$appConfig->expects($this->once())->method('setValueBool')->willReturnCallback(static function () use (&$done): bool {
			$done = true;
			return true;
		});
		$step = new RemoveDeletedColumnsFromPageSidebars($pageMapper, $columnMapper, $appConfig);

		$step->run($this->createMock(IOutput::class));
		$step->run($this->createMock(IOutput::class));

		$this->assertSame([['tab' => 'files', 'visible' => true, 'columnIds' => [11]], ['tab' => 'relations', 'visible' => false, 'columnIds' => []]], $stale->getSidebarList());
	}
}
