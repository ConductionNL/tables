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
use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Helper\InstanceTimezone;
use OCA\Tables\Model\AggregateTarget;
use OCA\Tables\Model\RowListQuery;
use OCA\Tables\Service\AggregateService;
use OCA\Tables\Service\AggregationService;
use OCA\Tables\Service\RelationService;
use OCA\Tables\Service\RowQueryResolver;
use OCA\Tables\Service\RowService;
use OCP\IConfig;
use OCP\IUserManager;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

final class AggregateServiceTest extends TestCase {
	private AggregationService&MockObject $aggregationService;
	private RowService&MockObject $rowService;
	private IUserManager&MockObject $userManager;
	private AggregateService $service;
	private Column $amount;
	private Column $status;
	private Column $due;
	private AggregateTarget $target;

	protected function setUp(): void {
		$this->aggregationService = $this->createMock(AggregationService::class);
		$this->rowService = $this->createMock(RowService::class);
		$this->userManager = $this->createMock(IUserManager::class);
		$config = $this->createMock(IConfig::class);
		$config->method('getSystemValueString')->with('default_timezone', 'UTC')->willReturn('UTC');
		$this->service = new AggregateService($this->aggregationService, $this->rowService, new RowQueryResolver(), $this->userManager, $this->createMock(RelationService::class), new InstanceTimezone($config));
		$this->amount = new Column();
		$this->amount->setId(7);
		$this->amount->setTechnicalName('amount');
		$this->amount->setType(Column::TYPE_NUMBER);
		$this->amount->setNumberPrefix('€');
		$this->amount->setNumberDecimals(2);
		$this->status = new Column();
		$this->status->setId(5);
		$this->status->setTechnicalName('status');
		$this->status->setType(Column::TYPE_TEXT);
		$this->due = new Column();
		$this->due->setId(6);
		$this->due->setTechnicalName('due');
		$this->due->setType(Column::TYPE_DATETIME);
		$this->target = new AggregateTarget(3, [7 => $this->amount], [], 'alice', false, 'alice');
	}

	private function groupTarget(): AggregateTarget {
		return new AggregateTarget(3, [7 => $this->amount, 5 => $this->status, 6 => $this->due], [], 'alice', false, 'alice');
	}

	public function testOneColumnIsGroupedByTheAggregationServiceAndSumsEachGroup(): void {
		$this->aggregationService->method('resolveTarget')->willReturn($this->groupTarget());
		$this->aggregationService->expects($this->once())->method('grouped')
			->with($this->anything(), $this->status, [$this->amount], AggregateOrder::VALUE_ASC, AggregateService::MAX_GROUPS)
			->willReturn([
				['key' => 'closed', 'label' => 'Closed', 'type' => null, 'rows' => 1, 'columns' => [7 => ['count' => 1, 'sum' => 5.0, 'min' => '5', 'max' => '5']]],
				['key' => 'open', 'label' => null, 'type' => null, 'rows' => 2, 'columns' => [7 => ['count' => 2, 'sum' => 17.0, 'min' => '7', 'max' => '10']]],
				['key' => null, 'label' => null, 'type' => null, 'rows' => 1, 'columns' => [7 => ['count' => 1, 'sum' => 2.0, 'min' => '2', 'max' => '2']]],
			]);
		$this->rowService->expects($this->never())->method('findPage');

		$result = $this->service->grouped(3, null, null, null, 'alice', 'sum', 'amount', ['status'], null);

		$this->assertSame([
			['keys' => ['closed'], 'labels' => ['Closed'], 'value' => 5.0],
			['keys' => ['open'], 'labels' => ['open'], 'value' => 17.0],
			['keys' => [null], 'labels' => [null], 'value' => 2.0],
		], $result['groups']);
		$this->assertSame(4, $result['rows']);
	}

