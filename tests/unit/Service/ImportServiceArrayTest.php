<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Service;

use OCA\Tables\Db\Column;
use OCA\Tables\Db\Row2;
use OCA\Tables\Helper\CircleHelper;
use OCA\Tables\Helper\ColumnsHelper;
use OCA\Tables\Helper\UserHelper;
use OCA\Tables\Service\ColumnService;
use OCA\Tables\Service\ImportService;
use OCA\Tables\Service\PermissionsService;
use OCA\Tables\Service\RowService;
use OCA\Tables\Service\Support\AuditLogServiceInterface;
use OCA\Tables\Service\TableService;
use OCA\Tables\Service\ViewService;
use OCP\BackgroundJob\IJobList;
use OCP\Files\AppData\IAppDataFactory;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IAppData;
use OCP\Files\IFilenameValidator;
use OCP\Files\IRootFolder;
use OCP\Files\Storage\IStorage;
use OCP\IL10N;
use OCP\ITempManager;
use OCP\IUserManager;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * A CSV file holds an array cell as a JSON list, which is imported with its order and duplicates.
 */
class ImportServiceArrayTest extends TestCase {
	private const TABLE_ID = 3;

	private string $csvFile;

	protected function setUp(): void {
		$this->csvFile = tempnam(sys_get_temp_dir(), 'tables-import') . '.csv';
		file_put_contents($this->csvFile, implode("\n", [
			'Emails,Scores',
			'"[""b@example.org"",""a@example.org"",""b@example.org""]","[2.5,1,2.5]"',
			'a@example.org,"[1,""many""]"',
			'"[]",[3]',
		]) . "\n");
	}

	protected function tearDown(): void {
		unlink($this->csvFile);
	}

	public function testArraysAreImportedFromJsonListsOnly(): void {
		$created = [];
		$rowService = $this->createMock(RowService::class);
		$rowService->method('create')->willReturnCallback(static function (int $tableId, ?int $viewId, array $data) use (&$created): Row2 {
			$created[] = array_column($data, 'value', 'columnId');
			return new Row2();
		});

		$stats = $this->createImportService($rowService)->importV2('alice', ImportService::IMPORT_TYPE_USER_FILE, 'arrays.csv', self::TABLE_ID, null);

		$this->assertSame(3, $stats->insertedRowsCount);
		// a plain value and a list with an element that is no number are no array cells and import empty
		$this->assertSame(2, $stats->errorsParsingCount);
		$this->assertSame(['b@example.org', 'a@example.org', 'b@example.org'], $created[0][11]);
		$this->assertEquals([2.5, 1, 2.5], $created[0][12]);
		$this->assertNull($created[1][11]);
		$this->assertNull($created[1][12]);
		$this->assertSame([], $created[2][11]);
		$this->assertEquals([3], $created[2][12]);
	}

	private function createImportService(RowService $rowService): ImportService {
		$storage = $this->createMock(IStorage::class);
		$storage->method('getLocalFile')->willReturn($this->csvFile);
		$file = $this->createMock(File::class);
		$file->method('getStorage')->willReturn($storage);
		$file->method('getInternalPath')->willReturn('arrays.csv');
		// getUserFolder() returns an IUserFolder from Nextcloud 36 on
		$userFolder = $this->createMock(interface_exists(\OCP\Files\IUserFolder::class) ? \OCP\Files\IUserFolder::class : Folder::class);
		$userFolder->method('get')->willReturn($file);
		$rootFolder = $this->createMock(IRootFolder::class);
		$rootFolder->method('getUserFolder')->willReturn($userFolder);

		$emails = new Column();
		$emails->setId(11);
		$emails->setTitle('Emails');
		$emails->setType(Column::TYPE_ARRAY);
		$emails->setSubtype('text-line');
		$scores = new Column();
		$scores->setId(12);
		$scores->setTitle('Scores');
		$scores->setType(Column::TYPE_ARRAY);
		$scores->setSubtype('number');
		$columnService = $this->createMock(ColumnService::class);
		$columnService->method('findOrCreateColumnsByTitleForTableAsArray')->willReturn([$emails, $scores]);

		$columnsHelper = new ColumnsHelper($this->createMock(UserHelper::class), $this->createMock(CircleHelper::class));

		$appDataFactory = $this->createMock(IAppDataFactory::class);
		$appDataFactory->method('get')->willReturn($this->createMock(IAppData::class));
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(static fn (string $text, array $parameters = []): string => vsprintf($text, $parameters));

		return new ImportService(
			$this->createMock(PermissionsService::class),
			$this->createMock(LoggerInterface::class),
			'alice',
			$rootFolder,
			$columnService,
			$rowService,
			$this->createMock(TableService::class),
			$this->createMock(ViewService::class),
			$this->createMock(IUserManager::class),
			$columnsHelper,
			$this->createMock(IJobList::class),
			$this->createMock(ITempManager::class),
			$this->createMock(IFilenameValidator::class),
			$appDataFactory,
			$this->createMock(AuditLogServiceInterface::class),
			new \OCA\Tables\RowAudit\RowAuditScope(),
			$l10n,
		);
	}
}
