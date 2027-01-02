<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Link;

use OCA\Tables\AppInfo\Application;
use OCA\Tables\Db\ColumnMapper;
use OCA\Tables\Db\Context;
use OCA\Tables\Db\ContextMapper;
use OCA\Tables\Db\Row2;
use OCA\Tables\Db\Row2Mapper;
use OCA\Tables\Db\Table;
use OCA\Tables\Db\TableMapper;
use OCA\Tables\Link\ApplicationLinkTarget;
use OCA\Tables\Link\FileLinkTarget;
use OCA\Tables\Link\LinkTargets;
use OCA\Tables\Link\RowLinkTarget;
use OCA\Tables\Link\TableLinkTarget;
use OCA\Tables\Link\TablesUrl;
use OCA\Tables\Link\TaskLinkTarget;
use OCA\Tables\Link\TaskReader;
use OCA\Tables\Service\PermissionsService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\Node;
use OCP\IURLGenerator;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class LinkTargetsTest extends TestCase {
	private \OCP\Calendar\IManager&\PHPUnit\Framework\MockObject\MockObject $calendarManager;
	private Row2Mapper&MockObject $rowMapper;
	private ColumnMapper&MockObject $columnMapper;
	private TableMapper&MockObject $tableMapper;
	private ContextMapper&MockObject $contextMapper;
	private PermissionsService&MockObject $permissions;
	private Folder&MockObject $userFolder;
	private LinkTargets $targets;

	protected function setUp(): void {
		$this->rowMapper = $this->createMock(Row2Mapper::class);
		$this->columnMapper = $this->createMock(ColumnMapper::class);
		$this->tableMapper = $this->createMock(TableMapper::class);
		$this->contextMapper = $this->createMock(ContextMapper::class);
		$this->permissions = $this->createMock(PermissionsService::class);
		$urls = $this->createMock(IURLGenerator::class);
		$urls->method('linkToRouteAbsolute')->willReturnCallback(
			fn (string $route, array $args = []) => 'https://cloud/' . $route . ($args === [] ? '' : '?' . http_build_query($args))
		);
		$urls->method('getAbsoluteURL')->willReturnCallback(fn (string $path) => 'https://cloud' . ($path === '' ? '/' : $path));
		$this->userFolder = $this->createMock(Folder::class);
		$root = $this->createMock(IRootFolder::class);
		$root->method('getUserFolder')->with('bob')->willReturn($this->userFolder);

		$this->calendarManager = $this->createMock(\OCP\Calendar\IManager::class);
		$tablesUrl = new TablesUrl($urls);
		$this->targets = new LinkTargets(
			new RowLinkTarget($this->rowMapper, $this->permissions, $urls, $tablesUrl, $this->columnMapper, $this->tableMapper),
			new TableLinkTarget($this->permissions, $urls, $tablesUrl, $this->tableMapper),
			new FileLinkTarget($root, $urls),
			new ApplicationLinkTarget($this->permissions, $urls, $tablesUrl, $this->contextMapper),
			new TaskLinkTarget(new TaskReader($this->calendarManager), $urls),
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
	/**
	 * @dataProvider urlProvider
	 */
	public function testAUrlOfThisInstanceNamesTheObjectItOpens(string $url, ?array $expected): void {
		$this->assertSame($expected, $this->targets->fromUrl($url));
	}

	public static function urlProvider(): array {
		return [
			'row' => ['https://cloud/apps/tables/#/table/3/row/7', ['tables_row', '7']],
			'row with index.php' => ['https://cloud/index.php/apps/tables/#/table/3/row/7', ['tables_row', '7']],
			'row in a view' => ['https://cloud/apps/tables/#/view/5/row/7', ['tables_row', '7']],
			'row on an application page' => ['https://cloud/apps/tables/#/application/2/page/4/row/7', ['tables_row', '7']],
			'row in an application' => ['https://cloud/apps/tables/#/application/2/row/7', ['tables_row', '7']],
			'table' => ['https://cloud/apps/tables/#/table/3', ['tables_table', '3']],
			'application' => ['https://cloud/apps/tables/#/application/2', ['tables_application', '2']],
			'application page is not a link end' => ['https://cloud/apps/tables/#/application/2/page/4', null],
			'file link' => ['https://cloud/f/40', ['file', '40']],
			'file link with index.php' => ['https://cloud/index.php/f/40', ['file', '40']],
			'file in Files' => ['https://cloud/apps/files/files/40?dir=/Cases&openfile=true', ['file', '40']],
			'file by fileid' => ['https://cloud/index.php/apps/files/?dir=/Cases&fileid=40', ['file', '40']],
			'view is not a link end' => ['https://cloud/apps/tables/#/view/5', null],
			'another instance' => ['https://other/apps/tables/#/table/3/row/7', null],
			'another app' => ['https://cloud/apps/deck/#/board/1/card/2', null],
		];
	}

	public function testOnlyAnObjectTheUserMayOpenMayBeLinked(): void {
		$this->permissions->method('canAccessNodeById')->with(Application::NODE_TYPE_TABLE, 3, 'bob')->willReturnOnConsecutiveCalls(true, false);

		$this->assertTrue($this->targets->mayLink('tables_table', '3', 'bob'));
		$this->assertFalse($this->targets->mayLink('tables_table', '3', 'bob'));
		$this->assertTrue($this->targets->mayLink('deck-card', '2', 'bob'), 'a kind Tables does not know is left to its own app');
	}

	public function testAnApplicationOpensOnlyForSomeoneWithAccess(): void {
		$this->permissions->method('canAccessContextById')->with(2, 'bob')->willReturnOnConsecutiveCalls(true, false);

		$this->assertSame('https://cloud/tables.page.index#/application/2', $this->targets->openUrl('tables_application', '2', 'bob'));
		$this->assertNull($this->targets->openUrl('tables_application', '2', 'bob'));
	}

	public function testARowIsSummarisedByItsFirstTextAndItsTable(): void {
		$this->rowMapper->method('getTableIdForRow')->with(7)->willReturn(3);
		$this->columnMapper->method('findAllByTable')->with(3)->willReturn([]);
		$row = new Row2();
		$row->setData([['columnId' => 1, 'value' => 12], ['columnId' => 2, 'value' => '<p>Permit Main Street 12</p>']]);
		$this->rowMapper->method('find')->with(7, [])->willReturn($row);
		$table = new Table();
		$table->setTitle('Permits');
		$this->tableMapper->method('find')->with(3)->willReturn($table);

		$this->assertSame(['title' => 'Permit Main Street 12', 'table' => 'Permits'], $this->targets->summary('tables_row', '7', 'bob'));
	}

	public function testAFileIsSummarisedByItsNameAndType(): void {
		$node = $this->createMock(Node::class);
		$node->method('getName')->willReturn('permit.pdf');
		$node->method('getMimetype')->willReturn('application/pdf');
		$this->userFolder->method('getFirstNodeById')->with(40)->willReturn($node);

		$this->assertSame(['title' => 'permit.pdf', 'mimetype' => 'application/pdf'], $this->targets->summary('file', '40', 'bob'));
	}

	public function testAnApplicationIsSummarisedByItsName(): void {
		$application = new Context();
		$application->setName('Permits');
		$this->contextMapper->method('findById')->with(2, 'bob', false)->willReturn($application);

		$this->assertSame(['title' => 'Permits'], $this->targets->summary('tables_application', '2', 'bob'));
	}

	public function testAGoneObjectOrAKindTablesDoesNotKnowHasNoSummary(): void {
		$this->tableMapper->method('find')->willThrowException(new DoesNotExistException('gone'));

		$this->assertSame([], $this->targets->summary('tables_table', '3', 'bob'));
		$this->assertSame([], $this->targets->summary('deck-card', '2', 'bob'));
	}
}
