<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Migration;

use OCA\Tables\Db\Link;
use OCA\Tables\Db\LinkMapper;
use OCA\Tables\Db\RowSleeveMapper;
use OCA\Tables\Migration\RemoveLinksOfDeletedRows;
use OCP\IAppConfig;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use OCP\Server;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * @group DB
 */
class RemoveLinksOfDeletedRowsTest extends TestCase {
	private IDBConnection $db;
	private LinkMapper $links;
	private RowSleeveMapper&MockObject $rowSleeveMapper;
	private IAppConfig&MockObject $appConfig;

	protected function setUp(): void {
		$this->db = Server::get(IDBConnection::class);
		if (!$this->db->tableExists('tables_links')) {
			$this->markTestSkipped('tables_links is not migrated on this instance');
		}
		$this->links = new LinkMapper($this->db);
		$this->rowSleeveMapper = $this->createMock(RowSleeveMapper::class);
		$this->appConfig = $this->createMock(IAppConfig::class);
		$this->db->getQueryBuilder()->delete('tables_links')->executeStatement();
	}

	protected function tearDown(): void {
		if ($this->db->tableExists('tables_links')) {
			$this->db->getQueryBuilder()->delete('tables_links')->executeStatement();
		}
	}

	private function link(string $sourceType, string $sourceId, string $targetType, string $targetId): void {
		$link = new Link();
		$link->setEnds($sourceType, $sourceId, $targetType, $targetId);
		$link->setLinkType(Link::TYPE_RELATED);
		$link->setCreatedBy('alice');
		$link->setCreatedAt('2026-12-19 06:00:00');
		$this->links->insert($link);
	}

	private function step(): RemoveLinksOfDeletedRows {
		return new RemoveLinksOfDeletedRows($this->db, $this->rowSleeveMapper, $this->appConfig);
	}

	public function testRemovesLinksWhoseRowEndIsGoneAndKeepsTheRest(): void {
		$this->link(Link::ROW_OBJECT, '1', 'file', '10');
		$this->link(Link::ROW_OBJECT, '2', 'file', '11');
		$this->link('deck-card', '5', Link::ROW_OBJECT, '3');
		$this->link(Link::ROW_OBJECT, '1', Link::ROW_OBJECT, '3');
		$this->link('deck-card', '5', 'file', '12');
		$this->appConfig->method('getValueBool')->willReturn(false);
		$this->rowSleeveMapper->method('findExistingIds')->willReturn([1 => true]);
		$this->appConfig->expects($this->once())->method('setValueBool')->with('tables', RemoveLinksOfDeletedRows::DONE_KEY, true);

		$this->step()->run($this->createMock(IOutput::class));

		$this->assertCount(1, $this->links->findBySource(Link::ROW_OBJECT, '1'));
		$this->assertCount(0, $this->links->findBySource(Link::ROW_OBJECT, '2'));
		$this->assertCount(0, $this->links->findByTarget(Link::ROW_OBJECT, '3'));
		$this->assertCount(1, $this->links->findBySource('deck-card', '5'));
	}

	public function testRunsOnlyOnce(): void {
		$this->link(Link::ROW_OBJECT, '2', 'file', '11');
		$this->appConfig->method('getValueBool')->willReturn(true);
		$this->rowSleeveMapper->expects($this->never())->method('findExistingIds');
		$this->appConfig->expects($this->never())->method('setValueBool');

		$this->step()->run($this->createMock(IOutput::class));

		$this->assertCount(1, $this->links->findBySource(Link::ROW_OBJECT, '2'));
	}
}
