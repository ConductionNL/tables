<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Service;

use DateTimeImmutable;
use DateTimeZone;
use OCA\Tables\Constants\AggregateOrder;
use OCA\Tables\Constants\UsergroupType;
use OCA\Tables\Db\Column;
use OCA\Tables\Db\RowAggregateMapper;
use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Errors\InternalError;
use OCA\Tables\Errors\NotFoundError;
use OCA\Tables\Errors\PermissionError;
use OCA\Tables\Helper\CircleHelper;
use OCA\Tables\Helper\GroupHelper;
use OCA\Tables\Helper\InstanceTimezone;
use OCA\Tables\Helper\UserHelper;
use OCA\Tables\Model\AggregateKey;
use OCA\Tables\Model\AggregateTarget;
use OCA\Tables\Model\RowListQuery;
use OCP\Config\IUserConfig;
use Psr\Log\LoggerInterface;

/**
 * Counts, sums and compares the values of the rows of a table or view in the database, in
 * total, per group of a column's values or per period of a date and time. The rows are
 * those the rows listing returns for the same filter and search.
 *
 * A row counts in the group of each value it holds, so on a column with several values per
 * row the groups can hold more rows than there are. A row without a value has the default of
 * a text line, selection or number column, as the filter of the rows listing reads it; without
 * a default it is in the group null.
 *
 * @psalm-import-type ColumnAggregate from RowAggregateMapper
 * @psalm-import-type AggregateGroup from RowAggregateMapper
 * @psalm-type AggregateValue = array{rows: int, columns: array<int, ColumnAggregate>}
 * @psalm-type GroupValue = array{key: ?string, label: ?string, type: ?string, rows: int, columns: array<int, ColumnAggregate>}
 * @psalm-type BucketValue = array{start: string, end: string, rows: int, columns: array<int, ColumnAggregate>}
 */
class AggregationService {
	public const DEFAULT_GROUPS = 100;
	public const MAX_GROUPS = 1000;
	public const MAX_BUCKETS = 1000;
	// the stored days, hours or minutes a timeseries reads from the database at most
	public const MAX_TIME_GROUPS = 50000;
	public const INTERVALS = ['DAY', 'WEEK', 'MONTH', 'YEAR'];
	private const USERGROUP_TYPES = [UsergroupType::USER => 'user', UsergroupType::GROUP => 'group', UsergroupType::CIRCLE => 'team'];
	// the characters of a stored date and time that a period needs, as YYYY-MM-DD HH:MM
	private const PREFIX_YEAR = 4;
	private const PREFIX_MONTH = 7;
	private const PREFIX_DAY = 10;
	private const PREFIX_HOUR = 13;
	private const PREFIX_MINUTE = 16;
	private const PREFIX_FORMATS = [
		self::PREFIX_YEAR => '!Y',
		self::PREFIX_MONTH => '!Y-m',
		self::PREFIX_DAY => '!Y-m-d',
		self::PREFIX_HOUR => '!Y-m-d H',
		self::PREFIX_MINUTE => '!Y-m-d H:i',
	];

	public function __construct(
		private readonly RowService $rowService,
		private readonly RowAggregateMapper $aggregateMapper,
		private readonly InstanceTimezone $instanceTimezone,
		private readonly IUserConfig $userConfig,
		private readonly UserHelper $userHelper,
		private readonly GroupHelper $groupHelper,
		private readonly CircleHelper $circleHelper,
		private readonly LoggerInterface $logger,
	) {
	}

