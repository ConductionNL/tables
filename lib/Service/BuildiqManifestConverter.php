<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Service;

use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Helper\IconHelper;
use OCA\Tables\Helper\TextHelper;

/**
 * Turns an application package written by buildiq into a Tables application manifest.
 *
 * The package holds `app` (the application's identity), `manifest` (its pages and menu)
 * and `schemas` (one JSON Schema per object type, by name). A schema becomes a table, a
 * property a column, a `$ref` a relation column and an index page a menu item. Everything
 * Tables cannot represent is listed in `dropped` with the reason, and left out.
 * The field mapping is documented in docs/buildiq-manifest-mapping.md.
 */
class BuildiqManifestConverter {
	public const SOURCE = 'buildiq';
	private const START_PAGE = 'dashboard';
	private const TEXT_LIMIT = 255;
	private const FALLBACK_ICON = 'star';
	/** String formats that become a column type or subtype of their own. */
	private const MAPPED_FORMATS = ['date-time', 'date', 'time', 'uri', 'url', 'markdown', 'html', 'text'];
	/** The keywords of a property the converter maps; any other is reported as dropped */
	private const PROPERTY_KEYWORDS = ['$ref', 'type', 'enum', 'format', 'maxLength', 'minimum', 'maximum', 'items', 'title', 'description'];
	/** The keywords of a schema the converter reads */
	private const SCHEMA_KEYWORDS = ['$id', '$schema', 'type', 'title', 'description', 'properties', 'required'];
	/** The fields of `app` the converter reads */
	private const APP_FIELDS = ['name', 'title', 'slug', 'icon', 'description'];

	/**
	 * @param array<string, mixed> $package
	 * @return array{manifest: array<string, mixed>, dropped: list<array{path: string, reason: string}>}
	 * @throws BadRequestError when the package has no schemas
	 */
	public function convert(array $package): array {
		$schemas = $package['schemas'] ?? null;
		if (!is_array($schemas) || $schemas === []) {
			throw new BadRequestError('A buildiq package needs at least one schema under `schemas`');
		}
		$dropped = [];
		$names = array_map('strval', array_keys($schemas));
		$slugs = array_combine($names, ManifestService::uniqueSlugs(array_map(static fn (string $name): string => is_string($schemas[$name]['title'] ?? null) ? $schemas[$name]['title'] : $name, $names), 'table', '_'));

		$tables = [];
		foreach ($names as $name) {
			$tables[] = $this->table($name, is_array($schemas[$name]) ? $schemas[$name] : [], $slugs, $dropped);
		}

		$tables = self::withLabelColumns($tables);

		$app = is_array($package['app'] ?? null) ? $package['app'] : [];
		$appName = self::title($app['name'] ?? $app['title'] ?? null, 'Imported application', 'app.name', $dropped);
		$icon = is_string($app['icon'] ?? null) && IconHelper::isValid($app['icon']) ? $app['icon'] : null;
		if ($icon === null) {
			$dropped[] = ['path' => 'app.icon', 'reason' => (is_string($app['icon'] ?? null) ? 'the icon ' . $app['icon'] . ' is not one Tables has' : 'no icon given') . '; the application gets the ' . self::FALLBACK_ICON . ' icon'];
		}
		$manifest = [
			'format' => 'nextcloud-tables-application',
			'formatVersion' => 1,
			'application' => [
				'slug' => self::slug(is_string($app['slug'] ?? null) && $app['slug'] !== '' ? $app['slug'] : $appName),
				'name' => $appName,
				'icon' => $icon ?? self::FALLBACK_ICON,
				'description' => self::description($app['description'] ?? null, 'app.description', $dropped),
			],
			'tables' => $tables,
			'dependencies' => [],
			'nodes' => array_map(static fn (array $table): array => ['type' => 'table', 'table' => $table['slug'], 'permissions' => 1], $tables),
			'pages' => [[
				'slug' => self::START_PAGE,
				'type' => 'startpage',
				'title' => null,
				'icon' => null,
				'description' => null,
				'widgets' => [['type' => 'tables', 'title' => null, 'icon' => null, 'description' => null, 'layout' => ['x' => 0, 'y' => 0, 'width' => 12, 'height' => 8], 'settings' => [], 'source' => null]],
			]],
			'menu' => $this->menu(is_array($package['manifest'] ?? null) ? $package['manifest'] : [], $slugs, array_column($tables, 'title', 'slug'), $dropped),
			'links' => [],
		];
		foreach (array_keys($package) as $key) {
			if (!in_array($key, ['source', 'app', 'manifest', 'schemas'], true)) {
				$dropped[] = ['path' => (string)$key, 'reason' => 'not part of an application definition in Tables'];
			}
		}
		foreach (array_keys($app) as $key) {
			if (!in_array($key, self::APP_FIELDS, true)) {
				$dropped[] = ['path' => 'app.' . $key, 'reason' => 'not part of an application in Tables'];
			}
		}
		return ['manifest' => $manifest, 'dropped' => $dropped];
	}

