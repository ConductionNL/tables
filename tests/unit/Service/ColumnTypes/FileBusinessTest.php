<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Service\ColumnTypes;

use OCA\Tables\Db\Column;
use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Errors\NotFoundError;
use OCA\Tables\Service\ColumnTypes\FileBusiness;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class FileBusinessTest extends TestCase {
	private IRootFolder&MockObject $rootFolder;
	private Folder&MockObject $userFolder;
	private FileBusiness $business;
	private Column $column;

	protected function setUp(): void {
		$this->rootFolder = $this->createMock(IRootFolder::class);
		$this->userFolder = $this->createMock(Folder::class);
		$this->rootFolder->method('getUserFolder')->with('alice')->willReturn($this->userFolder);
		$this->business = new FileBusiness($this->createMock(LoggerInterface::class), $this->rootFolder);
		$this->column = new Column();
		$this->column->setId(3);
		$this->column->setType(Column::TYPE_FILE);
	}

	private function file(string $mimetype, bool $readable = true): File&MockObject {
		$file = $this->createMock(File::class);
		$file->method('getMimetype')->willReturn($mimetype);
		$file->method('isReadable')->willReturn($readable);
		return $file;
	}

	public function testReadableFileIsAccepted(): void {
		$this->userFolder->method('getFirstNodeById')->with(42)->willReturn($this->file('application/pdf'));
		$this->business->validateValue(42, $this->column, 'alice', 1, null);
		$this->business->validateValue('42', $this->column, 'alice', 1, null);
		$this->business->validateValue(['id' => 42, 'name' => 'a.pdf'], $this->column, 'alice', 1, null);
		$this->addToAssertionCount(1);
	}

	public function testEmptyValueNeedsNoFile(): void {
		$this->rootFolder->expects($this->never())->method('getUserFolder');
		$this->business->validateValue(null, $this->column, 'alice', 1, null);
		$this->business->validateValue('', $this->column, 'alice', 1, null);
	}

	public function testValueThatIsNotAnIdIsRefused(): void {
		$this->expectException(BadRequestError::class);
		$this->business->validateValue('report.pdf', $this->column, 'alice', 1, null);
	}

	public function testFileOutsideTheUsersFolderAnswersNotFound(): void {
		$this->userFolder->method('getFirstNodeById')->willReturn(null);
		$this->rootFolder->expects($this->never())->method('getFirstNodeById');
		$this->expectException(NotFoundError::class);
		$this->business->validateValue(42, $this->column, 'alice', 1, null);
	}

	public function testUnreadableFileAnswersNotFoundAsAMissingFileDoes(): void {
		$this->userFolder->method('getFirstNodeById')->willReturn($this->file('application/pdf', false));
		$this->expectException(NotFoundError::class);
		$this->expectExceptionMessage('The file does not exist.');
		$this->business->validateValue(42, $this->column, 'alice', 1, null);
	}

	public function testFolderIsRefusedWhenEveryTypeIsAccepted(): void {
		$folder = $this->createMock(Folder::class);
		$folder->method('getMimetype')->willReturn('httpd/unix-directory');
		$folder->method('isReadable')->willReturn(true);
		$this->userFolder->method('getFirstNodeById')->with(42)->willReturn($folder);
		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage('Expected the id of a file, not a folder.');
		$this->business->validateValue(42, $this->column, 'alice', 1, null);
	}

	public function testAcceptedTypesAreEnforced(): void {
		$this->column->setCustomSettings(json_encode([FileBusiness::SETTING_ACCEPTED_TYPES => ['image/*', 'application/pdf']]));
		$this->userFolder->method('getFirstNodeById')->willReturnMap([
			[1, $this->file('image/png')],
			[2, $this->file('application/pdf')],
			[3, $this->file('text/plain')],
		]);
		$this->business->validateValue(1, $this->column, 'alice', 1, null);
		$this->business->validateValue(2, $this->column, 'alice', 1, null);
		$this->expectException(BadRequestError::class);
		$this->business->validateValue(3, $this->column, 'alice', 1, null);
	}

	public function testParseValueStoresTheIdOnly(): void {
		$this->assertSame('42', $this->business->parseValue(['id' => 42, 'name' => 'a.pdf'], $this->column));
		$this->assertSame('null', $this->business->parseValue('', $this->column));
		$this->assertTrue($this->business->canBeParsed('42', $this->column));
		$this->assertFalse($this->business->canBeParsed('a.pdf', $this->column));
	}
}
