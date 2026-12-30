<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Service;

use OCA\Tables\Db\Column;
use OCA\Tables\Db\Row2;
use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Model\RowListQuery;
use OCA\Tables\Service\AggregateService;
use OCA\Tables\Service\ColumnService;
use OCA\Tables\Service\RelationService;
use OCA\Tables\Service\RowQueryResolver;
use OCA\Tables\Service\RowService;
use OCP\IUserManager;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

final class AggregateServiceTest extends TestCase {
	private RowService&MockObject $rowService;
	private ColumnService&MockObject $columnService;
	private IUserManager&MockObject $userManager;
	private RelationService&MockObject $relationService;
	private AggregateService $service;

	protected function setUp(): void {
		$this->rowService = $this->createMock(RowService::class);
		$this->columnService = $this->createMock(ColumnService::class);
		$this->userManager = $this->createMock(IUserManager::class);
		$this->relationService = $this->createMock(RelationService::class);
		$this->service = new AggregateService($this->rowService, $this->columnService, new RowQueryResolver(), $this->userManager, $this->relationService);
	}

	private function column(int $id, string $technicalName): Column {
		$column = new Column();
		$column->setId($id);
		$column->setTechnicalName($technicalName);
		$column->setType('number');
		return $column;
	}

	/**
	 * @param list<array{0: ?string, 1: mixed, 2?: string}> $rows status, price, createdAt
	 * @return list<Row2>
	 */
	private function groupRows(array $rows): array {
		$result = [];
		foreach ($rows as $index => $row) {
			$r = new Row2();
			$r->setId($index + 1);
			$r->setCreatedAt($row[2] ?? '2026-12-01 10:00:00');
			$r->setData([['columnId' => 5, 'value' => $row[0]], ['columnId' => 4, 'value' => $row[1]]]);
			$result[] = $r;
		}
		return $result;
	}

	public function testGroupsTheRowsByAColumnAndSumsEachGroup(): void {
		$this->columnService->method('findAllByTable')->with(3, 'reader')->willReturn([$this->column(4, 'price'), $this->column(5, 'status')]);
		$this->rowService->expects($this->once())->method('findPage')
			->with($this->callback(fn (RowListQuery $q): bool => $q->fields === ['status', 'price']), 3, null, 'reader')
			->willReturn(['rows' => $this->groupRows([['open', 10], ['closed', 5], ['open', '7'], [null, 2]]), 'total' => 4, 'extendColumnIds' => []]);

		$result = $this->service->grouped($this->query(), 3, null, 'reader', 'sum', 'price', ['status'], null);

		$this->assertSame([
			['keys' => ['closed'], 'labels' => ['closed'], 'value' => 5.0],
			['keys' => ['open'], 'labels' => ['open'], 'value' => 17.0],
			['keys' => [null], 'labels' => [null], 'value' => 2.0],
		], $result['groups']);
		$this->assertSame(4, $result['rows']);
	}

	public function testLabelsARelationGroupByTheLabelOfTheRowItPointsAt(): void {
		$caseType = $this->column(5, 'case_type');
		$caseType->setType(Column::TYPE_RELATION);
		$this->columnService->method('findAllByTable')->willReturn([$this->column(4, 'price'), $caseType]);
		$this->relationService->expects($this->atLeastOnce())->method('getRelationData')->with($caseType)
			->willReturn([11 => ['id' => 11, 'label' => 'Complaint'], 12 => ['id' => 12, 'label' => 'Permit request']]);
		$this->rowService->method('findPage')->willReturn(['rows' => $this->groupRows([[11, 3], [12, 4], [11, 5], [99, 1]]), 'total' => 4, 'extendColumnIds' => []]);

		$result = $this->service->grouped($this->query(), 3, null, 'reader', 'count', null, ['case_type'], null);

		$this->assertSame([
			['keys' => ['11'], 'labels' => ['Complaint'], 'value' => 2],
			['keys' => ['12'], 'labels' => ['Permit request'], 'value' => 1],
			['keys' => ['99'], 'labels' => ['99'], 'value' => 1],
		], $result['groups']);
	}