	public function testADateWithABucketIsATimeseriesKeyedByTheBucket(): void {
		$this->aggregationService->method('resolveTarget')->willReturn($this->groupTarget());
		$this->aggregationService->method('timezoneFor')->with('alice', null)->willReturn(new DateTimeZone('Europe/Amsterdam'));
		$this->aggregationService->expects($this->once())->method('timeseries')
			->with($this->anything(), Column::TYPE_META_CREATED_AT, 'MONTH', $this->isInstanceOf(DateTimeZone::class), null, null, [])
			->willReturn([
				['start' => '2026-11-01', 'end' => '2026-12-01', 'rows' => 2, 'columns' => []],
				['start' => '2026-12-01', 'end' => '2027-01-01', 'rows' => 0, 'columns' => []],
			]);

		$result = $this->service->grouped(3, null, null, null, 'alice', 'count', null, ['createdAt'], 'month');

		$this->assertSame([
			['keys' => ['2026-11'], 'labels' => ['2026-11'], 'value' => 2],
			['keys' => ['2026-12'], 'labels' => ['2026-12'], 'value' => 0],
		], $result['groups']);
		$this->assertSame(2, $result['rows']);
	}

	public function testADateColumnWithABucketIsATimeseriesOverThatColumn(): void {
		$this->aggregationService->method('resolveTarget')->willReturn($this->groupTarget());
		$this->aggregationService->method('timezoneFor')->willReturn(new DateTimeZone('UTC'));
		$this->aggregationService->expects($this->once())->method('timeseries')
			->with($this->anything(), $this->due, 'WEEK', $this->anything(), null, null, [$this->amount])
			->willReturn([['start' => '2026-12-14', 'end' => '2026-12-21', 'rows' => 3, 'columns' => [7 => ['count' => 3, 'sum' => 9.0, 'min' => '1', 'max' => '5']]]]);

		$result = $this->service->grouped(3, null, null, null, 'alice', 'max', 'amount', ['due'], 'week');

		$this->assertSame([['keys' => ['2026-W51'], 'labels' => ['2026-W51'], 'value' => 5]], $result['groups']);
	}

	public function testTwoFieldsAreGroupedOverTheRows(): void {
		$this->aggregationService->method('resolveTarget')->willReturn($this->groupTarget());
		$this->aggregationService->expects($this->never())->method('grouped');
		$rows = [];
		foreach ([['open', '2026-11-03 08:00:00'], ['open', '2026-11-20 08:00:00'], ['closed', '2026-12-01 08:00:00']] as $index => [$status, $created]) {
			$row = new Row2();
			$row->setId($index + 1);
			$row->setCreatedAt($created);
			$row->setData([['columnId' => 5, 'value' => $status]]);
			$rows[] = $row;
		}
		$this->rowService->method('findPage')->willReturn(['rows' => $rows, 'total' => 3, 'extendColumnIds' => []]);
		$this->aggregationService->method('timezoneFor')->willReturn(new DateTimeZone('UTC'));

		$result = $this->service->grouped(null, 8, null, null, 'alice', 'count', null, ['createdAt', 'status'], 'month');

		$this->assertSame([
			['keys' => ['2026-11', 'open'], 'labels' => ['2026-11', 'open'], 'value' => 2],
			['keys' => ['2026-12', 'closed'], 'labels' => ['2026-12', 'closed'], 'value' => 1],
		], $result['groups']);
		$this->assertSame(3, $result['rows']);
	}

	public function testTheCreatorIsLabelledByUserName(): void {
		$this->aggregationService->method('resolveTarget')->willReturn($this->groupTarget());
		$row = new Row2();
		$row->setId(1);
		$row->setCreatedBy('alice');
		$row->setCreatedAt('2026-12-01 10:00:00');
		$row->setData([]);
		$this->rowService->method('findPage')->willReturn(['rows' => [$row], 'total' => 1, 'extendColumnIds' => []]);
		$this->userManager->method('getDisplayName')->with('alice')->willReturn('Alice de Vries');

		$result = $this->service->grouped(3, null, null, null, 'alice', 'count', null, ['createdBy'], null);

		$this->assertSame([['keys' => ['alice'], 'labels' => ['Alice de Vries'], 'value' => 1]], $result['groups']);
	}

