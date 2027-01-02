<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Service;

use OCA\Tables\Constants\FilterOperator;
use OCA\Tables\Db\Column;
use OCA\Tables\Db\Widget;
use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Helper\ColumnsHelper;
use OCA\Tables\Helper\GroupVisibility;
use OCA\Tables\Helper\IconHelper;
use OCA\Tables\Helper\TextHelper;
use OCA\Tables\Model\FilterSet;
use OCA\Tables\Model\WidgetInput;
use OCA\Tables\Model\WidgetStyle;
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
	public const TYPE_CHART = 'chart';
	public const TYPE_STACKED_BAR = 'stackedbar';
	public const TYPE_PAGE_FILTER = 'pagefilter';
	/** Types that show one or more numbers over the rows of their source. */
	public const AGGREGATE_TYPES = [self::TYPE_STAT, self::TYPE_DELTA, self::TYPE_GAUGE, self::TYPE_STATS_BLOCK, self::TYPE_CHART, self::TYPE_STACKED_BAR];
	public const MAX_FILTERS = 10;
	/** Settings that hold one field of the widget's source. */
	public const FIELD_NAME_SETTINGS = ['field', 'dateField', 'groupBy', 'stackBy', 'titleField', 'subtitleField', 'imageField', 'latitudeField', 'longitudeField', 'geojsonField'];
	public const MAX_STATS = 6;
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
	public const TYPE_ROW = 'row';
	public const TYPE_RELATED_ROWS = 'relatedrows';
	public const TYPE_MAP = 'map';
	public const MAP_MAX_POINTS = 500;
	public const MAP_GEOMETRY_POINTS = 'points';
	public const MAP_GEOMETRY_GEOJSON = 'geojson';
	private const FIELD_MAX_LENGTH = 20;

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

	/** Columns, rows and characters per cell of a small table in a widget's settings. */
	public const TEXT_TABLE_MAX_COLUMNS = 10;
	public const TEXT_TABLE_MAX_ROWS = 50;
	public const TEXT_TABLE_CELL_MAX_LENGTH = 500;

	/** @var array<string, TablesWidgetType>|null */
	private ?array $types = null;

	public function __construct(
		private readonly IL10N $l10n,
		private readonly ISecureRandom $secureRandom,
		private readonly ?WidgetFilterConverter $filterConverter = null,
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
					// one call to action; shown as a button when both are set
					'linkLabel' => ['type' => 'string', 'title' => $this->l10n->t('Button text'), 'default' => ''],
					'linkUrl' => ['type' => 'url', 'title' => $this->l10n->t('Button link'), 'default' => '', 'hint' => $this->l10n->t('A web address, or a path in this Nextcloud starting with /')],
					// a file of the one who views the page, by id; shown only where they can read it
					'backgroundImage' => ['type' => 'file', 'title' => $this->l10n->t('Background image'), 'default' => '', 'mimeTypes' => self::IMAGE_MIME_TYPES, 'hint' => $this->l10n->t('An image from your files. People who cannot open the file see the header without it.')],
				],
			],
			self::TYPE_TEXT => [
				'type' => self::TYPE_TEXT,
				'title' => $this->l10n->t('Text'),
				'defaultWidth' => 6,
				'defaultHeight' => 2,
				'hasSource' => false,
				'settings' => [
					'text' => ['type' => 'text', 'title' => $this->l10n->t('Text'), 'default' => '', 'hint' => $this->l10n->t('Markdown: **bold**, *italic*, lists and links. Leave an empty line between paragraphs.')],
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
					'titleField' => ['type' => 'field', 'title' => $this->l10n->t('Name rows by'), 'default' => '', 'hint' => $this->l10n->t('The column that names a card. Leave empty to use the setting of the table or view.')],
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
					'quickEditColumns' => ['type' => 'string', 'title' => $this->l10n->t('Quick edit columns'), 'default' => '', 'hint' => $this->l10n->t('Technical names, separated by commas. Empty leaves out quick edit.')],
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
			self::TYPE_MAP => [
				'type' => self::TYPE_MAP,
				'title' => $this->l10n->t('Map'),
				'defaultWidth' => self::GRID_COLUMNS,
				'defaultHeight' => 8,
				'hasSource' => true,
				'settings' => [
					'geometry' => ['type' => 'enum', 'title' => $this->l10n->t('Where the places come from'), 'default' => self::MAP_GEOMETRY_POINTS, 'options' => [
						['value' => self::MAP_GEOMETRY_POINTS, 'label' => $this->l10n->t('A latitude and a longitude column')],
						['value' => self::MAP_GEOMETRY_GEOJSON, 'label' => $this->l10n->t('A json column with GeoJSON')],
					]],
					'latitudeField' => ['type' => 'string', 'title' => $this->l10n->t('Latitude column'), 'default' => '', 'requiredWhen' => ['setting' => 'geometry', 'in' => [self::MAP_GEOMETRY_POINTS]], 'hint' => $this->l10n->t('Technical name of a number column')],
					'longitudeField' => ['type' => 'string', 'title' => $this->l10n->t('Longitude column'), 'default' => '', 'requiredWhen' => ['setting' => 'geometry', 'in' => [self::MAP_GEOMETRY_POINTS]], 'hint' => $this->l10n->t('Technical name of a number column')],
					'geojsonField' => ['type' => 'string', 'title' => $this->l10n->t('GeoJSON column'), 'default' => '', 'requiredWhen' => ['setting' => 'geometry', 'in' => [self::MAP_GEOMETRY_GEOJSON]], 'hint' => $this->l10n->t('Technical name of a json column holding a GeoJSON geometry or feature')],
					'titleField' => ['type' => 'string', 'title' => $this->l10n->t('Title column'), 'default' => '', 'hint' => $this->l10n->t('Technical name. Empty uses the first column.')],
				],
			],
			self::TYPE_RELATED_ROWS => [
				'type' => self::TYPE_RELATED_ROWS,
				'title' => $this->l10n->t('Related rows'),
				'defaultWidth' => 6,
				'defaultHeight' => 5,
				'hasSource' => true,
				'settings' => [
					'relationField' => ['type' => 'string', 'title' => $this->l10n->t('Relation column'), 'default' => '', 'required' => true, 'hint' => $this->l10n->t('Technical name of the relation column: of the source for rows that point here, of the open row\'s table for rows it points at')],
					'direction' => ['type' => 'enum', 'title' => $this->l10n->t('Direction'), 'default' => 'in', 'options' => [
						['value' => 'in', 'label' => $this->l10n->t('Rows that point at this row')],
						['value' => 'out', 'label' => $this->l10n->t('Rows this row points at')],
						['value' => 'both', 'label' => $this->l10n->t('Both directions')],
					]],
					'titleField' => ['type' => 'string', 'title' => $this->l10n->t('Title column'), 'default' => '', 'hint' => $this->l10n->t('Technical name. Empty uses the first column.')],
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
					// a page, table or view by slug or id, so an export and import keep the link working
					'link' => ['type' => 'link', 'title' => $this->l10n->t('Opens'), 'default' => [], 'required' => false],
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
			// the row a detail page is open on; only a detail page holds it
			self::TYPE_ROW => [
				'type' => self::TYPE_ROW,
				'title' => $this->l10n->t('Open row'),
				'defaultWidth' => 6,
				'defaultHeight' => self::DATA_HEIGHT,
				'hasSource' => false,
				'settings' => [
					'part' => ['type' => 'enum', 'title' => $this->l10n->t('Shows'), 'default' => 'fields', 'options' => [
						['value' => 'fields', 'label' => $this->l10n->t('Fields')],
						['value' => 'metadata', 'label' => $this->l10n->t('Metadata')],
					]],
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
					'border' => ['type' => 'enum', 'title' => $this->l10n->t('Frame'), 'default' => 'line', 'options' => [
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
					'filter' => ['type' => 'filterGroups', 'title' => $this->l10n->t('Filter'), 'default' => []],
					'pageFilter' => $this->aggregateSettings()['pageFilter'],
				],
			],
			self::TYPE_CHART => [
				'type' => self::TYPE_CHART,
				'title' => $this->l10n->t('Chart'),
				'defaultWidth' => 6,
				'defaultHeight' => 5,
				'hasSource' => true,
				'settings' => [
					'chartType' => ['type' => 'enum', 'title' => $this->l10n->t('Chart type'), 'default' => 'bar', 'options' => [
						['value' => 'bar', 'label' => $this->l10n->t('Bar')],
						['value' => 'line', 'label' => $this->l10n->t('Line')],
						['value' => 'pie', 'label' => $this->l10n->t('Pie')],
					]],
					'groupBy' => ['type' => 'string', 'title' => $this->l10n->t('Group by'), 'default' => '', 'required' => true, 'hint' => $this->l10n->t('Technical name or id of a column, or createdAt or updatedAt')],
					'bucket' => $this->bucketSetting(),
				] + $this->aggregateSettings(),
			],
			self::TYPE_STACKED_BAR => [
				'type' => self::TYPE_STACKED_BAR,
				'title' => $this->l10n->t('Stacked bar'),
				'defaultWidth' => 6,
				'defaultHeight' => 5,
				'hasSource' => true,
				'settings' => [
					'groupBy' => ['type' => 'string', 'title' => $this->l10n->t('Bars'), 'default' => '', 'required' => true, 'hint' => $this->l10n->t('Technical name or id of the column with one bar per value')],
					'stackBy' => ['type' => 'string', 'title' => $this->l10n->t('Stacks'), 'default' => '', 'required' => true, 'hint' => $this->l10n->t('Technical name or id of the column with one part of each bar per value')],
					'bucket' => $this->bucketSetting(),
				] + $this->aggregateSettings(),
			],
			self::TYPE_PAGE_FILTER => [
				'type' => self::TYPE_PAGE_FILTER,
				'title' => $this->l10n->t('Page filter'),
				'defaultWidth' => self::GRID_COLUMNS,
				'defaultHeight' => 3,
				'hasSource' => false,
				'settings' => [
					'fields' => ['type' => 'string', 'title' => $this->l10n->t('Columns'), 'default' => '', 'required' => false, 'hint' => $this->l10n->t('Comma separated technical names of the columns a viewer can filter on; empty offers every column the following widgets share')],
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
					'group' => ['type' => 'string', 'title' => $this->l10n->t('Only this group'), 'default' => ''],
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
			'field' => ['type' => 'string', 'title' => $this->l10n->t('Column'), 'default' => '', 'requiredWhen' => ['setting' => 'aggregate', 'in' => [AggregateService::SUM, AggregateService::AVG, AggregateService::MIN, AggregateService::MAX]], 'hint' => $this->l10n->t('Technical name or id of a number column, not needed to count rows')],
			'filter' => ['type' => 'filterGroups', 'title' => $this->l10n->t('Filter'), 'default' => []],
			'pageFilter' => ['type' => 'enum', 'title' => $this->l10n->t('Page filter'), 'default' => 'ignore', 'options' => [
				['value' => 'ignore', 'label' => $this->l10n->t('Keep its own filter only')],
				['value' => 'follow', 'label' => $this->l10n->t('Also follow the page filter')],
			]],
		];
	}

	/**
	 * Puts the dates of the first grouping column in buckets, for a timeseries.
	 *
	 * @return TablesWidgetSettingSchema
	 */
	private function bucketSetting(): array {
		return ['type' => 'enum', 'title' => $this->l10n->t('Dates per'), 'default' => 'none', 'options' => [
			['value' => 'none', 'label' => $this->l10n->t('Each value')],
			['value' => 'day', 'label' => $this->l10n->t('Day')],
			['value' => 'week', 'label' => $this->l10n->t('Week')],
			['value' => 'month', 'label' => $this->l10n->t('Month')],
			['value' => 'year', 'label' => $this->l10n->t('Year')],
		]];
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
	 * The names of the settings of a widget type that hold a column of its source.
	 *
	 * @return list<string>
	 */
	public function columnSettings(string $type): array {
		return $this->settingsOfKind($type, 'column');
	}

	/**
	 * The names of the settings of a widget type that hold filter groups on its source.
	 *
	 * @return list<string>
	 */
	public function filterSettings(string $type): array {
		return $this->settingsOfKind($type, 'filterGroups');
	}

	/**
	 * The fields of the source that sanitized settings name by technical name, column id or
	 * meta field: the settings in {@see self::FIELD_NAME_SETTINGS}, the field of every flat
	 * filter and the field of every number of a stats block. Empty values name nothing.
	 *
	 * @param array<string, TablesWidgetValue> $settings
	 * @return list<array{0: string, 1: string}> pairs of setting name and field
	 */
	public function namedFields(string $type, array $settings): array {
		try {
			$schema = $this->get($type)['settings'];
		} catch (BadRequestError) {
			return [];
		}
		$named = [];
		foreach ($schema as $name => $property) {
			$name = (string)$name;
			$value = $settings[$name] ?? null;
			if (in_array($name, self::FIELD_NAME_SETTINGS, true) && in_array($property['type'], ['string', 'field'], true)) {
				if ((is_string($value) || is_int($value)) && TextHelper::trim((string)$value) !== '') {
					$named[] = [$name, TextHelper::trim((string)$value)];
				}
			} elseif ($property['type'] === 'filter' || $property['type'] === 'stats') {
				foreach (is_array($value) ? $value : [] as $item) {
					if (is_array($item) && is_string($item['field'] ?? null) && TextHelper::trim($item['field']) !== '') {
						$named[] = [$name, TextHelper::trim($item['field'])];
					}
				}
			}
		}
		return $named;
	}

	/**
	 * @return list<string>
	 */
	private function settingsOfKind(string $type, string $kind): array {
		try {
			$settings = $this->get($type)['settings'];
		} catch (BadRequestError) {
			return [];
		}
		$names = [];
		foreach ($settings as $name => $property) {
			if ($property['type'] === $kind) {
				$names[] = (string)$name;
			}
		}
		return $names;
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
		$this->checkConditionalSettings($type, $schema, $sanitized);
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
	 * A setting with `requiredWhen` is required while another setting of the widget has one
	 * of the listed values, such as the columns of the kind of map chosen, or the column of a
	 * calculation that is not a count. The widget dialog reads the same rule from the schema.
	 *
	 * @param array<string, TablesWidgetSettingSchema> $schema
	 * @param array<string, TablesWidgetValue> $settings
	 * @throws BadRequestError
	 */
	private function checkConditionalSettings(string $type, array $schema, array $settings): void {
		foreach ($schema as $name => $property) {
			$condition = $property['requiredWhen'] ?? null;
			if ($condition === null || !in_array($settings[$condition['setting']] ?? null, $condition['in'], true)) {
				continue;
			}
			$value = $settings[$name];
			if ($value === null || (is_string($value) && TextHelper::trim($value) === '')) {
				throw new BadRequestError('Widget setting ' . $type . '.' . $name . ' is required.');
			}
		}
	}

	/**
	 * @param TablesWidgetSettingSchema $property
	 * @return TablesWidgetValue
	 * @throws BadRequestError
	 */
	private function sanitizeValue(string $label, array $property, mixed $value): string|int|float|array|null {
		return match ($property['type']) {
			'filterGroups' => $this->sanitizeFilterGroups($label, $value),
			'table' => $this->sanitizeTextTable($label, $value, $property['required'] ?? false),
			'string', 'text' => $this->sanitizeText($label, $value, $property['required'] ?? false),
			'file' => $this->sanitizeFileId($label, $value, $property['required'] ?? false),
			'url' => $this->sanitizeUrl($label, $value),
			'enum' => $this->sanitizeEnum($label, $value, array_column($property['options'] ?? [], 'value')),
			'field' => $this->sanitizeField($label, $value),
			'tabs' => $this->sanitizeTabs($label, $value, $property['required'] ?? false, $property['maxItems'] ?? self::MAX_TABS),
			'column' => $this->sanitizeColumn($label, $value, $property['required'] ?? false),
			'number' => $this->sanitizeNumber($label, $value, $property['required'] ?? false),
			'filter' => $this->sanitizeFilter($label, $value, $property['maxItems'] ?? self::MAX_FILTERS),
			'stats' => $this->sanitizeStats($label, $value, $property['required'] ?? false, $property['maxItems'] ?? self::MAX_STATS),
			'link' => $this->sanitizeLink($label, $value, $property['required'] ?? false),
			'icon' => $this->sanitizeIcon($label, $value),
			'links' => $this->sanitizeLinkItems($label, $value, $property['required'] ?? false, $property['maxItems'] ?? self::MAX_LINK_ITEMS, $property['withIcon'] ?? false),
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
	 * A filter list kept outside a widget, such as the one a viewer picks with a page filter.
	 *
	 * @return list<array{field: string, operator: string, value: string}>
	 * @throws BadRequestError
	 */
	public function sanitizeFilters(string $label, mixed $value): array {
		return $this->sanitizeFilter($label, $value, self::MAX_FILTERS);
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
	 * The link marked as broken without its target, as an export gives it: a stored target
	 * is a database id or a name of this instance, which opens nothing elsewhere.
	 *
	 * @param array{kind: string, ...} $link
	 * @return array{kind: string, target: '', broken: true}
	 */
	public static function brokenWithoutTarget(array $link): array {
		return ['kind' => $link['kind'], 'target' => '', 'broken' => true];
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
		// a broken link may have lost its target, as an export gives it
		if ($target === '' && ($value['broken'] ?? false) === true) {
			return self::brokenWithoutTarget(['kind' => $kind]);
		}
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
	 * A column of the widget's source, by id; null when none is chosen. Whether the column
	 * belongs to the source is checked where the source is known.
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
	 * Filter groups in the syntax of the rows listing: a list of groups, each a list of
	 * `{columnId, operator, value}` conditions; the conditions of a group all hold, and
	 * one group is enough. Read and written by the rows listing's own filter model, so
	 * a stored filter is one the listing accepts.
	 *
	 * @return list<list<array{columnId: int, operator: string, value: mixed}>>
	 * @throws BadRequestError
	 */
	private function sanitizeFilterGroups(string $label, mixed $value): array {
		$value ??= [];
		if (!is_array($value) || !array_is_list($value)) {
			throw new BadRequestError('Widget setting ' . $label . ' must be a list of filter groups.');
		}
		foreach ($value as $group) {
			if (!is_array($group) || !array_is_list($group) || $group === []) {
				throw new BadRequestError('Widget setting ' . $label . ' must be a list of filter groups, each a list of conditions.');
			}
		}
		try {
			/** @var list<list<array{columnId: int, operator: string, value: mixed}>> $filter */
			$filter = FilterSet::createFromInputArray($value)->jsonSerialize();
		} catch (\InvalidArgumentException $e) {
			throw new BadRequestError('Widget setting ' . $label . ' holds an invalid condition: ' . $e->getMessage());
		}
		if (!ColumnsHelper::areFilterValuesValid($filter)) {
			throw new BadRequestError('Widget setting ' . $label . ' holds a value that does not fit its operator: a list only fits contains-item on a column, and a date field needs a date.');
		}
		return $filter;
	}

	/**
	 * A small table of text: a title per column and rows of one text per column.
	 * Titles are trimmed and needed; cells may be empty.
	 *
	 * @return array{headers: list<string>, rows: list<list<string>>}
	 * @throws BadRequestError
	 */
	private function sanitizeTextTable(string $label, mixed $value, bool $isRequired): array {
		$value ??= ['headers' => [], 'rows' => []];
		if (!is_array($value) || array_diff(array_keys($value), ['headers', 'rows']) !== []) {
			throw new BadRequestError('Widget setting ' . $label . ' must be a table of headers and rows.');
		}
		$headers = $value['headers'] ?? [];
		$rows = $value['rows'] ?? [];
		if (!is_array($headers) || !array_is_list($headers) || !is_array($rows) || !array_is_list($rows)) {
			throw new BadRequestError('Widget setting ' . $label . ' must have a list of headers and a list of rows.');
		}
		if ($isRequired && $headers === []) {
			throw new BadRequestError('Widget setting ' . $label . ' needs at least one column.');
		}
		if (count($headers) > self::TEXT_TABLE_MAX_COLUMNS || count($rows) > self::TEXT_TABLE_MAX_ROWS) {
			throw new BadRequestError('Widget setting ' . $label . ' holds at most ' . self::TEXT_TABLE_MAX_COLUMNS . ' columns and ' . self::TEXT_TABLE_MAX_ROWS . ' rows.');
		}
		if ($headers === [] && $rows !== []) {
			throw new BadRequestError('Widget setting ' . $label . ' has rows but no columns.');
		}
		$titles = [];
		foreach ($headers as $position => $header) {
			$title = is_string($header) ? TextHelper::trim($header) : '';
			if ($title === '' || mb_strlen($title) > TextHelper::TITLE_MAX_LENGTH) {
				throw new BadRequestError('Column ' . $position . ' of widget setting ' . $label . ' needs a title of at most ' . TextHelper::TITLE_MAX_LENGTH . ' characters.');
			}
			$titles[] = $title;
		}
		$cleanRows = [];
		foreach ($rows as $rowIndex => $row) {
			if (!is_array($row) || !array_is_list($row) || count($row) !== count($titles)) {
				throw new BadRequestError('Row ' . $rowIndex . ' of widget setting ' . $label . ' must hold one text per column.');
			}
			$cells = [];
			foreach ($row as $cell) {
				$cell ??= '';
				if (!is_string($cell) || mb_strlen($cell) > self::TEXT_TABLE_CELL_MAX_LENGTH) {
					throw new BadRequestError('Row ' . $rowIndex . ' of widget setting ' . $label . ' holds a cell that is not a text of at most ' . self::TEXT_TABLE_CELL_MAX_LENGTH . ' characters.');
				}
				$cells[] = $cell;
			}
			$cleanRows[] = $cells;
		}
		return ['headers' => $titles, 'rows' => $cleanRows];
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
	 * A column of the widget's source by its id, as text, or empty for none. Whether the
	 * column belongs to the source is not checked: a column that leaves the source names
	 * no row and the view's own setting applies, as for a card source.
	 *
	 * @throws BadRequestError
	 */
	private function sanitizeField(string $label, mixed $value): string {
		$value ??= '';
		if (is_int($value) && $value > 0) {
			return (string)$value;
		}
		if (!is_string($value) || ($value !== '' && (strlen($value) > self::FIELD_MAX_LENGTH || preg_match('/^[1-9][0-9]*$/', $value) !== 1))) {
			throw new BadRequestError('Widget setting ' . $label . ' must be the id of a column.');
		}
		return $value;
	}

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
		// a browser reads a backslash as a slash and drops tabs and line breaks, so /\host opens another host
		$hasUnsafeCharacter = preg_match('/[\\\\\s\x00-\x1f\x7f]/', $value) === 1;
		if (strlen($value) > self::URL_MAX_LENGTH || $hasUnsafeCharacter || (!$isPath && !$isWebAddress)) {
			throw new BadRequestError('Widget setting ' . $label . ' must be an http or https address or a path starting with /.');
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
	 * How an error names a widget: its position, and its title or else the title of its type.
	 *
	 * @param array<array-key, mixed> $widget
	 */
	private static function widgetName(int $index, array $widget, string $typeTitle): string {
		$title = is_string($widget['title'] ?? null) ? TextHelper::trim($widget['title']) : '';
		return 'Widget ' . $index . ' "' . ($title !== '' ? mb_substr($title, 0, TextHelper::TITLE_MAX_LENGTH) : $typeTitle) . '"';
	}

	/**
	 * The filter of a stat or chart widget of a scheme made fit for this instance. A scheme
	 * names the columns of a filter by technical name, which become the ids of the columns
	 * of that name in the table or view the widget shows here. A column id of another
	 * instance is never kept, so a filter that names one, or that cannot be made fit, is
	 * dropped with the reason and the widget still comes along.
	 *
	 * @param array<array-key, mixed> $widget the widget as the scheme holds it
	 * @param array{0: int, 1: ?int}|null $node the table or view the widget shows here, by type and id; a null id in a preview of an import that adds it
	 * @return array<array-key, mixed>
	 */
	public function withSchemeFilter(array $widget, ?array $node, ?\Closure $onDropped = null): array {
		$filter = $widget['settings']['filter'] ?? null;
		if (!in_array($widget['type'] ?? null, self::AGGREGATE_TYPES, true) || !is_array($filter) || $filter === []) {
			return $widget;
		}
		try {
			if (!WidgetFilterConverter::needsConversion($filter)) {
				foreach ($filter as $group) {
					foreach (is_array($group) ? $group : [] as $condition) {
						$columnId = is_array($condition) ? ($condition['columnId'] ?? null) : null;
						if (is_int($columnId) && !Column::isValidMetaTypeId($columnId)) {
							throw new BadRequestError('The filter names column ' . $columnId . ' by the id of another instance.');
						}
					}
				}
				return $widget;
			}
			if ($node === null || $this->filterConverter === null) {
				throw new BadRequestError('The filter names its columns, but the widget has no table or view here.');
			}
			// a preview of an import that adds the table writes nothing, so the filter is left out
			$widget['settings']['filter'] = $node[1] === null ? [] : WidgetFilterConverter::toGroups($filter, $this->filterConverter->columnsOfNode($node[0], $node[1]));
		} catch (BadRequestError $e) {
			if ($onDropped !== null) {
				$onDropped($e->getMessage());
			}
			unset($widget['settings']['filter']);
		}
		return $widget;
	}

	/**
	 * The filter of an imported stat or chart widget made fit for this instance: a flat list,
	 * or conditions that name their column by technical name, become groups by the column ids
	 * of the imported source; groups by column id get the ids the imported columns were given.
	 * A filter that cannot be made fit is dropped with the reason, so the widget still comes along.
	 *
	 * @param array<string, mixed> $widget the widget as exported
	 * @param int|null $nodeRelId the node relation its source was imported as
	 * @param array<int, int> $columnIds ids of the imported columns, by exported id
	 * @return array<string, mixed>
	 */
	public function withImportedFilter(array $widget, ?int $nodeRelId, array $columnIds, ?\Closure $onDropped = null): array {
		$filter = $widget['settings']['filter'] ?? null;
		if (!in_array($widget['type'] ?? null, self::AGGREGATE_TYPES, true) || !is_array($filter) || $filter === []) {
			return $widget;
		}
		try {
			if (WidgetFilterConverter::needsConversion($filter)) {
				if ($nodeRelId === null || $this->filterConverter === null) {
					throw new BadRequestError('The filter names its columns, but the widget has no imported table or view.');
				}
				$widget['settings']['filter'] = WidgetFilterConverter::toGroups($filter, $this->filterConverter->columnsOf($nodeRelId));
				return $widget;
			}
			// an import that created no columns keeps the ids of the columns it found
			if ($columnIds === []) {
				return $widget;
			}
			$widget['settings']['filter'] = array_map(static fn (mixed $group): array => array_map(static function (mixed $condition) use ($columnIds): mixed {
				$columnId = is_array($condition) ? ($condition['columnId'] ?? null) : null;
				if (is_int($columnId) && !Column::isValidMetaTypeId($columnId)) {
					if (!isset($columnIds[$columnId])) {
						throw new BadRequestError('The filter names column ' . $columnId . ', which did not come along.');
					}
					$condition['columnId'] = $columnIds[$columnId];
				}
				return $condition;
			}, is_array($group) ? $group : []), $filter);
		} catch (BadRequestError $e) {
			if ($onDropped !== null) {
				$onDropped($e->getMessage());
			}
			unset($widget['settings']['filter']);
		}
		return $widget;
	}

	/**
	 * Reads one widget as the API and the import receive it, with every rule its type
	 * sets. `source` is `{nodeRelId}` as given. With the nodes of the application, a source
	 * outside them is refused before anything is read from it, and a filter that names its
	 * columns is read against the columns of the source; without them, whether the source
	 * belongs to the application is for the caller to check. `groups`, when given, are read as
	 * an import keeps them: an empty list limits the widget to no group; whether the groups
	 * exist is for the caller to check.
	 *
	 * @param array<array-key, mixed>|null $applicationNodes the nodes of the application, by node relation id
	 * @throws BadRequestError
	 */
	public function readWidget(int $index, mixed $widget, ?array $applicationNodes = null): WidgetInput {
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
		if ($applicationNodes !== null && $nodeRelId !== null && !isset($applicationNodes[$nodeRelId])) {
			throw new BadRequestError('The source of widget ' . $index . ' must be {nodeRelId} of a table or view of this application.');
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
		$rawSettings = $widget['settings'] ?? null;
		try {
			// a filter saved as a flat list, or naming its columns by technical name, becomes groups by column id
			if (in_array($type, self::AGGREGATE_TYPES, true) && is_array($rawSettings) && WidgetFilterConverter::needsConversion($rawSettings['filter'] ?? null) && $nodeRelId !== null && $applicationNodes !== null && $this->filterConverter !== null) {
				$rawSettings['filter'] = WidgetFilterConverter::toGroups($rawSettings['filter'], $this->filterConverter->columnsOf($nodeRelId));
			}
			$settings = $this->sanitizeSettings($type, $rawSettings);
		} catch (BadRequestError $e) {
			throw new BadRequestError(self::widgetName($index, $widget, $typeSchema['title']) . ': ' . $e->getMessage(), $e->getCode(), $e);
		}
		try {
			$style = WidgetStyle::createFromInputArray($widget['style'] ?? null);
		} catch (\InvalidArgumentException $e) {
			throw new BadRequestError('Widget ' . $index . ': ' . $e->getMessage());
		}
		$hasGroups = array_key_exists('groups', $widget);
		try {
			$groups = $hasGroups ? GroupVisibility::imported($widget['groups']) : null;
		} catch (BadRequestError $e) {
			throw new BadRequestError('Widget ' . $index . ': ' . $e->getMessage(), $e->getCode(), $e);
		}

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
			$style->isEmpty() ? null : $style,
			$groups,
			$hasGroups,
			array_key_exists('style', $widget),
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
