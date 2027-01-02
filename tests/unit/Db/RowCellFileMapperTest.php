<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Db;

use OCA\Tables\Db\Column;
use OCA\Tables\Db\RowCellFile;
use OCA\Tables\Db\RowCellFileMapper;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\Node;
use OCP\IDBConnection;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\TestCase;

class RowCellFileMapperTest extends TestCase {
	private function mapper(?Node $node): RowCellFileMapper {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('alice');
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($user);
		$folder = $this->createMock(Folder::class);
		$folder->method('getFirstNodeById')->with(717)->willReturn($node);
		$root = $this->createMock(IRootFolder::class);
		$root->method('getUserFolder')->with('alice')->willReturn($folder);
		return new RowCellFileMapper($this->createMock(IDBConnection::class), $root, $session);
	}

	public function testAReadableFileReadsAsItsIdNameAndMimeType(): void {
		$node = $this->createMock(Node::class);
		$node->method('isReadable')->willReturn(true);
		$node->method('getName')->willReturn('contract.pdf');
		$node->method('getMimetype')->willReturn('application/pdf');

		$this->assertSame(
			['id' => 717, 'name' => 'contract.pdf', 'mimetype' => 'application/pdf'],
			$this->mapper($node)->formatRowData(new Column(), ['value' => 717]),
		);
	}

	public function testAFileTheUserCannotReadReadsAsNoAccessWithoutNameOrId(): void {
		$node = $this->createMock(Node::class);
		$node->method('isReadable')->willReturn(false);
		$node->expects($this->never())->method('getName');

		$this->assertSame(['accessible' => false], $this->mapper($node)->formatRowData(new Column(), ['value' => 717]));
	}

	public function testAMissingFileReadsAsNoAccess(): void {
		$this->assertSame(['accessible' => false], $this->mapper(null)->formatRowData(new Column(), ['value' => 717]));
	}

	public function testAnEmptyCellReadsAsNull(): void {
		$this->assertNull($this->mapper(null)->formatRowData(new Column(), ['value' => null]));
	}

	public function testTheSameFileInManyCellsIsLookedUpOnce(): void {
		$node = $this->createMock(Node::class);
		$node->method('isReadable')->willReturn(true);
		$node->method('getName')->willReturn('contract.pdf');
		$node->method('getMimetype')->willReturn('application/pdf');
		$folder = $this->createMock(Folder::class);
		$folder->expects($this->once())->method('getFirstNodeById')->with(717)->willReturn($node);
		$root = $this->createMock(IRootFolder::class);
		$root->expects($this->once())->method('getUserFolder')->with('alice')->willReturn($folder);
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('alice');
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($user);
		$mapper = new RowCellFileMapper($this->createMock(IDBConnection::class), $root, $session);

		for ($i = 0; $i < 3; $i++) {
			$this->assertSame('contract.pdf', $mapper->formatRowData(new Column(), ['value' => 717])['name'] ?? null);
		}
	}

	public function testWithoutAUserAFileReadsAsNoAccess(): void {
		$root = $this->createMock(IRootFolder::class);
		$root->expects($this->never())->method('getUserFolder');
		$mapper = new RowCellFileMapper($this->createMock(IDBConnection::class), $root, $this->createMock(IUserSession::class));

		$this->assertSame(['accessible' => false], $mapper->present(717, ''));
		$this->assertSame(['accessible' => false], $mapper->present(717, null));
	}

	public function testOnlyTheNoAccessValueIsRecognisedAsIt(): void {
		$this->assertTrue(RowCellFile::isNoAccess(['accessible' => false]));
		$this->assertFalse(RowCellFile::isNoAccess(['accessible' => false, 'id' => 3]));
		$this->assertFalse(RowCellFile::isNoAccess(['id' => 3, 'name' => 'a.pdf']));
		$this->assertFalse(RowCellFile::isNoAccess(null));
	}
}
