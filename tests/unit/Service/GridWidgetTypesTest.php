<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Service;

use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Model\WidgetInput;
use OCA\Tables\Service\GridWidgetTypes;
use OCP\IL10N;
use OCP\Security\ISecureRandom;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class GridWidgetTypesTest extends TestCase {
	private GridWidgetTypes $types;
	/** @var list<array{int, string}> */
	private array $randomCalls = [];

	protected function setUp(): void {
		parent::setUp();
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnArgument(0);
		$random = $this->createMock(ISecureRandom::class);
		$random->method('generate')->willReturnCallback(function (int $length, string $characters): string {
			$this->randomCalls[] = [$length, $characters];
			return str_repeat((string)count($this->randomCalls), $length);
		});
		$this->types = new GridWidgetTypes($l10n, $random);
	}

	public function testSanitizeFillsDefaultsAndDropsUnknownSettings(): void {
		$this->assertSame(
			['heading' => 'Welcome', 'subheading' => '', 'textAlign' => 'center', 'color' => 'warning', 'linkLabel' => '', 'linkUrl' => '', 'backgroundImage' => ''],
			$this->types->sanitizeSettings('header', ['heading' => 'Welcome', 'textAlign' => 'center', 'color' => 'warning', 'script' => '<b>']),
		);
		$this->assertSame(['heading' => 'Welcome', 'subheading' => '', 'textAlign' => 'start', 'color' => 'primary', 'linkLabel' => '', 'linkUrl' => '', 'backgroundImage' => ''], $this->types->sanitizeSettings('header', ['heading' => 'Welcome']));
		$this->assertSame([], $this->types->sanitizeSettings('tables', null));
		$this->assertSame(['text' => ''], $this->types->sanitizeSettings('text', null));
		$this->assertSame(['pageSize' => '25', 'titleField' => ''], $this->types->sanitizeSettings('data', ['pageSize' => '25']));
		$this->assertSame(['pageSize' => '50', 'titleField' => ''], $this->types->sanitizeSettings('data', null));
	}

	public function testTheListWidgetsReadARowsSourceWithTheirOwnSettings(): void {
		foreach (['objecttable', 'cardgrid'] as $type) {
			$definition = $this->types->get($type);
			$this->assertTrue($definition['hasSource'], $type . ' reads a table or view');
			$this->assertSame(['10', '25', '50'], array_column($definition['settings']['pageSize']['options'], 'value'));
		}
		$this->assertSame(['columns', 'sort', 'pageSize', 'quickEditColumns'], array_keys($this->types->get('objecttable')['settings']));
		$this->assertSame(['titleField', 'subtitleField', 'imageField', 'sort', 'pageSize'], array_keys($this->types->get('cardgrid')['settings']));
		$this->assertSame(
			['columns' => 'title,status', 'sort' => '-updatedAt', 'pageSize' => '25', 'quickEditColumns' => ''],
			$this->types->sanitizeSettings('objecttable', ['columns' => 'title,status', 'sort' => '-updatedAt', 'pageSize' => '25', 'filter' => 'x']),
		);
		$this->assertSame(
			'status,dueDate',
			$this->types->sanitizeSettings('objecttable', ['quickEditColumns' => 'status,dueDate'])['quickEditColumns'],
			'the quick edit columns are kept as the list names them',
		);
		$this->assertSame(
			['titleField' => '', 'subtitleField' => '', 'imageField' => '', 'sort' => '', 'pageSize' => '10'],
			$this->types->sanitizeSettings('cardgrid', null),
		);
	}

	public function testAnImageWidgetKeepsItsFileAndAlternativeText(): void {
		$this->assertSame(['file' => '42', 'alt' => 'Our logo', 'fit' => 'contain'], $this->types->sanitizeSettings('image', ['file' => 42, 'alt' => 'Our logo']));
		$this->assertSame(['file' => '42', 'alt' => 'Team photo', 'fit' => 'cover'], $this->types->sanitizeSettings('image', ['file' => '42', 'alt' => 'Team photo', 'fit' => 'cover']));
		$this->assertFalse($this->types->get('image')['hasSource']);
		$this->assertSame(GridWidgetTypes::IMAGE_MIME_TYPES, $this->types->get('image')['settings']['file']['mimeTypes'] ?? null);
		$this->assertSame(['file' => '43', 'description' => ''], $this->types->sanitizeSettings('video', ['file' => 43]));
		$this->assertSame(['file' => '43', 'description' => 'Launch walkthrough'], $this->types->sanitizeSettings('video', ['file' => '43', 'description' => 'Launch walkthrough']));
		$this->assertFalse($this->types->get('video')['hasSource']);
		$this->assertSame(GridWidgetTypes::VIDEO_MIME_TYPES, $this->types->get('video')['settings']['file']['mimeTypes'] ?? null);
	}

	public static function invalidVideoSettings(): array {
		return [
			'no file' => [['description' => 'Demo'], 'video.file is required'],
			'a URL instead of a file' => [['file' => 'https://video.example.org/demo.mp4'], 'video.file must be the id of a file'],
		];
	}

	#[DataProvider('invalidVideoSettings')]
	public function testAVideoWidgetPlaysOnlyAFileFromFiles(array $settings, string $message): void {
		$this->expectException(\OCA\Tables\Errors\BadRequestError::class);
		$this->expectExceptionMessage($message);
		$this->types->sanitizeSettings('video', $settings);
	}

	public static function invalidImageSettings(): array {
		return [
			'no alternative text' => [['file' => '42'], 'image.alt is required'],
			'blank alternative text' => [['file' => '42', 'alt' => '  '], 'image.alt is required'],
			'no file' => [['alt' => 'Logo'], 'image.file is required'],
			'a path instead of an id' => [['file' => '/Photos/logo.png', 'alt' => 'Logo'], 'image.file must be the id of a file'],
			'a negative id' => [['file' => -3, 'alt' => 'Logo'], 'image.file must be the id of a file'],
			'an unknown fit' => [['file' => '42', 'alt' => 'Logo', 'fit' => 'stretch'], 'image.fit must be one of'],
		];
	}

	#[DataProvider('invalidImageSettings')]
	public function testAnImageWidgetWithoutFileOrAlternativeTextIsRefused(array $settings, string $message): void {
		$this->expectException(\OCA\Tables\Errors\BadRequestError::class);
		$this->expectExceptionMessage($message);
		$this->types->sanitizeSettings('image', $settings);
	}

	public function testTheStagesWidgetNamesASelectionColumnOfItsSource(): void {
		$type = $this->types->get('stages');
		$this->assertTrue($type['hasSource']);
		$this->assertSame('column', $type['settings']['column']['type']);
		$this->assertSame('selection', $type['settings']['column']['columnType']);
		$this->assertSame(['column' => 7, 'order' => 'options'], $this->types->sanitizeSettings('stages', ['column' => 7, 'pageSize' => 10]));
		$this->assertSame(['column' => 7, 'order' => 'reversed'], $this->types->sanitizeSettings('stages', ['column' => 7, 'order' => 'reversed']));
	}

	public static function invalidStageColumns(): array {
		return [
			'missing' => [[], 'Widget setting stages.column is required.'],
			'empty' => [['column' => ''], 'Widget setting stages.column is required.'],
			'a label' => [['column' => 'Status'], 'Widget setting stages.column must be the id of a column.'],
			'a numeric string' => [['column' => '7'], 'Widget setting stages.column must be the id of a column.'],
			'zero' => [['column' => 0], 'Widget setting stages.column must be the id of a column.'],
		];
	}

	#[DataProvider('invalidStageColumns')]
	public function testTheStagesWidgetRefusesAnythingButAColumnId(array $settings, string $message): void {
		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage($message);
		$this->types->sanitizeSettings('stages', $settings);
	}

	public function testABannerIsANoteCardWithAnOptionalLink(): void {
		$this->assertSame(
			['heading' => 'Closed on Friday', 'text' => '', 'variant' => 'info', 'linkLabel' => '', 'link' => [], 'linkUrl' => ''],
			$this->types->sanitizeSettings('banner', ['heading' => 'Closed on Friday']),
		);
		$this->assertSame(
			['heading' => 'New form', 'text' => 'Use it from Monday', 'variant' => 'neutral', 'linkLabel' => 'Open', 'link' => [], 'linkUrl' => '/apps/forms/s/abc'],
			$this->types->sanitizeSettings('banner', ['heading' => 'New form', 'text' => 'Use it from Monday', 'variant' => 'neutral', 'linkLabel' => 'Open', 'linkUrl' => ' /apps/forms/s/abc ']),
		);
		$this->assertSame('https://example.org/help', $this->types->sanitizeSettings('banner', ['heading' => 'A', 'linkUrl' => 'https://example.org/help'])['linkUrl']);
		$this->assertSame(['info', 'success', 'warning', 'error', 'neutral'], array_column($this->types->get('banner')['settings']['variant']['options'], 'value'));
	}

	public function testABannerLinksToAPageByItsSlugAndKeepsItBrokenWhenItsTargetIsGone(): void {
		$settings = $this->types->sanitizeSettings('banner', ['heading' => 'Start here', 'link' => ['kind' => 'page', 'target' => 'intake']]);
		$this->assertSame(['kind' => 'page', 'target' => 'intake'], $settings['link']);

		$exported = GridWidgetTypes::mapLinks($settings, static fn (array $link): array => GridWidgetTypes::brokenWithoutTarget($link));
		$this->assertSame(['kind' => 'page', 'target' => '', 'broken' => true], $exported['link']);

		$imported = $this->types->sanitizeSettings('banner', ['heading' => 'Start here', 'link' => $exported['link']]);
		$this->assertTrue(GridWidgetTypes::isBroken($imported['link']));
	}

	public function testABannerRefusesALinkWithoutAValidTarget(): void {
		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage('banner.link has no valid table target');
		$this->types->sanitizeSettings('banner', ['heading' => 'A', 'link' => ['kind' => 'table', 'target' => 'abc']]);
	}

	public function testALabelNeedsItsTextAndDefaultsToNormalSize(): void {
		$this->assertSame(['text' => 'Open cases', 'size' => 'normal', 'textAlign' => 'start'], $this->types->sanitizeSettings('label', ['text' => 'Open cases']));
		$this->assertSame(['text' => 'Open cases', 'size' => 'large', 'textAlign' => 'center'], $this->types->sanitizeSettings('label', ['text' => 'Open cases', 'size' => 'large', 'textAlign' => 'center', 'color' => '#000']));
		$this->assertFalse($this->types->get('label')['hasSource']);
	}

	public function testTheDividerIsAFullWidthLineByDefault(): void {
		$divider = $this->types->get('divider');
		$this->assertSame([GridWidgetTypes::GRID_COLUMNS, GridWidgetTypes::DIVIDER_HEIGHT, false], [$divider['defaultWidth'], $divider['defaultHeight'], $divider['hasSource']]);
		$this->assertSame(['style' => 'line', 'lineStyle' => 'solid', 'heading' => ''], $this->types->sanitizeSettings('divider', null));
		$this->assertSame(
			['style' => 'heading', 'lineStyle' => 'dashed', 'heading' => 'Contacts'],
			$this->types->sanitizeSettings('divider', ['style' => 'heading', 'lineStyle' => 'dashed', 'heading' => 'Contacts', 'lineColor' => '#ff0000']),
		);
	}

	public function testTheRowWidgetShowsFieldsUnlessMetadataIsChosen(): void {
		$this->assertFalse($this->types->get('row')['hasSource']);
		$this->assertSame(['part' => 'fields'], $this->types->sanitizeSettings('row', null));
		$this->assertSame(['part' => 'metadata'], $this->types->sanitizeSettings('row', ['part' => 'metadata']));
		$this->expectException(BadRequestError::class);
		$this->types->sanitizeSettings('row', ['part' => 'history']);
	}

	public function testTheMapWidgetNamesItsCoordinateColumns(): void {
		$map = $this->types->get('map');
		$this->assertTrue($map['hasSource']);
		$this->assertSame(['geometry', 'latitudeField', 'longitudeField', 'geojsonField', 'titleField'], array_keys($map['settings']));
		$this->assertSame(
			['geometry' => 'points', 'latitudeField' => 'lat', 'longitudeField' => 'lng', 'geojsonField' => '', 'titleField' => ''],
			$this->types->sanitizeSettings('map', ['latitudeField' => 'lat', 'longitudeField' => 'lng', 'zoom' => 3]),
		);
	}

	public function testTheRelatedRowsWidgetNamesItsRelationColumn(): void {
		$related = $this->types->get('relatedrows');
		$this->assertTrue($related['hasSource']);
		$this->assertSame(['in', 'out', 'both'], array_column($related['settings']['direction']['options'], 'value'));
		$this->assertSame(
			['relationField' => 'customer', 'direction' => 'in', 'titleField' => ''],
			$this->types->sanitizeSettings('relatedrows', ['relationField' => 'customer']),
		);
		$this->assertSame(
			['relationField' => 'customer', 'direction' => 'out', 'titleField' => ''],
			$this->types->sanitizeSettings('relatedrows', ['relationField' => 'customer', 'direction' => 'out']),
		);
	}

	public function testAGeojsonMapNeedsOnlyItsJsonColumn(): void {
		$this->assertSame(
			['geometry' => 'geojson', 'latitudeField' => '', 'longitudeField' => '', 'geojsonField' => 'area', 'titleField' => 'name'],
			$this->types->sanitizeSettings('map', ['geometry' => 'geojson', 'geojsonField' => 'area', 'titleField' => 'name']),
		);
	}

	public function testAFieldSettingKeepsAColumnIdAsText(): void {
		$this->assertSame(['pageSize' => '50', 'titleField' => '12'], $this->types->sanitizeSettings('data', ['pageSize' => '50', 'titleField' => '12']));
		$this->assertSame(['pageSize' => '50', 'titleField' => '12'], $this->types->sanitizeSettings('data', ['titleField' => 12]));
		$this->assertSame(['pageSize' => '50', 'titleField' => ''], $this->types->sanitizeSettings('data', ['titleField' => null]));
		$this->assertSame('field', $this->types->get('data')['settings']['titleField']['type']);
	}

	public function testTheTextWidgetIsCalledTextAndExplainsParagraphs(): void {
		$text = $this->types->get('text');
		$this->assertSame('Text', $text['title']);
		$this->assertSame('Markdown: **bold**, *italic*, lists and links. Leave an empty line between paragraphs.', $text['settings']['text']['hint']);
		$this->assertArrayNotHasKey('hint', $this->types->get('header')['settings']['heading']);
	}

	public function testSettingsUpToTheLimitAreKept(): void {
		// {"text":"…"} adds 11 bytes around the text
		$text = str_repeat('a', GridWidgetTypes::SETTINGS_MAX_BYTES - 11);
		$this->assertSame(['text' => $text], $this->types->sanitizeSettings('text', ['text' => $text]));
	}

	public function testTheSettingsLimitCountsNonLatinTextAsWritten(): void {
		$text = str_repeat('я', 10000) . '/';
		$this->assertSame(['text' => $text], $this->types->sanitizeSettings('text', ['text' => $text]));
	}

	public function testTheHeaderKeepsTheFileIdOfItsBackgroundImage(): void {
		$setting = $this->types->get('header')['settings']['backgroundImage'];
		$this->assertSame('file', $setting['type']);
		$this->assertSame(GridWidgetTypes::IMAGE_MIME_TYPES, $setting['mimeTypes']);
		$this->assertSame('42', $this->types->sanitizeSettings('header', ['heading' => 'Hi', 'backgroundImage' => 42])['backgroundImage']);
	}

	public function testAPageFilterWithoutColumnsOffersTheSharedOnes(): void {
		$this->assertSame('', $this->types->sanitizeSettings('pagefilter', [])['fields']);
	}

	public static function invalidSettings(): array {
		return [
			'unknown type' => ['radar', [], 'Unknown widget type "radar"'],
			'settings not an object' => ['text', 'x', 'settings of a text widget must be an object'],
			'required heading missing' => ['header', ['heading' => '  '], 'header.heading is required'],
			'required heading of a no-break space' => ['header', ['heading' => "\u{00A0}\u{200B}"], 'header.heading is required'],
			'text not a string' => ['text', ['text' => 3], 'text.text must be a string'],
			'a free color' => ['header', ['heading' => 'A', 'color' => '#123456'], 'header.color must be one of'],
			'alignment unknown' => ['header', ['heading' => 'A', 'textAlign' => 'left'], 'header.textAlign must be one of'],
			'page size as a number' => ['data', ['pageSize' => 10], 'data.pageSize must be one of'],
			'page size off the list' => ['data', ['pageSize' => '20'], 'data.pageSize must be one of'],
			'object table page size of a data widget' => ['objecttable', ['pageSize' => '100'], 'objecttable.pageSize must be one of'],
			'card title not a string' => ['cardgrid', ['titleField' => ['title']], 'cardgrid.titleField must be a string'],
			'a banner without heading' => ['banner', [], 'banner.heading is required'],
			'a banner variant outside the note card types' => ['banner', ['heading' => 'A', 'variant' => 'primary'], 'banner.variant must be one of'],
			'a banner link that runs script' => ['banner', ['heading' => 'A', 'linkUrl' => 'javascript:alert(1)'], 'banner.linkUrl must be an http or https address'],
			'a banner link to another host without scheme' => ['banner', ['heading' => 'A', 'linkUrl' => '//evil.example'], 'banner.linkUrl must be an http or https address'],
			'a banner path with a backslash' => ['banner', ['heading' => 'A', 'linkUrl' => '/\\evil.example/login'], 'banner.linkUrl must be an http or https address'],
			'a banner path with a tab' => ['banner', ['heading' => 'A', 'linkUrl' => "/\t/evil.example"], 'banner.linkUrl must be an http or https address'],
			'a banner path with a line break' => ['banner', ['heading' => 'A', 'linkUrl' => "/apps\n/x"], 'banner.linkUrl must be an http or https address'],
			'a header web address with a backslash' => ['header', ['heading' => 'A', 'linkUrl' => 'https://cloud.example/\\evil'], 'header.linkUrl must be an http or https address'],
			'a banner link that is not text' => ['banner', ['heading' => 'A', 'linkUrl' => 5], 'banner.linkUrl must be a string'],
			'a label without text' => ['label', ['text' => ' '], 'label.text is required'],
			'a label size unknown' => ['label', ['text' => 'A', 'size' => 'huge'], 'label.size must be one of'],
			'a divider style unknown' => ['divider', ['style' => 'double'], 'divider.style must be one of'],
			'a divider line style unknown' => ['divider', ['lineStyle' => 'wavy'], 'divider.lineStyle must be one of'],
			'a divider heading that is not text' => ['divider', ['heading' => ['x']], 'divider.heading must be a string'],
			'related rows without a relation column' => ['relatedrows', [], 'relatedrows.relationField is required'],
			'related rows in an unknown direction' => ['relatedrows', ['relationField' => 'customer', 'direction' => 'sideways'], 'relatedrows.direction must be one of'],
			'map without a longitude column' => ['map', ['latitudeField' => 'lat'], 'map.longitudeField is required'],
			'geojson map without its column' => ['map', ['geometry' => 'geojson', 'latitudeField' => 'lat', 'longitudeField' => 'lng'], 'map.geojsonField is required'],
			'map of an unknown geometry' => ['map', ['geometry' => 'wkt', 'geojsonField' => 'area'], 'map.geometry must be one of'],
			'settings too large' => ['text', ['text' => str_repeat('a', 60000)], 'take more than 60000 bytes'],
			'text not utf-8' => ['text', ['text' => "\xff"], 'must be valid UTF-8 text'],
			'field not a column id' => ['data', ['titleField' => 'Name'], 'data.titleField must be the id of a column'],
			'field zero' => ['data', ['titleField' => '0'], 'data.titleField must be the id of a column'],
			'field negative' => ['data', ['titleField' => -3], 'data.titleField must be the id of a column'],
			'field too long' => ['data', ['titleField' => str_repeat('9', 21)], 'data.titleField must be the id of a column'],
			'link that runs script' => ['header', ['heading' => 'Hi', 'linkUrl' => 'javascript:alert(1)'], 'must be an http or https address or a path starting with /'],
			'link to another host without a scheme' => ['header', ['heading' => 'Hi', 'linkUrl' => '//evil.example'], 'must be an http or https address or a path starting with /'],
			'link with a data scheme' => ['header', ['heading' => 'Hi', 'linkUrl' => 'data:text/html,x'], 'must be an http or https address or a path starting with /'],
			'link not a string' => ['header', ['heading' => 'Hi', 'linkUrl' => 5], 'must be a string'],
			'image not a file id' => ['header', ['heading' => 'Hi', 'backgroundImage' => '/Photos/a.jpg'], 'must be the id of a file'],
			'image as a web address' => ['header', ['heading' => 'Hi', 'backgroundImage' => 'https://evil.example/a.jpg'], 'must be the id of a file'],
		];
	}

	public function testAHeaderLinkIsAWebAddressOrAPathInThisNextcloud(): void {
		$this->assertSame('', $this->types->sanitizeSettings('header', ['heading' => 'Hi'])['linkUrl']);
		$this->assertSame('https://example.com/a?b=1', $this->types->sanitizeSettings('header', ['heading' => 'Hi', 'linkUrl' => ' https://example.com/a?b=1 '])['linkUrl']);
		$this->assertSame('/apps/tables/#/application/3', $this->types->sanitizeSettings('header', ['heading' => 'Hi', 'linkUrl' => '/apps/tables/#/application/3', 'linkLabel' => 'Open'])['linkUrl']);
	}

	#[DataProvider('invalidSettings')]
	public function testSanitizeRejectsInvalidSettings(string $type, mixed $settings, string $message): void {
		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage($message);
		$this->types->sanitizeSettings($type, $settings);
	}

	public function testAPositionOnTheGridIsKept(): void {
		$this->assertSame(
			['gridX' => 6, 'gridY' => 3, 'gridWidth' => 6, 'gridHeight' => 100],
			$this->types->validatePosition(0, ['gridX' => 6, 'gridY' => 3, 'gridWidth' => 6, 'gridHeight' => 100, 'other' => 1]),
		);
	}

	public static function invalidPositions(): array {
		$at = ['gridX' => 0, 'gridY' => 0, 'gridWidth' => 6, 'gridHeight' => 2];
		return [
			'missing' => [['gridY' => 0, 'gridWidth' => 6, 'gridHeight' => 2], 'needs gridX'],
			'not a whole number' => [['gridX' => '1'] + $at, 'needs gridX'],
			'below the grid' => [['gridY' => -1] + $at, 'needs gridY'],
			'too far down' => [['gridY' => 10001] + $at, 'needs gridY'],
			'no width' => [['gridWidth' => 0] + $at, 'needs gridWidth'],
			'too high' => [['gridHeight' => 101] + $at, 'needs gridHeight'],
			'past the last column' => [['gridX' => 7] + $at, 'does not fit in 12 columns'],
		];
	}

	#[DataProvider('invalidPositions')]
	public function testAPositionOffTheGridIsRefused(array $widget, string $message): void {
		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage('Widget 3 ' . $message);
		$this->types->validatePosition(3, $widget);
	}

	public function testAWidgetIsReadWithEveryField(): void {
		$widget = $this->types->readWidget(0, [
			'id' => 31, 'type' => 'data', 'title' => ' Tasks ', 'icon' => 'star', 'description' => 'Open',
			'gridX' => 0, 'gridY' => 2, 'gridWidth' => 12, 'gridHeight' => 5, 'settings' => ['unknown' => 1], 'source' => ['nodeRelId' => 7],
		]);

		$this->assertSame([31, 'data', 'Tasks', 'star', 'Open', 0, 2, 12, 5, ['pageSize' => '50', 'titleField' => ''], 7], [
			$widget->id, $widget->type, $widget->title, $widget->icon, $widget->description,
			$widget->gridX, $widget->gridY, $widget->gridWidth, $widget->gridHeight, $widget->settings, $widget->nodeRelId,
		]);
	}

	public function testASettingErrorNamesTheWidgetByItsTitleOrType(): void {
		$base = ['type' => 'map', 'gridX' => 0, 'gridY' => 0, 'gridWidth' => 12, 'gridHeight' => 8, 'source' => ['nodeRelId' => 7]];
		try {
			$this->types->readWidget(4, $base + ['title' => 'Locations']);
			$this->fail('A map without columns was accepted');
		} catch (BadRequestError $e) {
			$this->assertSame('Widget 4 "Locations": Widget setting map.latitudeField is required.', $e->getMessage());
		}
		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage('Widget 2 "Map": Widget setting map.latitudeField is required.');
		$this->types->readWidget(2, $base);
	}

	public function testConditionalRequirementsAreInTheSchemaTheDialogReads(): void {
		$map = $this->types->get('map')['settings'];
		$this->assertSame(['setting' => 'geometry', 'in' => ['points']], $map['latitudeField']['requiredWhen']);
		$this->assertSame(['setting' => 'geometry', 'in' => ['points']], $map['longitudeField']['requiredWhen']);
		$this->assertSame(['setting' => 'geometry', 'in' => ['geojson']], $map['geojsonField']['requiredWhen']);
		foreach (['stat', 'delta', 'gauge', 'chart', 'stackedbar'] as $type) {
			$field = $this->types->get($type)['settings']['field'] ?? null;
			$this->assertNotNull($field, $type . ' has a field setting');
			$this->assertSame(['setting' => 'aggregate', 'in' => ['sum', 'avg', 'min', 'max']], $field['requiredWhen'], $type);
		}
	}

	public function testAMapOfTheOtherKindNeedsNoColumnsOfThisKind(): void {
		$settings = $this->types->sanitizeSettings('map', ['geometry' => 'geojson', 'geojsonField' => 'area']);
		$this->assertSame('', $settings['latitudeField']);
		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage('Widget setting map.latitudeField is required.');
		$this->types->sanitizeSettings('map', ['geometry' => 'points', 'latitudeField' => '  ', 'longitudeField' => 'lng', 'geojsonField' => 'area']);
	}

	public function testTheStyleOfAWidgetIsReadAndKeptThroughItsCopies(): void {
		$widget = $this->types->readWidget(0, ['type' => 'text', 'gridX' => 0, 'gridY' => 0, 'gridWidth' => 6, 'gridHeight' => 2, 'style' => ['background' => 'primary', 'border' => null]]);

		$this->assertSame(['background' => 'primary', 'border' => null], $widget->style?->jsonSerialize());
		$this->assertSame($widget->style, $widget->withId(4)->withNodeRelId(null)->withParent(0, 'tab-1')->withSettings(['text' => 'Hello'])->style);
	}

	public function testAWidgetWithoutColoursHasNoStyle(): void {
		$base = ['type' => 'text', 'gridX' => 0, 'gridY' => 0, 'gridWidth' => 6, 'gridHeight' => 2];

		$this->assertNull($this->types->readWidget(0, $base)->style);
		$this->assertNull($this->types->readWidget(0, $base + ['style' => ['background' => '', 'border' => null]])->style);
	}

	public static function icons(): array {
		return [
			'trimmed' => [' star ', 'star'],
			'no-break and zero-width spaces' => ["\u{00A0}star\u{200B}", 'star'],
			'only blanks' => ["\u{00A0} ", null],
		];
	}

	#[DataProvider('icons')]
	public function testTheIconOfAWidgetIsTrimmed(string $icon, ?string $expected): void {
		$widget = $this->types->readWidget(0, ['type' => 'text', 'icon' => $icon, 'gridX' => 0, 'gridY' => 0, 'gridWidth' => 6, 'gridHeight' => 2]);

		$this->assertSame($expected, $widget->icon);
	}

	public static function unreadableWidgets(): array {
		$widget = ['type' => 'text', 'gridX' => 0, 'gridY' => 0, 'gridWidth' => 6, 'gridHeight' => 2];
		return [
			'not an object' => ['text', 'Widget 1 must be an object'],
			'no type' => [['gridX' => 0], 'Widget 1 needs a type'],
			'unknown type' => [['type' => 'radar'] + $widget, 'Unknown widget type'],
			'id not a number' => [['id' => '3'] + $widget, 'The id of widget 1 must be a number'],
			'unknown icon' => [['icon' => 'no-such-icon'] + $widget, 'The icon of widget 1'],
			'source on a type without one' => [['source' => ['nodeRelId' => 7]] + $widget, 'Widget 1 is a text widget'],
			'source without a number' => [['type' => 'data', 'source' => ['nodeRelId' => '7']] + $widget, 'The source of widget 1'],
			'free colour as style' => [['style' => ['background' => '#ff0000']] + $widget, 'Widget 1: The widget background must be one of the theme colours'],
			'unknown style part' => [['style' => ['padding' => 'primary']] + $widget, 'Widget 1: A widget style has no part padding'],
			'style not an object' => [['style' => 'primary'] + $widget, 'Widget 1: A widget style must be an object'],
		];
	}

	#[DataProvider('unreadableWidgets')]
	public function testAWidgetThatBreaksARuleIsRefused(mixed $widget, string $message): void {
		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage($message);
		$this->types->readWidget(1, $widget);
	}

	public function testTabsAreKeptWithTheirKeysAndATabWithoutAKeyGetsOne(): void {
		$tabs = $this->types->sanitizeSettings('tabs', ['tabs' => [
			['key' => 'open_tasks-1', 'title' => ' Open '],
			['title' => 'Done'],
			['key' => '', 'title' => 'Later'],
		]])['tabs'];

		$this->assertSame(['key' => 'open_tasks-1', 'title' => 'Open'], $tabs[0]);
		$this->assertSame(['key' => '111111111111', 'title' => 'Done'], $tabs[1]);
		$this->assertSame(['key' => '222222222222', 'title' => 'Later'], $tabs[2]);
		$this->assertSame([[12, '0123456789abcdef'], [12, '0123456789abcdef']], $this->randomCalls);
	}

	public function testTheMaximumNumberOfTabsIsKept(): void {
		$tabs = array_map(fn (int $i) => ['key' => 't' . $i, 'title' => 'Tab ' . $i], range(1, GridWidgetTypes::MAX_TABS));
		$this->assertSame($tabs, $this->types->sanitizeSettings('tabs', ['tabs' => $tabs])['tabs']);
	}

	public function testATabKeyOfTheMaximumLengthIsKept(): void {
		$key = str_repeat('k', GridWidgetTypes::TAB_KEY_MAX_LENGTH);
		$this->assertSame([['key' => $key, 'title' => 'A']], $this->types->sanitizeSettings('tabs', ['tabs' => [['key' => $key, 'title' => 'A']]])['tabs']);
	}

	public static function invalidTabs(): array {
		$tab = ['key' => 'a', 'title' => 'A'];
		return [
			'not a list' => [['first' => $tab], 'tabs.tabs must be a list of tabs'],
			'not an array' => ['A', 'tabs.tabs must be a list of tabs'],
			'missing, so empty' => [null, 'tabs.tabs needs at least one tab'],
			'empty' => [[], 'tabs.tabs needs at least one tab'],
			'too many' => [array_map(fn (int $i) => ['key' => 't' . $i, 'title' => 'T'], range(0, GridWidgetTypes::MAX_TABS)), 'holds at most 20 tabs'],
			'tab not an object' => [['A'], 'Tab 0 of widget setting tabs.tabs needs a title'],
			'no title' => [[['key' => 'a']], 'Tab 0 of widget setting tabs.tabs needs a title'],
			'title not text' => [[['key' => 'a', 'title' => 5]], 'Tab 0 of widget setting tabs.tabs needs a title'],
			'blank title' => [[$tab, ['key' => 'b', 'title' => '  ']], 'Tab 1 of widget setting tabs.tabs needs a title'],
			'title of a no-break and a zero width space' => [[['key' => 'a', 'title' => "\u{00A0}\u{200B}"]], 'Tab 0 of widget setting tabs.tabs needs a title'],
			'title too long' => [[['key' => 'a', 'title' => str_repeat('a', 201)]], 'needs a title of at most 200 characters'],
			'key not text' => [[['key' => 5, 'title' => 'A']], 'Tab 0 of widget setting tabs.tabs needs a key'],
			'key with a space' => [[['key' => 'a b', 'title' => 'A']], 'Tab 0 of widget setting tabs.tabs needs a key'],
			'key with a trailing newline' => [[['key' => "a\n", 'title' => 'A']], 'Tab 0 of widget setting tabs.tabs needs a key'],
			'key with a leading newline' => [[['key' => "\na", 'title' => 'A']], 'Tab 0 of widget setting tabs.tabs needs a key'],
			'key with markup' => [[['key' => '<b>', 'title' => 'A']], 'Tab 0 of widget setting tabs.tabs needs a key'],
			'key too long' => [[['key' => str_repeat('k', 33), 'title' => 'A']], 'needs a key of at most 32 letters'],
			'duplicate key' => [[$tab, ['key' => 'a', 'title' => 'B']], 'Tab 1 of widget setting tabs.tabs has the key of another tab'],
		];
	}

	#[DataProvider('invalidTabs')]
	public function testTabsThatBreakARuleAreRefused(mixed $tabs, string $message): void {
		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage($message);
		$this->types->sanitizeSettings('tabs', $tabs === null ? [] : ['tabs' => $tabs]);
	}

	private static function widget(string $type, ?int $parentIndex = null, ?string $parentTab = null, ?int $id = null, ?int $parentId = null): WidgetInput {
		$settings = $type === GridWidgetTypes::TYPE_TABS ? ['tabs' => [['key' => 'a', 'title' => 'A'], ['key' => 'b', 'title' => 'B']]] : [];
		return new WidgetInput($id, $type, null, null, null, 0, 0, 6, 2, $settings, null, $parentIndex, $parentTab, $parentId);
	}

	public function testWidgetsOnThePageAndInATabOfATabsWidgetAreAccepted(): void {
		$widgets = [
			self::widget('text'),
			self::widget('tabs'),
			self::widget('text', 1, 'b'),
			self::widget('data', 1, 'a'),
		];

		GridWidgetTypes::validateParents($widgets);
		foreach (array_keys($widgets) as $index) {
			GridWidgetTypes::validateParent($index, $widgets);
		}
		$this->addToAssertionCount(1);
	}

	public function testWidgetsInAContainerSitThereWithoutATab(): void {
		$widgets = [
			self::widget('header'),
			self::widget('container'),
			self::widget('text', 1),
			self::widget('data', 1),
		];

		GridWidgetTypes::validateParents($widgets);
		$this->addToAssertionCount(1);
	}

	public function testTheContainerFrameIsNotASecondBorderField(): void {
		$this->assertSame('Frame', $this->types->get('container')['settings']['border']['title']);
	}

	public function testTheContainerHasALineBorderByDefault(): void {
		$this->assertSame(['border' => 'line'], $this->types->sanitizeSettings('container', []));
		$this->assertSame(['border' => 'none'], $this->types->sanitizeSettings('container', ['border' => 'none']));
	}

	public static function misplacedWidgets(): array {
		return [
			'tab without a tabs widget' => [[self::widget('text', null, 'a')], 0, 'Widget 0 names a tab but no tabs widget'],
			'parent not a tabs widget' => [[self::widget('text'), self::widget('text', 0, 'a')], 1, 'Widget 1 must sit in a tabs widget or a container of the same page'],
			'parent not in the list' => [[self::widget('tabs'), self::widget('text', 5, 'a')], 1, 'Widget 1 must sit in a tabs widget or a container of the same page'],
			'its own parent' => [[self::widget('tabs', 0, 'a')], 0, 'Widget 0 must sit in a tabs widget or a container of the same page'],
			'tabs in a tab' => [[self::widget('tabs'), self::widget('tabs', 0, 'a')], 1, 'Widget 1 would nest tabs or containers more than one level deep'],
			'parent sits in a tab' => [[self::widget('tabs'), self::widget('tabs', 0, 'a'), self::widget('text', 1, 'a')], 2, 'Widget 2 would nest tabs or containers more than one level deep'],
			'unknown tab key' => [[self::widget('tabs'), self::widget('text', 0, 'c')], 1, 'Widget 1 must name the key of one of the tabs'],
			'no tab key' => [[self::widget('tabs'), self::widget('text', 0)], 1, 'Widget 1 must name the key of one of the tabs'],
			'tab in a container' => [[self::widget('container'), self::widget('text', 0, 'a')], 1, 'Widget 1 sits in a container, which has no tabs'],
			'container in a container' => [[self::widget('container'), self::widget('container', 0)], 1, 'Widget 1 would nest tabs or containers more than one level deep'],
			'container in a tab' => [[self::widget('tabs'), self::widget('container', 0, 'a')], 1, 'Widget 1 would nest tabs or containers more than one level deep'],
			'tabs in a container' => [[self::widget('container'), self::widget('tabs', 0)], 1, 'Widget 1 would nest tabs or containers more than one level deep'],
			'unresolved parentId' => [[self::widget('tabs', null, null, 10), self::widget('text', null, 'a', null, 10)], 1, 'Widget 1 names its tabs widget by an id that was not resolved'],
		];
	}

	/**
	 * @param list<WidgetInput> $widgets
	 */
	#[DataProvider('misplacedWidgets')]
	public function testAWidgetThatSitsWhereItCannotIsRefused(array $widgets, int $index, string $message): void {
		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage($message);
		GridWidgetTypes::validateParent($index, $widgets);
	}

	public function testEveryWidgetOfAListIsChecked(): void {
		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage('Widget 2 must name the key of one of the tabs');
		GridWidgetTypes::validateParents([self::widget('tabs'), self::widget('text', 0, 'a'), self::widget('text', 0, 'c')]);
	}

	public function testAParentIdBecomesThePositionOfThatWidget(): void {
		$text = self::widget('text', null, 'b', 12, 10);
		$onPage = self::widget('header', null, null, 11);
		$tabs = self::widget('tabs', null, null, 10);

		$resolved = GridWidgetTypes::resolveParents([$text, $onPage, $tabs]);

		$this->assertSame([2, 'b', null, 12], [$resolved[0]->parentIndex, $resolved[0]->parentTab, $resolved[0]->parentId, $resolved[0]->id]);
		$this->assertSame($onPage, $resolved[1]);
		$this->assertSame($tabs, $resolved[2]);
		GridWidgetTypes::validateParents($resolved);
	}

	public function testAParentIdOfAWidgetNotInTheListIsRefused(): void {
		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage('Widget 1 names a tabs widget that is not in the list');
		GridWidgetTypes::resolveParents([self::widget('tabs', null, null, 10), self::widget('text', null, 'a', null, 11)]);
	}

	public function testTheAggregateTypesListSourceCalculationColumnAndFilter(): void {
		foreach (GridWidgetTypes::AGGREGATE_TYPES as $type) {
			$schema = $this->types->get($type);
			$this->assertTrue($schema['hasSource'], $type);
			$this->assertSame('filterGroups', $schema['settings']['filter']['type'], $type);
		}
		foreach ([GridWidgetTypes::TYPE_STAT, GridWidgetTypes::TYPE_DELTA, GridWidgetTypes::TYPE_GAUGE] as $type) {
			$settings = $this->types->get($type)['settings'];
			$this->assertSame(['count', 'sum', 'avg', 'min', 'max'], array_column($settings['aggregate']['options'], 'value'), $type);
			$this->assertSame('string', $settings['field']['type'], $type);
		}
		$this->assertSame('number', $this->types->get('gauge')['settings']['target']['type']);
		$this->assertSame(['week', 'month', 'quarter'], array_column($this->types->get('delta')['settings']['period']['options'], 'value'));
	}

	public function testAStatCountsRowsByDefault(): void {
		$this->assertSame(['aggregate' => 'count', 'field' => '', 'filter' => [], 'pageFilter' => 'ignore'], $this->types->sanitizeSettings('stat', null));
	}

	public function testAStatOverAColumnNeedsTheColumn(): void {
		$this->assertSame(
			['aggregate' => 'sum', 'field' => 'price', 'filter' => [[['columnId' => 4, 'operator' => 'is-equal', 'value' => 'open']]], 'pageFilter' => 'ignore'],
			$this->types->sanitizeSettings('stat', ['aggregate' => 'sum', 'field' => 'price', 'filter' => [[['columnId' => 4, 'operator' => 'is-equal', 'value' => 'open']]]]),
		);
		$this->expectException(BadRequestError::class);
		$this->types->sanitizeSettings('stat', ['aggregate' => 'sum']);
	}

	public function testAFilterNeedsAKnownOperator(): void {
		$this->expectException(BadRequestError::class);
		$this->types->sanitizeSettings('stat', ['filter' => [[['columnId' => 4, 'operator' => 'like', 'value' => 'open']]]]);
	}

	public function testAFilterValueIsTextExceptAListForContainsItem(): void {
		$listOfItems = [[['columnId' => 4, 'operator' => 'contains-item', 'value' => ['open', 'closed']]]];
		$this->assertSame($listOfItems, $this->types->sanitizeSettings('stat', ['filter' => $listOfItems])['filter']);

		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage('holds a value that does not fit its operator');
		$this->types->sanitizeSettings('stat', ['filter' => [[['columnId' => 4, 'operator' => 'is-equal', 'value' => ['open']]]]]);
	}

	public function testAGaugeNeedsANumericTarget(): void {
		$this->assertSame(50, $this->types->sanitizeSettings('gauge', ['target' => 50])['target']);
		$this->assertSame(2.5, $this->types->sanitizeSettings('gauge', ['target' => 2.5])['target']);
		$this->expectException(BadRequestError::class);
		$this->types->sanitizeSettings('gauge', ['target' => '50']);
	}

	public function testAGaugeWithoutTargetIsRefused(): void {
		$this->expectException(BadRequestError::class);
		$this->types->sanitizeSettings('gauge', []);
	}

	public function testADeltaComparesAPeriodOnADateColumn(): void {
		$this->assertSame(
			['aggregate' => 'count', 'field' => '', 'filter' => [], 'pageFilter' => 'ignore', 'dateField' => 'createdAt', 'period' => 'month'],
			$this->types->sanitizeSettings('delta', null),
		);
		$this->expectException(BadRequestError::class);
		$this->types->sanitizeSettings('delta', ['period' => 'decade']);
	}

	public function testAStatsBlockHoldsLabelledNumbers(): void {
		$this->assertSame(
			['stats' => [['label' => 'Open', 'aggregate' => 'count', 'field' => ''], ['label' => 'Total', 'aggregate' => 'sum', 'field' => 'price']], 'filter' => [], 'pageFilter' => 'ignore'],
			$this->types->sanitizeSettings('statsblock', ['stats' => [['label' => ' Open '], ['label' => 'Total', 'aggregate' => 'sum', 'field' => 'price']]]),
		);
	}

	public function testAStatsBlockRefusesAnEmptyListAndTooManyNumbers(): void {
		try {
			$this->types->sanitizeSettings('statsblock', ['stats' => []]);
			$this->fail('an empty stats block was accepted');
		} catch (BadRequestError) {
		}
		$this->expectException(BadRequestError::class);
		$this->types->sanitizeSettings('statsblock', ['stats' => array_fill(0, GridWidgetTypes::MAX_STATS + 1, ['label' => 'Open'])]);
	}

	public function testAStatsBlockNumberOverAColumnNeedsTheColumn(): void {
		$this->expectException(BadRequestError::class);
		$this->types->sanitizeSettings('statsblock', ['stats' => [['label' => 'Total', 'aggregate' => 'sum']]]);
	}

	public function testALinkKeepsAPageSlugATableIdOrAUrl(): void {
		foreach ([['page', 'start'], ['table', '12'], ['view', '7'], ['url', 'https://example.org/a?b=c']] as [$kind, $target]) {
			$settings = $this->types->sanitizeSettings(GridWidgetTypes::TYPE_LINK, ['label' => 'Open', 'link' => ['kind' => $kind, 'target' => $target]]);
			$this->assertSame(['kind' => $kind, 'target' => $target], $settings['link']);
			$this->assertSame('secondary', $settings['variant']);
		}
	}

	public function testABrokenLinkMayComeWithoutATargetAndAnotherLinkMayNot(): void {
		$settings = $this->types->sanitizeSettings(GridWidgetTypes::TYPE_LINK, ['label' => 'Open', 'link' => ['kind' => 'table', 'target' => '', 'broken' => true]]);
		$this->assertSame(['kind' => 'table', 'target' => '', 'broken' => true], $settings['link']);

		$this->expectException(BadRequestError::class);
		$this->types->sanitizeSettings(GridWidgetTypes::TYPE_LINK, ['label' => 'Open', 'link' => ['kind' => 'table', 'target' => '']]);
	}

	public function testABrokenLinkKeepsItsMarkAndAnEmptyRequiredLinkIsStillRefused(): void {
		$settings = $this->types->sanitizeSettings(GridWidgetTypes::TYPE_LINK, ['label' => 'Open', 'link' => ['kind' => 'page', 'target' => 'gone', 'broken' => true]]);
		$this->assertSame(['kind' => 'page', 'target' => 'gone', 'broken' => true], $settings['link']);
		$this->assertTrue(GridWidgetTypes::isBroken($settings['link']));

		$this->assertSame(['kind' => 'page', 'target' => 'start'], $this->types->sanitizeSettings(GridWidgetTypes::TYPE_LINK, ['label' => 'Open', 'link' => ['kind' => 'page', 'target' => 'start', 'broken' => false]])['link']);

		$this->expectException(BadRequestError::class);
		$this->types->sanitizeSettings(GridWidgetTypes::TYPE_LINK, ['label' => 'Open', 'link' => []]);
	}

	public function testMapLinksKeepsTheBrokenMarkOfAStoredLink(): void {
		$this->assertSame(
			[['kind' => 'page', 'target' => 'gone', 'broken' => true], ['kind' => 'table', 'target' => '3']],
			GridWidgetTypes::linksOf(['items' => [
				['label' => 'Gone', 'link' => ['kind' => 'page', 'target' => 'gone', 'broken' => true]],
				['label' => 'Tasks', 'link' => ['kind' => 'table', 'target' => 3]],
			]]),
		);
	}

	#[DataProvider('invalidLinks')]
	public function testALinkWithoutAValidTargetIsRefused(mixed $link): void {
		$this->expectException(BadRequestError::class);
		$this->types->sanitizeSettings(GridWidgetTypes::TYPE_LINK, ['label' => 'Open', 'link' => $link]);
	}

	public static function invalidLinks(): array {
		return [
			'none' => [[]],
			'unknown kind' => [['kind' => 'app', 'target' => 'files']],
			'javascript url' => [['kind' => 'url', 'target' => 'javascript:alert(1)']],
			'protocol-relative url' => [['kind' => 'url', 'target' => '//example.org']],
			'table by name' => [['kind' => 'table', 'target' => 'Projects']],
			'page with capitals' => [['kind' => 'page', 'target' => 'Start Page']],
			'not an object' => ['https://example.org'],
		];
	}

	public function testALinksWidgetKeepsEachItemWithItsLabelAndLink(): void {
		$settings = $this->types->sanitizeSettings(GridWidgetTypes::TYPE_LINKS, ['items' => [
			['label' => ' Projects ', 'link' => ['kind' => 'table', 'target' => '12']],
			['label' => 'Handbook', 'link' => ['kind' => 'url', 'target' => 'https://example.org/handbook']],
		]]);
		$this->assertSame('', $settings['heading']);
		$this->assertSame([
			['label' => 'Projects', 'link' => ['kind' => 'table', 'target' => '12']],
			['label' => 'Handbook', 'link' => ['kind' => 'url', 'target' => 'https://example.org/handbook']],
		], $settings['items']);
	}

	#[DataProvider('invalidLinkItems')]
	public function testALinksWidgetWithABadItemIsRefused(mixed $items, string $message): void {
		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage($message);
		$this->types->sanitizeSettings(GridWidgetTypes::TYPE_LINKS, ['items' => $items]);
	}

	public static function invalidLinkItems(): array {
		$item = ['label' => 'Open', 'link' => ['kind' => 'page', 'target' => 'start']];
		return [
			'no items' => [[], 'needs at least one link'],
			'not a list' => [['a' => $item], 'must be a list of links'],
			'too many' => [array_fill(0, GridWidgetTypes::MAX_LINK_ITEMS + 1, $item), 'holds at most'],
			'item without label' => [[['link' => $item['link']]], 'links.items.0.label'],
			'item without link' => [[['label' => 'Open']], 'links.items.0.link needs a target'],
			'javascript url' => [[['label' => 'Open', 'link' => ['kind' => 'url', 'target' => 'javascript:alert(1)']]], 'no valid url target'],
		];
	}

	public function testLinksOfReadsALinkSettingAndEveryLinkOfALinksSetting(): void {
		$one = ['kind' => 'view', 'target' => '7'];
		$two = ['kind' => 'page', 'target' => 'start'];
		$this->assertSame([$one], GridWidgetTypes::linksOf(['label' => 'Open', 'link' => $one]));
		$this->assertSame([$one, $two], GridWidgetTypes::linksOf(
			['items' => [['label' => 'A', 'link' => $one], ['label' => 'B', 'link' => $two]]],
		));
		$this->assertSame([], GridWidgetTypes::linksOf(['text' => 'Hello', 'tabs' => [['key' => 'a', 'title' => 'A']]]));
	}

	public function testMapLinksEmptiesALinkSettingAndDropsAnEmptiedItem(): void {
		$dropTables = static fn (array $link): array => $link['kind'] === 'table' ? [] : $link;
		$this->assertSame(
			['label' => 'Open', 'link' => []],
			GridWidgetTypes::mapLinks(['label' => 'Open', 'link' => ['kind' => 'table', 'target' => '3']], $dropTables),
		);
		$this->assertSame(
			['heading' => 'Go', 'items' => [['label' => 'B', 'link' => ['kind' => 'view', 'target' => '4']]]],
			GridWidgetTypes::mapLinks(['heading' => 'Go', 'items' => [
				['label' => 'A', 'link' => ['kind' => 'table', 'target' => '3']],
				['label' => 'B', 'link' => ['kind' => 'view', 'target' => '4']],
			]], $dropTables),
		);
	}

	public function testAQuickLinkKeepsItsIconAndAnEmptyIconIsAllowed(): void {
		$settings = $this->types->sanitizeSettings(GridWidgetTypes::TYPE_QUICKLINKS, ['items' => [
			['label' => 'Requests', 'icon' => ' account ', 'link' => ['kind' => 'table', 'target' => '3']],
			['label' => 'Help', 'link' => ['kind' => 'url', 'target' => 'https://example.org']],
		]]);
		$this->assertSame(['account', ''], array_column($settings['items'], 'icon'));
	}

	public function testAQuickLinkWithAnUnknownIconIsRefused(): void {
		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage('quicklinks.items.0.icon must be the name of an icon');
		$this->types->sanitizeSettings(GridWidgetTypes::TYPE_QUICKLINKS, ['items' => [['label' => 'Go', 'icon' => '../etc', 'link' => ['kind' => 'page', 'target' => 'start']]]]);
	}

	public function testALinksWidgetItemHasNoIcon(): void {
		$settings = $this->types->sanitizeSettings(GridWidgetTypes::TYPE_LINKS, ['items' => [['label' => 'Go', 'icon' => 'table', 'link' => ['kind' => 'page', 'target' => 'start']]]]);
		$this->assertSame([['label' => 'Go', 'link' => ['kind' => 'page', 'target' => 'start']]], $settings['items']);
	}

	public function testMapLinksKeepsTheOtherKeysOfAnItem(): void {
		$this->assertSame(
			['items' => [['label' => 'A', 'icon' => 'table', 'link' => ['kind' => 'table', 'target' => '8']]]],
			GridWidgetTypes::mapLinks(['items' => [['label' => 'A', 'icon' => 'table', 'link' => ['kind' => 'table', 'target' => '3']]]], static fn (array $link): array => ['kind' => 'table', 'target' => '8']),
		);
	}

	public function testATileKeepsItsTitleIconAndLink(): void {
		$settings = $this->types->sanitizeSettings(GridWidgetTypes::TYPE_TILE, ['heading' => 'Requests', 'icon' => ' account ', 'link' => ['kind' => 'view', 'target' => '4']]);
		$this->assertSame(['heading' => 'Requests', 'text' => '', 'icon' => 'account', 'link' => ['kind' => 'view', 'target' => '4']], $settings);
		$this->assertSame([['kind' => 'view', 'target' => '4']], GridWidgetTypes::linksOf($settings));
	}

	#[DataProvider('invalidTiles')]
	public function testATileThatBreaksARuleIsRefused(array $settings, string $message): void {
		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage($message);
		$this->types->sanitizeSettings(GridWidgetTypes::TYPE_TILE, $settings);
	}

	public static function invalidTiles(): array {
		$link = ['kind' => 'page', 'target' => 'start'];
		return [
			'no title' => [['link' => $link], 'tile.heading is required'],
			'no link' => [['heading' => 'Go'], 'tile.link needs a target'],
			'unknown icon' => [['heading' => 'Go', 'icon' => 'no-such-icon', 'link' => $link], 'tile.icon must be the name of an icon'],
			'icon not text' => [['heading' => 'Go', 'icon' => 5, 'link' => $link], 'tile.icon must be the name of an icon'],
		];
	}

	public function testAMenuWidgetShowsTheMenuAsAListUnlessItAsksForButtons(): void {
		$this->assertSame(['layout' => 'list', 'group' => ''], $this->types->sanitizeSettings(GridWidgetTypes::TYPE_MENU, []));
		$this->assertSame(['layout' => 'buttons', 'group' => ''], $this->types->sanitizeSettings(GridWidgetTypes::TYPE_MENU, ['layout' => 'buttons']));
		$this->assertSame(['layout' => 'list', 'group' => 'Registers'], $this->types->sanitizeSettings(GridWidgetTypes::TYPE_MENU, ['group' => 'Registers']));
		$this->expectException(BadRequestError::class);
		$this->types->sanitizeSettings(GridWidgetTypes::TYPE_MENU, ['layout' => 'mega']);
	}

	public function testAChartGroupsByAColumnInBucketsOfDates(): void {
		$this->assertSame(
			['chartType' => 'line', 'groupBy' => 'createdAt', 'bucket' => 'month', 'aggregate' => 'count', 'field' => '', 'filter' => [], 'pageFilter' => 'ignore'],
			$this->types->sanitizeSettings('chart', ['chartType' => 'line', 'groupBy' => 'createdAt', 'bucket' => 'month']),
		);
		$this->assertSame(['bar', 'line', 'pie'], array_column($this->types->get('chart')['settings']['chartType']['options'], 'value'));
	}

	public function testAChartNeedsAGroupingAndAKnownType(): void {
		foreach ([['chartType' => 'bar'], ['groupBy' => 'status', 'chartType' => 'radar'], ['groupBy' => 'status', 'aggregate' => 'sum']] as $settings) {
			try {
				$this->types->sanitizeSettings('chart', $settings);
				$this->fail('accepted ' . json_encode($settings));
			} catch (BadRequestError) {
				$this->addToAssertionCount(1);
			}
		}
	}

	public function testAStackedBarNeedsBothGroupings(): void {
		$this->assertSame(
			['groupBy' => 'owner', 'stackBy' => 'status', 'bucket' => 'none', 'aggregate' => 'count', 'field' => '', 'filter' => [], 'pageFilter' => 'ignore'],
			$this->types->sanitizeSettings('stackedbar', ['groupBy' => 'owner', 'stackBy' => 'status']),
		);
		$this->expectException(BadRequestError::class);
		$this->types->sanitizeSettings('stackedbar', ['groupBy' => 'owner']);
	}

	private function sanitizeColumn(mixed $value, bool $isRequired = false): mixed {
		$method = new \ReflectionMethod(GridWidgetTypes::class, 'sanitizeValue');
		return $method->invoke($this->types, 'chart.column', ['type' => 'column', 'title' => 'Column', 'default' => null, 'required' => $isRequired], $value);
	}

	public function testAColumnSettingKeepsAColumnId(): void {
		$this->assertSame(12, $this->sanitizeColumn(12));
	}

	public function testAnEmptyColumnSettingIsNullUnlessRequired(): void {
		$this->assertNull($this->sanitizeColumn(null));
		$this->assertNull($this->sanitizeColumn(''));

		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage('Widget setting chart.column is required.');
		$this->sanitizeColumn(null, true);
	}

	/** @return array<string, array{0: mixed}> */
	public static function notAColumnId(): array {
		return ['zero' => [0], 'negative' => [-3], 'a name' => ['status'], 'digits' => ['12'], 'a float' => [1.5], 'an object' => [['id' => 3]]];
	}

	#[DataProvider('notAColumnId')]
	public function testAColumnSettingThatIsNotAColumnIdIsRefused(mixed $value): void {
		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage('Widget setting chart.column must be the id of a column.');
		$this->sanitizeColumn($value);
	}

	public function testOnlyTheStagesWidgetHasAColumnSettingAndAnUnknownTypeHasNone(): void {
		foreach (array_keys($this->types->all()) as $type) {
			$this->assertSame($type === 'stages' ? ['column'] : [], $this->types->columnSettings($type), $type);
		}
		$this->assertSame([], $this->types->columnSettings('no-such-type'));
	}

	private function sanitizeFilter(mixed $value): mixed {
		return $this->types->sanitizeSettings('stat', ['filter' => $value])['filter'];
	}

	public function testAFilterWithEveryOperatorRoundTripsUnchanged(): void {
		$filter = [];
		foreach (\OCA\Tables\Constants\FilterOperator::cases() as $index => $operator) {
			$filter[] = [['columnId' => $index + 1, 'operator' => $operator->value, 'value' => 'v' . $index]];
		}

		$stored = $this->sanitizeFilter($filter);

		$this->assertSame($filter, $stored);
		$this->assertSame($stored, \OCA\Tables\Model\FilterSet::createFromInputArray($stored)->jsonSerialize());
	}

	public function testAnEmptyFilterIsAnEmptyList(): void {
		$this->assertSame([], $this->sanitizeFilter(null));
		$this->assertSame([], $this->sanitizeFilter([]));
	}

	/** @return array<string, array{0: mixed}> */
	public static function invalidFilters(): array {
		return [
			'not a list' => [['a' => 1]],
			'a group that is not a list' => [[['columnId' => 1, 'operator' => 'is-equal', 'value' => 1]]],
			'an empty group' => [[[]]],
			'an unknown operator' => [[[['columnId' => 1, 'operator' => 'is-similar', 'value' => 1]]]],
			'a condition without a value' => [[[['columnId' => 1, 'operator' => 'is-equal']]]],
		];
	}

	#[DataProvider('invalidFilters')]
	public function testAnInvalidFilterIsRefused(mixed $value): void {
		$this->expectException(BadRequestError::class);
		$this->sanitizeFilter($value);
	}

	private function sanitizeTextTable(mixed $value, bool $isRequired = false): mixed {
		$method = new \ReflectionMethod(GridWidgetTypes::class, 'sanitizeValue');
		return $method->invoke($this->types, 'text.table', ['type' => 'table', 'title' => 'Table', 'default' => null, 'required' => $isRequired], $value);
	}

	public function testATextTableKeepsItsCellsAndTrimsItsColumnTitles(): void {
		$this->assertSame(
			['headers' => ['Day', 'Opening hours'], 'rows' => [['Monday', ' 9 to 17 '], ['Sunday', '']]],
			$this->sanitizeTextTable(['headers' => [' Day ', "Opening hours\u{00A0}"], 'rows' => [['Monday', ' 9 to 17 '], ['Sunday', null]]]),
		);
	}

	public function testAnEmptyTextTableHasNoColumnsAndNoRows(): void {
		$this->assertSame(['headers' => [], 'rows' => []], $this->sanitizeTextTable(null));
		$this->assertSame(['headers' => [], 'rows' => []], $this->sanitizeTextTable(['headers' => []]));
	}

	public function testARequiredTextTableNeedsAColumn(): void {
		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage('needs at least one column');
		$this->sanitizeTextTable(null, true);
	}

	/** @return array<string, array{0: mixed, 1: string}> */
	public static function invalidTextTables(): array {
		return [
			'not an object' => ['a|b', 'must be a table of headers and rows'],
			'an unknown part' => [['headers' => ['A'], 'rows' => [], 'style' => 'x'], 'must be a table of headers and rows'],
			'headers not a list' => [['headers' => ['a' => 'A'], 'rows' => []], 'a list of headers and a list of rows'],
			'a column without a title' => [['headers' => ['A', ' '], 'rows' => []], 'Column 1 of widget setting text.table needs a title'],
			'rows without columns' => [['headers' => [], 'rows' => [[]]], 'has rows but no columns'],
			'a row of the wrong width' => [['headers' => ['A', 'B'], 'rows' => [['a']]], 'Row 0 of widget setting text.table must hold one text per column'],
			'a cell that is not text' => [['headers' => ['A'], 'rows' => [[3]]], 'holds a cell that is not a text'],
			'a cell too long' => [['headers' => ['A'], 'rows' => [[str_repeat('a', GridWidgetTypes::TEXT_TABLE_CELL_MAX_LENGTH + 1)]]], 'holds a cell that is not a text'],
			'too many columns' => [['headers' => array_fill(0, GridWidgetTypes::TEXT_TABLE_MAX_COLUMNS + 1, 'A'), 'rows' => []], 'holds at most'],
			'too many rows' => [['headers' => ['A'], 'rows' => array_fill(0, GridWidgetTypes::TEXT_TABLE_MAX_ROWS + 1, ['a'])], 'holds at most'],
		];
	}

	#[DataProvider('invalidTextTables')]
	public function testAnInvalidTextTableIsRefused(mixed $value, string $message): void {
		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage($message);
		$this->sanitizeTextTable($value);
	}

	public function testNamedFieldsListsTheFieldsOfSettingsFiltersAndStats(): void {
		$chart = $this->types->sanitizeSettings('chart', ['groupBy' => 'status', 'aggregate' => 'sum', 'field' => 'amount', 'filter' => [[['columnId' => 4, 'operator' => 'is-equal', 'value' => 'x']]]]);
		$this->assertSame([['groupBy', 'status'], ['field', 'amount']], $this->types->namedFields('chart', $chart));

		$block = $this->types->sanitizeSettings('statsblock', ['stats' => [['label' => 'All', 'aggregate' => 'count'], ['label' => 'Sum', 'aggregate' => 'sum', 'field' => 'amount']]]);
		$this->assertSame([['stats', 'amount']], $this->types->namedFields('statsblock', $block));

		$this->assertSame([], $this->types->namedFields('related', ['relationField' => 'case']));
		$this->assertSame([], $this->types->namedFields('relatedrows', $this->types->sanitizeSettings('relatedrows', ['relationField' => 'case'])));
	}

	public function testAFlatFilterIsReadAsOneGroupAgainstTheColumnsOfTheSource(): void {
		$status = new \OCA\Tables\Db\Column();
		$status->setId(41);
		$status->setTechnicalName('status');
		$status->setType('text');
		$status->setSubtype('line');
		$converter = $this->createMock(\OCA\Tables\Service\WidgetFilterConverter::class);
		$converter->method('columnsOf')->with(7)->willReturn([$status]);
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnArgument(0);
		$types = new GridWidgetTypes($l10n, $this->createMock(ISecureRandom::class), $converter);

		$input = $types->readWidget(0, ['type' => 'stat', 'gridX' => 0, 'gridY' => 0, 'gridWidth' => 3, 'gridHeight' => 2, 'source' => ['nodeRelId' => 7], 'settings' => ['filter' => [['field' => 'status', 'operator' => 'is-equal', 'value' => 'open']]]], [7 => ['id' => 7]]);

		$this->assertSame([[['columnId' => 41, 'operator' => 'is-equal', 'value' => 'open']]], $input->settings['filter']);
	}

	public function testAFilterIsNotReadAgainstASourceOutsideTheApplication(): void {
		$converter = $this->createMock(\OCA\Tables\Service\WidgetFilterConverter::class);
		$converter->expects($this->never())->method('columnsOf');
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnArgument(0);
		$types = new GridWidgetTypes($l10n, $this->createMock(ISecureRandom::class), $converter);
		$widget = ['type' => 'stat', 'gridX' => 0, 'gridY' => 0, 'gridWidth' => 3, 'gridHeight' => 2, 'source' => ['nodeRelId' => 8], 'settings' => ['filter' => [['field' => 'salary', 'operator' => 'is-equal', 'value' => '1']]]];

		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage('The source of widget 0 must be {nodeRelId} of a table or view of this application.');
		$types->readWidget(0, $widget, [7 => ['id' => 7]]);
	}

	public function testAnImportedFilterGetsTheIdsOfTheImportedColumnsOrIsDropped(): void {
		$widget = ['type' => 'chart', 'settings' => ['filter' => [[['columnId' => 5, 'operator' => 'is-equal', 'value' => 'x'], ['columnId' => -1, 'operator' => 'is-greater-than', 'value' => '2']]]]];

		$this->assertSame([[['columnId' => 50, 'operator' => 'is-equal', 'value' => 'x'], ['columnId' => -1, 'operator' => 'is-greater-than', 'value' => '2']]], $this->types->withImportedFilter($widget, 3, [5 => 50])['settings']['filter']);
		$reasons = [];
		$this->assertArrayNotHasKey('filter', $this->types->withImportedFilter($widget, 3, [6 => 60], function (string $reason) use (&$reasons): void {
			$reasons[] = $reason;
		})['settings']);
		$this->assertCount(1, $reasons);
	}

	public function testWidgetsThatShowAFileAreLeftOutAndTheirTabsRenumbered(): void {
		$types = $this->getMockBuilder(GridWidgetTypes::class)->disableOriginalConstructor()->onlyMethods(['all'])->getMock();
		$types->method('all')->willReturn([
			'image' => ['settings' => ['file' => ['type' => 'file', 'title' => 'Image']]],
			'tabs' => ['settings' => []],
			'text' => ['settings' => ['text' => ['type' => 'text', 'title' => 'Text']]],
		]);

		$kept = $types->withoutFileWidgets([
			['type' => 'image', 'settings' => ['file' => '12']],
			['type' => 'tabs', 'settings' => []],
			['type' => 'text', 'settings' => ['text' => 'a'], 'parentIndex' => 1, 'parentTab' => 'one'],
			['type' => 'image', 'settings' => ['file' => '']],
		]);

		$this->assertSame([
			['type' => 'tabs', 'settings' => []],
			['type' => 'text', 'settings' => ['text' => 'a'], 'parentIndex' => 0, 'parentTab' => 'one'],
			['type' => 'image', 'settings' => ['file' => '']],
		], $kept);
	}

	public function testMapColumnsReplacesOnlySetSettingsOfTypeColumn(): void {
		$schema = ['column' => ['type' => 'column'], 'other' => ['type' => 'column'], 'order' => ['type' => 'enum']];
		$mapped = GridWidgetTypes::mapColumns(['column' => 7, 'other' => null, 'order' => 7], $schema, static fn (mixed $id): string => 'name-' . $id);
		$this->assertSame(['column' => 'name-7', 'other' => null, 'order' => 7], $mapped);
	}
}
