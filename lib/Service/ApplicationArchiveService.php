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
use OCP\ITempManager;
use ZipArchive;

/**
 * Packs an application into one ZIP file: `manifest.json` with the structure and one
 * `rows/<table slug>.json` per exported table with the rows the exporter may read.
 */
class ApplicationArchiveService {
	public const MANIFEST_PATH = 'manifest.json';
	public const ROWS_DIRECTORY = 'rows/';

	public function __construct(
		private readonly ManifestService $manifestService,
		private readonly ITempManager $tempManager,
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
