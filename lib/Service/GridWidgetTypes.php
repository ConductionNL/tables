<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Service;

use OCA\Tables\Db\Widget;
use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Helper\IconHelper;
use OCA\Tables\Helper\TextHelper;
use OCA\Tables\Model\WidgetInput;
use OCA\Tables\ResponseDefinitions;
use OCA\Tables\Validation\TechnicalNameValidator;
use OCP\IL10N;
use OCP\Security\ISecureRandom;

/**
 * The widget types a page can hold. Every type has a schema for its settings;
 * the frontend renders its form from it and saved widgets are validated against it.
 * A type with a source shows a table or view of the application.
 *
 * @psalm-import-type TablesWidgetValue from ResponseDefinitions
 * @psalm-import-type TablesWidgetSettingSchema from ResponseDefinitions
 * @psalm-import-type TablesWidgetType from ResponseDefinitions
 * @psalm-import-type TablesWidgetLink from ResponseDefinitions
 * @psalm-import-type TablesWidgetLinkItem from ResponseDefinitions
 */
class GridWidgetTypes {
	public const TYPE_HEADER = 'header';
	public const TYPE_TEXT = 'text';
	public const TYPE_DATA = 'data';
	public const TYPE_TABLES = 'tables';
	public const TYPE_TABS = 'tabs';
	public const TYPE_LINK = 'link';
	public const TYPE_LINKS = 'links';
	public const TYPE_QUICKLINKS = 'quicklinks';
	public const TYPE_TILE = 'tile';
	public const TYPE_MENU = 'menu';
	public const LINK_KINDS = ['page', 'table', 'view', 'url'];
	public const LINK_HEIGHT = 1;
	public const LINKS_HEIGHT = 4;
	public const QUICKLINKS_HEIGHT = 2;
	public const MAX_QUICKLINKS = 12;
	public const TILE_HEIGHT = 3;
	public const MAX_LINK_ITEMS = 50;

	public const GRID_COLUMNS = 12;
	public const HEADER_HEIGHT = 2;
	public const DATA_HEIGHT = 5;
	public const TABLES_HEIGHT = 8;
	public const GRID_MAX_HEIGHT = 100;
	public const GRID_MAX_Y = 10000;
	public const MAX_WIDGETS_PER_PAGE = 100;
	public const MAX_TABS = 20;
	public const TAB_KEY_MAX_LENGTH = 32;
	private const TAB_KEY_PATTERN = '/^[A-Za-z0-9_-]+\z/';
	/** Bytes of the settings as stored JSON. */
	public const SETTINGS_MAX_BYTES = 60000;

	/** @var array<string, TablesWidgetType>|null */
	private ?array $types = null;

	public function __construct(
		private readonly IL10N $l10n,
		private readonly ISecureRandom $secureRandom,
	) {
	}

