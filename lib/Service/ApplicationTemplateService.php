<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Service;

use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Errors\NotFoundError;
use OCA\Tables\Vendor\Symfony\Component\Uid\Uuid;

/**
 * The example applications that ship with the app. Each one is a folder under
 * `templates/applications/<slug>/` in the application file layout, unpacked:
 * `application.json`, `tables/<slug>.json`, `pages.json` and optional
 * `rows/<slug>.json`. A template becomes a manifest with rows that the manifest
 * import creates as a new application. Its rows get new uuids every time, with cells
 * that name another row's uuid following along, so creating a template twice gives
 * two applications with their own rows.
 */
class ApplicationTemplateService {
	/** The longest name a context (an application) may have. */
	public const MAX_NAME_LENGTH = 200;

	private readonly string $directory;

	public function __construct(?string $directory = null) {
		$this->directory = rtrim($directory ?? dirname(__DIR__, 2) . '/templates/applications', '/');
	}

	/**
	 * The shipped templates, sorted by name.
	 *
	 * @return list<array{slug: string, name: string, description: string, icon: string|null, tables: list<string>}>
	 */
	public function list(): array {
		$templates = [];
		foreach (glob($this->directory . '/*/' . ApplicationArchiveLayout::METADATA_PATH) ?: [] as $path) {
			$slug = basename(dirname($path));
			if (!self::isSlug($slug)) {
				continue;
			}
			$metadata = self::decode($path);
			$application = is_array($metadata['application'] ?? null) ? $metadata['application'] : [];
			$templates[] = [
				'slug' => $slug,
				'name' => (string)($application['name'] ?? $slug),
				'description' => (string)($application['description'] ?? ''),
				'icon' => isset($application['icon']) ? (string)$application['icon'] : null,
				'tables' => array_values(array_map('strval', (array)($metadata['tables'] ?? []))),
			];
		}
		usort($templates, static fn (array $a, array $b): int => strcasecmp($a['name'], $b['name']));
		return $templates;
	}

	/**
	 * The manifest with the name the person gave the new application, so a second
	 * application made from the same template can be told apart. An empty name keeps the
	 * template's own name; a longer one than an application name may be is cut.
	 *
	 * @param array<string, mixed> $manifest a template's manifest
	 * @return array<string, mixed>
	 */
	public static function named(array $manifest, ?string $name): array {
		$name = trim((string)$name);
		if ($name !== '' && is_array($manifest['application'] ?? null)) {
			$manifest['application']['name'] = mb_substr($name, 0, self::MAX_NAME_LENGTH);
		}
		return $manifest;
	}

	/**
	 * The manifest of one template, with its rows when it has any.
	 *
	 * @return array<string, mixed>
	 * @throws NotFoundError when no template has that slug
	 * @throws BadRequestError when the template's files do not fit together
	 */
	public function manifest(string $slug): array {
		$folder = $this->directory . '/' . $slug;
		if (!self::isSlug($slug) || !is_file($folder . '/' . ApplicationArchiveLayout::METADATA_PATH)) {
			throw new NotFoundError('There is no application template ' . $slug);
		}

		$tables = [];
		foreach (glob($folder . '/tables/*.json') ?: [] as $path) {
			$tables[basename($path, '.json')] = self::decode($path);
		}
		$pagesPath = $folder . '/' . ApplicationArchiveLayout::PAGES_PATH;
		$manifest = ApplicationArchiveLayout::join(
			self::decode($folder . '/' . ApplicationArchiveLayout::METADATA_PATH),
			$tables,
			is_file($pagesPath) ? self::decode($pagesPath) : null,
		);

		$rows = [];
		foreach (glob($folder . '/rows/*.json') ?: [] as $path) {
			$rows[basename($path, '.json')] = array_values(self::decode($path));
		}
		if ($rows !== []) {
			$manifest['rows'] = self::withNewUuids($rows);
		}
		return $manifest;
	}

	/**
	 * The files a template ships under `files/`, by the path a file cell of its rows
	 * names (`files/photos/laptop.png`). Empty for a template without files.
	 *
	 * @return array<string, string>
	 * @throws NotFoundError when no template has that slug
	 */
	public function files(string $slug): array {
		$folder = $this->directory . '/' . $slug;
		if (!self::isSlug($slug) || !is_file($folder . '/' . ApplicationArchiveLayout::METADATA_PATH)) {
			throw new NotFoundError('There is no application template ' . $slug);
		}
		$root = $folder . '/' . ApplicationArchiveService::FILES_DIRECTORY;
		if (!is_dir($root)) {
			return [];
		}
		$files = [];
		$entries = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
		foreach ($entries as $entry) {
			if (!$entry instanceof \SplFileInfo || !$entry->isFile() || $entry->isLink()) {
				continue;
			}
			$relative = str_replace(DIRECTORY_SEPARATOR, '/', substr($entry->getPathname(), strlen($root)));
			$contents = file_get_contents($entry->getPathname());
			if ($contents !== false) {
				$files[ApplicationArchiveService::FILES_DIRECTORY . $relative] = $contents;
			}
		}
		ksort($files);
		return $files;
	}

	/**
	 * @param array<string, list<mixed>> $rowsByTable
	 * @return array<string, list<mixed>>
	 */
	private static function withNewUuids(array $rowsByTable): array {
		$new = [];
		foreach ($rowsByTable as $rows) {
			foreach ($rows as $row) {
				if (is_array($row) && is_string($row['uuid'] ?? null)) {
					$new[$row['uuid']] = Uuid::v7()->toRfc4122();
				}
			}
		}
		foreach ($rowsByTable as $slug => $rows) {
			foreach ($rows as $index => $row) {
				if (!is_array($row)) {
					continue;
				}
				if (is_string($row['uuid'] ?? null)) {
					$rowsByTable[$slug][$index]['uuid'] = $new[$row['uuid']];
				}
				foreach ((array)($row['cells'] ?? []) as $column => $value) {
					if (is_string($value) && isset($new[$value])) {
						$rowsByTable[$slug][$index]['cells'][$column] = $new[$value];
					}
				}
			}
		}
		return $rowsByTable;
	}

	private static function isSlug(string $slug): bool {
		return preg_match('/^[a-z0-9][a-z0-9_-]*$/', $slug) === 1;
	}

	/**
	 * @return array<array-key, mixed>
	 * @throws BadRequestError
	 */
	private static function decode(string $path): array {
		$contents = file_get_contents($path);
		try {
			$value = json_decode($contents === false ? '' : $contents, true, 512, JSON_THROW_ON_ERROR);
		} catch (\JsonException) {
			throw new BadRequestError(basename($path) . ' of an application template is not valid JSON');
		}
		if (!is_array($value)) {
			throw new BadRequestError(basename($path) . ' of an application template is not a JSON object or list');
		}
		return $value;
	}
}
