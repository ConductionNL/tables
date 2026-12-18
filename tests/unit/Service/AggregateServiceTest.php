<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Service;

use OCA\Tables\Db\Row2;
use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Model\RowListQuery;
use OCA\Tables\Service\AggregateService;
use OCA\Tables\Service\RowService;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

final class AggregateServiceTest extends TestCase {
	private RowService&MockObject $rowService;
	private AggregateService $service;

	protected function setUp(): void {
		$this->rowService = $this->createMock(RowService::class);
		$this->service = new AggregateService($this->rowService);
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

		$this->assertSame(['aggregate' => 'count', 'field' => null, 'value' => 12, 'rows' => 12], $this->service->value($this->query(), 3, null, 'reader', 'count', null));
	}

	public function testSumReadsOnlyTheFieldAndSkipsEmptyCells(): void {
		$this->rowService->expects($this->once())->method('findPage')
			->with($this->callback(fn (RowListQuery $q): bool => $q->fields === ['price']), null, 5, 'reader')
			->willReturn(['rows' => $this->rows([2, '3.5', null, 'n/a']), 'total' => 4, 'extendColumnIds' => []]);

		$this->assertSame(['aggregate' => 'sum', 'field' => 'price', 'value' => 5.5, 'rows' => 4], $this->service->value($this->query(), null, 5, 'reader', 'sum', 'price'));
	}

	public function testPagesThroughEveryMatchingRow(): void {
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

	public function testReduce(): void {
		$this->assertSame(0, AggregateService::reduce('sum', []));
		$this->assertNull(AggregateService::reduce('avg', []));
		$this->assertSame(2.0, AggregateService::reduce('avg', [1.0, 3.0]));
		$this->assertSame(1.0, AggregateService::reduce('min', [3.0, 1.0]));
		$this->assertSame(2, AggregateService::reduce('count', [3.0, 1.0]));
	}
}