	/**
	 * @return array<string, TablesWidgetType>
	 */
	public function all(): array {
		return $this->types ??= [
			self::TYPE_HEADER => [
				'type' => self::TYPE_HEADER,
				'title' => $this->l10n->t('Header'),
				'defaultWidth' => self::GRID_COLUMNS,
				'defaultHeight' => self::HEADER_HEIGHT,
				'hasSource' => false,
				'settings' => [
					'heading' => ['type' => 'string', 'title' => $this->l10n->t('Heading'), 'default' => '', 'required' => true],
					'subheading' => ['type' => 'string', 'title' => $this->l10n->t('Subheading'), 'default' => ''],
					'textAlign' => ['type' => 'enum', 'title' => $this->l10n->t('Text alignment'), 'default' => 'start', 'options' => [
						['value' => 'start', 'label' => $this->l10n->t('Start')],
						['value' => 'center', 'label' => $this->l10n->t('Centered')],
						['value' => 'end', 'label' => $this->l10n->t('End')],
					]],
					// colour pairs of the theme, so the header stays readable in light, dark and high contrast
					'color' => ['type' => 'enum', 'title' => $this->l10n->t('Color'), 'default' => 'primary', 'options' => [
						['value' => 'primary', 'label' => $this->l10n->t('Primary')],
						['value' => 'neutral', 'label' => $this->l10n->t('Neutral')],
						['value' => 'success', 'label' => $this->l10n->t('Success')],
						['value' => 'warning', 'label' => $this->l10n->t('Warning')],
						['value' => 'error', 'label' => $this->l10n->t('Error')],
					]],
				],
			],
			self::TYPE_TEXT => [
				'type' => self::TYPE_TEXT,
				'title' => $this->l10n->t('Text'),
				'defaultWidth' => 6,
				'defaultHeight' => 2,
				'hasSource' => false,
				'settings' => [
					'text' => ['type' => 'text', 'title' => $this->l10n->t('Text'), 'default' => '', 'hint' => $this->l10n->t('Leave an empty line between paragraphs')],
				],
			],
			self::TYPE_DATA => [
				'type' => self::TYPE_DATA,
				'title' => $this->l10n->t('Table or view'),
				'defaultWidth' => self::GRID_COLUMNS,
				'defaultHeight' => self::DATA_HEIGHT,
				'hasSource' => true,
				'settings' => [],
			],
			self::TYPE_TABLES => [
				'type' => self::TYPE_TABLES,
				'title' => $this->l10n->t('Tables and views'),
				'defaultWidth' => self::GRID_COLUMNS,
				'defaultHeight' => self::TABLES_HEIGHT,
				'hasSource' => false,
				'settings' => [],
			],
			self::TYPE_TABS => [
				'type' => self::TYPE_TABS,
				'title' => $this->l10n->t('Tabs'),
				'defaultWidth' => self::GRID_COLUMNS,
				'defaultHeight' => 8,
				'hasSource' => false,
				'settings' => [
					'tabs' => ['type' => 'tabs', 'title' => $this->l10n->t('Tabs'), 'default' => [], 'required' => true, 'maxItems' => self::MAX_TABS],
				],
			],
			self::TYPE_LINK => [
				'type' => self::TYPE_LINK,
				'title' => $this->l10n->t('Link'),
				'defaultWidth' => 3,
				'defaultHeight' => self::LINK_HEIGHT,
				'hasSource' => false,
				'settings' => [
					'label' => ['type' => 'string', 'title' => $this->l10n->t('Label'), 'default' => '', 'required' => true],
					'link' => ['type' => 'link', 'title' => $this->l10n->t('Opens'), 'default' => [], 'required' => true],
					'variant' => ['type' => 'enum', 'title' => $this->l10n->t('Style'), 'default' => 'secondary', 'options' => [
						['value' => 'primary', 'label' => $this->l10n->t('Primary')],
						['value' => 'secondary', 'label' => $this->l10n->t('Secondary')],
						['value' => 'tertiary', 'label' => $this->l10n->t('Tertiary')],
					]],
				],
			],
			self::TYPE_LINKS => [
				'type' => self::TYPE_LINKS,
				'title' => $this->l10n->t('Links'),
				'defaultWidth' => 4,
				'defaultHeight' => self::LINKS_HEIGHT,
				'hasSource' => false,
				'settings' => [
					'heading' => ['type' => 'string', 'title' => $this->l10n->t('Heading'), 'default' => ''],
					'items' => ['type' => 'links', 'title' => $this->l10n->t('Links'), 'default' => [], 'required' => true, 'maxItems' => self::MAX_LINK_ITEMS],
				],
			],
			self::TYPE_QUICKLINKS => [
				'type' => self::TYPE_QUICKLINKS,
				'title' => $this->l10n->t('Quick links'),
				'defaultWidth' => self::GRID_COLUMNS,
				'defaultHeight' => self::QUICKLINKS_HEIGHT,
				'hasSource' => false,
				'settings' => [
					'items' => ['type' => 'links', 'title' => $this->l10n->t('Quick links'), 'default' => [], 'required' => true, 'maxItems' => self::MAX_QUICKLINKS, 'withIcon' => true],
				],
			],
			self::TYPE_TILE => [
				'type' => self::TYPE_TILE,
				'title' => $this->l10n->t('Tile'),
				'defaultWidth' => 3,
				'defaultHeight' => self::TILE_HEIGHT,
				'hasSource' => false,
				'settings' => [
					'heading' => ['type' => 'string', 'title' => $this->l10n->t('Title'), 'default' => '', 'required' => true],
					'text' => ['type' => 'string', 'title' => $this->l10n->t('Text'), 'default' => ''],
					'icon' => ['type' => 'icon', 'title' => $this->l10n->t('Icon'), 'default' => '', 'hint' => $this->l10n->t('The name of an icon, for example account')],
					'link' => ['type' => 'link', 'title' => $this->l10n->t('Opens'), 'default' => [], 'required' => true],
				],
			],
			self::TYPE_MENU => [
				'type' => self::TYPE_MENU,
				'title' => $this->l10n->t('Menu'),
				'defaultWidth' => 4,
				'defaultHeight' => 6,
				'hasSource' => false,
				'settings' => [
					'layout' => ['type' => 'enum', 'title' => $this->l10n->t('Layout'), 'default' => 'list', 'options' => [
						['value' => 'list', 'label' => $this->l10n->t('List')],
						['value' => 'buttons', 'label' => $this->l10n->t('Buttons')],
					]],
				],
			],
		];
	}

