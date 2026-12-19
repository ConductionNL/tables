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
			'kind not served yet' => [[self::openReport(['kind' => 'create_row'])]],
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

	public function testEncodeAndDecodeRoundTrip(): void {
		$actions = PageActions::normalize([self::openReport()], self::SLUGS);
		$this->assertSame($actions, PageActions::decode(PageActions::encode($actions)));
		$this->assertNull(PageActions::encode(null));
		$this->assertNull(PageActions::decode(null));
		$this->assertNull(PageActions::decode('not json'));
		$this->assertNull(PageActions::decode('[]'));
	}
}
