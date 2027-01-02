<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Service;

use OCA\Tables\Db\Column;
use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Model\AggregateTarget;
use OCA\Tables\Service\AggregateService;
use OCA\Tables\Service\AggregationService;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

final class AggregateServiceTest extends TestCase {
	private AggregationService&MockObject $aggregationService;
	private AggregateService $service;
	private Column $amount;
	private AggregateTarget $target;

	protected function setUp(): void {
		$this->aggregationService = $this->createMock(AggregationService::class);
		$this->service = new AggregateService($this->aggregationService);
		$this->amount = new Column();
		$this->amount->setId(7);
		$this->amount->setTechnicalName('amount');
		$this->amount->setType(Column::TYPE_NUMBER);
		$this->amount->setNumberPrefix('€');
		$this->amount->setNumberDecimals(2);
		$this->target = new AggregateTarget(3, [7 => $this->amount], [], 'alice', false, 'alice');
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