	public function testGroupingRefusesAnUnknownFieldABadBucketAndTooManyFields(): void {
		$this->aggregationService->method('resolveTarget')->willReturn($this->groupTarget());
		foreach ([[['nope'], null], [['amount'], 'hour'], [['amount', 'id', 'createdAt'], null], [[], null]] as [$groupBy, $bucket]) {
			try {
				$this->service->grouped(3, null, null, null, 'alice', 'count', null, $groupBy, $bucket);
				$this->fail('accepted ' . json_encode([$groupBy, $bucket]));
			} catch (BadRequestError) {
				$this->addToAssertionCount(1);
			}
		}
	}

	private function row(int $id, array $cells, string $createdAt = '2026-12-01 10:00:00'): Row2 {
		$row = new Row2();
		$row->setId($id);
		$row->setCreatedAt($createdAt);
		$row->setData(array_map(static fn (int $columnId, mixed $value): array => ['columnId' => $columnId, 'value' => $value], array_keys($cells), $cells));
		return $row;
	}

	public function testTwoFieldsBucketADateInTheUsersTimezoneAsATimeseriesDoes(): void {
		$this->aggregationService->method('resolveTarget')->willReturn($this->groupTarget());
		$this->aggregationService->method('timezoneFor')->with('alice', null)->willReturn(new DateTimeZone('Europe/Amsterdam'));
		// 23:30 UTC on 2 October is 01:30 on 3 October in Amsterdam
		$this->rowService->method('findPage')->willReturn(['rows' => [$this->row(1, [5 => 'open'], '2026-10-02 23:30:00')], 'total' => 1, 'extendColumnIds' => []]);

		$result = $this->service->grouped(3, null, null, null, 'alice', 'count', null, ['createdAt', 'status'], 'day');

		$this->assertSame([['keys' => ['2026-10-03', 'open'], 'labels' => ['2026-10-03', 'open'], 'value' => 1]], $result['groups']);
	}

	public function testGroupsOverTheRowsAreOrderedByValueWithoutAValueLast(): void {
		$this->aggregationService->method('resolveTarget')->willReturn($this->groupTarget());
		$this->rowService->method('findPage')->willReturn(['rows' => [
			$this->row(1, [5 => '10', 7 => 1]),
			$this->row(2, [5 => null, 7 => 1]),
			$this->row(3, [5 => '9', 7 => 1]),
			$this->row(4, [5 => '9', 7 => 2]),
		], 'total' => 4, 'extendColumnIds' => []]);

		$result = $this->service->grouped(3, null, null, null, 'alice', 'count', null, ['status', 'amount'], null);

		$this->assertSame([['9', '1'], ['9', '2'], ['10', '1'], [null, '1']], array_column($result['groups'], 'keys'));
	}

	public function testGroupsOverTheRowsReadEveryPage(): void {
		$this->aggregationService->method('resolveTarget')->willReturn($this->groupTarget());
		$offsets = [];
		$this->rowService->method('findPage')->willReturnCallback(function (RowListQuery $query) use (&$offsets): array {
			$offsets[] = $query->offset;
			return ['rows' => [$this->row(count($offsets), [5 => 'open', 7 => count($offsets) * 10])], 'total' => RowListQuery::MAX_LIMIT + 1, 'extendColumnIds' => []];
		});

		$result = $this->service->grouped(3, null, null, null, 'alice', 'avg', 'amount', ['status', 'id'], null);

		$this->assertSame([0, RowListQuery::MAX_LIMIT], $offsets);
		$this->assertSame([10.0, 20.0], array_column($result['groups'], 'value'));
	}