	/**
	 * The widgets without those that show a file. A Files node id names a file of the
	 * instance the manifest came from; here the same id can be another file the importer
	 * may read, so such a widget is left out, as the import of an application does. The
	 * tabs widgets the remaining widgets sit in are renumbered.
	 *
	 * @param list<array<string, mixed>> $widgets
	 * @return list<array<string, mixed>>
	 */
	public function withoutFileWidgets(array $widgets): array {
		$types = $this->all();
		$kept = [];
		$newIndex = [];
		foreach ($widgets as $index => $widget) {
			$settings = $types[$widget['type']]['settings'] ?? [];
			$showsFile = false;
			foreach ($settings as $key => $setting) {
				if (($setting['type'] ?? null) === 'file' && ($widget['settings'][$key] ?? '') !== '') {
					$showsFile = true;
				}
			}
			if (!$showsFile) {
				$newIndex[$index] = count($kept);
				$kept[] = $widget;
			}
		}
		foreach ($kept as &$widget) {
			if (isset($widget['parentIndex'])) {
				$widget['parentIndex'] = $newIndex[$widget['parentIndex']] ?? $widget['parentIndex'];
			}
		}
		return $kept;
	}

	/**
	 * The widgets a start page starts with: one full width widget that lists the tables and
	 * views of its application.
	 *
	 * @return list<WidgetInput>
	 */
	public function startPageWidgets(): array {
		return [new WidgetInput(null, self::TYPE_TABLES, null, null, null, 0, 0, self::GRID_COLUMNS, self::TABLES_HEIGHT, [], null)];
	}

	/**
	 * The keys of the tabs of a tabs widget, in the order of its `tabs` setting.
	 *
	 * @param array<string, TablesWidgetValue> $settings
	 * @return list<string>
	 */
	public static function tabKeys(array $settings): array {
		$tabs = $settings['tabs'] ?? [];
		return is_array($tabs) ? array_column($tabs, 'key') : [];
	}

	/**
	 * @return TablesWidgetType
	 * @throws BadRequestError
	 */
	public function get(string $type): array {
		$types = $this->all();
		if (!isset($types[$type])) {
			throw new BadRequestError('Unknown widget type "' . $type . '", expected one of: ' . implode(', ', array_keys($types)));
		}
		return $types[$type];
	}

	/**
	 * Checks the settings of a widget against the schema of its type and returns them
	 * with defaults filled in and unknown settings dropped. Stored as JSON they take at
	 * most {@see self::SETTINGS_MAX_BYTES} bytes.
	 *
	 * @return array<string, TablesWidgetValue>
	 * @throws BadRequestError
	 */
	public function sanitizeSettings(string $type, mixed $settings): array {
		$schema = $this->get($type)['settings'];
		$settings ??= [];
		if (!is_array($settings)) {
			throw new BadRequestError('The settings of a ' . $type . ' widget must be an object.');
		}
		$sanitized = [];
		foreach ($schema as $name => $property) {
			$value = array_key_exists($name, $settings) ? $settings[$name] : $property['default'];
			$sanitized[$name] = $this->sanitizeValue($type . '.' . $name, $property, $value);
		}
		$json = json_encode((object)$sanitized, Widget::SETTINGS_JSON_FLAGS);
		if ($json === false) {
			throw new BadRequestError('The settings of a ' . $type . ' widget must be valid UTF-8 text.');
		}
		if (strlen($json) > self::SETTINGS_MAX_BYTES) {
			throw new BadRequestError('The settings of a ' . $type . ' widget take more than ' . self::SETTINGS_MAX_BYTES . ' bytes.');
		}
		return $sanitized;
	}