	/**
	 * @param array<string, mixed> $schema
	 * @param array<string, string> $slugs table slug by schema name
	 * @param list<array{path: string, reason: string}> $dropped
	 * @return array<string, mixed>
	 */
	private function table(string $name, array $schema, array $slugs, array &$dropped): array {
		$properties = is_array($schema['properties'] ?? null) ? $schema['properties'] : [];
		$required = array_map('strval', is_array($schema['required'] ?? null) ? $schema['required'] : []);
		$technicalNames = ManifestService::uniqueSlugs(array_map(static fn (int|string $property): string => self::wordsOf((string)$property), array_keys($properties)), 'column', '_');
		$columns = [];
		foreach (array_keys($properties) as $index => $property) {
			$path = 'schemas.' . $name . '.properties.' . $property;
			$definition = is_array($properties[$property]) ? $properties[$property] : [];
			$column = $this->column($definition, $slugs, $path, $dropped);
			if (is_string($column)) {
				$dropped[] = ['path' => $path, 'reason' => $column];
				continue;
			}
			foreach (array_keys($definition) as $keyword) {
				if (!in_array($keyword, self::PROPERTY_KEYWORDS, true)) {
					$dropped[] = ['path' => $path . '.' . $keyword, 'reason' => 'the ' . $keyword . ' keyword; Tables keeps no such rule on a column'];
				}
			}
			$format = $definition['format'] ?? null;
			if (is_string($format) && !isset($definition['$ref']) && !in_array($format, self::MAPPED_FORMATS, true)) {
				$dropped[] = ['path' => $path . '.format', 'reason' => 'the ' . $format . ' format; Tables keeps the property as a ' . $column['type'] . ' column without it'];
			}
			$columns[] = [
				'technicalName' => $technicalNames[$index],
				'title' => self::title($definition['title'] ?? null, (string)$property, $path . '.title', $dropped),
				'mandatory' => in_array((string)$property, $required, true),
				'description' => self::description($definition['description'] ?? null, $path . '.description', $dropped),
			] + $column;
		}
		foreach (array_keys($schema) as $keyword) {
			if (!in_array($keyword, self::SCHEMA_KEYWORDS, true)) {
				$dropped[] = ['path' => 'schemas.' . $name . '.' . $keyword, 'reason' => 'the ' . $keyword . ' keyword; Tables keeps no such rule on a table'];
			}
		}
		return [
			'slug' => $slugs[$name],
			'title' => self::title($schema['title'] ?? null, $name, 'schemas.' . $name . '.title', $dropped),
			'emoji' => null,
			'description' => self::description($schema['description'] ?? null, 'schemas.' . $name . '.description', $dropped),
			'columns' => $columns,
			'views' => [],
		];
	}

