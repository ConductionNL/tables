<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Service;

use OCA\Tables\Db\Column;
use OCA\Tables\Db\RowCellFile;
use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Errors\InternalError;
use OCA\Tables\Errors\PermissionError;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\MultipleObjectsReturnedException;
use OCP\DB\Exception;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IFilenameValidator;
use OCP\Files\IRootFolder;
use OCP\Files\Node;
use OCP\Files\NotPermittedException;
use OCP\Files\Storage\ISharedStorage;
use OCP\IAppConfig;
use OCP\ITempManager;
use OCP\Util;
use ZipArchive;

/**
 * Packs an application into one ZIP file: `manifest.json` with the structure, one
 * `rows/<table slug>.json` per exported table with the rows the exporter may read, and
 * under `files/<node id>/<name>` the files those rows' file cells point at that the
 * exporter may download; a file cell holds that path inside the ZIP. Reads such a ZIP back
 * within the size limits the admin configured.
 *
 * The limits hold both ways, so an export that succeeds can be imported again: the ZIP
 * itself, the number of entries, the unpacked size and the size of its JSON. Files are
 * copied as streams and never held in memory; JSON is decoded only when the memory it
 * needs is left.
 */
class ApplicationArchiveService {
	public const MANIFEST_PATH = 'manifest.json';
	public const ROWS_DIRECTORY = 'rows/';
	public const FILES_DIRECTORY = 'files/';
	public const CONFIG_MAX_BYTES = 'archive_max_bytes';
	public const CONFIG_MAX_UNPACKED_BYTES = 'archive_max_unpacked_bytes';
	public const CONFIG_MAX_ENTRIES = 'archive_max_entries';
	public const CONFIG_MAX_JSON_BYTES = 'archive_max_json_bytes';
	public const DEFAULT_MAX_BYTES = 50 * 1024 * 1024;
	public const DEFAULT_MAX_UNPACKED_BYTES = 200 * 1024 * 1024;
	public const DEFAULT_MAX_ENTRIES = 10_000;
	public const DEFAULT_MAX_JSON_BYTES = 20 * 1024 * 1024;
	/** Bytes PHP needs at most for one decoded JSON object, a small hash table */
	private const DECODED_OBJECT_BYTES = 400;
	/** Bytes PHP needs at most for one decoded JSON list */
	private const DECODED_LIST_BYTES = 56;
	/** Bytes PHP needs at most for one more element of a decoded object or list */
	private const DECODED_ELEMENT_BYTES = 32;

	public function __construct(
		private readonly ManifestService $manifestService,
		private readonly ITempManager $tempManager,
		private readonly IAppConfig $appConfig,
		private readonly IRootFolder $rootFolder,
		private readonly IFilenameValidator $filenameValidator,
	) {
	}

	/**
	 * Builds the ZIP of an application in a temporary file. The stream reads the ZIP; the
	 * file is gone once the stream is closed. `name` is the name of the application.
	 *
	 * @return array{name: string, stream: resource, size: int}
	 * @throws PermissionError when the user may not manage the application
	 * @throws InternalError when the ZIP cannot be written
	 * @throws BadRequestError when the ZIP would exceed a size limit of the import
	 * @throws DoesNotExistException
	 * @throws MultipleObjectsReturnedException
	 * @throws Exception
	 */
	public function exportFile(int $contextId, string $userId): array {
		$structure = $this->manifestService->export($contextId, $userId);
		$tableSlugs = array_values(array_map('strval', array_column($structure['tables'] ?? [], 'slug')));
		$manifest = $tableSlugs === [] ? $structure : $this->manifestService->export($contextId, $userId, $tableSlugs);

		$rowsByTable = $manifest['rows'] ?? [];
		unset($manifest['rows']);

		$budget = new ArchiveBudget(
			$this->limit(self::CONFIG_MAX_ENTRIES, self::DEFAULT_MAX_ENTRIES),
			$this->limit(self::CONFIG_MAX_UNPACKED_BYTES, self::DEFAULT_MAX_UNPACKED_BYTES),
			$this->limit(self::CONFIG_MAX_JSON_BYTES, self::DEFAULT_MAX_JSON_BYTES),
		);
		$entries = [];
		foreach (ApplicationArchiveLayout::split($manifest) as $name => $part) {
			$entries[$name] = $budget->json(self::encode($part));
		}
		$files = [];
		try {
			$fileColumns = self::fileColumns($manifest);
			foreach ($tableSlugs as $slug) {
				$rows = $this->packFileCells($rowsByTable[$slug] ?? [], $fileColumns[$slug] ?? [], $userId, $files, $budget);
				unset($rowsByTable[$slug]);
				$entries[self::ROWS_DIRECTORY . $slug . '.json'] = $budget->json(self::encode(array_values($rows)));
			}
			return ['name' => (string)($manifest['application']['name'] ?? '')] + $this->zip($entries, $files);
		} finally {
			foreach ($files as $copy) {
				@unlink($copy);
			}
		}
	}