	/**
	 * @param TablesWidgetSettingSchema $property
	 * @return TablesWidgetValue
	 * @throws BadRequestError
	 */
	private function sanitizeValue(string $label, array $property, mixed $value): string|array {
		return match ($property['type']) {
			'string', 'text' => $this->sanitizeText($label, $value, $property['required'] ?? false),
			'enum' => $this->sanitizeEnum($label, $value, array_column($property['options'] ?? [], 'value')),
			'tabs' => $this->sanitizeTabs($label, $value, $property['required'] ?? false, $property['maxItems'] ?? self::MAX_TABS),
			'link' => $this->sanitizeLink($label, $value, $property['required'] ?? false),
			'icon' => $this->sanitizeIcon($label, $value),
			'links' => $this->sanitizeLinkItems($label, $value, $property['required'] ?? false, $property['maxItems'] ?? self::MAX_LINK_ITEMS, $property['withIcon'] ?? false),
		};
	}

	/**
	 * The name of an icon, or empty for none.
	 *
	 * @throws BadRequestError
	 */
	private function sanitizeIcon(string $label, mixed $value): string {
		$icon = is_string($value) ? TextHelper::trim($value) : $value;
		if ($icon === null || $icon === '') {
			return '';
		}
		if (!is_string($icon) || !IconHelper::isValid($icon)) {
			throw new BadRequestError('Widget setting ' . $label . ' must be the name of an icon.');
		}
		return $icon;
	}

	/**
	 * A list of link items, each a `label` and a `link` with the shape of a link setting,
	 * and with `$hasIcon` an `icon`, the name of an icon, which may be empty.
	 *
	 * @return list<TablesWidgetLinkItem>
	 * @throws BadRequestError
	 */
	private function sanitizeLinkItems(string $label, mixed $value, bool $isRequired, int $maxItems, bool $hasIcon): array {
		$value ??= [];
		if (!is_array($value) || !array_is_list($value)) {
			throw new BadRequestError('Widget setting ' . $label . ' must be a list of links.');
		}
		if ($isRequired && $value === []) {
			throw new BadRequestError('Widget setting ' . $label . ' needs at least one link.');
		}
		if (count($value) > $maxItems) {
			throw new BadRequestError('Widget setting ' . $label . ' holds at most ' . $maxItems . ' links.');
		}
		$items = [];
		foreach ($value as $position => $item) {
			$itemLabel = $label . '.' . $position;
			if (!is_array($item)) {
				throw new BadRequestError('Widget setting ' . $itemLabel . ' must be {label, link}.');
			}
			$itemText = is_string($item['label'] ?? null) ? TextHelper::trim($item['label']) : '';
			if ($itemText === '' || mb_strlen($itemText) > TextHelper::TITLE_MAX_LENGTH) {
				throw new BadRequestError('Widget setting ' . $itemLabel . '.label needs a label of at most ' . TextHelper::TITLE_MAX_LENGTH . ' characters.');
			}
			$link = $item['link'] ?? null;
			if ($link === null || $link === []) {
				throw new BadRequestError('Widget setting ' . $itemLabel . '.link needs a target.');
			}
			$sanitized = ['label' => $itemText, 'link' => $this->sanitizeLinkTarget($itemLabel . '.link', $link)];
			if ($hasIcon) {
				$icon = is_string($item['icon'] ?? null) ? TextHelper::trim($item['icon']) : '';
				if ($icon !== '' && !IconHelper::isValid($icon)) {
					throw new BadRequestError('Widget setting ' . $itemLabel . '.icon must be the name of an icon.');
				}
				$sanitized['icon'] = $icon;
			}
			$items[] = $sanitized;
		}
		return $items;
	}

