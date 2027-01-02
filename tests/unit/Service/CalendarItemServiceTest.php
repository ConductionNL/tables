<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Service;

use DateTimeImmutable;
use OCA\Tables\Service\CalendarItemService;
use OCP\Calendar\ICalendar;
use OCP\Calendar\IManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class CalendarItemServiceTest extends TestCase {
	private IManager&MockObject $manager;
	private CalendarItemService $service;

	protected function setUp(): void {
		$this->manager = $this->createMock(IManager::class);
		$this->service = new CalendarItemService($this->manager, $this->createMock(LoggerInterface::class));
	}

	public function testAnEventIsFoundByItsUidInTheUsersCalendars(): void {
		$empty = $this->calendar('Personal', []);
		$work = $this->calendar('Work', [[
			'uid' => 'hearing-1',
			'type' => 'VEVENT',
			'objects' => [[
				'SUMMARY' => ['Hearing', []],
				'DTSTART' => [new DateTimeImmutable('2027-01-12T09:00:00+00:00'), []],
				'DTEND' => [new DateTimeImmutable('2027-01-12T10:00:00+00:00'), []],
			]],
		]]);
		$this->manager->expects($this->once())->method('getCalendarsForPrincipal')->with('principals/users/alice')->willReturn([$empty, $work]);

		$item = $this->service->find('alice', 'hearing-1');

		$this->assertSame([
			'uid' => 'hearing-1',
			'available' => true,
			'type' => 'event',
			'title' => 'Hearing',
			'start' => '2027-01-12T09:00:00+00:00',
			'end' => '2027-01-12T10:00:00+00:00',
			'calendar' => 'Work',
		], $item);
		$this->service->find('alice', 'hearing-1');
	}

	public function testARepeatablePropertyUsesItsFirstValue(): void {
		$this->manager->method('getCalendarsForPrincipal')->willReturn([$this->calendar('Work', [[
			'uid' => 'visit-1',
			'type' => 'VEVENT',
			'objects' => [['SUMMARY' => [['Visit', []], ['Second', []]]]],
		]])]);

		$this->assertSame('Visit', $this->service->find('alice', 'visit-1')['title']);
	}

	public function testATaskUsesItsDueTime(): void {
		$this->manager->method('getCalendarsForPrincipal')->willReturn([$this->calendar('Tasks', [[
			'uid' => 'todo-1',
			'type' => 'VTODO',
			'objects' => [['SUMMARY' => [['File the report', []]], 'DUE' => [[new DateTimeImmutable('2027-02-01T17:00:00+00:00'), []]]]],
		]])]);

		$item = $this->service->find('alice', 'todo-1');

		$this->assertSame('task', $item['type']);
		$this->assertSame('2027-02-01T17:00:00+00:00', $item['start']);
		$this->assertNull($item['end']);
	}

	public function testAnAllDayItemHasADateWithoutTime(): void {
		$value = new \Sabre\VObject\Parameter(new \Sabre\VObject\Component\VCalendar(), 'VALUE', 'DATE');
		$this->manager->method('getCalendarsForPrincipal')->willReturn([$this->calendar('Tasks', [[
			'uid' => 'todo-2',
			'type' => 'VTODO',
			'objects' => [['SUMMARY' => [['Renew the permit', []]], 'DUE' => [[new DateTimeImmutable('2027-01-15T00:00:00+00:00'), ['VALUE' => $value]]]]],
		], [
			'uid' => 'day-1',
			'type' => 'VEVENT',
			'objects' => [['SUMMARY' => [['Open day', []]], 'DTSTART' => [new DateTimeImmutable('2027-01-20T00:00:00+00:00'), ['VALUE' => 'DATE']], 'DTEND' => [new DateTimeImmutable('2027-01-21T00:00:00+00:00'), ['VALUE' => 'DATE']]]],
		]])]);

		$this->assertSame('2027-01-15', $this->service->find('alice', 'todo-2')['start']);
		$day = $this->service->find('alice', 'day-1');
		$this->assertSame(['2027-01-20', '2027-01-21'], [$day['start'], $day['end']]);
	}

	public function testTheCalendarsOfAUserAreListedOncePerRequest(): void {
		$this->manager->expects($this->once())->method('getCalendarsForPrincipal')->willReturn([$this->calendar('Work', [])]);

		$this->service->find('alice', 'a-1');
		$this->service->find('alice', 'a-2');
		$this->service->search('alice', 'x', 5, ['event', 'task']);
	}

	public function testAnItemTheUserCannotSeeIsUnavailable(): void {
		$this->manager->method('getCalendarsForPrincipal')->willReturn([$this->calendar('Personal', [])]);

		$item = $this->service->find('bob', 'hearing-1');

		$this->assertFalse($item['available']);
		$this->assertSame('hearing-1', $item['uid']);
		$this->assertNull($item['title']);
	}

	public function testAFailingCalendarDoesNotFailTheLookup(): void {
		$broken = $this->createMock(ICalendar::class);
		$broken->method('search')->willThrowException(new \RuntimeException('backend down'));
		$this->manager->method('getCalendarsForPrincipal')->willReturn([$broken]);

		$this->assertFalse($this->service->find('alice', 'hearing-1')['available']);
	}

	public function testAPublicReaderSeesNothing(): void {
		$this->manager->expects($this->never())->method('getCalendarsForPrincipal');

		$this->assertFalse($this->service->find('', 'hearing-1')['available']);
	}

	public function testResolveCellsReplacesOnlyCalendarCells(): void {
		$this->manager->method('getCalendarsForPrincipal')->willReturn([]);
		$row = ['id' => 7, 'data' => [['columnId' => 1, 'value' => 'hearing-1'], ['columnId' => 2, 'value' => 'text'], ['columnId' => 1, 'value' => '']]];

		$resolved = $this->service->resolveCells($row, [1], 'alice');

		$this->assertFalse($resolved['data'][0]['value']['available']);
		$this->assertSame('text', $resolved['data'][1]['value']);
		$this->assertSame('', $resolved['data'][2]['value']);
	}

	public function testSearchReturnsItemsFromEveryCalendarUpToTheLimit(): void {
		$work = $this->calendar('Work', [
			['uid' => 'a', 'type' => 'VEVENT', 'objects' => [['SUMMARY' => ['Hearing A', []]]]],
			['uid' => 'b', 'type' => 'VEVENT', 'objects' => [['SUMMARY' => ['Hearing B', []]]]],
		]);
		$tasks = $this->calendar('Tasks', [
			['uid' => 'c', 'type' => 'VTODO', 'objects' => [['SUMMARY' => ['Hearing notes', []]]]],
		]);
		$this->manager->method('getCalendarsForPrincipal')->willReturn([$work, $tasks]);

		$this->assertSame(['a', 'b', 'c'], array_column($this->service->search('alice', 'Hearing', 10), 'uid'));
		$this->assertSame(['a', 'b'], array_column($this->service->search('alice', 'Hearing', 2), 'uid'));
		$this->assertSame([], $this->service->search('', 'Hearing', 10));
	}

	public function testSearchReturnsOnlyTheAskedKinds(): void {
		$mixed = $this->calendar('Work', [
			['uid' => 'a', 'type' => 'VEVENT', 'objects' => [['SUMMARY' => ['Hearing A', []]]]],
			['uid' => 'c', 'type' => 'VTODO', 'objects' => [['SUMMARY' => ['Hearing notes', []]]]],
		]);
		$this->manager->method('getCalendarsForPrincipal')->willReturn([$mixed]);

		$this->assertSame(['c'], array_column($this->service->search('alice', 'Hearing', 10, ['task']), 'uid'));
		$this->assertSame(['a'], array_column($this->service->search('alice', 'Hearing', 10, ['event']), 'uid'));
		$this->assertSame(['a', 'c'], array_column($this->service->search('alice', 'Hearing', 10, ['event', 'task']), 'uid'));
	}

	public function testATypesFilterIsPassedOnlyForOneKind(): void {
		$calendar = $this->createMock(ICalendar::class);
		$calendar->expects($this->exactly(2))->method('search')
			->willReturnCallback(function (string $pattern, array $properties, array $options): array {
				static $call = 0;
				$call++;
				$this->assertSame($call === 1 ? ['types' => ['VTODO']] : [], $options);
				return [];
			});
		$this->manager->method('getCalendarsForPrincipal')->willReturn([$calendar]);

		$this->service->search('alice', 'x', 5, ['task']);
		$this->service->search('alice', 'x', 5);
	}

	/**
	 * @return list<array{0: mixed, 1: bool}>
	 */
	public static function kinds(): array {
		return [[['event'], true], [['task'], true], [['event', 'task'], true], [[], false], [['event', 'event'], false], [['meeting'], false], [[1], false], ['event', false], [['a' => 'event'], false]];
	}

	#[DataProvider('kinds')]
	public function testValidKinds(mixed $kinds, bool $expected): void {
		$this->assertSame($expected, CalendarItemService::isValidKinds($kinds));
	}

	public function testAcceptedKindsDefaultToBoth(): void {
		$this->assertSame(['event', 'task'], CalendarItemService::acceptedKinds([]));
		$this->assertSame(['event', 'task'], CalendarItemService::acceptedKinds(['calendarKinds' => 'nonsense']));
		$this->assertSame(['task'], CalendarItemService::acceptedKinds(['calendarKinds' => ['task']]));
		$this->assertSame(['event', 'task'], CalendarItemService::acceptedKinds(['calendarKinds' => ['task', 'event']]));
	}

	/**
	 * @return list<array{0: mixed, 1: bool}>
	 */
	public static function uids(): array {
		return [['abc-123@example.com', true], ['', false], [str_repeat('a', 256), false], [str_repeat('a', 255), true], ["a\nb", true], [42, false], [null, false], ['urn:uuid:0f2c4a1e-9b1d-4c6e-8a3f-5d7e9b1c2a4f', true], ['uid with spaces <x>', true], ['<abc>', true]];
	}

	#[DataProvider('uids')]
	public function testWellFormedUids(mixed $uid, bool $expected): void {
		$this->assertSame($expected, CalendarItemService::isWellFormedUid($uid));
	}

	private function calendar(string $name, array $results): ICalendar&MockObject {
		$calendar = $this->createMock(ICalendar::class);
		$calendar->method('getDisplayName')->willReturn($name);
		$calendar->method('search')->willReturnCallback(
			fn (string $pattern, array $properties, array $options, ?int $limit = null): array => array_slice(array_values(array_filter(
				$results,
				fn (array $result): bool => isset($options['uid']) ? $result['uid'] === $options['uid'] : str_contains((string)($result['objects'][0]['SUMMARY'][0] ?? ''), $pattern),
			)), 0, $limit),
		);
		return $calendar;
	}
}
