<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Helper;

use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Helper\PageListSettings;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class PageListSettingsTest extends TestCase {
	private const COLUMNS = [11, 12, 13];

	public function testNullOrAnEmptyObjectIsTheViewsOwnList(): void {
		$this->assertNull(PageListSettings::normalize(null, self::COLUMNS));
		$this->assertNull(PageListSettings::normalize([], self::COLUMNS));
	}

	public function testSettingsAreKeptInTheirOrderWithDefaults(): void {
		$this->assertSame(
			['columns' => [13, 11], 'sort' => [['columnId' => 12, 'mode' => 'DESC'], ['columnId' => 11, 'mode' => 'ASC']], 'quickFilters' => [12], 'opensDetail' => true],
			PageListSettings::normalize(['columns' => [13, 11, 13], 'sort' => [['columnId' => 12, 'mode' => 'DESC'], ['columnId' => 11]], 'quickFilters' => [12]], self::COLUMNS),
		);
		$this->assertSame(
			['columns' => [], 'sort' => [], 'quickFilters' => [], 'opensDetail' => false],
			PageListSettings::normalize(['opensDetail' => false], self::COLUMNS),
		);
	}

	#[DataProvider('refusals')]
	public function testARequestThatDoesNotFitIsRefused(mixed $settings, string $message): void {
		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage($message);
		PageListSettings::normalize($settings, self::COLUMNS);
	}

	public static function refusals(): array {
		return [
			'a list instead of an object' => [[11, 12], 'must be an object'],
			'an unknown key' => [['layout' => 'cards'], 'do not know: layout'],
			'a column the page does not show' => [['columns' => [99]], 'does not show'],
			'a quick filter the page does not show' => [['quickFilters' => [99]], 'does not show'],
			'too many columns' => [['columns' => range(1, PageListSettings::MAX_COLUMNS + 1)], 'at most 50'],
			'a sort rule on a column the page does not show' => [['sort' => [['columnId' => 99]]], 'Sort rule 0'],
			'a sort mode that is neither ASC nor DESC' => [['sort' => [['columnId' => 11, 'mode' => 'up']]], 'ASC or DESC'],
			'a column sorted twice' => [['sort' => [['columnId' => 11], ['columnId' => 11, 'mode' => 'DESC']]], 'twice'],
			'too many sort rules' => [['sort' => [['columnId' => 11], ['columnId' => 12], ['columnId' => 13], ['columnId' => 11]]], 'at most 3 rules'],
			'opensDetail that is not a boolean' => [['opensDetail' => 'yes'], 'true or false'],
		];
	}

	public function testADeletedColumnLeavesEveryPart(): void {
		$settings = PageListSettings::normalize(['columns' => [11, 12], 'sort' => [['columnId' => 12, 'mode' => 'DESC']], 'quickFilters' => [12, 13], 'opensDetail' => false], self::COLUMNS);
		$this->assertSame(
			['columns' => [11], 'sort' => [], 'quickFilters' => [13], 'opensDetail' => false],
			PageListSettings::withoutColumn($settings, 12),
		);
	}

	public function testTheJsonTextRoundTrips(): void {
		$settings = PageListSettings::normalize(['columns' => [12], 'sort' => [['columnId' => 11, 'mode' => 'DESC']]], self::COLUMNS);
		$this->assertSame($settings, PageListSettings::decode(PageListSettings::encode($settings)));
		$this->assertNull(PageListSettings::encode(null));
		$this->assertNull(PageListSettings::decode(null));
	}

	public function testABrokenStoredValueReadsAsTheViewsOwnList(): void {
		$this->assertNull(PageListSettings::decode('{not json'));
		$this->assertNull(PageListSettings::decode('{"opensDetail":"yes"}'));
	}

	public function testOnlyTheGivenColumnsStayInEveryPart(): void {
		$settings = ['columns' => [1, 2, 3], 'sort' => [['columnId' => 3, 'mode' => 'DESC'], ['columnId' => 1, 'mode' => 'ASC']], 'quickFilters' => [3, 2], 'opensDetail' => false];

		$this->assertSame(
			['columns' => [1, 2], 'sort' => [['columnId' => 1, 'mode' => 'ASC']], 'quickFilters' => [2], 'opensDetail' => false],
			PageListSettings::onlyColumns($settings, [1, 2]),
		);
		$this->assertSame($settings, PageListSettings::onlyColumns($settings, [1, 2, 3]));
	}

	public function testImportedSettingsNameTheirColumnsByTheIdsOfTheTechnicalNames(): void {
		$manifest = ['columns' => ['budget', 'gone', 'name'], 'sort' => [['column' => 'gone', 'mode' => 'ASC'], ['column' => 'budget', 'mode' => 'DESC']], 'quickFilters' => ['name', 'gone'], 'opensDetail' => false];
		$map = ['name' => 21, 'budget' => 22];

		$this->assertSame(
			['columns' => [22, 21], 'sort' => [['columnId' => 22, 'mode' => 'DESC']], 'quickFilters' => [21], 'opensDetail' => false],
			PageListSettings::forImport($manifest, $map),
		);
		$this->assertSame(['gone'], PageListSettings::unknownColumns($manifest, $map));
		$this->assertNull(PageListSettings::forImport(null, $map));
		$this->assertNull(PageListSettings::forImport(['opensDetail' => 'yes'], $map));
	}
}