	/**
	 * Every link in the settings of a widget: a setting that is a link, and the link of
	 * every item of a setting that is a list of link items. The paths that check, rewrite
	 * or hide links read them through here, so a new widget type that holds links in
	 * either shape needs no change there.
	 *
	 * @param array<array-key, mixed> $settings
	 * @return list<TablesWidgetLink>
	 */
	public static function linksOf(array $settings): array {
		$links = [];
		self::mapLinks($settings, static function (array $link) use (&$links): array {
			$links[] = $link;
			return $link;
		});
		return $links;
	}

	/**
	 * The settings with every link replaced by what `$replace` returns for it. An empty
	 * array empties a link setting and drops the item from a list of link items.
	 *
	 * @param array<array-key, mixed> $settings
	 * @param callable(TablesWidgetLink): (TablesWidgetLink|array<empty, empty>) $replace
	 * @return array<array-key, mixed>
	 */
	public static function mapLinks(array $settings, callable $replace): array {
		foreach ($settings as $name => $value) {
			if (self::isLink($value)) {
				$settings[$name] = $replace(self::link($value));
			} elseif (self::isLinkItemList($value)) {
				$items = [];
				foreach ($value as $item) {
					$link = $replace(self::link($item['link']));
					if ($link !== []) {
						$items[] = array_replace($item, ['link' => $link]);
					}
				}
				$settings[$name] = $items;
			}
		}
		return $settings;
	}

	/**
	 * Replaces the value of every setting that the widget type declares as a column
	 * (`type: column`) and that is set; other settings are kept as they are.
	 *
	 * @param array<string, mixed> $settings the settings of one widget
	 * @param array<string, array<string, mixed>> $schema the settings schema of its type
	 * @param callable(mixed): mixed $replace gives the new value for a set column setting
	 * @return array<string, mixed>
	 */
	public static function mapColumns(array $settings, array $schema, callable $replace): array {
		foreach ($schema as $name => $property) {
			if (($property['type'] ?? null) === 'column' && isset($settings[$name]) && $settings[$name] !== '') {
				$settings[$name] = $replace($settings[$name]);
			}
		}
		return $settings;
	}

	/**
	 * @psalm-assert-if-true list<array{label: string, link: array{kind: 'page'|'table'|'view'|'url', target: string|int, broken?: mixed}}> $value
	 */
	private static function isLinkItemList(mixed $value): bool {
		if (!is_array($value) || $value === [] || !array_is_list($value)) {
			return false;
		}
		foreach ($value as $item) {
			if (!is_array($item) || !is_string($item['label'] ?? null) || !self::isLink($item['link'] ?? null)) {
				return false;
			}
		}
		return true;
	}

	/**
	 * A link setting as stored; settings written before targets were strings may hold an
	 * integer id.
	 *
	 * @psalm-assert-if-true array{kind: 'page'|'table'|'view'|'url', target: string|int, broken?: mixed} $value
	 */
	private static function isLink(mixed $value): bool {
		return is_array($value)
			&& in_array($value['kind'] ?? null, self::LINK_KINDS, true)
			&& (is_string($value['target'] ?? null) || is_int($value['target'] ?? null));
	}

	/**
	 * @param array{kind: 'page'|'table'|'view'|'url', target: string|int, broken?: mixed} $value
	 * @return TablesWidgetLink
	 */
	private static function link(array $value): array {
		$link = ['kind' => $value['kind'], 'target' => (string)$value['target']];
		return ($value['broken'] ?? false) === true ? self::broken($link) : $link;
	}

	/**
	 * The link marked as broken: its page, table or view is gone. A broken link is kept,
	 * so the widget stays valid and its owner sees what to repair, but it opens nothing
	 * and a viewer who cannot manage the application does not get it.
	 *
	 * @param TablesWidgetLink $link
	 * @return TablesWidgetLink
	 */
	public static function broken(array $link): array {
		return ['kind' => $link['kind'], 'target' => $link['target'], 'broken' => true];
	}

