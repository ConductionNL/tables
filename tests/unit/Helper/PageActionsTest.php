<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Helper;

use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Helper\PageActions;
use PHPUnit\Framework\TestCase;

class PageActionsTest extends TestCase {
	private const SLUGS = ['dashboard', 'report'];

	private static function openReport(array $override = []): array {
		return array_merge(['id' => 'report', 'label' => ' Open the report ', 'icon' => 'chart', 'kind' => 'open_page', 'settings' => ['page' => 'report']], $override);
	}

	private static function setDone(array $settings = []): array {
		return ['id' => 'done', 'label' => 'Mark as done', 'kind' => 'set_value', 'settings' => array_merge(['nodeRelId' => 20, 'columnId' => 5, 'value' => 'done'], $settings)];
	}

	private static function addTask(array $settings = []): array {
		return ['id' => 'add', 'label' => 'New task', 'kind' => 'create_row', 'settings' => array_merge(['nodeRelId' => 20, 'values' => [['columnId' => 5, 'value' => 'open']], 'page' => 'report'], $settings)];
	}

	public function testACreateRowActionKeepsNodeValuesAndPage(): void {
		$this->assertSame(
			['nodeRelId' => 20, 'values' => [['columnId' => 5, 'value' => 'open'], ['columnId' => 6, 'value' => null]], 'page' => 'report'],
			PageActions::normalize([self::addTask(['values' => [['columnId' => 5, 'value' => 'open', 'x' => 1], ['columnId' => 6]], 'extra' => 1])], self::SLUGS, [20])[0]['settings'],
		);
	}

	public function testACreateRowActionNeedsNoValuesOrPage(): void {
		$this->assertSame(
			['nodeRelId' => 20, 'values' => [], 'page' => null],
			PageActions::normalize([self::addTask(['values' => [], 'page' => ''])], self::SLUGS, [20])[0]['settings'],
		);
	}

	public function testASetValueActionKeepsNodeColumnAndValue(): void {
		$this->assertSame(
			['nodeRelId' => 20, 'columnId' => 5, 'value' => true],
			PageActions::normalize([self::setDone(['value' => true, 'extra' => 1])], self::SLUGS, [20])[0]['settings'],
		);
	}

	public function testNullAndEmptyRemoveTheActions(): void {
		$this->assertNull(PageActions::normalize(null, self::SLUGS));
		$this->assertNull(PageActions::normalize([], self::SLUGS));
	}

	public function testAnOpenPageActionIsStoredTrimmed(): void {
		$this->assertSame(
			[['id' => 'report', 'label' => 'Open the report', 'icon' => 'chart', 'kind' => 'open_page', 'settings' => ['page' => 'report']]],
			PageActions::normalize([self::openReport(['settings' => ['page' => 'report', 'extra' => 1]])], self::SLUGS),
		);
	}

	public function testAnEmptyIconIsStoredAsNone(): void {
		$this->assertNull(PageActions::normalize([self::openReport(['icon' => ''])], self::SLUGS)[0]['icon']);
	}

	public static function invalidActions(): array {
		return [
			'not a list' => [['a' => self::openReport()]],
			'not an object' => [['report']],
			'no id' => [[self::openReport(['id' => null])]],
			'id with capitals' => [[self::openReport(['id' => 'Report'])]],
			'same id twice' => [[self::openReport(), self::openReport()]],
			'no label' => [[self::openReport(['label' => '  '])]],
			'label too long' => [[self::openReport(['label' => str_repeat('a', 101)])]],
			'icon not a string' => [[self::openReport(['icon' => 3])]],
			'unknown kind' => [[self::openReport(['kind' => 'api_call'])]],
			'create row without a node' => [[self::addTask(['nodeRelId' => null])]],
			'create row in a node of another application' => [[self::addTask(['nodeRelId' => 99])]],
			'create row values not a list' => [[self::addTask(['values' => ['5' => 'open']])]],
			'create row value without a column' => [[self::addTask(['values' => [['value' => 'open']]])]],
			'create row same column twice' => [[self::addTask(['values' => [['columnId' => 5], ['columnId' => 5]]])]],
			'create row value a list' => [[self::addTask(['values' => [['columnId' => 5, 'value' => ['a']]]])]],
			'create row too many values' => [[self::addTask(['values' => array_map(static fn (int $i): array => ['columnId' => $i], range(1, 51))])]],
			'create row opens a page of another application' => [[self::addTask(['page' => 'elsewhere'])]],
			'set value without a node' => [[self::setDone(['nodeRelId' => null])]],
			'set value in a node of another application' => [[self::setDone(['nodeRelId' => 99])]],
			'set value without a column' => [[self::setDone(['columnId' => 0])]],
			'set value to a list' => [[self::setDone(['value' => ['a']])]],
			'settings not an object' => [[self::openReport(['settings' => 'report'])]],
			'page of another application' => [[self::openReport(['settings' => ['page' => 'elsewhere']])]],
			'page named by id' => [[self::openReport(['settings' => ['page' => 7]])]],
		];
	}