	public function testGroupsOverTheRowsRefuseMoreRowsThanTheyMayRead(): void {
		$this->aggregationService->method('resolveTarget')->willReturn($this->groupTarget());
		$this->rowService->method('findPage')->willReturn(['rows' => [], 'total' => AggregateService::MAX_ROWS + 1, 'extendColumnIds' => []]);

		$this->expectException(BadRequestError::class);
		$this->service->grouped(3, null, null, null, 'alice', 'count', null, ['status', 'amount'], null);
	}

	public function testATimeseriesWithMoreThanTheGroupLimitIsRefused(): void {
		$this->aggregationService->method('resolveTarget')->willReturn($this->groupTarget());
		$this->aggregationService->method('timezoneFor')->willReturn(new DateTimeZone('UTC'));
		$this->aggregationService->method('timeseries')->willReturn(array_fill(0, AggregateService::MAX_GROUPS + 1, ['start' => '2026-01-01', 'end' => '2026-01-02', 'rows' => 0, 'columns' => []]));

		$this->expectException(BadRequestError::class);
		$this->service->grouped(3, null, null, null, 'alice', 'count', null, ['createdAt'], 'day');
	}

	public function testAUsergroupCellIsLabelledByItsDisplayNamesAndKeyedByItsValue(): void {
		$owner = new Column();
		$owner->setId(8);
		$owner->setTechnicalName('owner');
		$owner->setType(Column::TYPE_USERGROUP);
		$this->aggregationService->method('resolveTarget')->willReturn(new AggregateTarget(3, [5 => $this->status, 8 => $owner], [], 'alice', false, 'alice'));
		$value = [['id' => 'bob', 'type' => 0, 'displayName' => 'Bob Builder']];
		$this->rowService->method('findPage')->willReturn(['rows' => [$this->row(1, [8 => $value, 5 => 'open'])], 'total' => 1, 'extendColumnIds' => []]);

		$result = $this->service->grouped(3, null, null, null, 'alice', 'count', null, ['owner', 'status'], null);

		$this->assertSame([[json_encode($value), 'open']], array_column($result['groups'], 'keys'));
		$this->assertSame([['Bob Builder', 'open']], array_column($result['groups'], 'labels'));
	}

	public function testBucketsReadTheStoredTimezoneAndCountInTheLocalOne(): void {
		$this->assertSame('2026-10-03', AggregateService::bucket('2026-10-02 23:30:00', 'day', new DateTimeZone('UTC'), new DateTimeZone('Europe/Amsterdam')));
		$this->assertSame('2026-10', AggregateService::bucket('2026-10-31 23:30:00', 'month', new DateTimeZone('Europe/Amsterdam'), new DateTimeZone('Europe/Amsterdam')));
	}

	public function testBuckets(): void {
		$this->assertSame('2026-12-18', AggregateService::bucket('2026-12-18 23:10:00', 'day'));
		$this->assertSame('2026-W51', AggregateService::bucket('2026-12-18', 'week'));
		$this->assertSame('2026-12', AggregateService::bucket('2026-12-18', 'month'));
		$this->assertSame('2026', AggregateService::bucket('2026-12-18', 'year'));
		$this->assertSame('soon', AggregateService::bucket('soon', 'month'));
	}

	public function testCountResolvesTheTargetLikeTheListingAndTakesItsRows(): void {
		$filter = [[['columnId' => 7, 'operator' => 'is-greater-than', 'value' => 1]]];
		$this->aggregationService->expects($this->once())->method('resolveTarget')->with(3, null, $filter, 'ap', 'alice')->willReturn($this->target);
		$this->aggregationService->expects($this->once())->method('value')->with($this->target, [])->willReturn(['rows' => 4, 'columns' => []]);

		$this->assertSame(['aggregate' => 'count', 'field' => null, 'value' => 4, 'rows' => 4, 'format' => null], $this->service->value(3, null, $filter, 'ap', 'alice', 'count', null));
	}

