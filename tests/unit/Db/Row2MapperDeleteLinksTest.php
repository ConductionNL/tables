<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Db;

use OCA\Tables\Db\ColumnMapper;
use OCA\Tables\Db\Link;
use OCA\Tables\Db\LinkMapper;
use OCA\Tables\Db\Row2;
use OCA\Tables\Db\Row2Mapper;
use OCA\Tables\Db\RowSleeveMapper;
use OCA\Tables\Db\SearchIndexMapper;
use OCA\Tables\Db\ViewMapper;
use OCA\Tables\Helper\ColumnsHelper;
use OCA\Tables\Helper\UserHelper;
use OCA\Tables\Service\PermissionsService;
use OCP\IDBConnection;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

class Row2MapperDeleteLinksTest extends TestCase {
	private IDBConnection&MockObject $db;
	private LinkMapper&MockObject $linkMapper;
	private RowSleeveMapper&MockObject $rowSleeveMapper;
	private Row2Mapper $mapper;

	protected function setUp(): void {
		$this->db = $this->createMock(IDBConnection::class);
		$this->linkMapper = $this->createMock(LinkMapper::class);
		$this->rowSleeveMapper = $this->createMock(RowSleeveMapper::class);
		$columnsHelper = $this->createMock(ColumnsHelper::class);
		$columnsHelper->columns = [];

		$this->mapper = new Row2Mapper(
			'alice',
			$this->db,
			new NullLogger(),
			$this->createMock(UserHelper::class),
			$this->rowSleeveMapper,
			$columnsHelper,
			$this->createMock(ColumnMapper::class),
			$this->createMock(ViewMapper::class),
			$this->createMock(PermissionsService::class),
			$this->createMock(SearchIndexMapper::class),
			$this->linkMapper,
		);
	}

	private function row(int $id): Row2 {
		$row = new Row2();
		$row->setId($id);
		return $row;
	}

	public function testDeletingARowRemovesItsLinksBeforeTheCommit(): void {
		$order = [];
		$this->db->expects($this->once())->method('beginTransaction')->willReturnCallback(function () use (&$order): void {
			$order[] = 'begin';
		});
		$this->rowSleeveMapper->expects($this->once())->method('deleteById')->with(42)->willReturnCallback(function () use (&$order): void {
			$order[] = 'sleeve';
		});
		$this->linkMapper->expects($this->once())->method('deleteForObject')
			->with(Link::ROW_OBJECT, '42')
			->willReturnCallback(function () use (&$order): int {
				$order[] = 'links';
				return 2;
			});
		$this->db->expects($this->once())->method('commit')->willReturnCallback(function () use (&$order): void {
			$order[] = 'commit';
		});
		$this->db->expects($this->never())->method('rollBack');

		$this->mapper->delete($this->row(42));

		$this->assertSame(['begin', 'sleeve', 'links', 'commit'], $order);
	}

	public function testARowWhoseLinksCannotBeRemovedStays(): void {
		$this->db->expects($this->once())->method('beginTransaction');
		$this->linkMapper->method('deleteForObject')->willThrowException(new \RuntimeException('locked'));
		$this->db->expects($this->never())->method('commit');
		$this->db->expects($this->once())->method('rollBack');

		$this->expectException(\Exception::class);
		$this->mapper->delete($this->row(7));
	}

	public function testDeletingATableRemovesTheLinksOfItsRowsBeforeTheRows(): void {
		$order = [];
		$this->rowSleeveMapper->expects($this->once())->method('findIdsForTable')->with(5)->willReturn([11, 12]);
		$this->linkMapper->expects($this->once())->method('deleteForObjects')
			->with(Link::ROW_OBJECT, ['11', '12'])
			->willReturnCallback(function () use (&$order): int {
				$order[] = 'links';
				return 3;
			});
		$this->rowSleeveMapper->expects($this->once())->method('deleteAllForTable')->with(5)->willReturnCallback(function () use (&$order): int {
			$order[] = 'sleeves';
			return 2;
		});

		$this->mapper->deleteAllForTable(5, []);

		$this->assertSame(['links', 'sleeves'], $order);
	}

	public function testATableWhoseLinksCannotBeRemovedStillLosesItsRows(): void {
		$this->rowSleeveMapper->method('findIdsForTable')->willReturn([11]);
		$this->linkMapper->method('deleteForObjects')->willThrowException(new \OCP\DB\Exception('locked'));
		$this->rowSleeveMapper->expects($this->once())->method('deleteAllForTable')->with(5);

		$this->mapper->deleteAllForTable(5, []);
	}
}
