<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Helper;

use OCA\Tables\Db\Page;
use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Helper\PageSidebar;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class PageSidebarTest extends TestCase {
	private const COLUMNS = [11, 12, 13];

	public function testATabListKeepsItsOrderVisibilityAndColumns(): void {
		$this->assertSame(
			[
				['tab' => 'relations', 'visible' => true, 'columnIds' => [12]],
				['tab' => 'files', 'visible' => false, 'columnIds' => []],
				['tab' => 'activity', 'visible' => true, 'columnIds' => []],
			],
			PageSidebar::normalize([
				['tab' => 'relations', 'columnIds' => [12, 12], 'extra' => 1],
				['tab' => 'files', 'visible' => false],
				['tab' => 'activity', 'visible' => true],
			], self::COLUMNS),
		);
	}

	public function testNullOrAnEmptyListIsTheDefaultSidebar(): void {
		$this->assertNull(PageSidebar::normalize(null, self::COLUMNS));
		$this->assertNull(PageSidebar::normalize([], self::COLUMNS));
		$this->assertSame(['files', 'relations', 'activity'], array_column(PageSidebar::effective(null), 'tab'));
	}

	public static function refusedSidebars(): array {
		return [
			'not a list' => [['tab' => 'files']],
			'an unknown tab' => [[['tab' => 'mails']]],
			'a tab twice' => [[['tab' => 'files'], ['tab' => 'files']]],
			'visible is no boolean' => [[['tab' => 'files', 'visible' => 'yes']]],
			'a column of another table' => [[['tab' => 'files', 'columnIds' => [99]]]],
			'a column id that is no integer' => [[['tab' => 'relations', 'columnIds' => ['12']]]],
			'activity reads no columns' => [[['tab' => 'activity', 'columnIds' => [11]]]],
		];
	}

	#[DataProvider('refusedSidebars')]
	public function testARequestThatDoesNotFitIsRefused(mixed $tabs): void {
		$this->expectException(BadRequestError::class);
		PageSidebar::normalize($tabs, self::COLUMNS);
	}

	public function testTabsThatAreNotListedFollowInTheDefaultOrder(): void {
		$tabs = PageSidebar::effective([['tab' => 'activity', 'visible' => false, 'columnIds' => []]]);

		$this->assertSame([['activity', false], ['files', true], ['relations', true]], array_map(static fn (array $tab): array => [$tab['tab'], $tab['visible']], $tabs));
	}

	public function testADeletedColumnLeavesEveryTab(): void {
		$tabs = PageSidebar::withoutColumn([
			['tab' => 'files', 'visible' => true, 'columnIds' => [11, 12]],
			['tab' => 'relations', 'visible' => true, 'columnIds' => [12]],
		], 12);

		$this->assertSame([[11], []], array_column($tabs, 'columnIds'));
		$this->assertSame([true, false], array_column($tabs, 'visible'), 'a tab that lost the last column it was limited to is hidden, not widened to every column');
	}

	public function testATabThatReadsEveryColumnStaysAsItIsWhenAColumnIsDeleted(): void {
		$tabs = PageSidebar::withoutColumn([['tab' => 'relations', 'visible' => true, 'columnIds' => []]], 12);

		$this->assertSame([['tab' => 'relations', 'visible' => true, 'columnIds' => []]], $tabs);
	}

	public function testThePageStoresTheSidebarAsJsonTextAndReadsItBack(): void {
		$page = new Page();
		$page->setSidebarList([['tab' => 'relations', 'visible' => true, 'columnIds' => [12]]]);

		$this->assertSame('[{"tab":"relations","visible":true,"columnIds":[12]}]', $page->getSidebar());
		$this->assertSame([['tab' => 'relations', 'visible' => true, 'columnIds' => [12]]], $page->getSidebarList());
		$this->assertSame(['relations', 'files', 'activity'], array_column($page->jsonSerialize()['sidebar'], 'tab'));

		$page->setSidebar('not json');
		$this->assertNull($page->getSidebarList(), 'a broken stored value reads as the default sidebar');
	}

	public function testAnImportedSidebarReadsTheImportedColumnsAndDropsTheOthers(): void {
		$this->assertSame(
			[['tab' => 'relations', 'visible' => false, 'columnIds' => [112]], ['tab' => 'files', 'visible' => false, 'columnIds' => []], ['tab' => 'activity', 'visible' => true, 'columnIds' => []]],
			PageSidebar::forImport([
				['tab' => 'relations', 'visible' => false, 'columnIds' => [12, 77]],
				['tab' => 'files', 'visible' => true, 'columnIds' => [78]],
				['tab' => 'activity', 'visible' => true],
			], [12 => 112]),
			'a tab none of whose columns came along is hidden, not widened to every column',
		);
		$this->assertNull(PageSidebar::forImport([['tab' => 'mails']], [12 => 112]), 'a sidebar that does not fit is left out, not the page');
		$this->assertNull(PageSidebar::forImport(null, []));
	}
}
