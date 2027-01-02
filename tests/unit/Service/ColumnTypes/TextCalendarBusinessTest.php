<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Service\ColumnTypes;

use OCA\Tables\Db\Column;
use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Service\CalendarItemService;
use OCA\Tables\Service\ColumnTypes\TextCalendarBusiness;
use OCP\IL10N;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class TextCalendarBusinessTest extends TestCase {
	private CalendarItemService&MockObject $items;
	private TextCalendarBusiness $business;
	private Column $column;

	protected function setUp(): void {
		$this->items = $this->createMock(CalendarItemService::class);
		$this->items->method('find')->willReturnCallback(fn (string $userId, string $uid): array => match (true) {
			$userId === 'alice' && $uid === 'hearing-1' => $this->item($uid, 'event'),
			$userId === 'alice' && $uid === 'todo-1' => $this->item($uid, 'task'),
			$userId === 'alice' && $uid === '<hearing 2>' => $this->item($uid, 'event'),
			default => ['uid' => $uid, 'available' => false, 'type' => null, 'title' => null, 'start' => null, 'end' => null, 'calendar' => null],
		});
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnArgument(0);
		$this->business = new TextCalendarBusiness($this->createMock(LoggerInterface::class), $this->items, $l10n);
		$this->column = new Column();
		$this->column->setTitle('Hearing');
		$this->column->setType(Column::TYPE_TEXT);
		$this->column->setSubtype(Column::SUBTYPE_TEXT_CALENDAR);
	}

	public function testTheUidIsStoredAsText(): void {
		$this->assertSame('"hearing-1"', $this->business->parseValue('hearing-1', $this->column));
		$this->assertSame('""', $this->business->parseValue(null, $this->column));
		$this->assertSame('""', $this->business->parseValue(str_repeat('x', 256), $this->column));
		$this->assertSame(json_encode('<event> 1@example.com'), $this->business->parseValue('<event> 1@example.com', $this->column));
	}

	public function testAUidWithWhitespaceAndAngleBracketsIsAccepted(): void {
		$this->business->validateValue('<hearing 2>', $this->column, 'alice', 3, 7);
		$this->addToAssertionCount(1);
	}

	public function testAUidOverTheColumnLengthIsRefused(): void {
		$this->items->expects($this->never())->method('find');

		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage('must be a UID of at most 255 characters');
		$this->business->validateValue(str_repeat('x', 256), $this->column, 'alice', 3, 7);
	}

	public function testAReadableItemIsAccepted(): void {
		$this->business->validateValue('hearing-1', $this->column, 'alice', 3, 7);
		$this->business->validateValue('', $this->column, 'bob', 3, 7);
		$this->addToAssertionCount(1);
	}

	public function testAnItemTheWriterCannotReadIsRefused(): void {
		$this->expectException(BadRequestError::class);
		$this->business->validateValue('hearing-1', $this->column, 'bob', 3, 7);
	}

	public function testACellAsItReadsIsWrittenBackAsItsUid(): void {
		$asItReads = ['uid' => 'hearing-1', 'available' => true, 'title' => 'Shown'];

		$this->assertSame('"hearing-1"', $this->business->parseValue($asItReads, $this->column));
		$this->assertTrue($this->business->canBeParsed($asItReads, $this->column));
		$this->business->validateValue($asItReads, $this->column, 'alice', 3, 7);
	}

	public function testAnArrayWithoutAUidIsRefused(): void {
		$this->items->expects($this->never())->method('find');

		$this->assertFalse($this->business->canBeParsed(['title' => 'x'], $this->column));
		$this->expectException(BadRequestError::class);
		$this->business->validateValue(['uid' => 42], $this->column, 'alice', 3, 7);
	}

	public function testAColumnWithoutKindsAcceptsEventsAndTasks(): void {
		$this->business->validateValue('hearing-1', $this->column, 'alice', 3, 7);
		$this->business->validateValue('todo-1', $this->column, 'alice', 3, 7);
		$this->addToAssertionCount(1);
	}

	public function testATaskColumnRefusesAnEvent(): void {
		$this->column->setCustomSettings(json_encode(['calendarKinds' => ['task']]));
		$this->business->validateValue('todo-1', $this->column, 'alice', 3, 7);

		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage('only holds tasks');
		$this->business->validateValue('hearing-1', $this->column, 'alice', 3, 7);
	}

	public function testAnEventColumnRefusesATask(): void {
		$this->column->setCustomSettings(json_encode(['calendarKinds' => ['event']]));

		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage('only holds events');
		$this->business->validateValue('todo-1', $this->column, 'alice', 3, 7);
	}

	public function testCanBeParsed(): void {
		$this->assertTrue($this->business->canBeParsed('hearing-1', $this->column));
		$this->assertTrue($this->business->canBeParsed(null, $this->column));
		$this->assertFalse($this->business->canBeParsed(str_repeat('x', 300), $this->column));
	}

	private function item(string $uid, string $type): array {
		return ['uid' => $uid, 'available' => true, 'type' => $type, 'title' => 'Item', 'start' => null, 'end' => null, 'calendar' => 'Work'];
	}
}