	/**
	 * @param TablesWidgetLink $link
	 */
	public static function isBroken(array $link): bool {
		return ($link['broken'] ?? false) === true;
	}

	/**
	 * A link target: a page of the application by its slug, a table or a view by its id,
	 * or an http(s) URL. Whether the target belongs to the application, and whether a
	 * viewer may open it, is checked when the page is saved and when it is shown.
	 *
	 * @return TablesWidgetLink|array<empty, empty>
	 * @throws BadRequestError
	 */
	private function sanitizeLink(string $label, mixed $value, bool $isRequired): array {
		if ($value === null || $value === []) {
			if ($isRequired) {
				throw new BadRequestError('Widget setting ' . $label . ' needs a target.');
			}
			return [];
		}
		return $this->sanitizeLinkTarget($label, $value);
	}

	/**
	 * A link that is set: its kind and a target valid for that kind.
	 *
	 * @return TablesWidgetLink
	 * @throws BadRequestError
	 */
	private function sanitizeLinkTarget(string $label, mixed $value): array {
		$kind = is_array($value) ? ($value['kind'] ?? null) : null;
		$target = is_array($value) ? ($value['target'] ?? null) : null;
		if (!in_array($kind, self::LINK_KINDS, true) || !is_string($target) && !is_int($target)) {
			throw new BadRequestError('Widget setting ' . $label . ' must be {kind, target} with kind one of: ' . implode(', ', self::LINK_KINDS) . '.');
		}
		$target = trim((string)$target);
		$valid = match ($kind) {
			'page' => TechnicalNameValidator::isValid($target),
			'table', 'view' => preg_match('/^[1-9][0-9]{0,18}\z/', $target) === 1,
			'url' => preg_match('#^https?://#i', $target) === 1 && filter_var($target, FILTER_VALIDATE_URL) !== false,
		};
		if (!$valid) {
			throw new BadRequestError('Widget setting ' . $label . ' has no valid ' . $kind . ' target.');
		}
		if (($value['broken'] ?? false) === true) {
			return self::broken(['kind' => $kind, 'target' => $target]);
		}
		return ['kind' => $kind, 'target' => $target];
	}

	/**
	 * A list of tabs, each a `key` that stays when the tab is renamed or moved and a `title`.
	 * A tab without a key gets a new one.
	 *
	 * @return list<array{key: string, title: string}>
	 * @throws BadRequestError
	 */
	private function sanitizeTabs(string $label, mixed $value, bool $isRequired, int $maxItems): array {
		$value ??= [];
		if (!is_array($value) || !array_is_list($value)) {
			throw new BadRequestError('Widget setting ' . $label . ' must be a list of tabs.');
		}
		if ($isRequired && $value === []) {
			throw new BadRequestError('Widget setting ' . $label . ' needs at least one tab.');
		}
		if (count($value) > $maxItems) {
			throw new BadRequestError('Widget setting ' . $label . ' holds at most ' . $maxItems . ' tabs.');
		}
		$tabs = [];
		$keys = [];
		foreach ($value as $position => $tab) {
			$title = is_array($tab) && is_string($tab['title'] ?? null) ? TextHelper::trim($tab['title']) : '';
			if ($title === '' || mb_strlen($title) > TextHelper::TITLE_MAX_LENGTH) {
				throw new BadRequestError('Tab ' . $position . ' of widget setting ' . $label . ' needs a title of at most ' . TextHelper::TITLE_MAX_LENGTH . ' characters.');
			}
			$key = is_array($tab) ? ($tab['key'] ?? null) : null;
			if ($key === null || $key === '') {
				$key = $this->secureRandom->generate(12, ISecureRandom::CHAR_DIGITS . 'abcdef');
			}
			if (!is_string($key) || strlen($key) > self::TAB_KEY_MAX_LENGTH || preg_match(self::TAB_KEY_PATTERN, $key) !== 1) {
				throw new BadRequestError('Tab ' . $position . ' of widget setting ' . $label . ' needs a key of at most ' . self::TAB_KEY_MAX_LENGTH . ' letters, digits, dashes and underscores.');
			}
			if (isset($keys[$key])) {
				throw new BadRequestError('Tab ' . $position . ' of widget setting ' . $label . ' has the key of another tab.');
			}
			$keys[$key] = true;
			$tabs[] = ['key' => $key, 'title' => $title];
		}
		return $tabs;
	}

