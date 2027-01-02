<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Service;

use DateTimeZone;
use OCA\Tables\Constants\AggregateOrder;
use OCA\Tables\Db\Column;
use OCA\Tables\Db\Row2;
use OCA\Tables\Db\RowAggregateMapper;
use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Helper\CircleHelper;
use OCA\Tables\Helper\GroupHelper;
use OCA\Tables\Helper\InstanceTimezone;
use OCA\Tables\Helper\UserHelper;
use OCA\Tables\Model\AggregateTarget;
use OCA\Tables\Model\RowListQuery;
use OCA\Tables\Service\AggregationService;
use OCA\Tables\Service\RowQueryResolver;
use OCA\Tables\Service\RowService;
use OCA\Tables\Tests\Unit\Database\DatabaseTestCase;
use OCA\Tables\Tests\Unit\Db\Row2MapperTestDependencies;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\Config\IUserConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;

/**
 * Aggregates the rows of a real table: the numbers must match the rows that the rows
 * listing returns for the same filter, groups count a row once per value, and periods are
 * counted in the timezone asked for.
 */
class AggregationServiceDatabaseTest extends DatabaseTestCase {
	use Row2MapperTestDependencies;

	private int $tableId;
	/** @var list<int> rows of another table */
	private array $targets = [];
	/** @var array<string, Column> */
	private array $columns = [];
	private InstanceTimezone&MockObject $instanceTimezone;
	private AggregationService $service;
	private RowQueryResolver $resolver;

	protected function setUp(): void {
		parent::setUp();
		$this->setupDependencies();
		$this->cleanupTablesData();

		$this->tableId = $this->createTestTable(['title' => 'Aggregation test'])['id'];
		$this->givenColumn('status', Column::TYPE_SELECTION, '', ['selection_options' => json_encode([['id' => 1, 'label' => 'Open'], ['id' => 2, 'label' => 'Closed'], ['id' => 3, 'label' => 'On hold']])]);
		$this->givenColumn('labels', Column::TYPE_SELECTION, 'multi', ['selection_options' => json_encode([['id' => 1, 'label' => 'Red'], ['id' => 2, 'label' => 'Blue']])]);
		$this->givenColumn('done', Column::TYPE_SELECTION, Column::SUBTYPE_SELECTION_CHECK);
		$this->givenColumn('amount', Column::TYPE_NUMBER, '', ['number_decimals' => 2]);
		$this->givenColumn('ordered', Column::TYPE_DATETIME, '');
		$this->givenColumn('due', Column::TYPE_DATETIME, Column::SUBTYPE_DATETIME_DATE);
		$this->givenColumn('name', Column::TYPE_TEXT, Column::SUBTYPE_TEXT_LINE);
		$this->givenColumn('tags', Column::TYPE_ARRAY, 'text-line');
		$this->givenColumn('owner', Column::TYPE_USERGROUP, '');
		$this->givenColumn('parents', Column::TYPE_RELATION, '', ['custom_settings' => json_encode([Column::RELATION_TYPE => Column::RELATION_TYPE_TABLE, Column::RELATION_TARGET_ID => $this->tableId, Column::RELATION_MULTIPLE_ITEMS => true])]);
		$this->columnMapper->method('find')->willReturnCallback(function (int $id): Column {
			foreach ($this->columns as $column) {
				if ($column->getId() === $id) {
					return $column;
				}
			}
			throw new DoesNotExistException('test');
		});

		$targetTableId = $this->createTestTable(['title' => 'Targets'])['id'];
		$this->targets = [$this->createTestRow($targetTableId)['id'], $this->createTestRow($targetTableId)['id']];
		$this->givenRow(['status' => '1', 'labels' => [1, 2], 'done' => 'true', 'amount' => 10.5, 'ordered' => '2026-01-15 10:00', 'due' => '2026-01-20', 'name' => 'alpha', 'tags' => ['x', 'y', 'x'], 'owner' => [['id' => 'alice', 'type' => 0], ['id' => 'staff', 'type' => 1]], 'parents' => $this->targets]);
		$this->givenRow(['status' => '1', 'labels' => [1], 'done' => 'false', 'amount' => 20, 'ordered' => '2026-01-31 23:30', 'due' => '2026-02-01', 'name' => 'beta', 'tags' => ['x'], 'owner' => [['id' => 'alice', 'type' => 0]], 'parents' => [$this->targets[1]]]);
		$this->givenRow(['status' => '2', 'amount' => 5, 'ordered' => '2026-03-29 00:30', 'due' => '2026-03-29', 'name' => 'gamma']);
		$this->givenRow(['status' => '3', 'labels' => [2], 'ordered' => '2026-10-24 22:30', 'name' => 'alpha']);
		$this->givenRow(['amount' => 100, 'name' => '']);

		$this->instanceTimezone = $this->createMock(InstanceTimezone::class);
		$this->instanceTimezone->method('get')->willReturn(new DateTimeZone('UTC'));
		$userHelper = $this->createMock(UserHelper::class);
		$userHelper->method('getUserDisplayName')->willReturnCallback(static fn (string $userId): string => ucfirst($userId));
		$groupHelper = $this->createMock(GroupHelper::class);
		$groupHelper->method('getGroupDisplayName')->willReturnCallback(static fn (string $groupId): string => 'Group ' . $groupId);
		$this->service = new AggregationService(
			$this->createMock(RowService::class),
			new RowAggregateMapper($this->connectionAdapter, $this->mapper, $this->logger),
			$this->instanceTimezone,
			$this->createMock(IUserConfig::class),
			$userHelper,
			$groupHelper,
			$this->createMock(CircleHelper::class),
			$this->logger,
		);
		$this->resolver = new RowQueryResolver();
	}