	/**
	 * The rows of the table or view that the rows listing returns for the filter and search,
	 * after checking that the user can read them.
	 *
	 * @param mixed $filter as the filter parameter of the rows listing
	 * @param mixed $filterGroups as the filterGroups parameter of the rows listing
	 * @throws BadRequestError
	 * @throws InternalError
	 * @throws NotFoundError
	 * @throws PermissionError
	 */
	public function resolveTarget(?int $tableId, ?int $viewId, mixed $filter, ?string $search, string $userId, mixed $filterGroups = null): AggregateTarget {
		try {
			$query = RowListQuery::createFromRequest(null, null, null, null, $search, null, $filter, null, $filterGroups);
		} catch (\InvalidArgumentException $e) {
			throw new BadRequestError($e->getMessage());
		}
		$listing = $this->rowService->resolveListing($query, $tableId, $viewId, $userId);
		$columns = [];
		foreach ($listing['columns'] as $column) {
			$columns[$column->getId()] = $column;
		}
		return new AggregateTarget(
			$listing['tableId'],
			$columns,
			$listing['criteria']['filter'],
			$listing['filterUserId'],
			$listing['criteria']['matchesNothing'],
			$userId,
			$listing['criteria']['search'],
		);
	}

	/**
	 * @param Column[] $measureColumns columns of the target
	 * @return AggregateValue
	 * @throws InternalError
	 * @throws \InvalidArgumentException for a column the user does not see in the target
	 */
	public function value(AggregateTarget $target, array $measureColumns): array {
		$measureColumns = $this->targetColumns($target, $measureColumns);
		if ($target->matchesNothing) {
			return ['rows' => 0, 'columns' => $this->emptyColumns($measureColumns)];
		}
		$group = $this->aggregate($target, $measureColumns)[0];
		return ['rows' => $group['rows'], 'columns' => $group['columns']];
	}

	/**
	 * The groups of the values of a column, with the group null for rows without a value
	 * unless only values are wanted.
	 *
	 * @param Column[] $measureColumns columns of the target
	 * @return list<GroupValue>
	 * @throws BadRequestError
	 * @throws InternalError
	 * @throws \InvalidArgumentException for a column the user does not see in the target
	 */
	public function grouped(AggregateTarget $target, Column $groupColumn, array $measureColumns, AggregateOrder $order, int $limit, bool $onlyValues = false): array {
		$groupColumn = $target->column($groupColumn->getId());
		$measureColumns = $this->targetColumns($target, $measureColumns);
		if ($limit < 1 || $limit > self::MAX_GROUPS) {
			throw new BadRequestError(sprintf('limit must be between 1 and %d.', self::MAX_GROUPS));
		}
		if ($target->matchesNothing) {
			return [];
		}

		if ($groupColumn->getType() === Column::TYPE_SELECTION) {
			$groups = $this->selectionGroups($target, $groupColumn, $measureColumns, $order);
		} else {
			// one more, in case the group null is left out
			$found = $this->aggregate($target, $measureColumns, AggregateKey::ofColumn($groupColumn), $order, $limit + 1);
			$groups = $this->labelGroups($groupColumn, $found, $target->userId);
		}
		if ($onlyValues) {
			$groups = array_values(array_filter($groups, static fn (array $group): bool => $group['key'] !== null));
		}
		return array_slice($groups, 0, $limit);
	}