	/**
	 * Replaces each file cell by the file's path inside the ZIP and copies the file.
	 * A cell whose file the user cannot read or may not download is left out.
	 *
	 * @param array<array-key, mixed> $rows
	 * @param list<string> $fileColumns technical names of the table's file columns
	 * @param array<string, string> $files local copies by path inside the ZIP
	 * @return array<array-key, mixed>
	 * @throws BadRequestError when the files exceed a size limit
	 * @throws InternalError when a file cannot be copied
	 */
	private function packFileCells(array $rows, array $fileColumns, string $userId, array &$files, ArchiveBudget $budget): array {
		if ($fileColumns === []) {
			return $rows;
		}
		$userFolder = $this->rootFolder->getUserFolder($userId);
		foreach ($rows as $index => $row) {
			foreach ($fileColumns as $column) {
				if (!isset($row['cells'][$column])) {
					continue;
				}
				$path = $this->packFile($userFolder, RowCellFile::idOf($row['cells'][$column]), $files, $budget);
				if ($path === null) {
					unset($rows[$index]['cells'][$column]);
				} else {
					$rows[$index]['cells'][$column] = $path;
				}
			}
		}
		return $rows;
	}

	/**
	 * @param array<string, string> $files
	 * @throws BadRequestError when the file exceeds a size limit
	 * @throws InternalError when the file cannot be copied
	 */
	private function packFile(Folder $userFolder, int|false|null $nodeId, array &$files, ArchiveBudget $budget): ?string {
		if (!is_int($nodeId)) {
			return null;
		}
		$node = $userFolder->getFirstNodeById($nodeId);
		if (!$node instanceof File || !$node->isReadable() || !self::isDownloadable($node)) {
			return null;
		}
		$path = self::FILES_DIRECTORY . $nodeId . '/' . $node->getName();
		if (isset($files[$path])) {
			return $path;
		}
		$budget->file((int)$node->getSize());
		$copy = $this->tempManager->getTemporaryFile();
		if ($copy === false) {
			throw new InternalError('Could not create a temporary file for the application archive');
		}
		try {
			$source = $node->fopen('r');
		} catch (NotPermittedException) {
			@unlink($copy);
			return null;
		}
		$target = fopen($copy, 'wb');
		$copied = $source !== false && $target !== false ? stream_copy_to_stream($source, $target) : false;
		if (is_resource($source)) {
			fclose($source);
		}
		if (is_resource($target)) {
			fclose($target);
		}
		if ($copied === false) {
			@unlink($copy);
			throw new InternalError('Could not copy a file into the application archive');
		}
		$files[$path] = $copy;
		return $path;
	}

	/**
	 * Whether the file may be downloaded: a share can allow viewing it but not downloading it.
	 */
	private static function isDownloadable(Node $node): bool {
		$storage = $node->getStorage();
		if (!$storage->instanceOfStorage(ISharedStorage::class)) {
			return true;
		}
		/** @var ISharedStorage $storage */
		return $storage->getShare()->getAttributes()?->getAttribute('permissions', 'download') !== false;
	}

	/**
	 * Imports an application ZIP: writes the files of the rows the import inserts into a
	 * new folder named after the application in the user's home, points the file cells at
	 * them and hands the manifest to `$import`. A row the import keeps brings no file, and
	 * without any file no folder is made. When `$import` fails, the folder is removed again.
	 *
	 * @template T
	 * @param callable(array<string, mixed>): T $import
	 * @param (callable(array<string, mixed>): list<string>)|null $keptRows the uuids of the rows the import would keep
	 * @return T
	 * @throws BadRequestError when the ZIP exceeds a size limit or is not an application ZIP
	 */
	public function import(string $path, string $userId, callable $import, ?callable $keptRows = null): mixed {
		return $this->withArchive($path, fn (array $archive): mixed => $this->importWithFiles($archive['manifest'], $archive['files'], $userId, $import, $keptRows));
	}

