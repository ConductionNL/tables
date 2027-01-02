<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Service;

use OCA\Tables\Db\Column;
use OCA\Tables\Db\Row2;
use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Errors\InternalError;
use OCA\Tables\Errors\PermissionError;
use OCA\Tables\Helper\ColumnsHelper;
use OCA\Tables\Service\ColumnService;
use OCA\Tables\Service\ColumnTypes\IColumnTypeBusiness;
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

class ImportServiceRowErrorsTest extends TestCase {
	private const TABLE_ID = 3;

	private string $csvFile;
	private bool $mandatory = false;

	protected function setUp(): void {
		$this->csvFile = tempnam(sys_get_temp_dir(), 'tables-import') . '.csv';
		file_put_contents($this->csvFile, "Mail\nzed@example.org\nnot an address\nyara@example.org\n");
	}

	protected function tearDown(): void {
		unlink($this->csvFile);
	}

	public function testStoresTheValidRowsAndListsTheRefusedOnes(): void {
		$rowService = $this->createMock(RowService::class);
		$rowService->expects($this->exactly(3))->method('create')->willReturnCallback(static function (int $tableId, ?int $viewId, array $data): Row2 {
			if ($data[0]['value'] === 'not an address') {
				throw new BadRequestError('Validation failed: Mail did not match the criteria for Email address, such as jane@example.org');
			}
			return new Row2();
		});

		$stats = $this->createImportService($rowService)->importV2('alice', ImportService::IMPORT_TYPE_USER_FILE, 'mails.csv', self::TABLE_ID, null);

		$this->assertSame(2, $stats->insertedRowsCount);
		$this->assertSame(1, $stats->errorsCount);
		$this->assertSame([
			['row' => 3, 'message' => 'Validation failed: Mail did not match the criteria for Email address, such as jane@example.org'],
		], $stats->rowErrors);
	}

	public function testListsRowsRefusedForOtherReasonsToo(): void {
		file_put_contents($this->csvFile, "Mail,Note\nzed@example.org,a\n,b\nyara@example.org,c\n");
		$this->mandatory = true;
		$rowService = $this->createMock(RowService::class);
		$rowService->method('create')->willReturnCallback(static function (int $tableId, ?int $viewId, array $data): Row2 {
			if ($data[0]['value'] === 'yara@example.org') {
				throw new InternalError('The cells cannot be written');
			}
			return new Row2();
		});

		$stats = $this->createImportService($rowService)->importV2('alice', ImportService::IMPORT_TYPE_USER_FILE, 'mails.csv', self::TABLE_ID, null);

		$this->assertSame(1, $stats->insertedRowsCount);
		$this->assertSame(2, $stats->errorsCount);
		$this->assertSame([
			['row' => 3, 'message' => 'Mail is mandatory but has no value.'],
			['row' => 4, 'message' => 'The row could not be stored because of an internal error.'],
		], $stats->rowErrors);
	}

	public function testListsRowsWithAnInvalidIdOrWithoutPermission(): void {
		file_put_contents($this->csvFile, "ID,Mail\nabc,zed@example.org\n,yara@example.org\n,xavier@example.org\n");
		$rowService = $this->createMock(RowService::class);
		$rowService->method('create')->willReturnCallback(static function (int $tableId, ?int $viewId, array $data): Row2 {
			if ($data[0]['value'] === 'yara@example.org') {
				throw new PermissionError('No permission to create rows');
			}
			return new Row2();
		});

		$stats = $this->createImportService($rowService)->importV2('alice', ImportService::IMPORT_TYPE_USER_FILE, 'mails.csv', self::TABLE_ID, null);

		$this->assertSame(1, $stats->insertedRowsCount);
		$this->assertSame(2, $stats->errorsCount);
		$this->assertSame([
			['row' => 2, 'message' => 'The ID abc is not a number.'],
			['row' => 3, 'message' => 'You are not allowed to store this row.'],
		], $stats->rowErrors);
	}

	private function createImportService(RowService $rowService): ImportService {
		$storage = $this->createMock(IStorage::class);
		$storage->method('getLocalFile')->willReturn($this->csvFile);
		$file = $this->createMock(File::class);
		$file->method('getStorage')->willReturn($storage);
		$file->method('getInternalPath')->willReturn('mails.csv');
		// getUserFolder() returns an IUserFolder from Nextcloud 36 on
		$userFolder = $this->createMock(interface_exists(\OCP\Files\IUserFolder::class) ? \OCP\Files\IUserFolder::class : Folder::class);
		$userFolder->method('get')->willReturn($file);
		$rootFolder = $this->createMock(IRootFolder::class);
		$rootFolder->method('getUserFolder')->willReturn($userFolder);

		$mail = new Column();
		$mail->setId(11);
		$mail->setTitle('Mail');
		$mail->setType(Column::TYPE_TEXT);
		$mail->setSubtype(Column::SUBTYPE_TEXT_LINE);
		$mail->setFormat('email');
		$mail->setMandatory($this->mandatory);
		$columnService = $this->createMock(ColumnService::class);
		$note = new Column();
		$note->setId(12);
		$note->setTitle('Note');
		$note->setType(Column::TYPE_TEXT);
		$note->setSubtype(Column::SUBTYPE_TEXT_LINE);
		$idColumn = new Column();
		$idColumn->setId(Column::TYPE_META_ID);
		$columns = ['Mail' => $mail, 'Note' => $note, 'ID' => $idColumn];
		$columnService->method('findOrCreateColumnsByTitleForTableAsArray')->willReturnCallback(
			static fn (?int $tableId, ?int $viewId, array $titles): array => array_map(static fn (string $title): Column => $columns[$title], $titles),
		);

		$business = $this->createMock(IColumnTypeBusiness::class);
		$business->method('canBeParsedDisplayValue')->willReturn(true);
		$business->method('parseDisplayValue')->willReturnCallback(static fn (mixed $value): string => json_encode($value));
		$columnsHelper = $this->createMock(ColumnsHelper::class);
		$columnsHelper->method('getColumnBusinessObject')->willReturn($business);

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
			$l10n,
			new \OCA\Tables\RowAudit\RowAuditScope(),
		);
	}
}