	protected function tearDown(): void {
		$this->cleanupTablesData();
		parent::tearDown();
	}

	/**
	 * @return array<string, array{array<string, mixed>, ?string}>
	 */
	public static function filterProvider(): array {
		return [
			'no filter' => [[], null],
			'a selection' => [['status' => '1'], null],
			'a comparison' => [['amount' => ['is-greater-than' => '6']], null],
			'an empty cell' => [['amount' => ['is-empty' => '']], null],
			'a date' => [['ordered' => ['is-lower-than' => '2026-03-01 00:00']], null],
			'a list element' => [['tags' => 'x'], null],
			'a usergroup' => [['owner' => ['contains-item' => 'alice']], null],
			'a search' => [[], 'alp'],
			'a filter and a search' => [['status' => ['is-not-equal' => '2']], 'a'],
			'a meta field' => [['id' => ['is-greater-than' => '0']], null],
		];
	}

	/**
	 * @param array<string, mixed> $filter
	 */
	#[DataProvider('filterProvider')]
	public function testCountSumAndAverageMatchTheRowsOfTheListing(array $filter, ?string $search): void {
		$target = $this->target($filter, $search);
		$rows = $this->mapper->findAll(array_keys($target->columns), $this->tableId, null, null, $target->filter ?: null, null, 'user1', search: $target->search ?: null);
		$amounts = array_values(array_filter(array_map(fn (Row2 $row): mixed => $this->getCellValue($row, $this->columns['amount']->getId()), $rows), static fn (mixed $amount): bool => $amount !== '' && $amount !== null));

		$value = $this->service->value($target, [$this->columns['amount']]);

		$this->assertSame(count($rows), $value['rows']);
		$this->assertSame($this->mapper->countRows($this->tableId, array_keys($target->columns), $target->filter, 'user1', $target->search), $value['rows']);
		$this->assertSame(count($amounts), $value['columns'][$this->columns['amount']->getId()]['count']);
		$this->assertEqualsWithDelta((float)array_sum($amounts), (float)$value['columns'][$this->columns['amount']->getId()]['sum'], 0.0001);
	}

	public function testASearchNarrowsTheRowsThatAreAggregated(): void {
		$value = $this->service->value($this->target([], 'alp'), [$this->columns['amount']]);

		$this->assertSame(2, $value['rows']);
		$this->assertEqualsWithDelta(10.5, (float)$value['columns'][$this->columns['amount']->getId()]['sum'], 0.0001);
	}

