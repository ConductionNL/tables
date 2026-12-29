<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\{{namespace}}\Migration;

use OCP\App\IAppManager;
use OCP\Migration\IOutput;
use OCP\Migration\IRepairStep;
use OCP\Server;
use RuntimeException;

/**
 * Imports the manifest this app ships into Tables, on install and on every update.
 */
class ImportManifest implements IRepairStep {
	private const TABLES_MIN_MAJOR = 3;

	public function getName(): string {
		return 'Import the {{id}} application into Tables';
	}

	public function run(IOutput $output): void {
		$appManager = Server::get(IAppManager::class);
		if (!$appManager->isEnabledForAnyone('tables')
			|| (int)explode('.', $appManager->getAppVersion('tables'))[0] < self::TABLES_MIN_MAJOR) {
			throw new RuntimeException('{{id}} needs Tables ' . self::TABLES_MIN_MAJOR . ' or later. Install and enable Tables first.');
		}
		$manifest = json_decode((string)file_get_contents(__DIR__ . '/../../appinfo/manifest.json'), true, 512, JSON_THROW_ON_ERROR);
		$contextId = Server::get(\OCA\Tables\Service\AppPackageInstaller::class)->installOrUpdate('{{id}}', $manifest);
		$output->info('The application is Tables application ' . $contextId . '.');
	}
}
