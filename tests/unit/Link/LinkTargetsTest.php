<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Link;

use OCA\Tables\AppInfo\Application;
use OCA\Tables\Db\Row2Mapper;
use OCA\Tables\Link\FileLinkTarget;
use OCA\Tables\Link\LinkTargets;
use OCA\Tables\Link\RowLinkTarget;
use OCA\Tables\Link\TableLinkTarget;
use OCA\Tables\Service\PermissionsService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\Node;
use OCP\IURLGenerator;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class LinkTargetsTest extends TestCase {
	private Row2Mapper&MockObject $rowMapper;
	private PermissionsService&MockObject $permissions;
	private Folder&MockObject $userFolder;
	private LinkTargets $targets;

	protected function setUp(): void {
		$this->rowMapper = $this->createMock(Row2Mapper::class);
		$this->permissions = $this->createMock(PermissionsService::class);
		$urls = $this->createMock(IURLGenerator::class);
		$urls->method('linkToRouteAbsolute')->willReturnCallback(
			fn (string $route, array $args = []) => 'https://cloud/' . $route . ($args === [] ? '' : '?' . http_build_query($args))
		);
		$this->userFolder = $this->createMock(Folder::class);
		$root = $this->createMock(IRootFolder::class);
		$root->method('getUserFolder')->with('bob')->willReturn($this->userFolder);

		$this->targets = new LinkTargets(
			new RowLinkTarget($this->rowMapper, $this->permissions, $urls),
			new TableLinkTarget($this->permissions, $urls),
			new FileLinkTarget($root, $urls),
		);
	}

	public function testARowOfATableTheReaderMayReadOpens(): void {
		$this->rowMapper->method('getTableIdForRow')->with(7)->willReturn(3);
		$this->permissions->method('canReadRowsByElementId')->with(3, 'table', 'bob')->willReturn(true);

		$this->assertSame('https://cloud/tables.page.index#/table/3/row/7', $this->targets->openUrl('tables_row', '7', 'bob'));
	}

	public function testARowOfATableTheReaderMayNotReadHasNoUrl(): void {
		$this->rowMapper->method('getTableIdForRow')->willReturn(3);
		$this->permissions->method('canReadRowsByElementId')->willReturn(false);

		$this->assertNull($this->targets->openUrl('tables_row', '7', 'bob'));
	}

	public function testADeletedRowHasNoUrl(): void {
		$this->rowMapper->method('getTableIdForRow')->willThrowException(new DoesNotExistException('gone'));
		$this->permissions->expects($this->never())->method('canReadRowsByElementId');

		$this->assertNull($this->targets->openUrl('tables_row', '7', 'bob'));
	}

	public function testATableOpensOnlyForSomeoneWithAccess(): void {
		$this->permissions->method('canAccessNodeById')
			->willReturnCallback(fn (int $type, int $id, ?string $user) => $type === Application::NODE_TYPE_TABLE && $id === 5);

		$this->assertSame('https://cloud/tables.page.index#/table/5', $this->targets->openUrl('tables_table', '5', 'bob'));
		$this->assertNull($this->targets->openUrl('tables_table', '6', 'bob'));
	}

	public function testAFileOpensOnlyWhenTheReaderFindsIt(): void {
		$this->userFolder->method('getFirstNodeById')
			->willReturnCallback(fn (int $id) => $id === 40 ? $this->createMock(Node::class) : null);

		$this->assertSame('https://cloud/files.viewcontroller.showFile?fileid=40', $this->targets->openUrl('file', '40', 'bob'));
		$this->assertNull($this->targets->openUrl('file', '41', 'bob'));
	}

	public function testAKindTablesDoesNotKnowShowsNoUrl(): void {
		$this->assertNull($this->targets->openUrl('mail-message', '<a@example.org>', 'bob'));
		$this->assertNull($this->targets->openUrl('deck-card', '12', 'bob'));
	}

	public function testANonNumericIdNeverOpens(): void {
		$this->permissions->expects($this->never())->method('canAccessNodeById');

		$this->assertNull($this->targets->openUrl('tables_table', '5 or 1', 'bob'));
		$this->assertNull($this->targets->openUrl('file', 'x', 'bob'));
	}
}
