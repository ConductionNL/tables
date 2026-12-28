<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Service;

use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Errors\InternalError;
use OCA\Tables\Errors\PermissionError;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\MultipleObjectsReturnedException;
use OCP\DB\Exception;
use OCP\IAppConfig;
use OCP\ITempManager;
use ZipArchive;

/**
 * Packs an application into one ZIP file: `manifest.json` with the structure and one
 * `rows/<table slug>.json` per exported table with the rows the exporter may read, and
 * reads such a ZIP back into a manifest within the size limits the admin configured.
 */
class ApplicationArchiveService {
	public const MANIFEST_PATH = 'manifest.json';
	public const ROWS_DIRECTORY = 'rows/';
	public const CONFIG_MAX_BYTES = 'archive_max_bytes';
	public const CONFIG_MAX_UNPACKED_BYTES = 'archive_max_unpacked_bytes';
	public const CONFIG_MAX_ENTRIES = 'archive_max_entries';
	public const DEFAULT_MAX_BYTES = 50 * 1024 * 1024;
	public const DEFAULT_MAX_UNPACKED_BYTES = 200 * 1024 * 1024;
	public const DEFAULT_MAX_ENTRIES = 10_000;

	public function __construct(
		private readonly ManifestService $manifestService,
		private readonly ITempManager $tempManager,
		private readonly IAppConfig $appConfig,
	) {
	}

	/**
	 * Builds the ZIP of an application and returns its contents.
	 *
	 * @throws PermissionError when the user may not manage the application
	 * @throws InternalError when the ZIP cannot be written
	 * @throws BadRequestError
	 * @throws DoesNotExistException
	 * @throws MultipleObjectsReturnedException
	 * @throws Exception
	 */
	public function export(int $contextId, string $userId): string {
		$structure = $this->manifestService->export($contextId, $userId);
		$tableSlugs = array_values(array_map('strval', array_column($structure['tables'] ?? [], 'slug')));
		$manifest = $tableSlugs === [] ? $structure : $this->manifestService->export($contextId, $userId, $tableSlugs);

		$rowsByTable = $manifest['rows'] ?? [];
		unset($manifest['rows']);

		$entries = [self::MANIFEST_PATH => self::encode($manifest)];
		foreach ($tableSlugs as $slug) {
			$entries[self::ROWS_DIRECTORY . $slug . '.json'] = self::encode(array_values($rowsByTable[$slug] ?? []));
		}
		return $this->zip($entries);
	}

	/**
	 * Reads an application ZIP into one manifest, the rows files under `rows` by table slug.
	 *
	 * @return array<string, mixed>
	 * @throws BadRequestError when the ZIP exceeds a size limit or is not an application ZIP
	 */
	public function read(string $path): array {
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
			return $this->readEntries($zip);
		} finally {
			$zip->close();
		}
	}

	/**
	 * @return array<string, mixed>
	 * @throws BadRequestError
	 */
	private function readEntries(ZipArchive $zip): array {
		if ($zip->numFiles > $this->limit(self::CONFIG_MAX_ENTRIES, self::DEFAULT_MAX_ENTRIES)) {
			throw new BadRequestError('The application archive holds more files than the limit');
		}
		$maxUnpacked = $this->limit(self::CONFIG_MAX_UNPACKED_BYTES, self::DEFAULT_MAX_UNPACKED_BYTES);
		$unpacked = 0;
		$manifest = null;
		$rows = [];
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
			if ($name === self::MANIFEST_PATH) {
				$manifest = $this->decode($zip, $index, $name);
				continue;
			}
			$slug = self::rowsFileSlug($name);
			if ($slug === null) {
				throw new BadRequestError('The application archive holds an unexpected file: ' . $name);
			}
			$rows[$slug] = array_values($this->decode($zip, $index, $name));
		}
		if ($manifest === null) {
			throw new BadRequestError('The application archive has no ' . self::MANIFEST_PATH);
		}
		unset($manifest['rows']);
		if ($rows !== []) {
			$manifest['rows'] = $rows;
		}
		return $manifest;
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
	 * @param array<string, string> $entries file contents by path inside the ZIP
	 * @throws InternalError
	 */
	private function zip(array $entries): string {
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
			if (!$zip->close()) {
				throw new InternalError('Could not write the application archive');
			}
			$contents = file_get_contents($path);
			if ($contents === false) {
				throw new InternalError('Could not read the application archive');
			}
			return $contents;
		} finally {
			@unlink($path);
		}
	}

	private static function encode(mixed $value): string {
		return json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
	}
}