	/**
	 * The periods of a date and time column, or of createdAt or updatedAt, in the timezone,
	 * from the first to the last period with rows, or from and to as dates in the
	 * timezone, with the periods between them that have no rows.
	 *
	 * @param Column|int $time a date and time column or the id of a meta time
	 * @param 'DAY'|'WEEK'|'MONTH'|'YEAR' $interval
	 * @param Column[] $measureColumns
	 * @return list<BucketValue>
	 * @throws BadRequestError
	 * @throws InternalError
	 * @throws \InvalidArgumentException for a column the user does not see in the target
	 */
	public function timeseries(AggregateTarget $target, Column|int $time, string $interval, DateTimeZone $timezone, ?string $from, ?string $to, array $measureColumns): array {
		if ($time instanceof Column) {
			$time = $target->column($time->getId());
		}
		$measureColumns = $this->targetColumns($target, $measureColumns);
		$firstDay = $from === null ? null : $this->parseDate('from', $from, $timezone);
		$lastDay = $to === null ? null : $this->parseDate('to', $to, $timezone);
		if ($firstDay !== null && $lastDay !== null && $lastDay < $firstDay) {
			throw new BadRequestError('to lies before from.');
		}
		$afterLastDay = $lastDay?->modify('+1 day');
		if ($firstDay !== null && $afterLastDay !== null) {
			$this->assertBucketCount($this->bucketStart($firstDay, $interval), $afterLastDay, $interval);
		}

		$partials = [];
		if (!$target->matchesNothing) {
			$partials = $this->timePartials($target, $time, $interval, $timezone, $firstDay, $afterLastDay, $measureColumns);
		}

		$buckets = [];
		foreach ($partials as $partial) {
			$start = $this->bucketStart($partial['day'], $interval)->format('Y-m-d');
			$part = ['rows' => $partial['rows'], 'columns' => $partial['columns']];
			$buckets[$start] = isset($buckets[$start]) ? $this->mergePartials($buckets[$start], $part, $measureColumns) : $part;
		}
		ksort($buckets, SORT_STRING);
		if ($buckets === [] && ($firstDay === null || $afterLastDay === null)) {
			return [];
		}

		$current = $this->bucketStart($firstDay ?? new DateTimeImmutable(array_key_first($buckets), $timezone), $interval);
		$end = $afterLastDay ?? $this->nextBucket(new DateTimeImmutable((string)array_key_last($buckets), $timezone), $interval);
		if ($firstDay === null || $afterLastDay === null) {
			$this->assertBucketCount($current, $end, $interval);
		}
		$series = [];
		while ($current < $end) {
			$next = $this->nextBucket($current, $interval);
			$found = $buckets[$current->format('Y-m-d')] ?? ['rows' => 0, 'columns' => $this->emptyColumns($measureColumns)];
			$series[] = ['start' => $current->format('Y-m-d'), 'end' => $next->format('Y-m-d'), 'rows' => $found['rows'], 'columns' => $found['columns']];
			$current = $next;
		}
		return $series;
	}

	/**
	 * The timezone periods are counted in: the requested one, else the user's, else the
	 * instance's.
	 *
	 * @throws BadRequestError for a name that is no IANA timezone
	 */
	public function timezoneFor(string $userId, ?string $requested): DateTimeZone {
		if ($requested !== null) {
			if (!in_array($requested, DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true)) {
				throw new BadRequestError(sprintf('%s is no IANA timezone.', $requested));
			}
			return new DateTimeZone($requested);
		}
		$userTimezone = $this->userConfig->getValueString($userId, 'core', 'timezone');
		if ($userTimezone !== '' && in_array($userTimezone, DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true)) {
			return new DateTimeZone($userTimezone);
		}
		return $this->instanceTimezone->get();
	}

	/**
	 * The columns as the target has them, so that only columns the user sees are read.
	 *
	 * @param Column[] $columns
	 * @return list<Column>
	 * @throws \InvalidArgumentException for a column the user does not see in the target
	 */
	private function targetColumns(AggregateTarget $target, array $columns): array {
		return array_values(array_map(static fn (Column $column): Column => $target->column($column->getId()), $columns));
	}

	/**
	 * @param Column[] $measureColumns
	 * @return list<AggregateGroup>
	 * @throws InternalError
	 */
	private function aggregate(AggregateTarget $target, array $measureColumns, ?AggregateKey $key = null, ?AggregateOrder $order = null, ?int $limit = null): array {
		return $this->aggregateMapper->aggregate(
			$target->tableId,
			array_keys($target->columns),
			$target->filter,
			$target->search,
			$target->filterUserId,
			$measureColumns,
			$key,
			$order,
			$limit,
		);
	}