	/**
	 * @dataProvider invalidActions
	 */
	public function testInvalidActionsAreRefused(array $actions): void {
		$this->expectException(BadRequestError::class);
		PageActions::normalize($actions, self::SLUGS, [20]);
	}

	public function testAtMostTwentyActions(): void {
		$actions = array_map(static fn (int $i): array => self::openReport(['id' => 'a' . $i]), range(1, 21));
		$this->expectException(BadRequestError::class);
		PageActions::normalize($actions, self::SLUGS);
	}

	public function testWithoutPageDropsOnlyActionsOpeningIt(): void {
		$actions = PageActions::normalize([self::openReport(), self::openReport(['id' => 'home', 'settings' => ['page' => 'dashboard']])], self::SLUGS);
		$left = PageActions::withoutPage($actions, 'report');
		$this->assertSame(['home'], array_column($left, 'id'));
		$this->assertNull(PageActions::withoutPage($left, 'dashboard'));
	}

	public function testWithoutPageKeepsACreateRowActionButDropsItsPage(): void {
		$actions = PageActions::normalize([self::addTask(), self::openReport()], self::SLUGS, [20]);
		$left = PageActions::withoutPage($actions, 'report');
		$this->assertSame(['add'], array_column($left, 'id'));
		$this->assertNull($left[0]['settings']['page']);
		$this->assertSame($left, PageActions::withoutPage($left, 'report'));
	}

	public function testWithoutNodeRelsDropsOnlyActionsWritingToThem(): void {
		$actions = PageActions::normalize([self::setDone(), self::addTask(['nodeRelId' => 21]), self::openReport()], self::SLUGS, [20, 21]);
		$left = PageActions::withoutNodeRels($actions, [20]);
		$this->assertSame(['add', 'report'], array_column($left, 'id'));
		$this->assertSame($left, PageActions::withoutNodeRels($left, [20]));
		$this->assertSame(['report'], array_column(PageActions::withoutNodeRels($left, [21]), 'id'));
	}

	public function testWithoutNodeRelsLeavesNullWhenNoneAreLeft(): void {
		$actions = PageActions::normalize([self::setDone(), self::addTask()], self::SLUGS, [20]);
		$this->assertNull(PageActions::withoutNodeRels($actions, [20]));
	}

	public function testWithoutColumnDropsASetValueOnItAndTrimsCreateRowValues(): void {
		$actions = PageActions::normalize([
			self::setDone(),
			array_merge(self::setDone(['columnId' => 6]), ['id' => 'other']),
			self::addTask(['values' => [['columnId' => 5, 'value' => 'open'], ['columnId' => 6, 'value' => 'x']]]),
			self::openReport(),
		], self::SLUGS, [20]);
		$left = PageActions::withoutColumn($actions, 5);
		$this->assertSame(['other', 'add', 'report'], array_column($left, 'id'));
		$this->assertSame([['columnId' => 6, 'value' => 'x']], $left[1]['settings']['values']);
		$this->assertSame($left, PageActions::withoutColumn($left, 5));
	}

	public function testWithoutColumnLeavesNullWhenNoneAreLeft(): void {
		$this->assertNull(PageActions::withoutColumn(PageActions::normalize([self::setDone()], self::SLUGS, [20]), 5));
	}

