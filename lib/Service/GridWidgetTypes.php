<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Service;

use OCA\Tables\Constants\FilterOperator;
use OCA\Tables\Db\Widget;
use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Helper\IconHelper;
use OCA\Tables\Helper\TextHelper;
use OCA\Tables\Model\WidgetInput;
use OCA\Tables\ResponseDefinitions;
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
 */
class GridWidgetTypes {
	public const TYPE_HEADER = 'header';
	public const TYPE_TEXT = 'text';
	public const TYPE_DATA = 'data';
	public const TYPE_TABLES = 'tables';
	public const TYPE_TABS = 'tabs';
	public const TYPE_OBJECT_TABLE = 'objecttable';
	public const TYPE_CARD_GRID = 'cardgrid';
	public const TYPE_CONTAINER = 'container';
	/** Widget types other widgets can sit in. */
	public const PARENT_TYPES = [self::TYPE_TABS, self::TYPE_CONTAINER];
	public const TYPE_IMAGE = 'image';
	public const TYPE_VIDEO = 'video';
	public const TYPE_STAGES = 'stages';
	public const TYPE_DIVIDER = 'divider';
	public const TYPE_LABEL = 'label';
	public const TYPE_BANNER = 'banner';
	public const TYPE_STAT = 'stat';
	public const TYPE_DELTA = 'delta';
	public const TYPE_GAUGE = 'gauge';
	public const TYPE_STATS_BLOCK = 'statsblock';
	/** Types that show one or more numbers over the rows of their source. */
	public const AGGREGATE_TYPES = [self::TYPE_STAT, self::TYPE_DELTA, self::TYPE_GAUGE, self::TYPE_STATS_BLOCK];
	public const MAX_FILTERS = 10;
	public const MAX_STATS = 6;

