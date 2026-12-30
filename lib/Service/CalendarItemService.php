<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Service;

use OCA\Tables\ResponseDefinitions;
use OCP\Calendar\ICalendar;
use OCP\Calendar\IManager;
use Psr\Log\LoggerInterface;

/**
 * Looks up calendar events and tasks by their iCalendar UID in the calendars a user can
 * read, through the server's calendar interface.
 *
 * @psalm-import-type TablesCalendarItem from ResponseDefinitions
 */
class CalendarItemService {
	public const MAX_UID_LENGTH = 255;
	/** Column setting with the kinds of item a column accepts. */
	public const SETTING_KINDS = 'calendarKinds';
	public const KIND_EVENT = 'event';
	public const KIND_TASK = 'task';
	public const KINDS = [self::KIND_EVENT, self::KIND_TASK];

	/** @var array<string, TablesCalendarItem> */
	private array $cache = [];

	public function __construct(
		private readonly IManager $calendarManager,
		private readonly LoggerInterface $logger,
	) {
	}

	/**
	 * Whether a value can be a UID: a non-empty string of at most MAX_UID_LENGTH bytes.
	 * RFC 5545 makes a UID free text, so whitespace and angle brackets are allowed; the
	 * value is escaped wherever it is shown.
	 */
	public static function isWellFormedUid(mixed $uid): bool {
		return is_string($uid)
			&& $uid !== ''
			&& strlen($uid) <= self::MAX_UID_LENGTH;
	}

	/**
	 * Whether a value is a valid list of accepted kinds: at least one, each known, no repeats.
	 */
	public static function isValidKinds(mixed $kinds): bool {
		return is_array($kinds)
			&& array_is_list($kinds)
			&& $kinds !== []
			&& count(array_filter($kinds, 'is_string')) === count($kinds)
			&& count(array_unique($kinds)) === count($kinds)
			&& array_diff($kinds, self::KINDS) === [];
	}

	/**
	 * The kinds of item a column accepts; both when the column does not say.
	 *
	 * @param array<array-key, mixed> $settings the custom settings of the column
	 * @return list<'event'|'task'>
	 */
	public static function acceptedKinds(array $settings): array {
		$kinds = $settings[self::SETTING_KINDS] ?? null;
		if (!self::isValidKinds($kinds)) {
			return self::KINDS;
		}
		/** @var list<'event'|'task'> $kinds */
		return array_values(array_intersect(self::KINDS, $kinds));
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

	/**
	 * Events and tasks in the user's calendars whose title contains the term, for a picker.
	 *
	 * @param list<string> $kinds the kinds of item to return
	 * @return list<TablesCalendarItem>
	 */
	public function search(string $userId, string $term, int $limit, array $kinds = self::KINDS): array {
		if ($userId === '' || $limit < 1) {
			return [];
		}
		$items = [];
		$options = $kinds === self::KINDS ? [] : ['types' => array_map(fn (string $kind): string => $kind === self::KIND_TASK ? 'VTODO' : 'VEVENT', $kinds)];
		foreach ($this->calendarsOf($userId) as $calendar) {
			try {
				$results = $calendar->search($term, ['SUMMARY'], $options, $limit - count($items));
			} catch (\Throwable $e) {
				$this->logger->warning('Could not search a calendar: ' . $e->getMessage(), ['exception' => $e]);
				continue;
			}
			foreach ($results as $result) {
				$uid = $result['uid'] ?? null;
				if (!is_string($uid) || isset($items[$uid])) {
					continue;
				}
				$item = $this->itemFromResult($calendar, $uid, $result);
				if ($item === null) {
					continue;
				}
				$this->cache[$userId . "\n" . $uid] = $item;
				if (in_array($item['type'], $kinds, true)) {
					$items[$uid] = $item;
				}
			}
			if (count($items) >= $limit) {
				break;
			}
		}
		return array_values($items);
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
			if (($result['uid'] ?? null) === $uid) {
				$item = $this->itemFromResult($calendar, $uid, $result);
				if ($item !== null) {
					return $item;
				}
			}
		}
		return null;
	}

	/**
	 * @param array<array-key, mixed> $result one search result of a calendar
	 * @return TablesCalendarItem|null
	 */
	private function itemFromResult(ICalendar $calendar, string $uid, array $result): ?array {
		$object = $result['objects'][0] ?? null;
		if (!is_array($object)) {
			return null;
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
