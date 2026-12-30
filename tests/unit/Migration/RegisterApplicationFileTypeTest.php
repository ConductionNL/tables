<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Migration;

use OCA\Tables\Migration\RegisterApplicationFileType;
use OCP\Files\IMimeTypeLoader;
use OCP\Migration\IOutput;
use PHPUnit\Framework\TestCase;

class RegisterApplicationFileTypeTest extends TestCase {
	private string $directory;

	protected function setUp(): void {
		$this->directory = sys_get_temp_dir() . '/tables-mimetype-' . bin2hex(random_bytes(4));
		mkdir($this->directory);
	}

	protected function tearDown(): void {
		@unlink($this->directory . '/mimetypemapping.json');
		@rmdir($this->directory);
	}

	public function testTheExtensionIsAddedNextToExistingMappingsAndExistingFilesAreUpdated(): void {
		file_put_contents($this->directory . '/mimetypemapping.json', '{"foo":["text/x-foo"]}');
		$loader = $this->createMock(IMimeTypeLoader::class);
		$loader->method('getId')->with('application/vnd.nextcloud.tables.app+zip')->willReturn(77);
		$loader->expects($this->once())->method('updateFilecache')->with('tablesapp', 77)->willReturn(2);
		$output = $this->createMock(IOutput::class);
		$output->expects($this->once())->method('info')->with($this->stringContains('2 existing files updated'));

		(new RegisterApplicationFileType($loader, $this->directory))->run($output);

		$this->assertSame(
			['foo' => ['text/x-foo'], 'tablesapp' => ['application/vnd.nextcloud.tables.app+zip']],
			json_decode((string)file_get_contents($this->directory . '/mimetypemapping.json'), true),
		);
	}

	public function testWithoutAMappingFileOneIsWritten(): void {
		$loader = $this->createMock(IMimeTypeLoader::class);
		$loader->method('getId')->willReturn(1);

		(new RegisterApplicationFileType($loader, $this->directory))->run($this->createMock(IOutput::class));

		$this->assertSame(['tablesapp' => ['application/vnd.nextcloud.tables.app+zip']], json_decode((string)file_get_contents($this->directory . '/mimetypemapping.json'), true));
	}

	public function testABrokenMappingFileIsLeftAloneWithAWarning(): void {
		file_put_contents($this->directory . '/mimetypemapping.json', '{broken');
		$loader = $this->createMock(IMimeTypeLoader::class);
		$loader->expects($this->never())->method('updateFilecache');
		$output = $this->createMock(IOutput::class);
		$output->expects($this->once())->method('warning');

		(new RegisterApplicationFileType($loader, $this->directory))->run($output);

		$this->assertSame('{broken', file_get_contents($this->directory . '/mimetypemapping.json'));
	}

	public function testTheStepRunsOnAFreshInstallAndOnEveryUpgrade(): void {
		$info = simplexml_load_string((string)file_get_contents(__DIR__ . '/../../../appinfo/info.xml'));
		$this->assertNotFalse($info);

		foreach (['install', 'post-migration'] as $phase) {
			$steps = [];
			foreach ($info->{'repair-steps'}->{$phase}->step ?? [] as $step) {
				$steps[] = (string)$step;
			}
			$this->assertContains(RegisterApplicationFileType::class, $steps, $phase);
		}
	}
}
