<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Db;

use OCA\Tables\Db\Link;
use OCA\Tables\Db\LinkMapper;
use OCP\IDBConnection;
use OCP\Server;
use PHPUnit\Framework\TestCase;

/**
 * @group DB
 */
class LinkMapperDeleteForObjectsTest extends TestCase {
	private IDBConnection $db;
	private LinkMapper $mapper;

	protected function setUp(): void {
		$this->db = Server::get(IDBConnection::class);
		if (!$this->db->tableExists('tables_links')) {
			$this->markTestSkipped('tables_links is not migrated on this instance');
		}
		$this->mapper = new LinkMapper($this->db);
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
		$this->mapper->insert($link);
	}

	private function linkCount(): int {
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('*'))->from('tables_links');
		return (int)$qb->executeQuery()->fetchOne();
	}

	public function testRemovesLinksFromEitherEndOfTheGivenRowsOnly(): void {
		$this->link(Link::ROW_OBJECT, '1', 'mail', '<a@example.org>');
		$this->link(Link::ROW_OBJECT, '9', Link::ROW_OBJECT, '2');
		$this->link(Link::ROW_OBJECT, '9', 'file', '77');
		$this->link('deck_card', '2', 'file', '78');

		$removed = $this->mapper->deleteForObjects(Link::ROW_OBJECT, ['1', '2']);

		$this->assertSame(2, $removed);
		$this->assertSame(2, $this->linkCount());
		$this->assertCount(1, $this->mapper->findBySource(Link::ROW_OBJECT, '9'));
		$this->assertCount(1, $this->mapper->findBySource('deck_card', '2'));
	}

	public function testRemovesAcrossMoreIdsThanOneChunk(): void {
		$ids = [];
		for ($i = 1; $i <= LinkMapper::DELETE_CHUNK + 5; $i++) {
			$ids[] = (string)$i;
		}
		$this->link(Link::ROW_OBJECT, '1', 'file', '1');
		$this->link(Link::ROW_OBJECT, (string)(LinkMapper::DELETE_CHUNK + 5), 'file', '2');
		$this->link(Link::ROW_OBJECT, (string)(LinkMapper::DELETE_CHUNK + 6), 'file', '3');

		$this->assertSame(2, $this->mapper->deleteForObjects(Link::ROW_OBJECT, $ids));
		$this->assertSame(1, $this->linkCount());
	}

	public function testNoIdsRemovesNothing(): void {
		$this->link(Link::ROW_OBJECT, '1', 'file', '1');

		$this->assertSame(0, $this->mapper->deleteForObjects(Link::ROW_OBJECT, []));
		$this->assertSame(1, $this->linkCount());
	}
}
