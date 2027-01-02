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
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IFilenameValidator;
use OCP\Files\IRootFolder;
use OCP\Files\Storage\ISharedStorage;
use OCP\IAppConfig;
use OCP\ITempManager;
use OCP\Share\IAttributes;
use OCP\Share\IShare;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use ZipArchive;

class ApplicationArchiveServiceTest extends TestCase {
	private ManifestService&MockObject $manifestService;
	private ITempManager&MockObject $tempManager;
	private Folder&MockObject $userFolder;
	/** @var array<string, int> */
	private array $limits = [];
	/** @var list<string> */
	private array $paths = [];

	protected function setUp(): void {
		$this->manifestService = $this->createMock(ManifestService::class);
		$this->tempManager = $this->createMock(ITempManager::class);
		$this->userFolder = $this->createMock(Folder::class);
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

	public function testTheZipSplitsTheManifestAndHoldsOneRowsFilePerTable(): void {
		$structure = ['formatVersion' => 1, 'tables' => [['slug' => 'projects'], ['slug' => 'tasks']], 'pages' => [['slug' => 'home']], 'menu' => [['page' => 'home']]];
		$rows = [
			'projects' => [['uuid' => 'p-1', 'cells' => ['name' => 'Alpha']]],
			'tasks' => [['uuid' => 't-1', 'cells' => ['project' => 'p-1']], ['uuid' => 't-2', 'cells' => []]],
		];
		$this->manifestService->expects($this->exactly(2))->method('export')
			->willReturnCallback(static fn (int $contextId, string $userId, array $rowsOf = []): array => $rowsOf === []
				? $structure
				: ($rowsOf === ['projects', 'tasks'] ? $structure + ['rows' => $rows] : throw new \LogicException('unexpected tables')));

		$entries = $this->unzip($this->exported('alice'));

		$this->assertSame(['application.json', 'tables/projects.json', 'tables/tasks.json', 'pages.json', 'rows/projects.json', 'rows/tasks.json'], array_keys($entries));
		$this->assertSame(['formatVersion' => 1, 'tables' => ['projects', 'tasks']], json_decode($entries['application.json'], true));
		$this->assertSame(['slug' => 'tasks'], json_decode($entries['tables/tasks.json'], true));
		$this->assertSame(['pages' => [['slug' => 'home']], 'menu' => [['page' => 'home']]], json_decode($entries['pages.json'], true));
		$this->assertSame($rows['projects'], json_decode($entries['rows/projects.json'], true));
		$this->assertSame($rows['tasks'], json_decode($entries['rows/tasks.json'], true));
		$this->assertSame([], $this->leftoverTemporaryFiles());
	}

	public function testATableWithoutReadableRowsGetsAnEmptyRowsFile(): void {
		$structure = ['formatVersion' => 1, 'tables' => [['slug' => 'empty']]];
		$this->manifestService->method('export')->willReturnCallback(static fn (int $contextId, string $userId, array $rowsOf = []): array => $rowsOf === [] ? $structure : $structure + ['rows' => []]);

		$entries = $this->unzip($this->exported('alice'));

		$this->assertSame([], json_decode($entries['rows/empty.json'], true));
	}

	public function testAnApplicationWithoutOwnTablesIsExportedOnceWithoutTableFiles(): void {
		$structure = ['formatVersion' => 1, 'tables' => [], 'dependencies' => [['slug' => 'shared', 'title' => 'Shared']]];
		$this->manifestService->expects($this->once())->method('export')->with(7, 'alice')->willReturn($structure);

		$entries = $this->unzip($this->exported('alice'));

		$this->assertSame(['application.json', 'pages.json'], array_keys($entries));
		$this->assertSame(['formatVersion' => 1, 'dependencies' => [['slug' => 'shared', 'title' => 'Shared']], 'tables' => []], json_decode($entries['application.json'], true));
	}

	public function testAUserWhoMayNotManageGetsNoZip(): void {
		$this->manifestService->method('export')->willThrowException(new PermissionError('no'));
		$this->tempManager->expects($this->never())->method('getTemporaryFile');

		$this->expectException(PermissionError::class);
		$this->service()->exportFile(7, 'reader');
	}

	public function testReadingTheExportGivesBackTheManifestWithItsRows(): void {
		$structure = ['formatVersion' => 1, 'tables' => [['slug' => 'projects']], 'pages' => [], 'menu' => []];
		$rows = ['projects' => [['uuid' => 'p-1', 'cells' => ['name' => 'Alpha']]]];
		$this->manifestService->method('export')->willReturnCallback(static fn (int $contextId, string $userId, array $rowsOf = []): array => $rowsOf === [] ? $structure : $structure + ['rows' => $rows]);

		$manifest = $this->service()->read($this->write($this->exported('alice')));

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
			'no manifest' => [['rows/x.json' => '[]'], [], 'has no application.json'],
			'table files without application.json' => [['tables/x.json' => '{"slug":"x"}'], [], 'has no application.json'],
			'a listed table without its file' => [['application.json' => '{"formatVersion":1,"tables":["x"]}'], [], 'no table file for: x'],
			'a table file that is not listed' => [['application.json' => '{"formatVersion":1,"tables":[]}', 'tables/x.json' => '{"slug":"x"}'], [], 'does not list: x'],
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
	 */
	#[DataProvider('refusedArchives')]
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

	public function testAReadableFileGoesIntoTheZipAndItsCellNamesItsPath(): void {
		$structure = ['formatVersion' => 1, 'tables' => [['slug' => 'docs', 'columns' => [['technicalName' => 'attachment', 'type' => 'file']]]]];
		$rows = ['docs' => [
			['uuid' => 'd-1', 'cells' => ['attachment' => ['id' => 41, 'name' => 'plan.pdf', 'mimetype' => 'application/pdf']]],
			['uuid' => 'd-2', 'cells' => ['attachment' => ['id' => 99, 'name' => 'secret.pdf', 'mimetype' => 'application/pdf']]],
		]];
		$this->manifestService->method('export')->willReturnCallback(static fn (int $contextId, string $userId, array $rowsOf = []): array => $rowsOf === [] ? $structure : $structure + ['rows' => $rows]);
		$this->userFolder->method('getFirstNodeById')->willReturnMap([[41, $this->file('plan.pdf', '%PDF-1.7')], [99, null]]);

		$entries = $this->unzip($this->exported('alice'));

		$this->assertSame('%PDF-1.7', $entries['files/41/plan.pdf']);
		$this->assertSame([
			['uuid' => 'd-1', 'cells' => ['attachment' => 'files/41/plan.pdf']],
			['uuid' => 'd-2', 'cells' => []],
		], json_decode($entries['rows/docs.json'], true));
	}

	public function testAFileSharedWithoutDownloadStaysOutOfTheZip(): void {
		$structure = ['formatVersion' => 1, 'tables' => [['slug' => 'docs', 'columns' => [['technicalName' => 'attachment', 'type' => 'file']]]]];
		$rows = ['docs' => [['uuid' => 'd-1', 'cells' => ['attachment' => ['id' => 41, 'name' => 'contract.pdf']]]]];
		$this->manifestService->method('export')->willReturnCallback(static fn (int $contextId, string $userId, array $rowsOf = []): array => $rowsOf === [] ? $structure : $structure + ['rows' => $rows]);
		$this->userFolder->method('getFirstNodeById')->willReturnMap([[41, $this->file('contract.pdf', '%PDF-1.7', false)]]);

		$entries = $this->unzip($this->exported('alice'));

		$this->assertArrayNotHasKey('files/41/contract.pdf', $entries);
		$this->assertSame([['uuid' => 'd-1', 'cells' => []]], json_decode($entries['rows/docs.json'], true));
	}

	public function testAFileSharedWithDownloadGoesIntoTheZip(): void {
		$structure = ['formatVersion' => 1, 'tables' => [['slug' => 'docs', 'columns' => [['technicalName' => 'attachment', 'type' => 'file']]]]];
		$rows = ['docs' => [['uuid' => 'd-1', 'cells' => ['attachment' => ['id' => 41, 'name' => 'contract.pdf']]]]];
		$this->manifestService->method('export')->willReturnCallback(static fn (int $contextId, string $userId, array $rowsOf = []): array => $rowsOf === [] ? $structure : $structure + ['rows' => $rows]);
		$this->userFolder->method('getFirstNodeById')->willReturnMap([[41, $this->file('contract.pdf', '%PDF-1.7', true)]]);

		$this->assertSame('%PDF-1.7', $this->unzip($this->exported('alice'))['files/41/contract.pdf']);
	}

	/** @return array<string, array{0: array<string, int>}> */
	public static function exportLimits(): array {
		return [
			'unpacked size' => [['archive_max_unpacked_bytes' => 100]],
			'entries' => [['archive_max_entries' => 2]],
			'data' => [['archive_max_json_bytes' => 50]],
			'zip size' => [['archive_max_bytes' => 100]],
		];
	}

	/**
	 * @param array<string, int> $limits
	 */
	#[DataProvider('exportLimits')]
	public function testAnExportTheImportWouldRefuseIsRefused(array $limits): void {
		$structure = ['formatVersion' => 1, 'application' => ['name' => 'Docs'], 'tables' => [['slug' => 'docs', 'columns' => [['technicalName' => 'attachment', 'type' => 'file']]]]];
		$rows = ['docs' => [['uuid' => 'd-1', 'cells' => ['attachment' => ['id' => 41, 'name' => 'plan.pdf']]]]];
		$this->manifestService->method('export')->willReturnCallback(static fn (int $contextId, string $userId, array $rowsOf = []): array => $rowsOf === [] ? $structure : $structure + ['rows' => $rows]);
		$this->userFolder->method('getFirstNodeById')->willReturnMap([[41, $this->file('plan.pdf', str_repeat('x', 200))]]);
		$this->limits = $limits;

		$this->expectException(BadRequestError::class);
		$this->service()->exportFile(7, 'alice');
	}

	public function testTheExportIsNamedAfterTheApplication(): void {
		$this->manifestService->method('export')->willReturn(['formatVersion' => 1, 'application' => ['name' => 'Case management']]);

		$this->assertSame('Case management', $this->service()->exportFile(7, 'alice')['name']);
	}

	public function testReadingAnArchiveDoesNotReadItsFiles(): void {
		$path = $this->zipOf([
			'manifest.json' => '{"formatVersion":1}',
			'files/41/big.bin' => str_repeat('x', 1000),
		]);
		$this->limits = ['archive_max_json_bytes' => 100];

		$this->assertSame(['formatVersion' => 1], $this->service()->read($path));
	}

	public function testJsonOverTheDataLimitIsRefused(): void {
		$path = $this->zipOf(['manifest.json' => '{"formatVersion":1}', 'rows/x.json' => json_encode(array_fill(0, 50, ['uuid' => 'u']))]);
		$this->limits = ['archive_max_json_bytes' => 100];

		$this->expectException(BadRequestError::class);
		$this->service()->read($path);
	}

	public function testJsonThatWouldNotFitInMemoryIsRefusedBeforeItIsDecoded(): void {
		$path = $this->zipOf(['manifest.json' => '{"formatVersion":1}', 'rows/x.json' => '[' . implode(',', array_fill(0, 100_000, '{"a":1}')) . ']']);
		$memoryLimit = (string)ini_get('memory_limit');
		// PHP refuses a limit below the memory it holds from the system, which is more than memory_get_usage()
		$this->assertNotFalse(ini_set('memory_limit', (string)(memory_get_usage(true) + 20 * 1024 * 1024)));
		try {
			$this->service()->read($path);
			$this->fail('The rows file was decoded');
		} catch (BadRequestError $e) {
			$this->assertStringContainsString('too large to read on this server', $e->getMessage());
		} finally {
			ini_set('memory_limit', $memoryLimit);
		}
	}

	public function testTheDecodedSizeIsAnUpperBound(): void {
		$json = '[' . implode(',', array_fill(0, 10_000, '{"a":1,"b":"x"}')) . ']';
		$before = memory_get_usage();
		$decoded = json_decode($json, true);
		$used = memory_get_usage() - $before;

		$this->assertCount(10_000, $decoded);
		$this->assertGreaterThan($used, ApplicationArchiveService::decodedSize($json));
	}

	public function testImportWritesTheFilesIntoAFolderNamedAfterTheApplicationAndPointsTheCellsAtThem(): void {
		$path = $this->zipOf([
			'manifest.json' => json_encode(['formatVersion' => 1, 'application' => ['name' => 'Project office'], 'tables' => [['slug' => 'docs', 'columns' => [['technicalName' => 'attachment', 'type' => 'file']]]]]),
			'rows/docs.json' => json_encode([['uuid' => 'd-1', 'cells' => ['attachment' => 'files/41/plan.pdf']], ['uuid' => 'd-2', 'cells' => ['attachment' => 'files/7/missing.pdf']]]),
			'files/41/plan.pdf' => '%PDF-1.7',
		]);
		$newFile = $this->createMock(File::class);
		$newFile->method('getId')->willReturn(512);
		$folder = $this->createMock(Folder::class);
		$folder->method('getNonExistingName')->willReturnArgument(0);
		$folder->expects($this->once())->method('newFile')->with('plan.pdf', $this->callback(static fn (mixed $contents): bool => is_resource($contents) && stream_get_contents($contents) === '%PDF-1.7'))->willReturn($newFile);
		$folder->expects($this->never())->method('delete');
		$this->userFolder->method('getNonExistingName')->with('Project office')->willReturn('Project office (2)');
		$this->userFolder->expects($this->once())->method('newFolder')->with('Project office (2)')->willReturn($folder);

		$imported = $this->service()->import($path, 'bob', static fn (array $manifest): array => $manifest['rows']);

		$this->assertSame(['docs' => [['uuid' => 'd-1', 'cells' => ['attachment' => 512]], ['uuid' => 'd-2', 'cells' => []]]], $imported);
	}

	public function testAFailedImportRemovesTheFolderItWrote(): void {
		$path = $this->zipOf([
			'manifest.json' => json_encode(['formatVersion' => 1, 'application' => ['name' => 'Project office'], 'tables' => [['slug' => 'docs', 'columns' => [['technicalName' => 'attachment', 'type' => 'file']]]]]),
			'rows/docs.json' => json_encode([['uuid' => 'd-1', 'cells' => ['attachment' => 'files/41/plan.pdf']]]),
			'files/41/plan.pdf' => '%PDF-1.7',
		]);
		$newFile = $this->createMock(File::class);
		$folder = $this->createMock(Folder::class);
		$folder->method('getNonExistingName')->willReturnArgument(0);
		$folder->method('newFile')->willReturn($newFile);
		$folder->expects($this->once())->method('delete');
		$this->userFolder->method('getNonExistingName')->willReturnArgument(0);
		$this->userFolder->method('newFolder')->willReturn($folder);

		$this->expectException(\RuntimeException::class);
		$this->service()->import($path, 'bob', static fn (array $manifest): never => throw new \RuntimeException('import failed'));
	}

	public function testFilesOfKeptRowsOrOfNoRowAreNotWritten(): void {
		$path = $this->zipOf([
			'manifest.json' => json_encode(['formatVersion' => 1, 'application' => ['name' => 'Project office'], 'tables' => [['slug' => 'docs', 'columns' => [['technicalName' => 'attachment', 'type' => 'file']]]]]),
			'rows/docs.json' => json_encode([['uuid' => 'd-1', 'cells' => ['attachment' => 'files/41/plan.pdf']]]),
			'files/41/plan.pdf' => '%PDF-1.7',
			'files/42/loose.txt' => 'loose',
		]);
		$this->userFolder->expects($this->never())->method('newFolder');

		$imported = $this->service()->import($path, 'bob', static fn (array $manifest): array => $manifest['rows'], static fn (array $manifest): array => ['D-1']);

		$this->assertSame(['docs' => [['uuid' => 'd-1', 'cells' => []]]], $imported);
	}

	/** @return array<string, array{0: mixed}> */
	public static function fileCellsThatAreNoPath(): array {
		return ['node id' => [12345], 'file as a cell reads' => [['id' => 12345, 'name' => 'x.pdf']], 'numeric text' => ['12345']];
	}

	#[DataProvider('fileCellsThatAreNoPath')]
	public function testAFileCellThatIsNoPathInTheZipIsLeftOut(mixed $cell): void {
		$path = $this->zipOf([
			'manifest.json' => json_encode(['formatVersion' => 1, 'application' => ['name' => 'Docs'], 'tables' => [['slug' => 'docs', 'columns' => [['technicalName' => 'attachment', 'type' => 'file']]]]]),
			'rows/docs.json' => json_encode([['uuid' => 'd-1', 'cells' => ['attachment' => $cell, 'title' => 'x']]]),
		]);
		$this->userFolder->expects($this->never())->method('newFolder');

		$imported = $this->service()->import($path, 'bob', static fn (array $manifest): array => $manifest['rows']);

		$this->assertSame(['docs' => [['uuid' => 'd-1', 'cells' => ['title' => 'x']]]], $imported);
	}

	public function testTheFolderNameIsOneTheServerAccepts(): void {
		$path = $this->zipOf([
			'manifest.json' => json_encode(['formatVersion' => 1, 'application' => ['name' => 'Office: ' . str_repeat('x', 300)], 'tables' => [['slug' => 'docs', 'columns' => [['technicalName' => 'attachment', 'type' => 'file']]]]]),
			'rows/docs.json' => json_encode([['uuid' => 'd-1', 'cells' => ['attachment' => 'files/41/plan.pdf']]]),
			'files/41/plan.pdf' => '%PDF-1.7',
		]);
		$newFile = $this->createMock(File::class);
		$folder = $this->createMock(Folder::class);
		$folder->method('getNonExistingName')->willReturnArgument(0);
		$folder->method('newFile')->willReturn($newFile);
		$this->userFolder->method('getNonExistingName')->willReturnArgument(0);
		$this->userFolder->expects($this->once())->method('newFolder')->with($this->callback(static fn (string $name): bool => str_starts_with($name, 'Office_ x') && strlen($name) <= 200))->willReturn($folder);

		$this->service()->import($path, 'bob', static fn (array $manifest): array => $manifest['rows']);
	}

	public function testAnArchiveWithoutFilesWritesNoFolder(): void {
		$this->userFolder->expects($this->never())->method('newFolder');

		$this->assertSame(['formatVersion' => 1], $this->service()->import($this->zipOf(['manifest.json' => '{"formatVersion":1}']), 'bob', static fn (array $manifest): array => $manifest));
	}

	/** @return array<string, array{0: string}> */
	public static function badFilePaths(): array {
		return ['nested' => ['files/41/a/b.pdf'], 'no id' => ['files/x/b.pdf'], 'parent' => ['files/41/..'], 'refused by the server' => ['files/41/.htaccess'], 'control character' => ["files/41/a\nb.pdf"]];
	}

	#[DataProvider('badFilePaths')]
	public function testAFileOutsideTheFilesLayoutIsRefused(string $name): void {
		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessageMatches('/unexpected file|file name this server does not accept/');
		$this->service()->read($this->zipOf(['manifest.json' => '{"formatVersion":1}', $name => 'x']));
	}

	private function exported(string $userId): string {
		$stream = $this->service()->exportFile(7, $userId)['stream'];
		$contents = (string)stream_get_contents($stream);
		fclose($stream);
		return $contents;
	}

	private function file(string $name, string $contents, ?bool $download = null): File&MockObject {
		$storage = $this->createMock(ISharedStorage::class);
		$storage->method('instanceOfStorage')->willReturn($download !== null);
		$attributes = $this->createMock(IAttributes::class);
		$attributes->method('getAttribute')->with('permissions', 'download')->willReturn($download);
		$share = $this->createMock(IShare::class);
		$share->method('getAttributes')->willReturn($attributes);
		$storage->method('getShare')->willReturn($share);
		$file = $this->createMock(File::class);
		$file->method('isReadable')->willReturn(true);
		$file->method('getName')->willReturn($name);
		$file->method('getSize')->willReturn(strlen($contents));
		$file->method('getStorage')->willReturn($storage);
		$file->method('fopen')->willReturnCallback(static function () use ($contents) {
			$stream = fopen('php://memory', 'w+b');
			fwrite($stream, $contents);
			rewind($stream);
			return $stream;
		});
		return $file;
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
		$rootFolder = $this->createMock(IRootFolder::class);
		$rootFolder->method('getUserFolder')->willReturn($this->userFolder);
		$filenameValidator = $this->createMock(IFilenameValidator::class);
		$filenameValidator->method('isFilenameValid')->willReturnCallback(static fn (string $name): bool => !str_starts_with($name, '.ht') && preg_match('/[\x00-\x1F]/', $name) !== 1);
		$filenameValidator->method('sanitizeFilename')->willReturnCallback(static fn (string $name): string => str_replace(':', '_', $name));
		return new ApplicationArchiveService($this->manifestService, $this->tempManager, $appConfig, $rootFolder, $filenameValidator);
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