	/**
	 * Imports a manifest whose file cells hold paths into `$files`, as an application ZIP
	 * does: the files the inserted rows point at are written into a new folder named after
	 * the application in the user's home and the cells point at them. An example
	 * application ships its files this way.
	 *
	 * @template T
	 * @param array<string, mixed> $manifest
	 * @param array<string, string|\Closure(): resource> $files file contents, or a function that opens them, by path as a file cell names it
	 * @param callable(array<string, mixed>): T $import
	 * @param (callable(array<string, mixed>): list<string>)|null $keptRows the uuids of the rows the import would keep
	 * @return T
	 */
	public function importWithFiles(array $manifest, array $files, string $userId, callable $import, ?callable $keptRows = null): mixed {
		$archive = ['manifest' => $manifest, 'files' => $files];
		$used = self::filesOfRows($manifest['rows'] ?? [], self::fileColumns($manifest), $keptRows === null ? [] : $keptRows($manifest));
		$archive['files'] = array_intersect_key($archive['files'], array_flip($used));
		if ($archive['files'] === []) {
			if (isset($manifest['rows'])) {
				$manifest['rows'] = self::unpackFileCells($manifest['rows'], self::fileColumns($manifest), []);
			}
			return $import($manifest);
		}

		$userFolder = $this->rootFolder->getUserFolder($userId);
		$name = (string)($manifest['application']['name'] ?? 'Imported application');
		$folder = $userFolder->newFolder($userFolder->getNonExistingName($this->acceptedFolderName($name)));
		try {
			$nodeIds = [];
			foreach ($archive['files'] as $zipPath => $contents) {
				if ($contents instanceof \Closure) {
					$contents = $contents();
				}
				try {
					$file = $folder->newFile($folder->getNonExistingName(basename($zipPath)), $contents);
				} finally {
					if (is_resource($contents)) {
						fclose($contents);
					}
				}
				$nodeIds[$zipPath] = $file->getId();
			}
			$manifest['rows'] = self::unpackFileCells($manifest['rows'] ?? [], self::fileColumns($manifest), $nodeIds);
			return $import($manifest);
		} catch (\Throwable $e) {
			$folder->delete();
			throw $e;
		}
	}

	/**
	 * The paths inside the ZIP that the file cells of the rows point at, leaving out the
	 * rows that are kept.
	 *
	 * @param array<array-key, mixed> $rowsByTable
	 * @param array<string, list<string>> $fileColumns
	 * @param list<string> $kept uuids of the rows the import keeps
	 * @return list<string>
	 */
	private static function filesOfRows(array $rowsByTable, array $fileColumns, array $kept): array {
		$kept = array_flip(array_map('strtolower', $kept));
		$paths = [];
		foreach ($rowsByTable as $slug => $rows) {
			foreach (is_array($rows) ? $rows : [] as $row) {
				if (isset($kept[strtolower((string)($row['uuid'] ?? ''))])) {
					continue;
				}
				foreach ($fileColumns[$slug] ?? [] as $column) {
					$value = $row['cells'][$column] ?? null;
					if (is_string($value)) {
						$paths[] = $value;
					}
				}
			}
		}
		return array_values(array_unique($paths));
	}

	/**
	 * @param array<array-key, mixed> $rowsByTable
	 * @param array<string, list<string>> $fileColumns
	 * @param array<string, int> $nodeIds new node id by path inside the ZIP
	 * @return array<array-key, mixed>
	 */
	private static function unpackFileCells(array $rowsByTable, array $fileColumns, array $nodeIds): array {
		foreach ($rowsByTable as $slug => $rows) {
			foreach ($rows as $index => $row) {
				foreach ($fileColumns[$slug] ?? [] as $column) {
					if (!array_key_exists($column, $row['cells'] ?? [])) {
						continue;
					}
					// a cell points only at a file of the archive, never at a file already on the server
					$value = $row['cells'][$column];
					if (is_string($value) && isset($nodeIds[$value])) {
						$rowsByTable[$slug][$index]['cells'][$column] = $nodeIds[$value];
					} else {
						unset($rowsByTable[$slug][$index]['cells'][$column]);
					}
				}
			}
		}
		return $rowsByTable;
	}

	/**
	 * Technical names of the file columns per table slug.
	 *
	 * @param array<string, mixed> $manifest
	 * @return array<string, list<string>>
	 */
	private static function fileColumns(array $manifest): array {
		$byTable = [];
		foreach ($manifest['tables'] ?? [] as $table) {
			foreach ($table['columns'] ?? [] as $column) {
				if (($column['type'] ?? null) === Column::TYPE_FILE) {
					$byTable[(string)$table['slug']][] = (string)$column['technicalName'];
				}
			}
		}
		return $byTable;
	}