	/**
	 * Selections are grouped per option, in the order of the options: a selection of
	 * several options is stored as a list, whose combinations are counted in the database
	 * and added up per option here.
	 *
	 * @param Column[] $measureColumns
	 * @return list<GroupValue>
	 * @throws InternalError
	 */
	private function selectionGroups(AggregateTarget $target, Column $groupColumn, array $measureColumns, AggregateOrder $order): array {
		$labels = [];
		$positions = [];
		foreach ($groupColumn->getSelectionOptionsArray() ?? [] as $position => $option) {
			$labels[(string)$option['id']] = (string)$option['label'];
			$positions[(string)$option['id']] = $position;
		}

		$groups = [];
		$keys = [];
		foreach ($this->aggregate($target, $measureColumns, AggregateKey::ofColumn($groupColumn)) as $found) {
			$partial = ['rows' => $found['rows'], 'columns' => $found['columns']];
			foreach ($this->selectionKeys($groupColumn, $found['key'][0]) as $key) {
				$index = $key ?? '';
				$groups[$index] = isset($groups[$index]) ? $this->mergePartials($groups[$index], $partial, $measureColumns) : $partial;
				$keys[$index] = $key;
			}
		}

		$result = [];
		foreach ($groups as $index => $group) {
			$key = $keys[$index];
			$result[] = [
				'key' => $key,
				'label' => $key === null ? null : ($labels[$key] ?? null),
				'type' => null,
				'rows' => $group['rows'],
				'columns' => $group['columns'],
			];
		}
		$position = static fn (?string $key): int => $key === null ? PHP_INT_MAX : ($positions[$key] ?? PHP_INT_MAX - 1);
		usort($result, static function (array $a, array $b) use ($order, $position): int {
			if (($a['key'] === null) !== ($b['key'] === null)) {
				return $a['key'] === null ? 1 : -1;
			}
			$byValue = $position($a['key']) <=> $position($b['key']) ?: strcmp((string)$a['key'], (string)$b['key']);
			if ($order->isByCount()) {
				$byCount = $a['rows'] <=> $b['rows'];
				return ($order->isDescending() ? -$byCount : $byCount) ?: $byValue;
			}
			return $order->isDescending() ? -$byValue : $byValue;
		});
		return $result;
	}

	/**
	 * The options a stored selection holds: the option id, the list of option ids of a
	 * selection of several options, or true or false for a checkbox.
	 *
	 * @return list<?string>
	 */
	private function selectionKeys(Column $column, ?string $stored): array {
		if ($stored === null) {
			return [null];
		}
		if ($column->getSubtype() === Column::SUBTYPE_SELECTION_CHECK) {
			return [json_decode($stored) === 'true' ? 'true' : 'false'];
		}
		if ($column->getSubtype() !== 'multi') {
			return [$stored];
		}
		$optionIds = json_decode($stored, true);
		if (!is_array($optionIds) || $optionIds === []) {
			return [null];
		}
		return array_values(array_unique(array_map(static fn (mixed $optionId): string => (string)$optionId, $optionIds)));
	}

	/**
	 * The groups with the names of the users, groups and teams of a usergroup column, as the
	 * user who reads them sees them.
	 *
	 * @param list<AggregateGroup> $found
	 * @return list<GroupValue>
	 */
	private function labelGroups(Column $groupColumn, array $found, string $userId): array {
		$groups = [];
		foreach ($found as $group) {
			$key = $group['key'][0];
			$label = null;
			$type = null;
			if ($key !== null && $groupColumn->getType() === Column::TYPE_USERGROUP) {
				$typeId = (int)$group['key'][1];
				$type = self::USERGROUP_TYPES[$typeId] ?? null;
				$label = match ($typeId) {
					UsergroupType::USER => $this->userHelper->getUserDisplayName($key),
					UsergroupType::GROUP => $this->groupHelper->getGroupDisplayName($key),
					UsergroupType::CIRCLE => $this->circleHelper->getCircleDisplayName($key, $userId),
					default => $key,
				};
			}
			$groups[] = ['key' => $key, 'label' => $label, 'type' => $type, 'rows' => $group['rows'], 'columns' => $group['columns']];
		}
		return $groups;
	}

