<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Service;

use OCA\Tables\Constants\AggregateOrder;
use OCA\Tables\Constants\UsergroupType;
use OCA\Tables\Db\Column;
use OCA\Tables\Db\RowAggregateMapper;
use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Helper\CircleHelper;
use OCA\Tables\Helper\GroupHelper;
use OCA\Tables\Helper\InstanceTimezone;
use OCA\Tables\Helper\UserHelper;
use OCA\Tables\Model\AggregateTarget;
use OCA\Tables\Model\RowListQuery;
use OCA\Tables\Model\RowSearch;
use OCA\Tables\Service\AggregationService;
use OCA\Tables\Service\RowService;
use OCP\Config\IUserConfig;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Test\TestCase;

/**
 * The target of an aggregation comes from the rows listing, and only its columns are read.
 */
class AggregationServiceTest extends TestCase {
	private RowService&MockObject $rowService;
	private RowAggregateMapper&MockObject $aggregateMapper;
	private CircleHelper&MockObject $circleHelper;
	private AggregationService $service;

	protected function setUp(): void {
		parent::setUp();
		$this->rowService = $this->createMock(RowService::class);
		$this->aggregateMapper = $this->createMock(RowAggregateMapper::class);
		$this->circleHelper = $this->createMock(CircleHelper::class);
		$this->service = new AggregationService(
			$this->rowService,
			$this->aggregateMapper,
			$this->createMock(InstanceTimezone::class),
			$this->createMock(IUserConfig::class),
			$this->createMock(UserHelper::class),
			$this->createMock(GroupHelper::class),
			$this->circleHelper,
			$this->createMock(LoggerInterface::class),
		);
	}

	public function testTheTargetIsTheRowsListingOfTheViewForTheReader(): void {
		$shown = $this->column(5, Column::TYPE_NUMBER);
		$search = RowSearch::withoutIndex([['columnId' => 5, 'operator' => 'contains', 'value' => '1', 'literal' => true]]);
		$this->rowService->expects($this->once())
			->method('resolveListing')
			->with($this->isInstanceOf(RowListQuery::class), null, 9, 'reader')
			->willReturn([
				'tableId' => 3,
				'columns' => [$shown],
				'criteria' => ['filter' => [['view filter']], 'search' => $search, 'matchesNothing' => false],
				'filterUserId' => 'owner',
			]);

		$target = $this->service->resolveTarget(null, 9, ['amount' => '1'], null, 'reader');

		$this->assertSame(3, $target->tableId);
		$this->assertSame([5 => $shown], $target->columns);
		$this->assertSame([['view filter']], $target->filter);
		$this->assertSame($search, $target->search);
		$this->assertSame('owner', $target->filterUserId);
		$this->assertSame('reader', $target->userId);
	}

	public function testAnInvalidFilterIsABadRequest(): void {
		$this->rowService->expects($this->never())->method('resolveListing');

		$this->expectException(BadRequestError::class);
		$this->service->resolveTarget(1, null, 'not a filter', null, 'reader');
	}

	public function testAColumnOutsideTheTargetIsNotMeasured(): void {
		$this->aggregateMapper->expects($this->never())->method('aggregate');

		$this->expectException(\InvalidArgumentException::class);
		$this->service->value($this->target([$this->column(5, Column::TYPE_NUMBER)]), [$this->column(6, Column::TYPE_NUMBER)]);
	}

	public function testAColumnOutsideTheTargetIsNotGrouped(): void {
		$this->aggregateMapper->expects($this->never())->method('aggregate');

		$this->expectException(\InvalidArgumentException::class);
		$this->service->grouped($this->target([$this->column(5, Column::TYPE_NUMBER)]), $this->column(6, Column::TYPE_NUMBER), [], AggregateOrder::COUNT_DESC, 10);
	}

	public function testAColumnOutsideTheTargetIsNoTimeseries(): void {
		$this->aggregateMapper->expects($this->never())->method('aggregate');

		$this->expectException(\InvalidArgumentException::class);
		$this->service->timeseries($this->target([$this->column(5, Column::TYPE_DATETIME)]), $this->column(6, Column::TYPE_DATETIME), 'DAY', new \DateTimeZone('UTC'), null, null, []);
	}

	public function testAColumnOutsideTheTargetIsNotMeasuredPerPeriod(): void {
		$this->aggregateMapper->expects($this->never())->method('aggregate');

		$this->expectException(\InvalidArgumentException::class);
		$this->service->timeseries($this->target([$this->column(5, Column::TYPE_DATETIME)]), $this->column(5, Column::TYPE_DATETIME), 'DAY', new \DateTimeZone('UTC'), null, null, [$this->column(6, Column::TYPE_NUMBER)]);
	}

	public function testTeamsAreNamedAsTheReaderSeesThem(): void {
		$owner = $this->column(5, Column::TYPE_USERGROUP);
		$this->aggregateMapper->method('aggregate')->willReturn([
			['key' => ['team1', (string)UsergroupType::CIRCLE], 'rows' => 2, 'columns' => []],
		]);
		$this->circleHelper->expects($this->once())
			->method('getCircleDisplayName')
			->with('team1', 'reader')
			->willReturn('Sales');

		$groups = $this->service->grouped($this->target([$owner]), $owner, [], AggregateOrder::COUNT_DESC, 10);

		$this->assertSame([['key' => 'team1', 'label' => 'Sales', 'type' => 'team', 'rows' => 2, 'columns' => []]], $groups);
	}

	/**
	 * @param list<Column> $columns
	 */
	private function target(array $columns): AggregateTarget {
		$byId = [];
		foreach ($columns as $column) {
			$byId[$column->getId()] = $column;
		}
		return new AggregateTarget(1, $byId, [], 'owner', false, 'reader');
	}

	private function column(int $id, string $type): Column {
		$column = new Column();
		$column->setId($id);
		$column->setType($type);
		$column->setSubtype('');
		return $column;
	}
}