	/**
	 * The name of the folder an import writes its files into: the application's name as
	 * this server accepts it as a folder name, at most 200 bytes.
	 */
	private function acceptedFolderName(string $name): string {
		$name = self::folderName($name);
		try {
			$name = $this->filenameValidator->sanitizeFilename($name);
		} catch (\Throwable) {
			return 'Imported application';
		}
		$name = trim(mb_strcut($name, 0, 200, 'UTF-8'));
		return $name === '' || !$this->filenameValidator->isFilenameValid($name) ? 'Imported application' : $name;
	}

	private static function folderName(string $name): string {
		$name = trim(str_replace(['/', '\\', "\0"], ' ', $name));
		return $name === '' || $name === '.' || $name === '..' ? 'Imported application' : $name;
	}

	/**
	 * Reads an application ZIP into one manifest, the rows files under `rows` by table slug.
	 *
	 * @return array<string, mixed>
	 * @throws BadRequestError when the ZIP exceeds a size limit or is not an application ZIP
	 */
	public function read(string $path): array {
		return $this->withArchive($path, static fn (array $archive): array => $archive['manifest']);
	}

	/**
	 * Opens an application ZIP and hands its manifest, and a function per file that opens
	 * the file as a stream, to `$use`. The streams can be opened only within `$use`.
	 *
	 * @template T
	 * @param callable(array{manifest: array<string, mixed>, files: array<string, \Closure(): resource>}): T $use
	 * @return T
	 * @throws BadRequestError
	 */
	private function withArchive(string $path, callable $use): mixed {
		$size = @filesize($path);
		if ($size === false) {
			throw new BadRequestError('The application archive cannot be read');
		}
		if ($size > $this->limit(self::CONFIG_MAX_BYTES, self::DEFAULT_MAX_BYTES)) {
			throw new BadRequestError('The application archive is larger than the size limit');
		}

		$zip = new ZipArchive();
		if ($zip->open($path, ZipArchive::RDONLY) !== true) {
			throw new BadRequestError('The application archive is not a ZIP file');
		}
		try {
			return $use($this->readEntries($zip));
		} finally {
			$zip->close();
		}
	}

	/**
	 * @return array{manifest: array<string, mixed>, files: array<string, \Closure(): resource>}
	 * @throws BadRequestError
	 */
	private function readEntries(ZipArchive $zip): array {
		if ($zip->numFiles > $this->limit(self::CONFIG_MAX_ENTRIES, self::DEFAULT_MAX_ENTRIES)) {
			throw new BadRequestError('The application archive holds more files than the limit');
		}
		$maxUnpacked = $this->limit(self::CONFIG_MAX_UNPACKED_BYTES, self::DEFAULT_MAX_UNPACKED_BYTES);
		$maxJson = $this->limit(self::CONFIG_MAX_JSON_BYTES, self::DEFAULT_MAX_JSON_BYTES);
		$unpacked = 0;
		$json = 0;
		$manifest = null;
		$metadata = null;
		$pages = null;
		$tables = [];
		$rows = [];
		$files = [];
		for ($index = 0; $index < $zip->numFiles; $index++) {
			$stat = $zip->statIndex($index);
			if ($stat === false) {
				throw new BadRequestError('The application archive is damaged');
			}
			$name = (string)$stat['name'];
			if (str_ends_with($name, '/')) {
				continue;
			}
			$unpacked += (int)$stat['size'];
			if ($unpacked > $maxUnpacked) {
				throw new BadRequestError('The application archive unpacks to more than the size limit');
			}
			if (self::isFilePath($name)) {
				if (!$this->filenameValidator->isFilenameValid(basename($name))) {
					throw new BadRequestError('The application archive holds a file name this server does not accept: ' . basename($name));
				}
				$files[$name] = static function () use ($zip, $index, $name) {
					$stream = $zip->getStreamIndex($index);
					if ($stream === false) {
						throw new BadRequestError('The application archive is damaged: ' . $name);
					}
					return $stream;
				};
				continue;
			}
			if (ApplicationArchiveLayout::isAttachment($name)) {
				continue;
			}
			$json += (int)$stat['size'];
			if ($json > $maxJson) {
				throw new BadRequestError('The application archive holds more data than the size limit');
			}
			if ($name === self::MANIFEST_PATH) {
				$manifest = $this->decode($zip, $index, $name);
				continue;
			}
			if ($name === ApplicationArchiveLayout::METADATA_PATH) {
				$metadata = $this->decode($zip, $index, $name);
				continue;
			}
			if ($name === ApplicationArchiveLayout::PAGES_PATH) {
				$pages = $this->decode($zip, $index, $name);
				continue;
			}
			$tableSlug = ApplicationArchiveLayout::tableFileSlug($name);
			if ($tableSlug !== null) {
				$tables[$tableSlug] = $this->decode($zip, $index, $name);
				continue;
			}
			$slug = self::rowsFileSlug($name);
			if ($slug === null) {
				throw new BadRequestError('The application archive holds an unexpected file: ' . $name);
			}
			$rows[$slug] = array_values($this->decode($zip, $index, $name));
		}
		if ($metadata !== null) {
			$manifest = ApplicationArchiveLayout::join($metadata, $tables, $pages);
		} elseif ($tables !== [] || $pages !== null) {
			throw new BadRequestError('The application archive has no ' . ApplicationArchiveLayout::METADATA_PATH);
		}
		if ($manifest === null) {
			throw new BadRequestError('The application archive has no ' . ApplicationArchiveLayout::METADATA_PATH);
		}
		unset($manifest['rows']);
		if ($rows !== []) {
			$manifest['rows'] = $rows;
		}
		return ['manifest' => $manifest, 'files' => $files];
	}