	public function testLabelsASelectionGroupByItsOptionLabel(): void {
		$status = $this->column(5, 'status');
		$status->setType(Column::TYPE_SELECTION);
		$status->setSubtype('');
		$status->setSelectionOptions(json_encode([['id' => 1, 'label' => 'Open'], ['id' => 2, 'label' => 'Closed']]));
		$this->columnService->method('findAllByTable')->willReturn([$this->column(4, 'price'), $status]);
		$this->rowService->method('findPage')->willReturn(['rows' => $this->groupRows([[1, 3], [2, 4], [1, 5], [9, 1]]), 'total' => 4, 'extendColumnIds' => []]);

		$result = $this->service->grouped($this->query(), 3, null, 'reader', 'count', null, ['status'], null);

		$this->assertSame([
			['keys' => ['1'], 'labels' => ['Open'], 'value' => 2],
			['keys' => ['2'], 'labels' => ['Closed'], 'value' => 1],
			['keys' => ['9'], 'labels' => ['9'], 'value' => 1],
		], $result['groups']);
	}

	public function testLabelsAUsergroupGroupByDisplayNameAndTheCreatorByUserName(): void {
		$owner = $this->column(5, 'owner');
		$owner->setType(Column::TYPE_USERGROUP);
		$this->columnService->method('findAllByTable')->willReturn([$this->column(4, 'price'), $owner]);
		$row = new Row2();
		$row->setId(1);
		$row->setCreatedBy('alice');
		$row->setCreatedAt('2026-12-01 10:00:00');
		$row->setData([['columnId' => 5, 'value' => [['id' => 'bob', 'type' => 0, 'displayName' => 'Bob Jansen']]], ['columnId' => 4, 'value' => 1]]);
		$this->rowService->method('findPage')->willReturn(['rows' => [$row], 'total' => 1, 'extendColumnIds' => []]);
		$this->userManager->method('getDisplayName')->with('alice')->willReturn('Alice de Vries');

		$result = $this->service->grouped($this->query(), 3, null, 'reader', 'count', null, ['owner', 'createdBy'], null);

		$this->assertSame(['Bob Jansen', 'Alice de Vries'], $result['groups'][0]['labels']);
	}

	public function testCountsPerMonthOfCreationAndStatus(): void {
		$this->columnService->method('findAllByView')->with(8, 'reader')->willReturn([$this->column(4, 'price'), $this->column(5, 'status')]);
		$this->rowService->method('findPage')->willReturn(['rows' => $this->groupRows([
			['open', 1, '2026-11-03 08:00:00'],
			['open', 1, '2026-11-20 08:00:00'],
			['closed', 1, '2026-12-01 08:00:00'],
		]), 'total' => 3, 'extendColumnIds' => []]);

		$result = $this->service->grouped($this->query(), null, 8, 'reader', 'count', null, ['createdAt', 'status'], 'month');

		$this->assertSame([
			['keys' => ['2026-11', 'open'], 'labels' => ['2026-11', 'open'], 'value' => 2],
			['keys' => ['2026-12', 'closed'], 'labels' => ['2026-12', 'closed'], 'value' => 1],
		], $result['groups']);
	}

	public function testGroupingRefusesAnUnknownFieldABadBucketAndTooManyFields(): void {
		$this->columnService->method('findAllByTable')->willReturn([$this->column(4, 'price')]);
		foreach ([[['nope'], null], [['price'], 'hour'], [['price', 'id', 'createdAt'], null], [[], null]] as [$groupBy, $bucket]) {
			try {
				$this->service->grouped($this->query(), 3, null, 'reader', 'count', null, $groupBy, $bucket);
				$this->fail('accepted ' . json_encode([$groupBy, $bucket]));
			} catch (BadRequestError) {
				$this->addToAssertionCount(1);
			}
		}
	}

	public function testBuckets(): void {
		$this->assertSame('2026-12-18', AggregateService::bucket('2026-12-18 23:10:00', 'day'));
		$this->assertSame('2026-W51', AggregateService::bucket('2026-12-18', 'week'));
		$this->assertSame('2026-12', AggregateService::bucket('2026-12-18', 'month'));
		$this->assertSame('2026', AggregateService::bucket('2026-12-18', 'year'));
		$this->assertSame('soon', AggregateService::bucket('soon', 'month'));
	}

	private function query(): RowListQuery {
		return RowListQuery::createFromRequest(null, null, null, null, null, null, ['status' => 'open']);
	}

	/**
	 * @param list<mixed> $values
	 * @return list<Row2>
	 */
	private function rows(array $values): array {
		$rows = [];
		foreach ($values as $index => $value) {
			$row = new Row2();
			$row->setId($index + 1);
			$row->setData([['columnId' => 4, 'value' => $value]]);
			$rows[] = $row;
		}
		return $rows;
	}

	public function testCountTakesTheTotalOfTheFilteredListingWithoutValues(): void {
		$this->rowService->expects($this->once())->method('findPage')
			->with($this->callback(fn (RowListQuery $q): bool => $q->fields === [] && $q->limit === 1 && $q->filters === $this->query()->filters), 3, null, 'reader')
			->willReturn(['rows' => [], 'total' => 12, 'extendColumnIds' => []]);

		$this->assertSame(['aggregate' => 'count', 'field' => null, 'value' => 12, 'rows' => 12, 'format' => null], $this->service->value($this->query(), 3, null, 'reader', 'count', null));
	}

