<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Service;

use InvalidArgumentException;
use OCA\Tables\Errors\InternalError;
use OCA\Tables\Errors\PermissionError;
use OCP\App\IAppManager;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\MultipleObjectsReturnedException;
use OCP\DB\Exception;
use OCP\ITempManager;
use ZipArchive;

/**
 * Builds an installable Nextcloud app from an application: the app template of
 * Tables with the application's manifest inside. A template file ending in `.tpl`
 * is written without that suffix.
 */
class AppPackageService {
	public const APP_ID_PREFIX = 'tables_app_';
	private const TEMPLATE_DIR = __DIR__ . '/../../resources/app-package';
	private const VERSION_PATTERN = '/^\d+\.\d+\.\d+$/';
	private const TEMPLATE_SUFFIX = '.tpl';

	public function __construct(
		private readonly ManifestService $manifestService,
		private readonly IAppManager $appManager,
		private readonly ITempManager $tempManager,
	) {
	}

	/**
	 * @return array{fileName: string, content: string} the app as a ZIP, named `<app id>-<version>.zip`
	 * @throws InvalidArgumentException when the version is not `major.minor.patch`
	 * @throws PermissionError when the user may not manage the application
	 * @throws InternalError when the manifest or the ZIP cannot be built
	 * @throws DoesNotExistException
	 * @throws MultipleObjectsReturnedException
	 * @throws Exception
	 */
	public function generate(int $contextId, string $userId, string $version): array {
		if (preg_match(self::VERSION_PATTERN, $version) !== 1) {
			throw new InvalidArgumentException('The version must be major.minor.patch, such as 1.0.0.');
		}

		$manifest = $this->manifestService->export($contextId, $userId);
		$placeholders = $this->placeholders($manifest, $userId, $version);
		$appId = $placeholders['id'];

		$files = ['appinfo/manifest.json' => json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n"];
		foreach ($this->templateFiles() as $relativePath => $template) {
			$files[$relativePath] = strtr($template, $this->escapedForXml($placeholders));
		}

		return ['fileName' => $appId . '-' . $version . '.zip', 'content' => $this->zip($appId, $files)];
	}

	/**
	 * The app id a generated app gets for an application slug: lower case letters,
	 * digits and underscores, as Nextcloud app ids are.
	 */
	public static function appIdFor(string $slug): string {
		return self::APP_ID_PREFIX . str_replace('-', '_', $slug);
	}

	/**
	 * @param array<string, mixed> $manifest
	 * @return array{id: string, name: string, summary: string, description: string, version: string, author: string, namespace: string, nextcloudMin: string, nextcloudMax: string}
	 * @throws InternalError when the manifest carries no application slug or name
	 */
	private function placeholders(array $manifest, string $userId, string $version): array {
		$application = $manifest['application'] ?? null;
		if (!is_array($application) || !is_string($application['slug'] ?? null) || !is_string($application['name'] ?? null)) {
			throw new InternalError('The manifest names no application slug and name.');
		}
		$description = is_string($application['description'] ?? null) ? $application['description'] : '';
		$slug = $application['slug'];
		[$nextcloudMin, $nextcloudMax] = $this->nextcloudRange();

		return [
			'id' => self::appIdFor($slug),
			'name' => $application['name'],
			'summary' => $description !== '' ? $description : $application['name'],
			'description' => $description,
			'version' => $version,
			'author' => $userId,
			'namespace' => 'TablesApp' . str_replace(' ', '', ucwords(str_replace('-', ' ', $slug))),
			'nextcloudMin' => $nextcloudMin,
			'nextcloudMax' => $nextcloudMax,
		];
	}

	/**
	 * The Nextcloud versions Tables itself supports, so that the generated app
	 * installs wherever Tables does.
	 *
	 * @return array{string, string}
	 */
	private function nextcloudRange(): array {
		$info = $this->appManager->getAppInfo('tables') ?? [];
		$attributes = $info['dependencies']['nextcloud']['@attributes'] ?? [];
		return [(string)($attributes['min-version'] ?? ''), (string)($attributes['max-version'] ?? '')];
	}

	/**
	 * @param array<string, string> $placeholders
	 * @return array<string, string> `{{name}}` => the value escaped for XML
	 */
	private function escapedForXml(array $placeholders): array {
		$replacements = [];
		foreach ($placeholders as $name => $value) {
			$replacements['{{' . $name . '}}'] = htmlspecialchars($value, ENT_XML1 | ENT_QUOTES, 'UTF-8');
		}
		return $replacements;
	}

	/**
	 * @return array<string, string> the template files by path relative to the template directory
	 * @throws InternalError when the template cannot be read
	 */
	private function templateFiles(): array {
		$root = realpath(self::TEMPLATE_DIR);
		if ($root === false) {
			throw new InternalError('The app template is missing.');
		}
		$files = [];
		$iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
		/** @var \SplFileInfo $file */
		foreach ($iterator as $file) {
			$content = file_get_contents($file->getPathname());
			if ($content === false) {
				throw new InternalError('The app template file ' . $file->getFilename() . ' cannot be read.');
			}
			$relativePath = substr($file->getPathname(), strlen($root) + 1);
			if (str_ends_with($relativePath, self::TEMPLATE_SUFFIX)) {
				$relativePath = substr($relativePath, 0, -strlen(self::TEMPLATE_SUFFIX));
			}
			$files[$relativePath] = $content;
		}
		ksort($files);
		return $files;
	}

	/**
	 * @param array<string, string> $files content by path inside the app directory
	 * @throws InternalError when the ZIP cannot be written
	 */
	private function zip(string $appId, array $files): string {
		$path = $this->tempManager->getTemporaryFile('.zip');
		if ($path === false) {
			throw new InternalError('No temporary file for the app ZIP.');
		}
		$zip = new ZipArchive();
		if ($zip->open($path, ZipArchive::OVERWRITE) !== true) {
			throw new InternalError('The app ZIP cannot be written.');
		}
		foreach ($files as $relativePath => $content) {
			$zip->addFromString($appId . '/' . $relativePath, $content);
		}
		$zip->close();
		$content = file_get_contents($path);
		if ($content === false) {
			throw new InternalError('The app ZIP cannot be read back.');
		}
		return $content;
	}
}
