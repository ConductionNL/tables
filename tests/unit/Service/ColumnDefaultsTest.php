<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Service;

use DateTimeImmutable;
use DateTimeZone;
use OCA\Tables\Db\Column;
use OCA\Tables\Model\RowDataInput;
use OCA\Tables\Service\ColumnDefaults;
use OCP\IDateTimeZone;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ColumnDefaultsTest extends TestCase {
	private ColumnDefaults $defaults;
	private DateTimeZone $zone;

	protected function setUp(): void {
		parent::setUp();
		$this->zone = new DateTimeZone('Pacific/Auckland');
		$dateTimeZone = $this->createMock(IDateTimeZone::class);
		$dateTimeZone->method('getTimeZone')->willReturn($this->zone);
		$this->defaults = new ColumnDefaults($dateTimeZone);
	}

	private static function column(int $id, string $type, string $subtype, callable $configure): Column {
		$column = new Column();
		$column->setId($id);
		$column->setType($type);
		$column->setSubtype($subtype);
		$configure($column);
		return $column;
	}

	public static function staticDefaults(): array {
		return [
			'text line' => [Column::TYPE_TEXT, Column::SUBTYPE_TEXT_LINE, static fn (Column $c) => $c->setTextDefault('n/a'), 'n/a'],
			'empty text' => [Column::TYPE_TEXT, Column::SUBTYPE_TEXT_LINE, static fn (Column $c) => $c->setTextDefault(''), null],
			'number' => [Column::TYPE_NUMBER, '', static fn (Column $c) => $c->setNumberDefault(7.5), 7.5],
			'number zero' => [Column::TYPE_NUMBER, '', static fn (Column $c) => $c->setNumberDefault(0.0), 0.0],
			'no number' => [Column::TYPE_NUMBER, '', static fn (Column $c) => $c->setNumberDefault(null), null],
			'selection' => [Column::TYPE_SELECTION, '', static fn (Column $c) => $c->setSelectionDefault('2'), 2],
			'selection encoded twice' => [Column::TYPE_SELECTION, '', static fn (Column $c) => $c->setSelectionDefault('"2"'), 2],
			'multi selection' => [Column::TYPE_SELECTION, Column::SUBTYPE_MULTI, static fn (Column $c) => $c->setSelectionDefault('[1,3]'), [1, 3]],
			'multi selection encoded twice' => [Column::TYPE_SELECTION, Column::SUBTYPE_MULTI, static fn (Column $c) => $c->setSelectionDefault('"[1]"'), [1]],
			'empty multi selection' => [Column::TYPE_SELECTION, Column::SUBTYPE_MULTI, static fn (Column $c) => $c->setSelectionDefault('[]'), null],
			'checked checkbox' => [Column::TYPE_SELECTION, Column::SUBTYPE_SELECTION_CHECK, static fn (Column $c) => $c->setSelectionDefault('true'), 'true'],
			'unchecked checkbox' => [Column::TYPE_SELECTION, Column::SUBTYPE_SELECTION_CHECK, static fn (Column $c) => $c->setSelectionDefault('false'), null],
			'date without default' => [Column::TYPE_DATETIME, Column::SUBTYPE_DATETIME_DATE, static fn (Column $c) => $c->setDatetimeDefault(''), null],
			'user' => [Column::TYPE_USERGROUP, '', static fn (Column $c) => $c->setUsergroupDefault('[{"id":"bob","type":0}]'), [['id' => 'bob', 'type' => 0]]],
			'user, me' => [Column::TYPE_USERGROUP, '', static fn (Column $c) => $c->setUsergroupDefault('[{"id":"@me","type":0},{"id":"staff","type":1}]'), [['id' => 'alice', 'type' => 0], ['id' => 'staff', 'type' => 1]]],
			'no user' => [Column::TYPE_USERGROUP, '', static fn (Column $c) => $c->setUsergroupDefault('[]'), null],
			'file' => [Column::TYPE_FILE, '', static fn (Column $c) => null, null],
		];
	}

	#[DataProvider('staticDefaults')]
	public function testTheDefaultOfEachColumnTypeIsTheValueARowCreateTakes(string $type, string $subtype, callable $configure, mixed $expected): void {
		$this->assertSame($expected, $this->defaults->valueFor(self::column(1, $type, $subtype, $configure), 'alice'));
	}

	/**
	 * @return array<string, array{0: ?string, 1: string, 2: mixed}>
	 */
	public static function meWithoutAUser(): array {
		return [
			'empty user, me and a group' => ['', '[{"id":"@me","type":0},{"id":"staff","type":1}]', [['id' => 'staff', 'type' => 1]]],
			'no user, me and a group' => [null, '[{"id":"@me","type":0},{"id":"staff","type":1}]', [['id' => 'staff', 'type' => 1]]],
			'empty user, me only' => ['', '[{"id":"@me","type":0}]', null],
			'no user, me only' => [null, '[{"id":"@me","type":0}]', null],
		];
	}

	/**
	 * A row created without a user, as through a public form, leaves "@me" out of a user default.
	 */
	#[DataProvider('meWithoutAUser')]
	public function testMeIsLeftOutWithoutAUser(?string $userId, string $default, mixed $expected): void {
		$column = self::column(1, Column::TYPE_USERGROUP, '', static fn (Column $c) => $c->setUsergroupDefault($default));
		$this->assertSame($expected, $this->defaults->valueFor($column, $userId));
	}

	public static function dynamicDefaults(): array {
		return [
			'date today' => [Column::SUBTYPE_DATETIME_DATE, 'today', 'Y-m-d'],
			'date and time now' => ['', 'now', 'Y-m-d H:i'],
			'time now' => [Column::SUBTYPE_DATETIME_TIME, 'now', 'H:i'],
		];
	}

	#[DataProvider('dynamicDefaults')]
	public function testTodayAndNowAreResolvedInTheTimeZoneOfTheUser(string $subtype, string $default, string $format): void {
		$before = (new DateTimeImmutable('now', $this->zone))->format($format);
		$value = $this->defaults->valueFor(self::column(1, Column::TYPE_DATETIME, $subtype, static fn (Column $c) => $c->setDatetimeDefault($default)), 'alice');
		$after = (new DateTimeImmutable('now', $this->zone))->format($format);
		$this->assertContains($value, [$before, $after]);
	}

	public function testOnlyColumnsLeftOutGetTheirDefault(): void {
		$columns = [
			self::column(1, Column::TYPE_TEXT, Column::SUBTYPE_TEXT_LINE, static fn (Column $c) => $c->setTextDefault('given')),
			self::column(2, Column::TYPE_TEXT, Column::SUBTYPE_TEXT_LINE, static fn (Column $c) => $c->setTextDefault('kept empty')),
			self::column(3, Column::TYPE_SELECTION, '', static fn (Column $c) => $c->setSelectionDefault('1')),
			self::column(4, Column::TYPE_TEXT, Column::SUBTYPE_TEXT_LINE, static fn (Column $c) => $c->setTextDefault('named empty')),
			self::column(5, Column::TYPE_TEXT, Column::SUBTYPE_TEXT_LINE, static fn (Column $c) => $c->setTextDefault(null)),
		];
		$data = (new RowDataInput())->add(1, 'mine')->add(2, '');

		$filled = $this->defaults->fill($data, $columns, 'alice', [4]);

		$cells = [];
		foreach ($filled as $cell) {
			$cells[$cell['columnId']] = $cell['value'];
		}
		$this->assertSame([1 => 'mine', 2 => '', 3 => 1], $cells);
	}
}
