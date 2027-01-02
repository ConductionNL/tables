<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Migration;

use OCA\Tables\Service\ApplicationArchiveLayout;
use OCP\Files\IMimeTypeLoader;
use OCP\Migration\IOutput;
use OCP\Migration\IRepairStep;

/**
 * Teaches Files the application file type: the extension goes into the instance's
 * `config/mimetypemapping.json`, and files that already carry it get the type in
 * the file cache. The server has no public call to register a type, so this writes
 * the same file an admin would edit by hand.
 */
class RegisterApplicationFileType implements IRepairStep {
	private readonly string $configDirectory;

	public function __construct(
		private readonly IMimeTypeLoader $mimeTypeLoader,
		?string $configDirectory = null,
	) {
		/** @psalm-suppress UndefinedClass the server names its config directory only on \OC */
		$this->configDirectory = rtrim($configDirectory ?? (string)\OC::$configDir, '/');
	}

	public function getName(): string {
		return 'Register the Tables application file type';
	}

	public function run(IOutput $output): void {
		$path = $this->configDirectory . '/mimetypemapping.json';
		$mapping = [];
		if (is_file($path)) {
			$mapping = json_decode((string)file_get_contents($path), true);
			if (!is_array($mapping)) {
				$output->warning('config/mimetypemapping.json is not valid JSON; the application file type was not registered');
				return;
			}
		}

		$wanted = [ApplicationArchiveLayout::MIME_TYPE];
		if (($mapping[ApplicationArchiveLayout::EXTENSION] ?? null) !== $wanted) {
			$mapping[ApplicationArchiveLayout::EXTENSION] = $wanted;
			if (file_put_contents($path, json_encode($mapping, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n") === false) {
				$output->warning('config/mimetypemapping.json could not be written; the application file type was not registered');
				return;
			}
		}

		$updated = $this->mimeTypeLoader->updateFilecache(
			ApplicationArchiveLayout::EXTENSION,
			$this->mimeTypeLoader->getId(ApplicationArchiveLayout::MIME_TYPE),
		);
		$output->info('Application files (.' . ApplicationArchiveLayout::EXTENSION . ') are known to Files; ' . $updated . ' existing files updated');
	}
}