	/**
	 * @throws BadRequestError
	 */
	private function sanitizeText(string $label, mixed $value, bool $isRequired): string {
		$value ??= '';
		if (!is_string($value)) {
			throw new BadRequestError('Widget setting ' . $label . ' must be a string.');
		}
		if ($isRequired && TextHelper::trim($value) === '') {
			throw new BadRequestError('Widget setting ' . $label . ' is required.');
		}
		return $value;
	}

	/**
	 * @param list<string> $allowed
	 * @throws BadRequestError
	 */
	private function sanitizeEnum(string $label, mixed $value, array $allowed): string {
		if (!is_string($value) || !in_array($value, $allowed, true)) {
			throw new BadRequestError('Widget setting ' . $label . ' must be one of: ' . implode(', ', $allowed) . '.');
		}
		return $value;
	}

	/**
	 * Reads one widget as the API and the import receive it, with every rule its type
	 * sets. `source` is `{nodeRelId}` as given; whether that node belongs to the
	 * application is for the caller to check.
	 *
	 * @throws BadRequestError
	 */
	public function readWidget(int $index, mixed $widget): WidgetInput {
		if (!is_array($widget)) {
			throw new BadRequestError('Widget ' . $index . ' must be an object.');
		}
		$type = $widget['type'] ?? null;
		if (!is_string($type)) {
			throw new BadRequestError('Widget ' . $index . ' needs a type.');
		}
		$typeSchema = $this->get($type);
		$id = $widget['id'] ?? null;
		if ($id !== null && !is_int($id)) {
			throw new BadRequestError('The id of widget ' . $index . ' must be a number.');
		}
		$icon = $widget['icon'] ?? null;
		if (is_string($icon)) {
			$icon = TextHelper::trim($icon);
		}
		if ($icon !== null && (!is_string($icon) || ($icon !== '' && !IconHelper::isValid($icon)))) {
			throw new BadRequestError('The icon of widget ' . $index . ' must be the name of an icon.');
		}
		$source = $widget['source'] ?? null;
		if ($source !== null && !$typeSchema['hasSource']) {
			throw new BadRequestError('Widget ' . $index . ' is a ' . $type . ' widget, which shows no table or view.');
		}
		$nodeRelId = is_array($source) ? ($source['nodeRelId'] ?? null) : null;
		if ($source !== null && !is_int($nodeRelId)) {
			throw new BadRequestError('The source of widget ' . $index . ' must be an object with a numeric nodeRelId.');
		}
		$parentIndex = $widget['parentIndex'] ?? null;
		if ($parentIndex !== null && !is_int($parentIndex)) {
			throw new BadRequestError('The parentIndex of widget ' . $index . ' must be a number.');
		}
		$parentId = $widget['parentId'] ?? null;
		if ($parentId !== null && !is_int($parentId)) {
			throw new BadRequestError('The parentId of widget ' . $index . ' must be a number.');
		}
		if ($parentIndex !== null && $parentId !== null) {
			throw new BadRequestError('Widget ' . $index . ' names its tabs widget by parentIndex or by parentId, not both.');
		}
		$parentTab = $widget['parentTab'] ?? null;
		if ($parentTab !== null && !is_string($parentTab)) {
			throw new BadRequestError('The parentTab of widget ' . $index . ' must be the key of a tab.');
		}
		$position = $this->validatePosition($index, $widget);
		$settings = $this->sanitizeSettings($type, $widget['settings'] ?? null);

		return new WidgetInput(
			$id,
			$type,
			TextHelper::title($widget['title'] ?? null, 'widget ' . $index),
			$icon === '' ? null : $icon,
			TextHelper::description($widget['description'] ?? null, 'widget ' . $index),
			$position['gridX'],
			$position['gridY'],
			$position['gridWidth'],
			$position['gridHeight'],
			$settings,
			$nodeRelId,
			$parentIndex,
			$parentTab,
			$parentId,
		);
	}

