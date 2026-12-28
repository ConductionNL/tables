<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Service;

use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Errors\PermissionError;
use OCA\Tables\Service\ApplicationArchiveService;
use OCA\Tables\Service\ManifestService;
use OCP\IAppConfig;
use OCP\ITempManager;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use ZipArchive;

class ApplicationArchiveServiceTest extends TestCase {
	private ManifestService&MockObject $manifestService;
	private ITempManager&MockObject $tempManager;
	/** @var array<string, int> */
	private array $limits = [];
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

	public function testReadingTheExportGivesBackTheManifestWithItsRows(): void {
		$structure = ['formatVersion' => 1, 'tables' => [['slug' => 'projects']]];
		$rows = ['projects' => [['uuid' => 'p-1', 'cells' => ['name' => 'Alpha']]]];
		$this->manifestService->method('export')->willReturnCallback(static fn (int $contextId, string $userId, array $rowsOf = []): array => $rowsOf === [] ? $structure : $structure + ['rows' => $rows]);

		$manifest = $this->service()->read($this->write($this->service()->export(7, 'alice')));

		$this->assertSame($structure + ['rows' => $rows], $manifest);
	}

	public function testRowsInsideManifestJsonAreIgnoredInFavourOfTheRowsFiles(): void {
		$path = $this->zipOf(['manifest.json' => '{"formatVersion":1,"rows":{"x":[{"uuid":"forged"}]}}', 'rows/x.json' => '[{"uuid":"real","cells":{}}]']);

		$this->assertSame(['formatVersion' => 1, 'rows' => ['x' => [['uuid' => 'real', 'cells' => []]]]], $this->service()->read($path));
	}

	/** @return array<string, array{0: array<string, string>, 1: array<string, int>, 2: string}> */
	public static function refusedArchives(): array {
		$manifest = ['manifest.json' => '{"formatVersion":1}'];
		return [
			'no manifest' => [['rows/x.json' => '[]'], [], 'has no manifest.json'],
			'an unexpected file' => [$manifest + ['../evil.php' => '<?php'], [], 'unexpected file'],
			'a rows file outside rows/' => [$manifest + ['x.json' => '[]'], [], 'unexpected file'],
			'invalid JSON' => [['manifest.json' => '{'], [], 'not valid JSON'],
			'a scalar manifest' => [['manifest.json' => '1'], [], 'not a JSON object'],
			'too many files' => [$manifest + ['rows/a.json' => '[]', 'rows/b.json' => '[]'], ['archive_max_entries' => 2], 'more files than the limit'],
			'too large unpacked' => [['manifest.json' => '{"formatVersion":1,"pad":"' . str_repeat('a', 2000) . '"}'], ['archive_max_unpacked_bytes' => 1000], 'unpacks to more than the size limit'],
			'too large packed' => [$manifest, ['archive_max_bytes' => 10], 'larger than the size limit'],
		];
	}

	/**
	 * @param array<string, string> $files
	 * @param array<string, int> $limits
	 * @dataProvider refusedArchives
	 */
	public function testAnArchiveThatIsNotAnApplicationZipOrTooLargeIsRefused(array $files, array $limits, string $reason): void {
		$this->limits = $limits;
		$path = $this->zipOf($files);

		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage($reason);
		$this->service()->read($path);
	}

	public function testAFileThatIsNotAZipIsRefused(): void {
		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage('not a ZIP file');
		$this->service()->read($this->write('plain text'));
	}

	public function testAZeroOrNegativeLimitFallsBackToTheDefault(): void {
		$this->limits = ['archive_max_bytes' => 0, 'archive_max_entries' => -1, 'archive_max_unpacked_bytes' => 0];

		$this->assertSame(['formatVersion' => 1], $this->service()->read($this->zipOf(['manifest.json' => '{"formatVersion":1}'])));
	}

	/** @param array<string, string> $files */
	private function zipOf(array $files): string {
		$path = (string)tempnam(sys_get_temp_dir(), 'tables-archive-in');
		$this->paths[] = $path;
		$zip = new ZipArchive();
		$zip->open($path, ZipArchive::OVERWRITE);
		foreach ($files as $name => $contents) {
			$zip->addFromString($name, $contents);
		}
		$zip->close();
		return $path;
	}

	private function write(string $contents): string {
		$path = (string)tempnam(sys_get_temp_dir(), 'tables-archive-in');
		$this->paths[] = $path;
		file_put_contents($path, $contents);
		return $path;
	}

	private function service(): ApplicationArchiveService {
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getValueInt')->willReturnCallback(fn (string $app, string $key, int $default): int => $this->limits[$key] ?? $default);
		return new ApplicationArchiveService($this->manifestService, $this->tempManager, $appConfig);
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