	public function testSumReadsOnlyTheFieldAndSkipsEmptyCells(): void {
		$price = $this->column(4, 'price');
		$price->setNumberPrefix('€');
		$price->setNumberDecimals(2);
		$this->columnService->method('findAllByView')->with(5, 'reader')->willReturn([$price, $this->column(5, 'status')]);
		$this->rowService->expects($this->once())->method('findPage')
			->with($this->callback(fn (RowListQuery $q): bool => $q->fields === ['price']), null, 5, 'reader')
			->willReturn(['rows' => $this->rows([2, '3.5', null, 'n/a']), 'total' => 4, 'extendColumnIds' => []]);

		$this->assertSame(['aggregate' => 'sum', 'field' => 'price', 'value' => 5.5, 'rows' => 4, 'format' => ['prefix' => '€', 'suffix' => '', 'decimals' => 2]], $this->service->value($this->query(), null, 5, 'reader', 'sum', 'price'));
	}

	public function testPagesThroughEveryMatchingRow(): void {
		$this->columnService->method('findAllByTable')->willReturn([$this->column(4, 'price')]);
		$first = $this->rows(array_fill(0, RowListQuery::MAX_LIMIT, 1));
		$this->rowService->expects($this->exactly(2))->method('findPage')
			->willReturnOnConsecutiveCalls(
				['rows' => $first, 'total' => RowListQuery::MAX_LIMIT + 1, 'extendColumnIds' => []],
				['rows' => $this->rows([9]), 'total' => RowListQuery::MAX_LIMIT + 1, 'extendColumnIds' => []],
			);

		$this->assertSame(9.0, $this->service->value($this->query(), 3, null, 'reader', 'max', 'price')['value']);
	}

	public function testRefusesMoreRowsThanItReads(): void {
		$this->rowService->method('findPage')->willReturn(['rows' => [], 'total' => AggregateService::MAX_ROWS + 1, 'extendColumnIds' => []]);

		$this->expectException(BadRequestError::class);
		$this->service->value($this->query(), 3, null, 'reader', 'sum', 'price');
	}

	public function testAValueOverAColumnNeedsAField(): void {
		$this->rowService->expects($this->never())->method('findPage');

		$this->expectException(BadRequestError::class);
		$this->service->value($this->query(), 3, null, 'reader', 'avg', ' ');
	}

	public function testRefusesAnUnknownAggregate(): void {
		$this->expectException(BadRequestError::class);
		$this->service->value($this->query(), 3, null, 'reader', 'median', 'price');
	}

	public function testOnlyANumberColumnCarriesAFormat(): void {
		$weight = $this->column(4, 'weight');
		$weight->setNumberSuffix(' kg');
		$this->assertSame(['prefix' => '', 'suffix' => ' kg', 'decimals' => null], AggregateService::format($weight));

		$status = $this->column(5, 'status');
		$status->setType(Column::TYPE_SELECTION);
		$this->assertNull(AggregateService::format($status));
	}

	public function testReduce(): void {
		$this->assertSame(0, AggregateService::reduce('sum', []));
		$this->assertNull(AggregateService::reduce('avg', []));
		$this->assertSame(2.0, AggregateService::reduce('avg', [1.0, 3.0]));
		$this->assertSame(1.0, AggregateService::reduce('min', [3.0, 1.0]));
		$this->assertSame(2, AggregateService::reduce('count', [3.0, 1.0]));
	}

	public function testASumOverATextColumnIsRefusedBeforeAnyRowIsRead(): void {
		$title = $this->column(6, 'title');
		$title->setType(Column::TYPE_TEXT);
		$this->columnService->method('findAllByTable')->willReturn([$this->column(4, 'price'), $title]);
		$this->rowService->expects($this->never())->method('findPage');

		foreach ([
			fn () => $this->service->value($this->query(), 3, null, 'reader', 'sum', 'title'),
			fn () => $this->service->value($this->query(), 3, null, 'reader', 'avg', '6'),
			fn () => $this->service->grouped($this->query(), 3, null, 'reader', 'sum', 'title', ['price'], null),
		] as $call) {
			try {
				$call();
				$this->fail('a calculation over a text column was answered');
			} catch (BadRequestError $e) {
				$this->assertStringContainsString('needs a number column', $e->getMessage());
			}
		}
	}
}