	/**
	 * The column type, subtype, settings and relation of a property, or why it is dropped.
	 *
	 * @param array<string, mixed> $definition
	 * @param array<string, string> $slugs
	 * @param list<array{path: string, reason: string}> $dropped
	 * @return array{type: string, subtype: string, settings: object, relation?: array<string, mixed>}|string
	 */
	private function column(array $definition, array $slugs, string $path, array &$dropped): array|string {
		$reference = $definition['$ref'] ?? null;
		if (is_string($reference)) {
			$target = $slugs[self::schemaName($reference)] ?? null;
			if ($target === null) {
				return 'relation to ' . $reference . ', which is not a schema of this package';
			}
			return ['type' => 'relation', 'subtype' => '', 'settings' => (object)[], 'relation' => ['type' => 'table', 'target' => ['table' => $target]]];
		}

		$type = $definition['type'] ?? null;
		$enum = is_array($definition['enum'] ?? null) ? array_values(array_filter($definition['enum'], 'is_scalar')) : [];
		if (in_array($type, ['number', 'integer'], true) && $enum !== []) {
			return self::selection('', $enum);
		}
		return match ($type) {
			'string' => $enum !== [] ? self::selection('', $enum) : self::text(is_string($definition['format'] ?? null) ? $definition['format'] : '', self::maxLength($definition, $path, $dropped)),
			'number' => ['type' => 'number', 'subtype' => '', 'settings' => (object)self::bounds($definition, $path, $dropped)],
			'integer' => ['type' => 'number', 'subtype' => '', 'settings' => (object)(['numberDecimals' => 0] + self::bounds($definition, $path, $dropped))],
			'boolean' => ['type' => 'selection', 'subtype' => 'check', 'settings' => (object)[]],
			'array' => $this->arrayColumn(is_array($definition['items'] ?? null) ? $definition['items'] : []),
			'object' => 'an object property; Tables has no column for nested objects',
			default => 'a property without a type Tables can map',
		};
	}

	/**
	 * @param array<string, mixed> $items
	 * @return array{type: string, subtype: string, settings: object}|string
	 */
	private function arrayColumn(array $items): array|string {
		if (isset($items['$ref'])) {
			return 'a list of relations; a relation column holds one target';
		}
		$enum = is_array($items['enum'] ?? null) ? array_values(array_filter($items['enum'], 'is_scalar')) : [];
		if (($items['type'] ?? null) === 'string' && $enum !== []) {
			return self::selection('multi', $enum);
		}
		return 'a list of values without fixed options; Tables has no list column';
	}

	/**
	 * @param list<scalar> $options
	 * @return array{type: string, subtype: string, settings: object}
	 */
	private static function selection(string $subtype, array $options): array {
		$selectionOptions = [];
		foreach (array_values(array_unique(array_map('strval', $options))) as $index => $label) {
			$selectionOptions[] = ['id' => $index + 1, 'label' => $label];
		}
		return ['type' => 'selection', 'subtype' => $subtype, 'settings' => (object)['selectionOptions' => $selectionOptions]];
	}

	/**
	 * The bounds of a number property as the settings of a number column; a bound that is
	 * not a number is reported as dropped.
	 *
	 * @param array<string, mixed> $definition
	 * @param list<array{path: string, reason: string}> $dropped
	 * @return array<string, float>
	 */
	private static function bounds(array $definition, string $path, array &$dropped): array {
		$settings = [];
		foreach (['minimum' => 'numberMin', 'maximum' => 'numberMax'] as $keyword => $setting) {
			if (!array_key_exists($keyword, $definition)) {
				continue;
			}
			if (is_int($definition[$keyword]) || is_float($definition[$keyword])) {
				$settings[$setting] = (float)$definition[$keyword];
			} else {
				$dropped[] = ['path' => $path . '.' . $keyword, 'reason' => 'a ' . $keyword . ' that is not a number'];
			}
		}
		if (isset($settings['numberMin'], $settings['numberMax']) && $settings['numberMin'] > $settings['numberMax']) {
			$dropped[] = ['path' => $path, 'reason' => 'a minimum above the maximum; the column has no bounds'];
			return [];
		}
		return $settings;
	}

