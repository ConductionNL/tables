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
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\IL10N;
use OCP\Security\ISecureRandom;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

final class WidgetFileTypesTest extends TestCase {
	private Folder&MockObject $userFolder;
	private WidgetFileTypes $checker;

	protected function setUp(): void {
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnArgument(0);
		$this->userFolder = $this->createMock(Folder::class);
		$rootFolder = $this->createMock(IRootFolder::class);
		$rootFolder->method('getUserFolder')->with('alice')->willReturn($this->userFolder);
		$this->checker = new WidgetFileTypes($rootFolder, new GridWidgetTypes($l10n, $this->createMock(ISecureRandom::class)));
	}

	private function fileOfType(string $mimeType): File {
		$file = $this->createMock(File::class);
		$file->method('getMimetype')->willReturn($mimeType);
		return $file;
	}

	public function testAPdfIsRefusedAsTheFileOfAnImageWidget(): void {
		$this->userFolder->method('getFirstNodeById')->with(12)->willReturn($this->fileOfType('application/pdf'));

		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage('The file of widget 1 is application/pdf');
		$this->checker->assertFileTypes([['type' => 'text', 'settings' => []], ['type' => 'image', 'settings' => ['file' => '12']]], 'alice');
	}

	public function testAnImageIsTakenByTheImageWidgetAndAVideoByTheVideoWidget(): void {
		$this->userFolder->method('getFirstNodeById')->willReturnMap([
			[12, $this->fileOfType('image/png')],
			[13, $this->fileOfType('video/mp4')],
		]);

		$this->checker->assertFileTypes([['type' => 'image', 'settings' => ['file' => '12']], ['type' => 'video', 'settings' => ['file' => 13]]], 'alice');
		$this->addToAssertionCount(1);
	}

	public function testAVideoIsRefusedAsTheFileOfAnImageWidget(): void {
		$this->userFolder->method('getFirstNodeById')->willReturn($this->fileOfType('video/mp4'));

		$this->expectException(BadRequestError::class);
		$this->checker->assertFileTypes([['type' => 'image', 'settings' => ['file' => '13']]], 'alice');
	}

	public function testAFileTheSaverCannotReadIsLeftToTheCheckWhenShown(): void {
		$this->userFolder->method('getFirstNodeById')->willReturn(null);

		$this->checker->assertFileTypes([['type' => 'image', 'settings' => ['file' => '99']]], 'alice');
		$this->addToAssertionCount(1);
	}
}