	public function testASearchAndAFilterBothNarrowTheGroups(): void {
		$groups = $this->service->grouped($this->target(['status' => ['is-not-equal' => '2']], 'ta'), $this->columns['name'], [], AggregateOrder::VALUE_ASC, 10, true);

		$this->assertSame([['beta', 1]], array_map(static fn (array $group): array => [$group['key'], $group['rows']], $groups));
	}

	public function testValueCountsTheValuesOfEachKindOfColumn(): void {
		$value = $this->service->value($this->target(), array_values($this->columns));

		$counts = array_map(fn (Column $column): int => $value['columns'][$column->getId()]['count'], $this->columns);
		$this->assertSame(['status' => 4, 'labels' => 3, 'done' => 2, 'amount' => 4, 'ordered' => 4, 'due' => 3, 'name' => 4, 'tags' => 2, 'owner' => 2, 'parents' => 2], $counts);
		$this->assertSame('5', $value['columns'][$this->columns['amount']->getId()]['min']);
		$this->assertSame('100', $value['columns'][$this->columns['amount']->getId()]['max']);
		$this->assertSame('2026-01-15 10:00', $value['columns'][$this->columns['ordered']->getId()]['min']);
		$this->assertSame('2026-10-24 22:30', $value['columns'][$this->columns['ordered']->getId()]['max']);
	}

	public function testAFilterThatMatchesNothingCountsNothing(): void {
		$value = $this->service->value($this->target(['parents' => (string)(max($this->targets) + 1000)]), [$this->columns['amount']]);

		$this->assertSame(0, $value['rows']);
		$this->assertSame(0, $value['columns'][$this->columns['amount']->getId()]['count']);
	}

	public function testGroupsBySelectionInTheOrderOfTheOptionsWithTheirLabels(): void {
		$groups = $this->service->grouped($this->target(), $this->columns['status'], [$this->columns['amount']], AggregateOrder::VALUE_ASC, 100);

		$this->assertSame([['1', 'Open', 2, 30.5], ['2', 'Closed', 1, 5.0], ['3', 'On hold', 1, null], [null, null, 1, 100.0]], $this->summarise($groups, 'amount'));
	}

	public function testGroupsByCountWithTheGroupNullLast(): void {
		$groups = $this->service->grouped($this->target(), $this->columns['status'], [], AggregateOrder::COUNT_ASC, 100);

		$this->assertSame(['2', '3', '1', null], array_column($groups, 'key'));
	}

	public function testASelectionOfSeveralOptionsCountsARowPerOption(): void {
		$groups = $this->service->grouped($this->target(), $this->columns['labels'], [$this->columns['amount']], AggregateOrder::VALUE_ASC, 100);

		$this->assertSame([['1', 'Red', 2, 30.5], ['2', 'Blue', 2, 10.5], [null, null, 2, 105.0]], $this->summarise($groups, 'amount'));
	}

	public function testACheckboxGroupsByTrueAndFalse(): void {
		$groups = $this->service->grouped($this->target(), $this->columns['done'], [], AggregateOrder::VALUE_ASC, 100);

		$this->assertEqualsCanonicalizing([['true', 1], ['false', 1], [null, 3]], array_map(static fn (array $group): array => [$group['key'], $group['rows']], $groups));
	}

	public function testAUsergroupCountsARowPerUserOrGroup(): void {
		$groups = $this->service->grouped($this->target(), $this->columns['owner'], [$this->columns['amount']], AggregateOrder::COUNT_DESC, 100);

		$this->assertSame([
			['key' => 'alice', 'label' => 'Alice', 'type' => 'user', 'rows' => 2, 'sum' => 30.5],
			['key' => 'staff', 'label' => 'Group staff', 'type' => 'group', 'rows' => 1, 'sum' => 10.5],
			['key' => null, 'label' => null, 'type' => null, 'rows' => 3, 'sum' => 105.0],
		], array_map(fn (array $group): array => ['key' => $group['key'], 'label' => $group['label'], 'type' => $group['type'], 'rows' => $group['rows'], 'sum' => $group['columns'][$this->columns['amount']->getId()]['sum']], $groups));
		$this->assertGreaterThan(5, array_sum(array_column($groups, 'rows')));
	}