	/**
	 * The maximum length of a text property, or null; a maxLength that is not a whole number
	 * above zero is reported as dropped.
	 *
	 * @param array<string, mixed> $definition
	 * @param list<array{path: string, reason: string}> $dropped
	 */
	private static function maxLength(array $definition, string $path, array &$dropped): ?int {
		if (!array_key_exists('maxLength', $definition)) {
			return null;
		}
		if (is_int($definition['maxLength']) && $definition['maxLength'] > 0) {
			return $definition['maxLength'];
		}
		$dropped[] = ['path' => $path . '.maxLength', 'reason' => 'a maxLength that is not a whole number above zero'];
		return null;
	}

	/**
	 * A title from the package: a text that is not empty, cut to the title limit. Anything
	 * else falls back and is reported as dropped, as a cut is.
	 *
	 * @param list<array{path: string, reason: string}> $dropped
	 */
	private static function title(mixed $value, string $fallback, string $path, array &$dropped): string {
		$title = is_string($value) ? trim($value) : '';
		if ($title === '') {
			if ($value !== null) {
				$dropped[] = ['path' => $path, 'reason' => 'not a text that is not empty; ' . $fallback . ' is used instead'];
			}
			$title = trim($fallback) === '' ? 'Untitled' : trim($fallback);
		}
		if (strlen($title) > TextHelper::TITLE_MAX_LENGTH) {
			$dropped[] = ['path' => $path, 'reason' => 'longer than ' . TextHelper::TITLE_MAX_LENGTH . ' bytes; the rest is cut off'];
			$title = mb_strcut($title, 0, TextHelper::TITLE_MAX_LENGTH, 'UTF-8');
		}
		return $title;
	}

	/**
	 * A description from the package: a text, cut to the description limit. Anything else
	 * is reported as dropped.
	 *
	 * @param list<array{path: string, reason: string}> $dropped
	 */
	private static function description(mixed $value, string $path, array &$dropped): string {
		if ($value === null) {
			return '';
		}
		if (!is_string($value)) {
			$dropped[] = ['path' => $path, 'reason' => 'not a text'];
			return '';
		}
		if (mb_strlen($value) > TextHelper::DESCRIPTION_MAX_LENGTH) {
			$dropped[] = ['path' => $path, 'reason' => 'longer than ' . TextHelper::DESCRIPTION_MAX_LENGTH . ' characters; the rest is cut off'];
			return mb_substr($value, 0, TextHelper::DESCRIPTION_MAX_LENGTH);
		}
		return $value;
	}

	/**
	 * @return array{type: string, subtype: string, settings: object}
	 */
	private static function text(string $format, ?int $maxLength): array {
		return match ($format) {
			'date-time' => ['type' => 'datetime', 'subtype' => '', 'settings' => (object)[]],
			'date' => ['type' => 'datetime', 'subtype' => 'date', 'settings' => (object)[]],
			'time' => ['type' => 'datetime', 'subtype' => 'time', 'settings' => (object)[]],
			'uri', 'url' => ['type' => 'text', 'subtype' => 'link', 'settings' => (object)[]],
			'markdown', 'html' => ['type' => 'text', 'subtype' => 'rich', 'settings' => (object)[]],
			'text' => ['type' => 'text', 'subtype' => 'long', 'settings' => (object)[]],
			default => ['type' => 'text', 'subtype' => $maxLength !== null && $maxLength > self::TEXT_LIMIT ? 'long' : 'line', 'settings' => $maxLength !== null ? (object)['textMaxLength' => $maxLength] : (object)[]],
		};
	}