	public function testEncodeAndDecodeRoundTrip(): void {
		$actions = PageActions::normalize([self::openReport()], self::SLUGS);
		$this->assertSame($actions, PageActions::decode(PageActions::encode($actions)));
		$this->assertNull(PageActions::encode(null));
		$this->assertNull(PageActions::decode(null));
		$this->assertNull(PageActions::decode('not json'));
		$this->assertNull(PageActions::decode('[]'));
	}

	public function testWithoutDanglingKeepsActionsWhoseTargetsExist(): void {
		$actions = [self::openReport(), self::setDone(), self::addTask()];

		$this->assertSame($actions, PageActions::withoutDangling($actions, ['report'], [20], [5]));
	}

	public function testWithoutDanglingDropsAnOpenPageActionToAMissingPage(): void {
		$this->assertNull(PageActions::withoutDangling([self::openReport()], ['intake'], [20], [5]));
	}

	public function testWithoutDanglingDropsWritingActionsOnAMissingNode(): void {
		$this->assertSame(['report'], array_column(PageActions::withoutDangling([self::openReport(), self::setDone(), self::addTask()], ['report'], [21], [5]), 'id'));
	}

	public function testWithoutDanglingDropsASetValueActionOnAMissingColumnAndTrimsCreateRow(): void {
		$left = PageActions::withoutDangling([self::setDone(), self::addTask(['values' => [['columnId' => 5, 'value' => 'open'], ['columnId' => 6, 'value' => 'x']]])], ['report'], [20], [6]);

		$this->assertSame(['add'], array_column($left, 'id'));
		$this->assertSame([['columnId' => 6, 'value' => 'x']], $left[0]['settings']['values']);
	}

	public function testWithoutDanglingKeepsACreateRowActionThatOpensAMissingPage(): void {
		$left = PageActions::withoutDangling([self::addTask()], ['intake'], [20], [5]);

		$this->assertNull($left[0]['settings']['page']);
		$this->assertSame([['columnId' => 5, 'value' => 'open']], $left[0]['settings']['values']);
	}

	public function testColumnIdsListsEachWrittenColumnOnce(): void {
		$this->assertSame([5, 6], PageActions::columnIds([self::openReport(), self::setDone(), self::addTask(['values' => [['columnId' => 5, 'value' => 'a'], ['columnId' => 6, 'value' => 'b']]])]));
	}

	public function testForImportKeepsOpenPageActionsPointedAtTheImportedSlugs(): void {
		$imported = PageActions::forImport([self::openReport(), self::openReport(['id' => 'gone', 'settings' => ['page' => 'missing']]), self::setDone(), self::addTask(), 'junk'], ['report' => 'report-2']);

		$this->assertSame(['report'], array_column($imported, 'id'));
		$this->assertSame(['page' => 'report-2'], $imported[0]['settings']);
		$this->assertSame(['report-2'], array_column(array_column(PageActions::normalize($imported, ['report-2']), 'settings'), 'page'));
	}

	public function testForImportPointsWriteActionsAtTheImportedTableAndColumnsOnlyWhenAllCameAlong(): void {
		$exported = [
			self::setDone(),
			self::setDone(['columnId' => 7]),
			self::addTask(['values' => [['columnId' => 5, 'value' => 'open'], ['columnId' => 6, 'value' => 'high']], 'page' => 'missing']),
			self::addTask(['values' => [['columnId' => 5, 'value' => 'open'], ['columnId' => 7, 'value' => 'x']]]),
			self::setDone(['nodeRelId' => 21]),
		];

		$imported = PageActions::forImport($exported, ['report' => 'report-2'], [20 => 120], [5 => 105, 6 => 106]);

		$this->assertSame([
			['nodeRelId' => 120, 'columnId' => 105, 'value' => 'done'],
			['nodeRelId' => 120, 'values' => [['columnId' => 105, 'value' => 'open'], ['columnId' => 106, 'value' => 'high']], 'page' => null],
		], array_column($imported, 'settings'), 'an unmapped column or table drops the action, an unmapped page only the page');
		$this->assertCount(2, PageActions::normalize($imported, ['report-2'], [120]));
	}

	public function testForImportTakesNothingFromWhatIsNotAList(): void {
		$this->assertSame([], PageActions::forImport(null, ['report' => 'report']));
	}
}