	public function testAnArrayCountsARowOncePerDistinctElement(): void {
		$groups = $this->service->grouped($this->target(), $this->columns['tags'], [$this->columns['amount']], AggregateOrder::COUNT_DESC, 100);

		$this->assertSame([['x', null, 2, 30.5], ['y', null, 1, 10.5], [null, null, 3, 105.0]], $this->summarise($groups, 'amount'));
	}

	public function testAnArrayCountsARowOncePerDistinctElementWithoutSumsToo(): void {
		$groups = $this->service->grouped($this->target(), $this->columns['tags'], [$this->columns['name'], $this->columns['owner']], AggregateOrder::COUNT_DESC, 100);

		$this->assertSame(
			[['x', 2, 2, 2], ['y', 1, 1, 1], [null, 3, 2, 0]],
			array_map(fn (array $group): array => [$group['key'], $group['rows'], $group['columns'][$this->columns['name']->getId()]['count'], $group['columns'][$this->columns['owner']->getId()]['count']], $groups),
		);
	}

	public function testARelationWithSeveralTargetsCountsARowPerTarget(): void {
		$groups = $this->service->grouped($this->target(), $this->columns['parents'], [], AggregateOrder::COUNT_DESC, 100);

		// a relation is grouped by the row id of its target
		$this->assertSame([[(string)$this->targets[1], 2], [(string)$this->targets[0], 1], [null, 3]], array_map(static fn (array $group): array => [$group['key'], $group['rows']], $groups));
	}

	public function testAnEmptyTextIsInTheGroupNull(): void {
		$groups = $this->service->grouped($this->target(), $this->columns['name'], [], AggregateOrder::VALUE_DESC, 100);

		$this->assertSame([['gamma', 1], ['beta', 1], ['alpha', 2], [null, 1]], array_map(static fn (array $group): array => [$group['key'], $group['rows']], $groups));
	}

	public function testGroupsAreLimited(): void {
		$groups = $this->service->grouped($this->target(), $this->columns['name'], [], AggregateOrder::COUNT_DESC, 2);

		$this->assertSame(['alpha', 'beta'], array_column($groups, 'key'));
	}

	public function testDistinctValuesComeWithTheirCountsWithoutTheGroupNull(): void {
		$values = $this->service->grouped($this->target(), $this->columns['name'], [], AggregateOrder::COUNT_DESC, 3, true);

		$this->assertSame([['alpha', 2], ['beta', 1], ['gamma', 1]], array_map(static fn (array $group): array => [$group['key'], $group['rows']], $values));
	}

	public function testDistinctValuesFollowTheFilter(): void {
		$values = $this->service->grouped($this->target(['status' => '1']), $this->columns['name'], [], AggregateOrder::VALUE_ASC, 10, true);

		$this->assertSame([['alpha', 1], ['beta', 1]], array_map(static fn (array $group): array => [$group['key'], $group['rows']], $values));
	}

	public function testALimitAboveTheMaximumIsRefused(): void {
		$this->expectException(BadRequestError::class);

		$this->service->grouped($this->target(), $this->columns['name'], [], AggregateOrder::COUNT_DESC, AggregationService::MAX_GROUPS + 1);
	}

	public function testAMonthlyTimeseriesHasTheMonthsWithoutRows(): void {
		$series = $this->service->timeseries($this->target(), $this->columns['ordered'], 'MONTH', new DateTimeZone('UTC'), null, null, [$this->columns['amount']]);

		$this->assertSame(
			['2026-01-01' => 2, '2026-02-01' => 0, '2026-03-01' => 1, '2026-04-01' => 0, '2026-05-01' => 0, '2026-06-01' => 0, '2026-07-01' => 0, '2026-08-01' => 0, '2026-09-01' => 0, '2026-10-01' => 1],
			array_combine(array_column($series, 'start'), array_column($series, 'rows')),
		);
		$this->assertSame('2026-02-01', $series[0]['end']);
		$this->assertSame(30.5, $series[0]['columns'][$this->columns['amount']->getId()]['sum']);
		$this->assertNull($series[1]['columns'][$this->columns['amount']->getId()]['sum']);
	}

