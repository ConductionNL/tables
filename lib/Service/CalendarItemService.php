<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Service;

use OCP\Calendar\ICalendar;
use OCP\Calendar\IManager;
use Psr\Log\LoggerInterface;

/**
 * Looks up calendar events and tasks by their iCalendar UID in the calendars a user can
 * read, through the server's calendar interface.
 *
 * @psalm-type TablesCalendarItem = array{
 *   uid: string,
 *   available: bool,
 *   type: 'event'|'task'|null,
 *   title: ?string,
 *   start: ?string,
 *   end: ?string,
 *   calendar: ?string,
 * }
 */
class CalendarItemService {
	public const MAX_UID_LENGTH = 255;

	/** @var array<string, TablesCalendarItem> */
	private array $cache = [];

	public function __construct(
		private readonly IManager $calendarManager,
		private readonly LoggerInterface $logger,
	) {
	}

	public static function isWellFormedUid(mixed $uid): bool {
		return is_string($uid)
			&& $uid !== ''
			&& strlen($uid) <= self::MAX_UID_LENGTH
			&& preg_match('/[\x00-\x1F\x7F]/', $uid) !== 1;
	}

	/**
	 * The item with this UID as the user sees it; unavailable when the user cannot read it
	 * or it no longer exists.
	 *
	 * @return TablesCalendarItem
	 */
	public function find(string $userId, string $uid): array {
		$cacheKey = $userId . "\n" . $uid;
		if (isset($this->cache[$cacheKey])) {
			return $this->cache[$cacheKey];
		}
		$item = $this->unavailable($uid);
		if ($userId !== '' && self::isWellFormedUid($uid)) {
			foreach ($this->calendarsOf($userId) as $calendar) {
				$found = $this->findInCalendar($calendar, $uid);
				if ($found !== null) {
					$item = $found;
					break;
				}
			}
		}
		return $this->cache[$cacheKey] = $item;
	}

	/**
	 * Replaces the UIDs in the calendar item cells of a serialized row by the items as the
	 * user sees them.
	 *
	 * @param array{data?: mixed, ...} $row
	 * @param list<int> $columnIds the calendar item columns of the row
	 * @return array{data?: mixed, ...}
	 */
	public function resolveCells(array $row, array $columnIds, string $userId): array {
		if ($columnIds === [] || !is_array($row['data'] ?? null)) {
			return $row;
		}
		foreach ($row['data'] as $index => $cell) {
			if (is_array($cell) && in_array($cell['columnId'] ?? null, $columnIds, true) && is_string($cell['value'] ?? null) && $cell['value'] !== '') {
				$row['data'][$index]['value'] = $this->find($userId, $cell['value']);
			}
		}
		return $row;
	}

	public function canRead(string $userId, string $uid): bool {
		return $this->find($userId, $uid)['available'];
	}

	/**
	 * @return list<ICalendar>
	 */
	private function calendarsOf(string $userId): array {
		try {
			return array_values($this->calendarManager->getCalendarsForPrincipal('principals/users/' . $userId));
		} catch (\Throwable $e) {
			$this->logger->warning('Could not list the calendars of a user: ' . $e->getMessage(), ['exception' => $e]);
			return [];
		}
	}

	/**
	 * @return TablesCalendarItem|null
	 */
	private function findInCalendar(ICalendar $calendar, string $uid): ?array {
		try {
			$results = $calendar->search('', [], ['uid' => $uid], 1);
		} catch (\Throwable $e) {
			$this->logger->warning('Could not search a calendar: ' . $e->getMessage(), ['exception' => $e]);
			return null;
		}
		foreach ($results as $result) {
			$object = $result['objects'][0] ?? null;
			if (!is_array($object) || ($result['uid'] ?? null) !== $uid) {
				continue;
			}
			$type = ($result['type'] ?? '') === 'VTODO' ? 'task' : 'event';
			return [
				'uid' => $uid,
				'available' => true,
				'type' => $type,
				'title' => $this->text($this->propertyValue($object['SUMMARY'] ?? null)),
				'start' => $this->time($this->propertyValue($object[$type === 'task' ? 'DUE' : 'DTSTART'] ?? null)),
				'end' => $this->time($this->propertyValue($object['DTEND'] ?? null)),
				'calendar' => $calendar->getDisplayName() ?? $calendar->getUri(),
			];
		}
		return null;
	}

	/**
	 * @return TablesCalendarItem
	 */
	private function unavailable(string $uid): array {
		return ['uid' => $uid, 'available' => false, 'type' => null, 'title' => null, 'start' => null, 'end' => null, 'calendar' => null];
	}

	/**
	 * The value of a property of a search result: a property that occurs once is
	 * [value, parameters], one that may repeat is a list of those.
	 */
	private function propertyValue(mixed $property): mixed {
		if (!is_array($property)) {
			return null;
		}
		$first = $property[0] ?? null;
		return is_array($first) ? ($first[0] ?? null) : $first;
	}

	private function text(mixed $value): ?string {
		return is_scalar($value) ? (string)$value : null;
	}

	private function time(mixed $value): ?string {
		return $value instanceof \DateTimeInterface ? $value->format(\DateTimeInterface::ATOM) : null;
	}
}