	/**
	 * The rows per stored day, hour or minute, each with the local day it falls on.
	 *
	 * The periods are counted in SQL on the stored text where the timezone does not
	 * matter: for dates, and for times stored in the timezone of the periods. Otherwise
	 * the rows are counted per stored hour, or per minute for a timezone whose offset is
	 * no whole number of hours, and those are added up per local day here.
	 *
	 * @param Column[] $measureColumns
	 * @return list<array{day: DateTimeImmutable, rows: int, columns: array<int, ColumnAggregate>}>
	 * @throws BadRequestError
	 * @throws InternalError
	 */
	private function timePartials(AggregateTarget $target, Column|int $time, string $interval, DateTimeZone $timezone, ?DateTimeImmutable $firstDay, ?DateTimeImmutable $afterLastDay, array $measureColumns): array {
		$isDate = $time instanceof Column && $time->getSubtype() === Column::SUBTYPE_DATETIME_DATE;
		$storedTimezone = $time instanceof Column ? $this->instanceTimezone->get() : new DateTimeZone('UTC');
		$isLocal = $isDate || $storedTimezone->getName() === $timezone->getName();
		$storedFormat = $time instanceof Column ? ($isDate ? 'Y-m-d' : 'Y-m-d H:i') : 'Y-m-d H:i:s';
		$from = $firstDay === null ? null : ($isDate ? $firstDay : $firstDay->setTimezone($storedTimezone))->format($storedFormat);
		// after 9999-12-31 comes a year of five digits, which sorts before every stored year
		$to = $afterLastDay === null || (int)$afterLastDay->format('Y') > 9999 ? null : ($isDate ? $afterLastDay : $afterLastDay->setTimezone($storedTimezone))->format($storedFormat);

		$prefixLength = $isLocal
			? match ($interval) {
				'YEAR' => self::PREFIX_YEAR,
				'MONTH' => self::PREFIX_MONTH,
				default => self::PREFIX_DAY,
			}
		: self::PREFIX_HOUR;
		$found = $this->timeGroups($target, $time, $prefixLength, $from, $to, $measureColumns);
		if (!$isLocal && !$this->hasWholeHourOffsets([$storedTimezone, $timezone], $found)) {
			$prefixLength = self::PREFIX_MINUTE;
			$found = $this->timeGroups($target, $time, $prefixLength, $from, $to, $measureColumns);
		}

		$partials = [];
		foreach ($found as $group) {
			$stored = DateTimeImmutable::createFromFormat(self::PREFIX_FORMATS[$prefixLength], (string)$group['key'][0], $isLocal ? $timezone : $storedTimezone);
			if ($stored === false) {
				continue;
			}
			$local = $stored->setTimezone($timezone);
			$partials[] = ['day' => $local->setTime(0, 0), 'rows' => $group['rows'], 'columns' => $group['columns']];
		}
		return $partials;
	}

	/**
	 * @param Column[] $measureColumns
	 * @return list<AggregateGroup>
	 * @throws BadRequestError when the rows hold more than MAX_TIME_GROUPS distinct times
	 * @throws InternalError
	 */
	private function timeGroups(AggregateTarget $target, Column|int $time, int $prefixLength, ?string $from, ?string $to, array $measureColumns): array {
		$key = $time instanceof Column
			? AggregateKey::ofColumnPrefix($time, $prefixLength, $from, $to)
			: AggregateKey::ofMetaPrefix($time, $prefixLength, $from, $to);
		$groups = $this->aggregate($target, $measureColumns, $key, null, self::MAX_TIME_GROUPS + 1);
		if (count($groups) > self::MAX_TIME_GROUPS) {
			throw new BadRequestError('There are too many distinct times, choose a shorter range or a longer interval.');
		}
		return $groups;
	}

	/**
	 * Whether the timezones are a whole number of hours from UTC over the stored hours found,
	 * so that an hour stored in one is an hour in the other.
	 *
	 * @param DateTimeZone[] $timezones
	 * @param list<AggregateGroup> $found
	 */
	private function hasWholeHourOffsets(array $timezones, array $found): bool {
		$hours = array_filter(array_map(static fn (array $group): ?string => $group['key'][0], $found));
		if ($hours === []) {
			return true;
		}
		$utc = new DateTimeZone('UTC');
		$first = (new DateTimeImmutable(substr(min($hours), 0, 10), $utc))->modify('-2 days')->getTimestamp();
		$last = (new DateTimeImmutable(substr(max($hours), 0, 10), $utc))->modify('+2 days')->getTimestamp();
		foreach ($timezones as $timezone) {
			foreach ($timezone->getTransitions($first, $last) ?: [] as $transition) {
				if ($transition['offset'] % 3600 !== 0) {
					return false;
				}
			}
		}
		return true;
	}