	private static function isFilePath(string $name): bool {
		return preg_match('#^files/[0-9]+/[^/\\\\]+$#', $name) === 1 && !str_ends_with($name, '/.') && !str_ends_with($name, '/..');
	}

	/**
	 * @return array<array-key, mixed>
	 * @throws BadRequestError
	 */
	private function decode(ZipArchive $zip, int $index, string $name): array {
		$contents = $zip->getFromIndex($index);
		if ($contents === false) {
			throw new BadRequestError('The application archive is damaged: ' . $name);
		}
		if (!self::fitsInMemory(self::decodedSize($contents))) {
			throw new BadRequestError($name . ' in the application archive is too large to read on this server');
		}
		try {
			$value = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
		} catch (\JsonException) {
			throw new BadRequestError($name . ' in the application archive is not valid JSON');
		}
		if (!is_array($value)) {
			throw new BadRequestError($name . ' in the application archive is not a JSON object or list');
		}
		return $value;
	}

	/**
	 * An upper bound of the memory PHP needs for the decoded JSON, counted from its objects,
	 * lists and separators.
	 */
	public static function decodedSize(string $json): int {
		return strlen($json)
			+ self::DECODED_OBJECT_BYTES * substr_count($json, '{')
			+ self::DECODED_LIST_BYTES * substr_count($json, '[')
			+ self::DECODED_ELEMENT_BYTES * (substr_count($json, ',') + substr_count($json, ':'));
	}

	private static function fitsInMemory(int $bytes): bool {
		$limit = Util::computerFileSize((string)ini_get('memory_limit'));
		if ($limit === false || $limit <= 0) {
			return true;
		}
		return memory_get_usage() + $bytes <= $limit;
	}

	private static function rowsFileSlug(string $name): ?string {
		if (preg_match('#^rows/([a-z0-9][a-z0-9_-]*)\.json$#', $name, $matches) !== 1) {
			return null;
		}
		return $matches[1];
	}

	private function limit(string $key, int $default): int {
		$value = $this->appConfig->getValueInt('tables', $key, $default);
		return $value > 0 ? $value : $default;
	}

	/**
	 * Writes the ZIP into a temporary file and opens it. The file is removed at once, so
	 * it is gone when the stream is closed.
	 *
	 * @param array<string, string> $entries contents by path inside the ZIP
	 * @param array<string, string> $files local copies by path inside the ZIP
	 * @return array{stream: resource, size: int}
	 * @throws InternalError
	 * @throws BadRequestError when the ZIP is larger than the size limit of the import
	 */
	private function zip(array $entries, array $files): array {
		$path = $this->tempManager->getTemporaryFile('.zip');
		if ($path === false) {
			throw new InternalError('Could not create a temporary file for the application archive');
		}
		try {
			$zip = new ZipArchive();
			if ($zip->open($path, ZipArchive::OVERWRITE) !== true) {
				throw new InternalError('Could not open the application archive for writing');
			}
			foreach ($entries as $name => $contents) {
				$zip->addFromString($name, $contents);
			}
			foreach ($files as $name => $copy) {
				$zip->addFile($copy, $name);
			}
			if (!$zip->close()) {
				throw new InternalError('Could not write the application archive');
			}
			clearstatcache(true, $path);
			$size = (int)filesize($path);
			if ($size > $this->limit(self::CONFIG_MAX_BYTES, self::DEFAULT_MAX_BYTES)) {
				throw new BadRequestError('The application archive would be larger than the size limit');
			}
			$stream = fopen($path, 'rb');
			if ($stream === false) {
				throw new InternalError('Could not read the application archive');
			}
			return ['stream' => $stream, 'size' => $size];
		} finally {
			@unlink($path);
		}
	}

	private static function encode(mixed $value): string {
		return json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
	}
}
