<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Service;

use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Service\GridWidgetTypes;
use OCA\Tables\Service\WidgetFileTypes;
use OCA\Tables\Service\WidgetService;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\NotPermittedException;
use OCP\IL10N;
use OCP\Security\ISecureRandom;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

final class WidgetFileTypesTest extends TestCase {
	private Folder&MockObject $userFolder;
	private WidgetService&MockObject $widgetService;
	private WidgetFileTypes $checker;

	protected function setUp(): void {
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnArgument(0);
		$this->userFolder = $this->createMock(Folder::class);
		$rootFolder = $this->createMock(IRootFolder::class);
		$rootFolder->method('getUserFolder')->with('alice')->willReturn($this->userFolder);
		$this->widgetService = $this->createMock(WidgetService::class);
		$this->checker = new WidgetFileTypes($rootFolder, new GridWidgetTypes($l10n, $this->createMock(ISecureRandom::class)), $this->widgetService);
	}

	private function fileOfType(string $mimeType, bool $readable = true): File {
		$file = $this->createMock(File::class);
		$file->method('getMimetype')->willReturn($mimeType);
		$file->method('isReadable')->willReturn($readable);
		return $file;
	}

	/**
	 * @param list<array<string, mixed>> $widgets the widgets page 5 holds
	 */
	private function storedWidgets(array $widgets): void {
		$this->widgetService->method('findByPageIds')->with([5])->willReturn([5 => $widgets]);
	}

	public function testAPdfIsRefusedAsTheFileOfAnImageWidget(): void {
		$this->userFolder->method('getFirstNodeById')->with(12)->willReturn($this->fileOfType('application/pdf'));

		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage('The file of widget 1 is application/pdf');
		$this->checker->assertFileTypes([['type' => 'text', 'settings' => []], ['type' => 'image', 'settings' => ['file' => '12']]], 'alice', 5);
	}

	public function testAnImageIsTakenByTheImageWidgetAndAVideoByTheVideoWidget(): void {
		$this->userFolder->method('getFirstNodeById')->willReturnMap([
			[12, $this->fileOfType('image/png')],
			[13, $this->fileOfType('video/mp4')],
		]);

		$this->checker->assertFileTypes([['type' => 'image', 'settings' => ['file' => '12']], ['type' => 'video', 'settings' => ['file' => 13]]], 'alice', 5);
		$this->addToAssertionCount(1);
	}

	public function testAVideoIsRefusedAsTheFileOfAnImageWidget(): void {
		$this->userFolder->method('getFirstNodeById')->willReturn($this->fileOfType('video/mp4'));

		$this->expectException(BadRequestError::class);
		$this->checker->assertFileTypes([['type' => 'image', 'settings' => ['file' => '13']]], 'alice', 5);
	}

	public function testANewFileTheSaverDoesNotHaveIsRefused(): void {
		$this->userFolder->method('getFirstNodeById')->willReturn(null);

		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage('The file of widget 0 cannot be read by you');
		$this->checker->assertFileTypes([['type' => 'image', 'settings' => ['file' => '99']]], 'alice', 5);
	}

	public function testANewFileTheSaverMayNotReadIsRefused(): void {
		$this->userFolder->method('getFirstNodeById')->willReturn($this->fileOfType('image/png', false));

		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage('The file of widget 0 cannot be read by you');
		$this->checker->assertFileTypes([['type' => 'image', 'settings' => ['file' => '99']]], 'alice', 5);
	}

	public function testANewFileIsRefusedWhenTheSaversFilesCannotBeOpened(): void {
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnArgument(0);
		$rootFolder = $this->createMock(IRootFolder::class);
		$rootFolder->method('getUserFolder')->willThrowException(new NotPermittedException());
		$checker = new WidgetFileTypes($rootFolder, new GridWidgetTypes($l10n, $this->createMock(ISecureRandom::class)), $this->widgetService);

		$this->expectException(BadRequestError::class);
		$checker->assertFileTypes([['type' => 'video', 'settings' => ['file' => '99']]], 'alice', 5);
	}

	public function testAFileThePageAlreadyShowsIsKeptAsItIsForASaverWhoCannotReadIt(): void {
		$this->storedWidgets([['id' => 8, 'type' => 'image', 'settings' => ['file' => '99', 'alt' => 'x']]]);
		$this->userFolder->expects($this->never())->method('getFirstNodeById');

		$this->checker->assertFileTypes([['id' => 8, 'type' => 'image', 'settings' => ['file' => 99, 'alt' => 'y']]], 'alice', 5);
		$this->addToAssertionCount(1);
	}

	public function testAFileThePageShowsInAnotherKindOfWidgetIsNew(): void {
		$this->storedWidgets([['id' => 8, 'type' => 'video', 'settings' => ['file' => '99']]]);
		$this->userFolder->method('getFirstNodeById')->willReturn(null);

		$this->expectException(BadRequestError::class);
		$this->checker->assertFileTypes([['id' => 8, 'type' => 'image', 'settings' => ['file' => '99']]], 'alice', 5);
	}

	public function testANewFileIsRefusedWhenLookingItUpIsNotPermitted(): void {
		$this->userFolder->method('getFirstNodeById')->willThrowException(new NotPermittedException());

		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage('The file of widget 0 cannot be read by you');
		$this->checker->assertFileTypes([['type' => 'image', 'settings' => ['file' => '99']]], 'alice', 5);
	}

	public function testAWidgetOfAnUnknownTypeIsLeftToTheWidgetValidation(): void {
		$this->userFolder->expects($this->never())->method('getFirstNodeById');
		$this->widgetService->expects($this->never())->method('findByPageIds');

		$this->checker->assertFileTypes([['type' => 'no-such-type', 'settings' => ['file' => '12']]], 'alice', 5);
	}

	public function testAFileSettingThatIsNoNodeIdIsLeftToTheWidgetValidation(): void {
		$this->userFolder->expects($this->never())->method('getFirstNodeById');

		$this->checker->assertFileTypes([
			['type' => 'image', 'settings' => ['file' => '']],
			['type' => 'image', 'settings' => ['file' => '12a']],
			['type' => 'video', 'settings' => ['file' => ['id' => 12]]],
			['type' => 'image', 'settings' => ['file' => '-12']],
		], 'alice', 5);
	}

	public function testASettingOfAnotherTypeHoldingDigitsIsNoFile(): void {
		$this->userFolder->expects($this->never())->method('getFirstNodeById');

		$this->checker->assertFileTypes([['type' => 'image', 'settings' => ['alt' => '12']]], 'alice', 5);
	}

	public function testTheFilePropertyOfAnotherWidgetTypeIsCheckedAgainstItsOwnTypes(): void {
		$this->userFolder->method('getFirstNodeById')->with(14)->willReturn($this->fileOfType('video/mp4'));

		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage('The file of widget 0 is video/mp4');
		$this->checker->assertFileTypes([['type' => 'header', 'settings' => ['backgroundImage' => '14']]], 'alice', 5);
	}

	public function testTheFilePropertyOfAnotherWidgetTypeTakesAFileOfItsTypes(): void {
		$this->userFolder->method('getFirstNodeById')->with(14)->willReturn($this->fileOfType('image/png'));

		$this->checker->assertFileTypes([['type' => 'header', 'settings' => ['backgroundImage' => '14']]], 'alice', 5);
		$this->addToAssertionCount(1);
	}
}