	/**
	 * @throws BadRequestError
	 */
	private function parseDate(string $name, string $date, DateTimeZone $timezone): DateTimeImmutable {
		$parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date, $timezone);
		if ($parsed === false || $parsed->format('Y-m-d') !== $date) {
			throw new BadRequestError(sprintf('%s must be a date as YYYY-MM-DD.', $name));
		}
		return $parsed;
	}

	private function bucketStart(DateTimeImmutable $day, string $interval): DateTimeImmutable {
		$day = $day->setTime(0, 0);
		return match ($interval) {
			'WEEK' => $day->modify('-' . ((int)$day->format('N') - 1) . ' days'),
			'MONTH' => $day->setDate((int)$day->format('Y'), (int)$day->format('m'), 1),
			'YEAR' => $day->setDate((int)$day->format('Y'), 1, 1),
			default => $day,
		};
	}

	private function nextBucket(DateTimeImmutable $start, string $interval): DateTimeImmutable {
		return match ($interval) {
			'WEEK' => $start->modify('+1 week'),
			'MONTH' => $start->modify('first day of next month'),
			'YEAR' => $start->modify('+1 year'),
			default => $start->modify('+1 day'),
		};
	}

	/**
	 * @throws BadRequestError
	 */
	private function assertBucketCount(DateTimeImmutable $start, DateTimeImmutable $end, string $interval): void {
		$count = 0;
		for ($current = $start; $current < $end; $current = $this->nextBucket($current, $interval)) {
			if (++$count > self::MAX_BUCKETS) {
				throw new BadRequestError(sprintf('A timeseries has at most %d periods, choose a longer interval or a shorter range.', self::MAX_BUCKETS));
			}
		}
	}

	/**
	 * Adds up the counts and sums of two parts of a group, and keeps the lowest minimum and
	 * the highest maximum.
	 *
	 * @param AggregateValue $group
	 * @param AggregateValue $part
	 * @param Column[] $measureColumns
	 * @return AggregateValue
	 */
	private function mergePartials(array $group, array $part, array $measureColumns): array {
		$group['rows'] += $part['rows'];
		foreach ($measureColumns as $column) {
			$columnId = $column->getId();
			$isNumber = $column->getStorageType() === Column::TYPE_NUMBER;
			$into = $group['columns'][$columnId];
			$add = $part['columns'][$columnId];
			$group['columns'][$columnId] = [
				'count' => $into['count'] + $add['count'],
				'sum' => $into['sum'] === null && $add['sum'] === null ? null : (float)$into['sum'] + (float)$add['sum'],
				'min' => $this->extreme($into['min'], $add['min'], $isNumber, -1),
				'max' => $this->extreme($into['max'], $add['max'], $isNumber, 1),
			];
		}
		return $group;
	}

	/**
	 * The lower (-1) or higher (1) of two stored values, compared as numbers or as text.
	 */
	private function extreme(?string $a, ?string $b, bool $isNumber, int $direction): ?string {
		if ($a === null || $b === null) {
			return $a ?? $b;
		}
		$comparison = $isNumber ? (float)$a <=> (float)$b : strcmp($a, $b);
		return $comparison * $direction >= 0 ? $a : $b;
	}

	/**
	 * @param Column[] $measureColumns
	 * @return array<int, ColumnAggregate>
	 */
	private function emptyColumns(array $measureColumns): array {
		$columns = [];
		foreach ($measureColumns as $column) {
			$columns[$column->getId()] = ['count' => 0, 'sum' => null, 'min' => null, 'max' => null];
		}
		return $columns;
	}
}