	public function testATimeseriesCountsTheDaysInTheTimezoneAcrossTheChangesOfDaylightSavingTime(): void {
		// stored in UTC: 2026-03-29 00:30 is 01:30 in Amsterdam, before the clocks go forward at 02:00,
		// and 2026-10-24 22:30 is 00:30 on the 25th, before they go back at 03:00
		$amsterdam = new DateTimeZone('Europe/Amsterdam');

		$march = $this->service->timeseries($this->target(), $this->columns['ordered'], 'DAY', $amsterdam, '2026-03-28', '2026-03-30', []);
		$october = $this->service->timeseries($this->target(), $this->columns['ordered'], 'DAY', $amsterdam, '2026-10-24', '2026-10-25', []);
		$january = $this->service->timeseries($this->target(), $this->columns['ordered'], 'DAY', $amsterdam, '2026-01-31', '2026-02-01', []);

		$this->assertSame(['2026-03-28' => 0, '2026-03-29' => 1, '2026-03-30' => 0], array_combine(array_column($march, 'start'), array_column($march, 'rows')));
		$this->assertSame(['2026-10-24' => 0, '2026-10-25' => 1], array_combine(array_column($october, 'start'), array_column($october, 'rows')));
		$this->assertSame(['2026-01-31' => 0, '2026-02-01' => 1], array_combine(array_column($january, 'start'), array_column($january, 'rows')));
	}

	public function testATimeseriesReadsTheStoredTimesInTheInstanceTimezone(): void {
		$this->instanceTimezone = $this->createMock(InstanceTimezone::class);
		$this->instanceTimezone->method('get')->willReturn(new DateTimeZone('Europe/Amsterdam'));
		$service = $this->serviceWithInstanceTimezone($this->instanceTimezone);

		// 2026-01-31 23:30 in Amsterdam is 22:30 in UTC, still on the 31st
		$series = $service->timeseries($this->target(), $this->columns['ordered'], 'DAY', new DateTimeZone('UTC'), '2026-01-31', '2026-02-01', []);

		$this->assertSame(['2026-01-31' => 1, '2026-02-01' => 0], array_combine(array_column($series, 'start'), array_column($series, 'rows')));
	}

	public function testATimezoneWithHalfHoursIsCountedPerMinute(): void {
		// 2026-01-31 23:30 UTC is 05:00 on 1 February in India
		$series = $this->service->timeseries($this->target(), $this->columns['ordered'], 'DAY', new DateTimeZone('Asia/Kolkata'), '2026-01-31', '2026-02-01', []);

		$this->assertSame(['2026-01-31' => 0, '2026-02-01' => 1], array_combine(array_column($series, 'start'), array_column($series, 'rows')));

		// 18:30 UTC is midnight in India: per hour it would count from 18:00 UTC, 23:30 on the 30th
		$this->givenRow(['ordered' => '2026-06-30 18:30']);
		$series = $this->service->timeseries($this->target(), $this->columns['ordered'], 'DAY', new DateTimeZone('Asia/Kolkata'), '2026-06-30', '2026-07-01', []);

		$this->assertSame(['2026-06-30' => 0, '2026-07-01' => 1], array_combine(array_column($series, 'start'), array_column($series, 'rows')));
	}

	public function testAnIsoWeekRunsAcrossTheNewYear(): void {
		$this->givenRow(['due' => '2026-12-31']);
		$this->givenRow(['due' => '2027-01-01']);

		$series = $this->service->timeseries($this->target(), $this->columns['due'], 'WEEK', new DateTimeZone('UTC'), '2026-12-28', '2027-01-04', []);

		$this->assertSame([['2026-12-28', '2027-01-04', 2], ['2027-01-04', '2027-01-11', 0]], array_map(static fn (array $bucket): array => [$bucket['start'], $bucket['end'], $bucket['rows']], $series));
	}

	public function testATimeseriesOfTheCreationTimeIsFoldedInAnotherTimezone(): void {
		foreach (['Europe/Amsterdam', 'Asia/Kolkata'] as $timezone) {
			$series = $this->service->timeseries($this->target(), Column::TYPE_META_CREATED_AT, 'DAY', new DateTimeZone($timezone), null, null, []);

			$this->assertSame(5, array_sum(array_column($series, 'rows')), $timezone);
		}
	}

