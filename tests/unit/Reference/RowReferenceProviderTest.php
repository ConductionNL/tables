<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Reference;

use OCA\Tables\Db\Row2;
use OCA\Tables\Db\Table;
use OCA\Tables\Errors\PermissionError;
use OCA\Tables\Link\TablesUrl;
use OCA\Tables\Reference\RowReferenceProvider;
use OCA\Tables\Service\RowService;
use OCA\Tables\Service\TableService;
use OCP\IL10N;
use OCP\IURLGenerator;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class RowReferenceProviderTest extends TestCase {
	private RowService&MockObject $rowService;
	private TableService&MockObject $tableService;

	protected function setUp(): void {
		$this->rowService = $this->createMock(RowService::class);
		$this->tableService = $this->createMock(TableService::class);
	}

	private function provider(?string $userId = 'alice'): RowReferenceProvider {
		$urls = $this->createMock(IURLGenerator::class);
		$urls->method('getAbsoluteURL')->willReturnCallback(fn (string $path) => 'https://cloud' . $path);
		$urls->method('imagePath')->willReturn('/apps/tables/img/app-dark.svg');
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(fn (string $text, array $args = []) => vsprintf($text, $args));
		return new RowReferenceProvider($urls, $this->rowService, $this->tableService, $l10n, new TablesUrl($urls), $userId);
	}

	private function row(array $data): Row2 {
		$row = new Row2();
		$row->setId(7);
		$row->setTableId(3);
		$row->setData($data);
		return $row;
	}

	public function testOnlyARowLinkOfThisInstanceMatches(): void {
		$provider = $this->provider();

		$this->assertTrue($provider->matchReference('https://cloud/apps/tables/#/table/3/row/7'));
		$this->assertTrue($provider->matchReference('https://cloud/index.php/apps/tables/#/table/3/row/7'));
		$this->assertTrue($provider->matchReference('https://cloud/apps/tables/#/view/5/row/7'));
		$this->assertTrue($provider->matchReference('https://cloud/apps/tables/#/application/2/page/4/row/7'));
		$this->assertFalse($provider->matchReference('https://cloud/apps/tables/#/table/3'));
		$this->assertFalse($provider->matchReference('https://other/apps/tables/#/table/3/row/7'));
	}

	public function testAReaderSeesTheRowTitleAndItsTable(): void {
		$this->rowService->method('find')->with(7)->willReturn($this->row([
			['columnId' => 1, 'value' => 4],
			['columnId' => 2, 'value' => ' <p>Permit Main Street 12</p> '],
		]));
		$table = new Table();
		$table->setTitle('Permits');
		$table->setEmoji('🏗');
		$this->tableService->method('find')->with(3, true, 'alice')->willReturn($table);

		$reference = $this->provider()->resolveReference('https://cloud/apps/tables/#/table/3/row/7');

		$this->assertNotNull($reference);
		$this->assertSame('Permit Main Street 12', $reference->getTitle());
		$this->assertSame('🏗 Permits', $reference->getDescription());
		$this->assertSame('tables_row', $reference->getRichObjectType());
		$this->assertSame(['id' => 7, 'tableId' => 3], array_intersect_key($reference->getRichObject(), ['id' => 0, 'tableId' => 0]));
	}

	public function testARowWithoutTextIsNamedByItsId(): void {
		$this->rowService->method('find')->willReturn($this->row([['columnId' => 1, 'value' => 4]]));
		$table = new Table();
		$table->setTitle('Permits');
		$this->tableService->method('find')->willReturn($table);

		$this->assertSame('Row 7', $this->provider()->resolveReference('https://cloud/apps/tables/#/table/3/row/7')?->getTitle());
	}

	public function testSomeoneWhoMayNotReadTheRowGetsNoPreview(): void {
		$this->rowService->method('find')->willThrowException(new PermissionError('no'));
		$this->tableService->expects($this->never())->method('find');

		$this->assertNull($this->provider()->resolveReference('https://cloud/apps/tables/#/table/3/row/7'));
	}

	public function testThePreviewIsCachedPerUser(): void {
		$this->assertSame('alice', $this->provider()->getCacheKey('https://cloud/apps/tables/#/table/3/row/7'));
		$this->assertSame('bob', $this->provider('bob')->getCacheKey('https://cloud/apps/tables/#/table/3/row/7'));
	}
}
