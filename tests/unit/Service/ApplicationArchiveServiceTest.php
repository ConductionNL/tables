<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Service;

use OCA\Tables\Errors\PermissionError;
use OCA\Tables\Service\ApplicationArchiveService;
use OCA\Tables\Service\ManifestService;
use OCP\ITempManager;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use ZipArchive;

class ApplicationArchiveServiceTest extends TestCase {
	private ManifestService&MockObject $manifestService;
	private ITempManager&MockObject $tempManager;
	/** @var list<string> */
	private array $paths = [];

	protected function setUp(): void {
		$this->manifestService = $this->createMock(ManifestService::class);
		$this->tempManager = $this->createMock(ITempManager::class);
		$this->tempManager->method('getTemporaryFile')->willReturnCallback(function (): string {
			$path = (string)tempnam(sys_get_temp_dir(), 'tables-archive-test');
			$this->paths[] = $path;
			return $path;
		});
	}

	protected function tearDown(): void {
		foreach ($this->paths as $path) {
			@unlink($path);
		}
	}

	public function testTheZipHoldsTheManifestWithoutRowsAndOneRowsFilePerTable(): void {
		$structure = ['formatVersion' => 1, 'tables' => [['slug' => 'projects'], ['slug' => 'tasks']]];
		$rows = [
			'projects' => [['uuid' => 'p-1', 'cells' => ['name' => 'Alpha']]],
			'tasks' => [['uuid' => 't-1', 'cells' => ['project' => 'p-1']], ['uuid' => 't-2', 'cells' => []]],
		];
		$this->manifestService->expects($this->exactly(2))->method('export')
			->willReturnCallback(static fn (int $contextId, string $userId, array $rowsOf = []): array => $rowsOf === []
				? $structure
				: ($rowsOf === ['projects', 'tasks'] ? $structure + ['rows' => $rows] : throw new \LogicException('unexpected tables')));

		$entries = $this->unzip($this->service()->export(7, 'alice'));

		$this->assertSame(['manifest.json', 'rows/projects.json', 'rows/tasks.json'], array_keys($entries));
		$this->assertSame($structure, json_decode($entries['manifest.json'], true));
		$this->assertSame($rows['projects'], json_decode($entries['rows/projects.json'], true));
		$this->assertSame($rows['tasks'], json_decode($entries['rows/tasks.json'], true));
		$this->assertSame([], $this->leftoverTemporaryFiles());
	}

	public function testATableWithoutReadableRowsGetsAnEmptyRowsFile(): void {
		$structure = ['formatVersion' => 1, 'tables' => [['slug' => 'empty']]];
		$this->manifestService->method('export')->willReturnCallback(static fn (int $contextId, string $userId, array $rowsOf = []): array => $rowsOf === [] ? $structure : $structure + ['rows' => []]);

		$entries = $this->unzip($this->service()->export(7, 'alice'));

		$this->assertSame([], json_decode($entries['rows/empty.json'], true));
	}

	public function testAnApplicationWithoutOwnTablesIsExportedOnceWithOnlyTheManifest(): void {
		$structure = ['formatVersion' => 1, 'tables' => [], 'dependencies' => [['slug' => 'shared', 'title' => 'Shared']]];
		$this->manifestService->expects($this->once())->method('export')->with(7, 'alice')->willReturn($structure);

		$entries = $this->unzip($this->service()->export(7, 'alice'));

		$this->assertSame(['manifest.json'], array_keys($entries));
		$this->assertSame($structure, json_decode($entries['manifest.json'], true));
	}

	public function testAUserWhoMayNotManageGetsNoZip(): void {
		$this->manifestService->method('export')->willThrowException(new PermissionError('no'));
		$this->tempManager->expects($this->never())->method('getTemporaryFile');

		$this->expectException(PermissionError::class);
		$this->service()->export(7, 'reader');
	}

	private function service(): ApplicationArchiveService {
		return new ApplicationArchiveService($this->manifestService, $this->tempManager);
	}

	/** @return array<string, string> */
	private function unzip(string $contents): array {
		$path = (string)tempnam(sys_get_temp_dir(), 'tables-archive-read');
		$this->paths[] = $path;
		file_put_contents($path, $contents);
		$zip = new ZipArchive();
		$this->assertTrue($zip->open($path));
		$entries = [];
		for ($index = 0; $index < $zip->numFiles; $index++) {
			$name = (string)$zip->getNameIndex($index);
			$entries[$name] = (string)$zip->getFromName($name);
		}
		$zip->close();
		return $entries;
	}

	/** @return list<string> */
	private function leftoverTemporaryFiles(): array {
		return array_values(array_filter(array_slice($this->paths, 0, 1), 'file_exists'));
	}
}