	/**
	 * Turns the `parentId` of each widget, the id of a widget listed in the same request,
	 * into the position of that widget, so a page read from the API can be saved as it is.
	 *
	 * @param list<WidgetInput> $widgets
	 * @return list<WidgetInput>
	 * @throws BadRequestError when a parentId names no widget of the list
	 */
	public static function resolveParents(array $widgets): array {
		$positions = [];
		foreach ($widgets as $position => $widget) {
			if ($widget->id !== null) {
				$positions[$widget->id] = $position;
			}
		}
		foreach ($widgets as $index => $widget) {
			if ($widget->parentId === null) {
				continue;
			}
			if (!isset($positions[$widget->parentId])) {
				throw new BadRequestError('Widget ' . $index . ' names a tabs widget that is not in the list.');
			}
			$widgets[$index] = $widget->withParent($positions[$widget->parentId], $widget->parentTab);
		}
		return $widgets;
	}

	/**
	 * Checks where each widget of a list sits, see {@see self::validateParent()}.
	 *
	 * @param list<WidgetInput> $widgets
	 * @throws BadRequestError
	 */
	public static function validateParents(array $widgets): void {
		foreach (array_keys($widgets) as $index) {
			self::validateParent($index, $widgets);
		}
	}

	/**
	 * Checks where one widget of a list sits: on the page, or in a tab of a tabs widget of
	 * the same list that sits on the page itself, so tabs go one level deep.
	 *
	 * @param list<WidgetInput> $widgets
	 * @throws BadRequestError
	 */
	public static function validateParent(int $index, array $widgets): void {
		$widget = $widgets[$index];
		if ($widget->parentId !== null) {
			throw new BadRequestError('Widget ' . $index . ' names its tabs widget by an id that was not resolved.');
		}
		if ($widget->parentIndex === null) {
			if ($widget->parentTab !== null) {
				throw new BadRequestError('Widget ' . $index . ' names a tab but no tabs widget.');
			}
			return;
		}
		$parent = $widgets[$widget->parentIndex] ?? null;
		if ($widget->parentIndex === $index || $parent === null || $parent->type !== self::TYPE_TABS) {
			throw new BadRequestError('Widget ' . $index . ' must sit in a tabs widget of the same page.');
		}
		if ($parent->parentIndex !== null || $widget->type === self::TYPE_TABS) {
			throw new BadRequestError('Widget ' . $index . ' would nest tabs more than one level deep.');
		}
		if ($widget->parentTab === null || !in_array($widget->parentTab, self::tabKeys($parent->settings), true)) {
			throw new BadRequestError('Widget ' . $index . ' must name the key of one of the tabs of its tabs widget.');
		}
	}

	/**
	 * The place of a widget on a grid of {@see self::GRID_COLUMNS} columns.
	 *
	 * @param array<array-key, mixed> $widget
	 * @return array{gridX: int, gridY: int, gridWidth: int, gridHeight: int}
	 * @throws BadRequestError
	 */
	public function validatePosition(int $index, array $widget): array {
		$limits = [
			'gridX' => [0, self::GRID_COLUMNS - 1],
			'gridY' => [0, self::GRID_MAX_Y],
			'gridWidth' => [1, self::GRID_COLUMNS],
			'gridHeight' => [1, self::GRID_MAX_HEIGHT],
		];
		$position = [];
		foreach ($limits as $name => [$minimum, $maximum]) {
			$value = $widget[$name] ?? null;
			if (!is_int($value) || $value < $minimum || $value > $maximum) {
				throw new BadRequestError('Widget ' . $index . ' needs ' . $name . ' as a whole number from ' . $minimum . ' to ' . $maximum . '.');
			}
			$position[$name] = $value;
		}
		if ($position['gridX'] + $position['gridWidth'] > self::GRID_COLUMNS) {
			throw new BadRequestError('Widget ' . $index . ' does not fit in ' . self::GRID_COLUMNS . ' columns.');
		}
		return $position;
	}
}