	public function testSumReadsTheNamedColumn(): void {
		$this->aggregationService->method('resolveTarget')->willReturn($this->target);
		$this->aggregationService->expects($this->once())->method('value')->with($this->target, [$this->amount])
			->willReturn(['rows' => 6, 'columns' => [7 => ['count' => 5, 'sum' => 40.0, 'min' => '2', 'max' => '15.5']]]);

		$this->assertSame(['aggregate' => 'sum', 'field' => 'amount', 'value' => 40.0, 'rows' => 6, 'format' => ['prefix' => '€', 'suffix' => '', 'decimals' => 2]], $this->service->value(3, null, null, null, 'alice', 'sum', 'amount'));
	}

	public function testAColumnCanBeNamedByItsId(): void {
		$this->aggregationService->method('resolveTarget')->willReturn($this->target);
		$this->aggregationService->method('value')->willReturn(['rows' => 2, 'columns' => [7 => ['count' => 2, 'sum' => 9.0, 'min' => '4', 'max' => '5']]]);

		$this->assertSame(5, $this->service->value(3, null, null, null, 'alice', 'max', '7')['value']);
	}

	public function testAnUnknownFieldIsRefused(): void {
		$this->aggregationService->method('resolveTarget')->willReturn($this->target);

		$this->expectException(BadRequestError::class);
		$this->service->value(3, null, null, null, 'alice', 'sum', 'price');
	}

	public function testAValueOverAColumnNeedsAField(): void {
		$this->aggregationService->expects($this->never())->method('resolveTarget');

		$this->expectException(BadRequestError::class);
		$this->service->value(3, null, null, null, 'alice', 'avg', ' ');
	}

	public function testASumOverATextColumnIsRefusedBeforeAnyValueIsRead(): void {
		$this->aggregationService->method('resolveTarget')->willReturn($this->groupTarget());
		$this->aggregationService->expects($this->never())->method('value');

		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage('The sum aggregate needs a number column; status is not one.');
		$this->service->value(3, null, null, null, 'alice', 'sum', 'status');
	}

	public function testAGroupedAverageOverATextColumnIsRefused(): void {
		$this->aggregationService->method('resolveTarget')->willReturn($this->groupTarget());
		$this->aggregationService->expects($this->never())->method('grouped');

		$this->expectException(BadRequestError::class);
		$this->service->grouped(3, null, null, null, 'alice', 'avg', 'status', ['due'], 'month');
	}

	public function testAGroupedCountMayNameAnyColumn(): void {
		$this->aggregationService->method('resolveTarget')->willReturn($this->groupTarget());
		$this->aggregationService->method('grouped')->willReturn([]);

		$this->assertSame([], $this->service->grouped(3, null, null, null, 'alice', 'count', 'status', ['status'], null)['groups']);
	}

	public function testRefusesAnUnknownAggregate(): void {
		$this->expectException(BadRequestError::class);
		$this->service->value(3, null, null, null, 'alice', 'median', 'amount');
	}

	public function testOnlyANumberColumnCarriesAFormat(): void {
		$this->amount->setNumberSuffix(' kg');
		$this->assertSame(['prefix' => '€', 'suffix' => ' kg', 'decimals' => 2], AggregateService::format($this->amount));

		$this->amount->setNumberDecimals(null);
		$this->assertNull(AggregateService::format($this->amount)['decimals']);

		$status = new Column();
		$status->setType(Column::TYPE_SELECTION);
		$this->assertNull(AggregateService::format($status));
	}

	public function testPick(): void {
		$measured = ['count' => 4, 'sum' => 10.0, 'min' => '1', 'max' => '4.5'];
		$this->assertSame(10.0, AggregateService::pick('sum', $measured));
		$this->assertSame(2.5, AggregateService::pick('avg', $measured));
		$this->assertSame(1, AggregateService::pick('min', $measured));
		$this->assertSame(4.5, AggregateService::pick('max', $measured));

		$empty = ['count' => 0, 'sum' => null, 'min' => null, 'max' => null];
		$this->assertSame(0, AggregateService::pick('sum', $empty));
		$this->assertNull(AggregateService::pick('avg', $empty));
		$this->assertNull(AggregateService::pick('min', $empty));
	}
}
