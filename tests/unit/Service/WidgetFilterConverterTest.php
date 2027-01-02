<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Service;

use OCA\Tables\Db\Column;
use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Service\WidgetFilterConverter;
use PHPUnit\Framework\TestCase;

final class WidgetFilterConverterTest extends TestCase {
	private static function column(int $id, string $technicalName, string $type = Column::TYPE_TEXT, string $subtype = ''): Column {
		$column = new Column();
		$column->setId($id);
		$column->setTechnicalName($technicalName);
		$column->setType($type);
		$column->setSubtype($subtype);
		return $column;
	}

	public function testAFlatListBecomesOneGroupWithTheSameConditions(): void {
		$columns = [self::column(11, 'status', Column::TYPE_SELECTION), self::column(12, 'tags', Column::TYPE_SELECTION, 'multi'), self::column(13, 'amount', Column::TYPE_NUMBER)];
		$flat = [
			['field' => 'status', 'operator' => '', 'value' => '1'],
			['field' => '13', 'operator' => 'is-greater-than', 'value' => '5'],
			['field' => 'tags', 'operator' => '', 'value' => '2'],
			['field' => 'createdAt', 'operator' => 'is-lower-than', 'value' => '2026-12-01'],
		];

		$this->assertTrue(WidgetFilterConverter::needsConversion($flat));
		$this->assertSame([[
			['columnId' => 11, 'operator' => 'is-equal', 'value' => '1'],
			['columnId' => 13, 'operator' => 'is-greater-than', 'value' => '5'],
			['columnId' => 12, 'operator' => 'contains-item', 'value' => '2'],
			['columnId' => Column::TYPE_META_CREATED_AT, 'operator' => 'is-lower-than', 'value' => '2026-12-01'],
		]], WidgetFilterConverter::toGroups($flat, $columns));
	}

	public function testGroupsByTechnicalNameGetColumnIdsAndBackForAManifest(): void {
		$columns = [self::column(21, 'status'), self::column(22, 'owner')];
		$portable = [[['column' => 'status', 'operator' => 'is-equal', 'value' => 'open']], [['column' => 'owner', 'operator' => 'is-empty', 'value' => ''], ['columnId' => Column::TYPE_META_ID, 'operator' => 'is-greater-than', 'value' => '3']]];

		$groups = WidgetFilterConverter::toGroups($portable, $columns);

		$this->assertSame([[['columnId' => 21, 'operator' => 'is-equal', 'value' => 'open']], [['columnId' => 22, 'operator' => 'is-empty', 'value' => ''], ['columnId' => Column::TYPE_META_ID, 'operator' => 'is-greater-than', 'value' => '3']]], $groups);
		$this->assertFalse(WidgetFilterConverter::needsConversion($groups));
		$this->assertSame($portable, WidgetFilterConverter::toPortable($groups, [21 => 'status', 22 => 'owner']));
	}

	public function testAGroupWithAColumnTheManifestDoesNotNameIsLeftOutWhole(): void {
		$groups = [
			[['columnId' => 21, 'operator' => 'is-equal', 'value' => 'open'], ['columnId' => 99, 'operator' => 'is-equal', 'value' => 'me']],
			[['columnId' => 21, 'operator' => 'is-equal', 'value' => 'new']],
		];

		$this->assertSame([[['column' => 'status', 'operator' => 'is-equal', 'value' => 'new']]], WidgetFilterConverter::toPortable($groups, [21 => 'status']));
	}

	public function testAListValueIsRefusedRatherThanComparedWithNothing(): void {
		$this->expectException(BadRequestError::class);
		WidgetFilterConverter::toGroups([['field' => 'tags', 'operator' => 'contains-item', 'value' => ['a', 'b']]], [self::column(12, 'tags', Column::TYPE_SELECTION, 'multi')]);
	}

	public function testAFieldThatIsNoColumnOfTheSourceIsRefused(): void {
		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage('nosuch');
		WidgetFilterConverter::toGroups([['field' => 'nosuch', 'operator' => 'is-equal', 'value' => 'x']], [self::column(1, 'status')]);
	}
}