	public const GRID_COLUMNS = 12;
	public const HEADER_HEIGHT = 2;
	public const DATA_HEIGHT = 5;
	public const TABLES_HEIGHT = 8;
	public const IMAGE_HEIGHT = 4;
	/** The image types the Files preview renders in every browser. */
	public const IMAGE_MIME_TYPES = ['image/png', 'image/jpeg', 'image/gif', 'image/webp'];
	public const VIDEO_HEIGHT = 5;
	/** The video types every supported browser plays in a video element. */
	public const VIDEO_MIME_TYPES = ['video/mp4', 'video/webm'];
	/** A Files node id: digits only, no leading zero. */
	private const FILE_ID_PATTERN = '/^[1-9][0-9]{0,18}\z/';
	public const STAGES_HEIGHT = 2;
	public const DIVIDER_HEIGHT = 1;
	public const GRID_MAX_HEIGHT = 100;
	public const GRID_MAX_Y = 10000;
	public const MAX_WIDGETS_PER_PAGE = 100;
	public const MAX_TABS = 20;
	public const TAB_KEY_MAX_LENGTH = 32;
	private const TAB_KEY_PATTERN = '/^[A-Za-z0-9_-]+\z/';
	/** Bytes of the settings as stored JSON. */
	public const SETTINGS_MAX_BYTES = 60000;
	public const URL_MAX_LENGTH = 2000;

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
				'settings' => [
					'pageSize' => ['type' => 'enum', 'title' => $this->l10n->t('Rows per page'), 'default' => '50', 'options' => [
						['value' => '10', 'label' => '10'],
						['value' => '25', 'label' => '25'],
						['value' => '50', 'label' => '50'],
						['value' => '100', 'label' => '100'],
					]],
				],
			],
			self::TYPE_OBJECT_TABLE => [
				'type' => self::TYPE_OBJECT_TABLE,
				'title' => $this->l10n->t('Object table'),
				'defaultWidth' => self::GRID_COLUMNS,
				'defaultHeight' => self::DATA_HEIGHT,
				'hasSource' => true,
				'settings' => [
					'columns' => ['type' => 'string', 'title' => $this->l10n->t('Columns'), 'default' => '', 'hint' => $this->l10n->t('Technical names, separated by commas. Empty shows the first three columns.')],
					'sort' => ['type' => 'string', 'title' => $this->l10n->t('Sort'), 'default' => '', 'hint' => $this->l10n->t('A technical name, with a minus in front to sort descending')],
					'pageSize' => $this->listPageSize(),
				],
			],
			self::TYPE_CARD_GRID => [
				'type' => self::TYPE_CARD_GRID,
				'title' => $this->l10n->t('Card grid'),
				'defaultWidth' => self::GRID_COLUMNS,
				'defaultHeight' => 8,
				'hasSource' => true,
				'settings' => [
					'titleField' => ['type' => 'string', 'title' => $this->l10n->t('Title column'), 'default' => '', 'hint' => $this->l10n->t('Technical name. Empty uses the first column.')],
					'subtitleField' => ['type' => 'string', 'title' => $this->l10n->t('Subtitle column'), 'default' => ''],
					'imageField' => ['type' => 'string', 'title' => $this->l10n->t('Image column'), 'default' => '', 'hint' => $this->l10n->t('A link column whose value is the address of an image')],
					'sort' => ['type' => 'string', 'title' => $this->l10n->t('Sort'), 'default' => '', 'hint' => $this->l10n->t('A technical name, with a minus in front to sort descending')],
					'pageSize' => $this->listPageSize(),
				],
			],
			self::TYPE_TABLES => [
				'type' => self::TYPE_TABLES,
				'title' => $this->l10n->t('Tables and views'),
				'defaultWidth' => self::GRID_COLUMNS,
				'defaultHeight' => self::TABLES_HEIGHT,
				'hasSource' => false,
				'settings' => [],
			],
			self::TYPE_BANNER => [
				'type' => self::TYPE_BANNER,
				'title' => $this->l10n->t('Banner'),
				'defaultWidth' => self::GRID_COLUMNS,
				'defaultHeight' => 2,
				'hasSource' => false,
				'settings' => [
					'heading' => ['type' => 'string', 'title' => $this->l10n->t('Heading'), 'default' => '', 'required' => true],
					'text' => ['type' => 'text', 'title' => $this->l10n->t('Text'), 'default' => ''],
					// the types of a note card, so the banner stays readable in light, dark and high contrast
					'variant' => ['type' => 'enum', 'title' => $this->l10n->t('Type'), 'default' => 'info', 'options' => [
						['value' => 'info', 'label' => $this->l10n->t('Information')],
						['value' => 'success', 'label' => $this->l10n->t('Success')],
						['value' => 'warning', 'label' => $this->l10n->t('Warning')],
						['value' => 'error', 'label' => $this->l10n->t('Error')],
						['value' => 'neutral', 'label' => $this->l10n->t('Neutral')],
					]],
					'linkLabel' => ['type' => 'string', 'title' => $this->l10n->t('Link text'), 'default' => ''],
					'linkUrl' => ['type' => 'url', 'title' => $this->l10n->t('Link address'), 'default' => '', 'hint' => $this->l10n->t('A web address starting with https://, or a path on this server starting with /')],
				],
			],
			self::TYPE_LABEL => [
				'type' => self::TYPE_LABEL,
				'title' => $this->l10n->t('Label'),
				'defaultWidth' => 4,
				'defaultHeight' => 1,
				'hasSource' => false,
				'settings' => [
					'text' => ['type' => 'string', 'title' => $this->l10n->t('Text'), 'default' => '', 'required' => true],
					'size' => ['type' => 'enum', 'title' => $this->l10n->t('Size'), 'default' => 'normal', 'options' => [
						['value' => 'normal', 'label' => $this->l10n->t('Normal')],
						['value' => 'large', 'label' => $this->l10n->t('Large')],
					]],
					'textAlign' => ['type' => 'enum', 'title' => $this->l10n->t('Text alignment'), 'default' => 'start', 'options' => [
						['value' => 'start', 'label' => $this->l10n->t('Start')],
						['value' => 'center', 'label' => $this->l10n->t('Centered')],
						['value' => 'end', 'label' => $this->l10n->t('End')],
					]],
				],
			],
			self::TYPE_DIVIDER => [
				'type' => self::TYPE_DIVIDER,
				'title' => $this->l10n->t('Divider'),
				'defaultWidth' => self::GRID_COLUMNS,
				'defaultHeight' => self::DIVIDER_HEIGHT,
				'hasSource' => false,
				'settings' => [
					'style' => ['type' => 'enum', 'title' => $this->l10n->t('Style'), 'default' => 'line', 'options' => [
						['value' => 'line', 'label' => $this->l10n->t('Line')],
						['value' => 'space', 'label' => $this->l10n->t('Empty space')],
						['value' => 'heading', 'label' => $this->l10n->t('Line with a heading')],
					]],
					'lineStyle' => ['type' => 'enum', 'title' => $this->l10n->t('Line style'), 'default' => 'solid', 'options' => [
						['value' => 'solid', 'label' => $this->l10n->t('Solid')],
						['value' => 'dashed', 'label' => $this->l10n->t('Dashed')],
						['value' => 'dotted', 'label' => $this->l10n->t('Dotted')],
					]],
					'heading' => ['type' => 'string', 'title' => $this->l10n->t('Heading'), 'default' => '', 'hint' => $this->l10n->t('Shown in the middle of the line with a heading')],
				],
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
			self::TYPE_CONTAINER => [
				'type' => self::TYPE_CONTAINER,
				'title' => $this->l10n->t('Container'),
				'defaultWidth' => self::GRID_COLUMNS,
				'defaultHeight' => 8,
				'hasSource' => false,
				'settings' => [
					'border' => ['type' => 'enum', 'title' => $this->l10n->t('Border'), 'default' => 'line', 'options' => [
						['value' => 'line', 'label' => $this->l10n->t('Line')],
						['value' => 'none', 'label' => $this->l10n->t('None')],
					]],
				],
			],
			self::TYPE_IMAGE => [
				'type' => self::TYPE_IMAGE,
				'title' => $this->l10n->t('Image'),
				'defaultWidth' => 6,
				'defaultHeight' => self::IMAGE_HEIGHT,
				'hasSource' => false,
				'settings' => [
					// the id of a node in Files, specific to this instance
					'file' => ['type' => 'file', 'title' => $this->l10n->t('Image'), 'default' => '', 'required' => true, 'mimeTypes' => self::IMAGE_MIME_TYPES],
					'alt' => ['type' => 'string', 'title' => $this->l10n->t('Alternative text'), 'default' => '', 'required' => true, 'hint' => $this->l10n->t('Describe the image for people who cannot see it')],
					'fit' => ['type' => 'enum', 'title' => $this->l10n->t('Fit'), 'default' => 'contain', 'options' => [
						['value' => 'contain', 'label' => $this->l10n->t('Show the whole image')],
						['value' => 'cover', 'label' => $this->l10n->t('Fill the widget')],
					]],
				],
			],
			self::TYPE_VIDEO => [
				'type' => self::TYPE_VIDEO,
				'title' => $this->l10n->t('Video'),
				'defaultWidth' => 6,
				'defaultHeight' => self::VIDEO_HEIGHT,
				'hasSource' => false,
				'settings' => [
					// the id of a node in Files, specific to this instance; outside hosts are not played
					'file' => ['type' => 'file', 'title' => $this->l10n->t('Video'), 'default' => '', 'required' => true, 'mimeTypes' => self::VIDEO_MIME_TYPES],
					'description' => ['type' => 'string', 'title' => $this->l10n->t('Description'), 'default' => '', 'hint' => $this->l10n->t('Say what the video shows for people who cannot watch it')],
				],
			],
			self::TYPE_STAGES => [
				'type' => self::TYPE_STAGES,
				'title' => $this->l10n->t('Stages'),
				'defaultWidth' => self::GRID_COLUMNS,
				'defaultHeight' => self::STAGES_HEIGHT,
				'hasSource' => true,
				'settings' => [
					// the options of this selection column, in their order, are the stages
					'column' => ['type' => 'column', 'title' => $this->l10n->t('Stage column'), 'default' => null, 'required' => true, 'columnType' => 'selection'],
					'order' => ['type' => 'enum', 'title' => $this->l10n->t('Order of the stages'), 'default' => 'options', 'options' => [
						['value' => 'options', 'label' => $this->l10n->t('As the options of the column')],
						['value' => 'reversed', 'label' => $this->l10n->t('Reversed')],
					]],
				],
			],
			self::TYPE_STAT => [
				'type' => self::TYPE_STAT,
				'title' => $this->l10n->t('Number'),
				'defaultWidth' => 3,
				'defaultHeight' => 2,
				'hasSource' => true,
				'settings' => $this->aggregateSettings(),
			],
			self::TYPE_DELTA => [
				'type' => self::TYPE_DELTA,
				'title' => $this->l10n->t('Change over time'),
				'defaultWidth' => 3,
				'defaultHeight' => 2,
				'hasSource' => true,
				'settings' => $this->aggregateSettings() + [
					'dateField' => ['type' => 'string', 'title' => $this->l10n->t('Date column'), 'default' => 'createdAt', 'required' => true, 'hint' => $this->l10n->t('Technical name or id of a date column, or createdAt or updatedAt')],
					'period' => ['type' => 'enum', 'title' => $this->l10n->t('Period'), 'default' => 'month', 'options' => [
						['value' => 'week', 'label' => $this->l10n->t('This week against last week')],
						['value' => 'month', 'label' => $this->l10n->t('This month against last month')],
						['value' => 'quarter', 'label' => $this->l10n->t('This quarter against last quarter')],
					]],
				],
			],
			self::TYPE_GAUGE => [
				'type' => self::TYPE_GAUGE,
				'title' => $this->l10n->t('Gauge'),
				'defaultWidth' => 3,
				'defaultHeight' => 3,
				'hasSource' => true,
				'settings' => $this->aggregateSettings() + [
					'target' => ['type' => 'number', 'title' => $this->l10n->t('Target'), 'default' => null, 'required' => true],
				],
			],
			self::TYPE_STATS_BLOCK => [
				'type' => self::TYPE_STATS_BLOCK,
				'title' => $this->l10n->t('Numbers'),
				'defaultWidth' => 6,
				'defaultHeight' => 2,
				'hasSource' => true,
				'settings' => [
					'stats' => ['type' => 'stats', 'title' => $this->l10n->t('Numbers'), 'default' => [], 'required' => true, 'maxItems' => self::MAX_STATS, 'options' => $this->aggregateOptions()],
					'filter' => ['type' => 'filter', 'title' => $this->l10n->t('Filter'), 'default' => [], 'maxItems' => self::MAX_FILTERS],
				],
			],
		];
	}

	/**
	 * The settings every widget that shows one number over its source shares.
	 *
	 * @return array<string, TablesWidgetSettingSchema>
	 */
	private function aggregateSettings(): array {
		return [
			'aggregate' => ['type' => 'enum', 'title' => $this->l10n->t('Calculation'), 'default' => AggregateService::COUNT, 'options' => $this->aggregateOptions()],
			'field' => ['type' => 'string', 'title' => $this->l10n->t('Column'), 'default' => '', 'hint' => $this->l10n->t('Technical name or id of a number column, not needed to count rows')],
			'filter' => ['type' => 'filter', 'title' => $this->l10n->t('Filter'), 'default' => [], 'maxItems' => self::MAX_FILTERS],
		];
	}

	/**
	 * @return list<array{value: string, label: string}>
	 */
	private function aggregateOptions(): array {
		return [
			['value' => AggregateService::COUNT, 'label' => $this->l10n->t('Number of rows')],
			['value' => AggregateService::SUM, 'label' => $this->l10n->t('Sum')],
			['value' => AggregateService::AVG, 'label' => $this->l10n->t('Average')],
			['value' => AggregateService::MIN, 'label' => $this->l10n->t('Lowest')],
			['value' => AggregateService::MAX, 'label' => $this->l10n->t('Highest')],
		];
	}

	/**
	 * The rows per page of a list widget; an enum because the settings schema has no number type.
	 *
	 * @return array{type: 'enum', title: string, default: string, options: list<array{value: string, label: string}>}
	 */
	private function listPageSize(): array {
		return ['type' => 'enum', 'title' => $this->l10n->t('Rows per page'), 'default' => '10', 'options' => [
			['value' => '10', 'label' => '10'],
			['value' => '25', 'label' => '25'],
			['value' => '50', 'label' => '50'],
		]];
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
		if (in_array($type, self::AGGREGATE_TYPES, true) && $type !== self::TYPE_STATS_BLOCK) {
			self::assertFieldForAggregate($type, (string)$sanitized['aggregate'], (string)$sanitized['field']);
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
	private function sanitizeValue(string $label, array $property, mixed $value): string|int|float|array|null {
		return match ($property['type']) {
			'string', 'text' => $this->sanitizeText($label, $value, $property['required'] ?? false),
			'file' => $this->sanitizeFileId($label, $value, $property['required'] ?? false),
			'url' => $this->sanitizeUrl($label, $value),
			'enum' => $this->sanitizeEnum($label, $value, array_column($property['options'] ?? [], 'value')),
			'tabs' => $this->sanitizeTabs($label, $value, $property['required'] ?? false, $property['maxItems'] ?? self::MAX_TABS),
			'column' => $this->sanitizeColumn($label, $value, $property['required'] ?? false),
			'number' => $this->sanitizeNumber($label, $value, $property['required'] ?? false),
			'filter' => $this->sanitizeFilter($label, $value, $property['maxItems'] ?? self::MAX_FILTERS),
			'stats' => $this->sanitizeStats($label, $value, $property['required'] ?? false, $property['maxItems'] ?? self::MAX_STATS),
		};
	}

	/**
	 * @throws BadRequestError
	 */
	private static function assertFieldForAggregate(string $label, string $aggregate, string $field): void {
		if ($aggregate !== AggregateService::COUNT && TextHelper::trim($field) === '') {
			throw new BadRequestError('Widget setting ' . $label . '.field is required for the ' . $aggregate . ' calculation.');
		}
	}

	/**
	 * @throws BadRequestError
	 */
	private function sanitizeNumber(string $label, mixed $value, bool $isRequired): int|float|null {
		if ($value === null || $value === '') {
			if ($isRequired) {
				throw new BadRequestError('Widget setting ' . $label . ' is required.');
			}
			return null;
		}
		if (is_int($value) || (is_float($value) && is_finite($value))) {
			return $value;
		}
		throw new BadRequestError('Widget setting ' . $label . ' must be a number.');
	}

	/**
	 * Filters as the rows listing takes them: a field, an operator and a value, all text.
	 * Whether the field and operator fit the source is checked when the value is read.
	 *
	 * @return list<array{field: string, operator: string, value: string}>
	 * @throws BadRequestError
	 */
	private function sanitizeFilter(string $label, mixed $value, int $maxItems): array {
		$value ??= [];
		if (!is_array($value) || !array_is_list($value)) {
			throw new BadRequestError('Widget setting ' . $label . ' must be a list of filters.');
		}
		if (count($value) > $maxItems) {
			throw new BadRequestError('Widget setting ' . $label . ' holds at most ' . $maxItems . ' filters.');
		}
		$filters = [];
		foreach ($value as $position => $filter) {
			$field = is_array($filter) && is_string($filter['field'] ?? null) ? TextHelper::trim($filter['field']) : '';
			$operator = is_array($filter) && is_string($filter['operator'] ?? null) ? TextHelper::trim($filter['operator']) : '';
			$filterValue = is_array($filter) ? ($filter['value'] ?? null) : null;
			if ($field === '' || !is_string($filterValue)) {
				throw new BadRequestError('Filter ' . $position . ' of widget setting ' . $label . ' needs a field and a text value.');
			}
			if ($operator !== '' && FilterOperator::tryFrom($operator) === null) {
				throw new BadRequestError('Filter ' . $position . ' of widget setting ' . $label . ' has an unknown operator.');
			}
			$filters[] = ['field' => $field, 'operator' => $operator, 'value' => $filterValue];
		}
		return $filters;
	}

	/**
	 * The numbers of a stats block, each a label, a calculation and its column.
	 *
	 * @return list<array{label: string, aggregate: string, field: string}>
	 * @throws BadRequestError
	 */
	private function sanitizeStats(string $label, mixed $value, bool $isRequired, int $maxItems): array {
		$value ??= [];
		if (!is_array($value) || !array_is_list($value)) {
			throw new BadRequestError('Widget setting ' . $label . ' must be a list of numbers.');
		}
		if ($isRequired && $value === []) {
			throw new BadRequestError('Widget setting ' . $label . ' needs at least one number.');
		}
		if (count($value) > $maxItems) {
			throw new BadRequestError('Widget setting ' . $label . ' holds at most ' . $maxItems . ' numbers.');
		}
		$allowed = array_column($this->aggregateOptions(), 'value');
		$stats = [];
		foreach ($value as $position => $stat) {
			$statLabel = is_array($stat) && is_string($stat['label'] ?? null) ? TextHelper::trim($stat['label']) : '';
			if ($statLabel === '' || mb_strlen($statLabel) > TextHelper::TITLE_MAX_LENGTH) {
				throw new BadRequestError('Number ' . $position . ' of widget setting ' . $label . ' needs a label of at most ' . TextHelper::TITLE_MAX_LENGTH . ' characters.');
			}
			$aggregate = $this->sanitizeEnum($label . '.' . $position . '.aggregate', is_array($stat) ? ($stat['aggregate'] ?? AggregateService::COUNT) : null, $allowed);
			$field = $this->sanitizeText($label . '.' . $position . '.field', is_array($stat) ? ($stat['field'] ?? '') : null, false);
			self::assertFieldForAggregate($label . '.' . $position, $aggregate, $field);
			$stats[] = ['label' => $statLabel, 'aggregate' => $aggregate, 'field' => TextHelper::trim($field)];
		}
		return $stats;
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
	 * The id of a column of the widget's source. Whether the column exists and has the
	 * expected type is checked when the widget renders: a removed column shows an empty state.
	 *
	 * @throws BadRequestError
	 */
	private function sanitizeColumn(string $label, mixed $value, bool $isRequired): ?int {
		if ($value === null || $value === '') {
			if ($isRequired) {
				throw new BadRequestError('Widget setting ' . $label . ' is required.');
			}
			return null;
		}
		if (!is_int($value) || $value < 1) {
			throw new BadRequestError('Widget setting ' . $label . ' must be the id of a column.');
		}
		return $value;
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
	 * The id of a Files node as a string of digits. Whether the viewer may read the node
	 * is checked when the page is shown, not here.
	 *
	 * @throws BadRequestError
	 */
	private function sanitizeFileId(string $label, mixed $value, bool $isRequired): string {
		if (is_int($value)) {
			$value = (string)$value;
		}
		$value ??= '';
		if (!is_string($value) || ($value !== '' && preg_match(self::FILE_ID_PATTERN, $value) !== 1)) {
			throw new BadRequestError('Widget setting ' . $label . ' must be the id of a file.');
		}
		if ($isRequired && $value === '') {
			throw new BadRequestError('Widget setting ' . $label . ' is required.');
		}
		return $value;
	}

	/**
	 * @param list<string> $allowed
	 * @throws BadRequestError
	 */
	/**
	 * An empty value, an http(s) address or a path on this server; nothing that runs script.
	 */
	private function sanitizeUrl(string $label, mixed $value): string {
		$value = TextHelper::trim($this->sanitizeText($label, $value, false));
		if ($value === '') {
			return '';
		}
		$isPath = str_starts_with($value, '/') && !str_starts_with($value, '//');
		$scheme = strtolower((string)parse_url($value, PHP_URL_SCHEME));
		$isWebAddress = in_array($scheme, ['http', 'https'], true) && filter_var($value, FILTER_VALIDATE_URL) !== false;
		if (strlen($value) > self::URL_MAX_LENGTH || (!$isPath && !$isWebAddress)) {
			throw new BadRequestError('Widget setting ' . $label . ' must be an http or https address or a path starting with /.');
		}
		return $value;
	}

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
	 * Checks where one widget of a list sits: on the page, in a tab of a tabs widget, or in
	 * a container, of the same list. The tabs widget or container sits on the page itself,
	 * and holds no tabs widget or container, so grouping goes one level deep.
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
		if ($widget->parentIndex === $index || $parent === null || !in_array($parent->type, self::PARENT_TYPES, true)) {
			throw new BadRequestError('Widget ' . $index . ' must sit in a tabs widget or a container of the same page.');
		}
		if ($parent->parentIndex !== null || in_array($widget->type, self::PARENT_TYPES, true)) {
			throw new BadRequestError('Widget ' . $index . ' would nest tabs or containers more than one level deep.');
		}
		if ($parent->type === self::TYPE_CONTAINER) {
			if ($widget->parentTab !== null) {
				throw new BadRequestError('Widget ' . $index . ' sits in a container, which has no tabs.');
			}
			return;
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