	public function testATimeseriesUpToTheLastDayOfTheYear9999KeepsItsRows(): void {
		$this->givenRow(['ordered' => '9999-06-01 10:00']);

		$series = $this->service->timeseries($this->target(), $this->columns['ordered'], 'YEAR', new DateTimeZone('UTC'), '9000-01-01', '9999-12-31', []);

		$this->assertCount(1000, $series);
		$this->assertSame(['9999-01-01', 1], [end($series)['start'], end($series)['rows']]);
	}

	public function testATimeseriesWithToBeforeFromIsRefused(): void {
		$this->expectException(BadRequestError::class);

		$this->service->timeseries($this->target(), $this->columns['ordered'], 'DAY', new DateTimeZone('UTC'), '2026-02-01', '2026-01-31', []);
	}

	public function testATimeseriesWithoutFromAndToWithTooManyPeriodsIsRefused(): void {
		$this->givenRow(['ordered' => '2030-01-01 00:00']);
		$this->expectException(BadRequestError::class);

		$this->service->timeseries($this->target(), $this->columns['ordered'], 'DAY', new DateTimeZone('UTC'), null, null, []);
	}

	public function testATimeseriesOverTooManyDistinctTimesIsRefused(): void {
		$mapper = $this->createMock(RowAggregateMapper::class);
		$mapper->expects($this->once())
			->method('aggregate')
			->with($this->tableId, $this->anything(), $this->anything(), null, 'user1', [], $this->anything(), null, AggregationService::MAX_TIME_GROUPS + 1)
			->willReturn(array_fill(0, AggregationService::MAX_TIME_GROUPS + 1, ['key' => ['2026-01-01'], 'rows' => 1, 'columns' => []]));
		$service = $this->serviceWith(userConfig: $this->createMock(IUserConfig::class), aggregateMapper: $mapper);
		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage('too many distinct times');

		$service->timeseries($this->target(), $this->columns['ordered'], 'MONTH', new DateTimeZone('UTC'), null, null, []);
	}

	public function testTheTimezoneIsTheOneAskedForElseTheUsersElseTheInstances(): void {
		$userConfig = $this->createMock(IUserConfig::class);
		$userConfig->method('getValueString')->willReturnCallback(static fn (string $userId): string => match ($userId) {
			'tokyo' => 'Asia/Tokyo',
			'nowhere' => 'Nowhere/Else',
			default => '',
		});
		$service = $this->serviceWith(userConfig: $userConfig);

		$this->assertSame('Pacific/Auckland', $service->timezoneFor('tokyo', 'Pacific/Auckland')->getName());
		$this->assertSame('Asia/Tokyo', $service->timezoneFor('tokyo', null)->getName());
		$this->assertSame('UTC', $service->timezoneFor('nowhere', null)->getName());
		$this->assertSame('UTC', $service->timezoneFor('user1', null)->getName());
		$this->expectException(BadRequestError::class);
		$service->timezoneFor('user1', 'Nowhere/Else');
	}

	public function testAWeeklyTimeseriesOfDatesStartsOnMonday(): void {
		$series = $this->service->timeseries($this->target(), $this->columns['due'], 'WEEK', new DateTimeZone('Pacific/Auckland'), null, null, []);

		$this->assertSame('2026-01-19', $series[0]['start']);
		$this->assertSame(1, $series[0]['rows']);
		$this->assertSame(['2026-01-26', 1], [$series[1]['start'], $series[1]['rows']]);
		$this->assertSame(['2026-03-23', 1], [end($series)['start'], end($series)['rows']]);
		$this->assertCount(10, $series);
	}

	public function testATimeseriesOfTheCreationTimeCountsEveryRow(): void {
		$series = $this->service->timeseries($this->target(), Column::TYPE_META_CREATED_AT, 'YEAR', new DateTimeZone('UTC'), null, null, []);

		$this->assertSame(5, array_sum(array_column($series, 'rows')));
	}

