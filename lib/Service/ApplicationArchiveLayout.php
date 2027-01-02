<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Service;

use OCA\Tables\Errors\BadRequestError;

/**
 * The file layout of an application file. A manifest is split into
 * `application.json` (format, application metadata, dependencies, nodes, links and
 * the order of the tables), one `tables/<slug>.json` per table, and `pages.json`
 * with the pages and the menu. An optional `logo.png` or `logo.svg` and an optional
 * `LICENSE` travel along unchanged. Joining the files gives the manifest back.
 */
final class ApplicationArchiveLayout {
	public const EXTENSION = 'tablesapp';
	public const MIME_TYPE = 'application/vnd.nextcloud.tables.app+zip';
	public const METADATA_PATH = 'application.json';
	public const PAGES_PATH = 'pages.json';
	public const TABLES_DIRECTORY = 'tables/';
	public const LICENSE_PATH = 'LICENSE';
	public const LOGO_PATHS = ['logo.png', 'logo.svg'];
	/** Manifest keys that go into pages.json; every other key except tables goes into application.json. */
	private const PAGE_KEYS = ['pages', 'menu'];

	/**
	 * Splits a manifest without rows into the JSON files of the layout.
	 *
	 * @param array<string, mixed> $manifest
	 * @return array<string, array<array-key, mixed>> JSON values by path inside the ZIP
	 */
	public static function split(array $manifest): array {
		$tables = is_array($manifest['tables'] ?? null) ? array_values($manifest['tables']) : [];
		$metadata = array_diff_key($manifest, array_flip(['tables', 'rows', ...self::PAGE_KEYS]));
		$metadata['tables'] = array_map(static fn (array $table): string => (string)$table['slug'], $tables);

		$entries = [self::METADATA_PATH => $metadata];
		foreach ($tables as $table) {
			$entries[self::TABLES_DIRECTORY . $table['slug'] . '.json'] = $table;
		}
		$entries[self::PAGES_PATH] = array_intersect_key($manifest, array_flip(self::PAGE_KEYS));
		return $entries;
	}

	/**
	 * Joins the JSON files of the layout back into a manifest, tables in the order
	 * `application.json` lists them.
	 *
	 * @param array<string, mixed> $metadata the decoded application.json
	 * @param array<string, array<array-key, mixed>> $tables the decoded table files by slug
	 * @param array<string, mixed>|null $pages the decoded pages.json, if any
	 * @return array<string, mixed>
	 * @throws BadRequestError when a table is listed without its file or a file is not listed
	 */
	public static function join(array $metadata, array $tables, ?array $pages): array {
		$order = is_array($metadata['tables'] ?? null) ? array_map('strval', $metadata['tables']) : [];
		$missing = array_diff($order, array_keys($tables));
		if ($missing !== []) {
			throw new BadRequestError('The application file has no table file for: ' . implode(', ', $missing));
		}
		$unlisted = array_diff(array_keys($tables), $order);
		if ($unlisted !== []) {
			throw new BadRequestError('The application file holds table files it does not list: ' . implode(', ', $unlisted));
		}

		$manifest = $metadata;
		$manifest['tables'] = array_map(static fn (string $slug): array => $tables[$slug], $order);
		foreach (self::PAGE_KEYS as $key) {
			$manifest[$key] = $pages[$key] ?? [];
		}
		return $manifest;
	}

	/**
	 * The slug of a table file path, or null when the path is not one.
	 */
	public static function tableFileSlug(string $path): ?string {
		if (preg_match('#^tables/([a-z0-9][a-z0-9_-]*)\.json$#', $path, $matches) !== 1) {
			return null;
		}
		return $matches[1];
	}

	/**
	 * Whether a path is the optional logo or licence, which are kept as they are.
	 */
	public static function isAttachment(string $path): bool {
		return $path === self::LICENSE_PATH || in_array($path, self::LOGO_PATHS, true);
	}

	/**
	 * The download name of an application file.
	 */
	public static function fileName(string $applicationName): string {
		$name = strtolower(trim((string)preg_replace('/[^A-Za-z0-9]+/', '-', $applicationName), '-'));
		return ($name === '' ? 'application' : $name) . '.' . self::EXTENSION;
	}

	/**
	 * The Content-Disposition header of a download of an application file, named after the
	 * application: the name in plain ASCII, and in full as UTF-8 (RFC 6266). A name without
	 * plain letters falls back to {@see self::fileName()}.
	 */
	public static function contentDisposition(string $applicationName): string {
		$name = trim((string)preg_replace('/[\x00-\x1F\x7F]+/', ' ', $applicationName));
		$name = (string)preg_replace('/ {2,}/', ' ', $name);
		$ascii = trim((string)preg_replace('/ {2,}/', ' ', (string)preg_replace('/[^\x20-\x7E]|["\\\\;:\/]/', '', $name)));
		$header = 'attachment; filename="' . (preg_match('/[A-Za-z0-9]/', $ascii) === 1 ? $ascii . '.' . self::EXTENSION : self::fileName($applicationName)) . '"';
		if ($name !== '') {
			$header .= "; filename*=UTF-8''" . rawurlencode($name . '.' . self::EXTENSION);
		}
		return $header;
	}
}