	/**
	 * Menu items for the index pages, in the order of the buildiq menu. An item is titled
	 * after its table, since buildiq labels are translation keys.
	 *
	 * @param array<string, mixed> $appManifest
	 * @param array<string, string> $slugs
	 * @param array<string, string> $titles table title by slug
	 * @param list<array{path: string, reason: string}> $dropped
	 * @return list<array<string, mixed>>
	 */
	private function menu(array $appManifest, array $slugs, array $titles, array &$dropped): array {
		$menu = [['parent' => null, 'title' => null, 'icon' => null, 'description' => null, 'target' => ['page' => self::START_PAGE]]];
		$pages = [];
		foreach (is_array($appManifest['pages'] ?? null) ? $appManifest['pages'] : [] as $index => $page) {
			$id = (string)($page['id'] ?? $index);
			$schema = $page['config']['schema'] ?? null;
			if (($page['type'] ?? null) === 'index' && is_string($schema) && isset($slugs[self::schemaName($schema)])) {
				$pages[$id] = $slugs[self::schemaName($schema)];
				continue;
			}
			$dropped[] = ['path' => 'manifest.pages.' . $id, 'reason' => 'a ' . (string)($page['type'] ?? 'untyped') . ' page; only index pages of a schema in the package become menu items'];
		}
		$items = is_array($appManifest['menu'] ?? null) ? $appManifest['menu'] : [];
		usort($items, static fn (mixed $a, mixed $b): int => (int)($a['order'] ?? 0) <=> (int)($b['order'] ?? 0));
		$added = [];
		foreach ($items as $item) {
			$table = $pages[(string)($item['route'] ?? '')] ?? null;
			if ($table === null || isset($added[$table])) {
				$dropped[] = ['path' => 'manifest.menu.' . (string)($item['id'] ?? ''), 'reason' => 'a menu entry that does not open an index page of the package'];
				continue;
			}
			$added[$table] = true;
			$menu[] = ['parent' => null, 'title' => $titles[$table] ?? null, 'icon' => null, 'description' => null, 'target' => ['table' => $table]];
		}
		foreach ($pages as $table) {
			if (!isset($added[$table])) {
				$added[$table] = true;
				$menu[] = ['parent' => null, 'title' => $titles[$table] ?? null, 'icon' => null, 'description' => null, 'target' => ['table' => $table]];
			}
		}
		foreach (['dependencies', 'flows', 'setup', 'walkthrough', 'widgets'] as $key) {
			if (!empty($appManifest[$key])) {
				$dropped[] = ['path' => 'manifest.' . $key, 'reason' => 'out of scope for Tables'];
			}
		}
		return $menu;
	}

	/**
	 * Gives each relation column a label column: the first text column of its target
	 * table, else its first column.
	 *
	 * @param list<array<string, mixed>> $tables
	 * @return list<array<string, mixed>>
	 */
	private static function withLabelColumns(array $tables): array {
		$labels = [];
		foreach ($tables as $table) {
			$text = array_values(array_filter($table['columns'], static fn (array $column): bool => $column['type'] === 'text'));
			$first = $text[0] ?? $table['columns'][0] ?? null;
			if ($first !== null) {
				$labels[$table['slug']] = $first['technicalName'];
			}
		}
		foreach ($tables as $tableIndex => $table) {
			foreach ($table['columns'] as $columnIndex => $column) {
				if (isset($column['relation'])) {
					$tables[$tableIndex]['columns'][$columnIndex]['relation']['labelColumn'] = $labels[$column['relation']['target']['table']] ?? null;
				}
			}
		}
		return $tables;
	}

	/**
	 * The slug of the application in the form an application stores it, so a second
	 * import of the package finds the application the first one made.
	 */
	public static function slug(string $name): string {
		// the fallback '0' cannot start a slug made of the name, so it marks a name without one
		$slug = ManifestService::slugify(self::wordsOf($name), '0', '_');
		if (str_starts_with($slug, '0') || preg_match('/^application(_[0-9]+)?$/D', $slug) === 1) {
			// never the slug an application made without one has; the same name gives the same slug
			return 'imported_' . substr(hash('sha256', $name), 0, 12);
		}
		return $slug;
	}

	/**
	 * A camelCase or PascalCase name as words, so that `decisionDate` becomes the
	 * technical name `decision_date`.
	 */
	private static function wordsOf(string $name): string {
		return (string)preg_replace('/(?<=[a-z0-9])(?=[A-Z])/', ' ', $name);
	}

	private static function schemaName(string $reference): string {
		$position = strrpos($reference, '/');
		return $position === false ? $reference : substr($reference, $position + 1);
	}
}