	public function testATimeseriesWithTooManyPeriodsIsRefused(): void {
		$this->expectException(BadRequestError::class);

		$this->service->timeseries($this->target(), $this->columns['ordered'], 'DAY', new DateTimeZone('UTC'), '2020-01-01', '2026-01-01', []);
	}

	public function testATimeseriesRefusesADateInAnotherFormat(): void {
		$this->expectException(BadRequestError::class);

		$this->service->timeseries($this->target(), $this->columns['ordered'], 'DAY', new DateTimeZone('UTC'), '2026-1-1', null, []);
	}

	public function testATimeseriesWithoutRowsIsEmpty(): void {
		$this->assertSame([], $this->service->timeseries($this->target(['status' => '3']), $this->columns['due'], 'MONTH', new DateTimeZone('UTC'), null, null, []));
	}

	/**
	 * @param array<string, mixed> $filter
	 */
	private function target(array $filter = [], ?string $search = null): AggregateTarget {
		$criteria = $this->resolver->resolve(RowListQuery::createFromRequest(null, null, null, null, $search, null, $filter), array_values($this->columns), [], []);
		$columns = [];
		foreach ($this->columns as $column) {
			$columns[$column->getId()] = $column;
		}
		return new AggregateTarget($this->tableId, $columns, $criteria['filter'], 'user1', $criteria['matchesNothing'], 'user1', $criteria['search']);
	}

	private function serviceWith(IUserConfig $userConfig, ?RowAggregateMapper $aggregateMapper = null): AggregationService {
		return new AggregationService(
			$this->createMock(RowService::class),
			$aggregateMapper ?? new RowAggregateMapper($this->connectionAdapter, $this->mapper, $this->logger),
			$this->instanceTimezone,
			$userConfig,
			$this->createMock(UserHelper::class),
			$this->createMock(GroupHelper::class),
			$this->createMock(CircleHelper::class),
			$this->logger,
		);
	}

	private function serviceWithInstanceTimezone(InstanceTimezone $instanceTimezone): AggregationService {
		return new AggregationService(
			$this->createMock(RowService::class),
			new RowAggregateMapper($this->connectionAdapter, $this->mapper, $this->logger),
			$instanceTimezone,
			$this->createMock(IUserConfig::class),
			$this->createMock(UserHelper::class),
			$this->createMock(GroupHelper::class),
			$this->createMock(CircleHelper::class),
			$this->logger,
		);
	}

	/**
	 * @param list<array{key: ?string, label: ?string, rows: int, columns: array<int, array{sum: ?float}>}> $groups
	 * @return list<array{?string, ?string, int, ?float}>
	 */
	private function summarise(array $groups, string $columnName): array {
		$columnId = $this->columns[$columnName]->getId();
		return array_map(static fn (array $group): array => [$group['key'], $group['label'], $group['rows'], $group['columns'][$columnId]['sum']], $groups);
	}

	/**
	 * @param array<string, mixed> $settings stored settings of the column
	 */
	private function givenColumn(string $name, string $type, string $subtype, array $settings = []): void {
		$column = new Column();
		$column->setId($this->createTestColumn($this->tableId, ['title' => ucfirst($name), 'type' => $type, 'subtype' => $subtype] + $settings)['id']);
		$column->setTableId($this->tableId);
		$column->setTitle(ucfirst($name));
		$column->setTechnicalName($name);
		$column->setType($type);
		$column->setSubtype($subtype);
		$column->setSelectionOptions($settings['selection_options'] ?? null);
		$column->setNumberDecimals($settings['number_decimals'] ?? null);
		$column->setCustomSettings($settings['custom_settings'] ?? null);
		$this->columns[$name] = $column;
	}

	/**
	 * @param array<string, mixed> $valuesByName
	 */
	private function givenRow(array $valuesByName): void {
		$row = new Row2();
		$row->setTableId($this->tableId);
		$data = [];
		foreach ($valuesByName as $columnName => $value) {
			$data[] = ['columnId' => $this->columns[$columnName]->getId(), 'value' => $value];
		}
		$row->setData($data);
		$this->mapper->insert($row, 'user1');
	}
}
