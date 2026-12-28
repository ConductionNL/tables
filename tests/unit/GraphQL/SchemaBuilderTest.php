<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\GraphQL;

use DateTimeZone;
use OCA\Tables\AppInfo\Application;
use OCA\Tables\Constants\AggregateOrder;
use OCA\Tables\Db\Column;
use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Errors\InternalError;
use OCA\Tables\Errors\PermissionError;
use OCA\Tables\GraphQL\AggregateNode;
use OCA\Tables\GraphQL\SchemaBuilder;
use OCA\Tables\Model\AggregateTarget;
use OCA\Tables\Service\AggregationService;
use OCA\Tables\Vendor\GraphQL\GraphQL;
use OCA\Tables\Vendor\GraphQL\Type\Schema;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class SchemaBuilderTest extends TestCase {
	private AggregationService&MockObject $aggregationService;
	private SchemaBuilder $builder;
	/** @var array<string, Column> */
	private array $columns;

	protected function setUp(): void {
		$this->aggregationService = $this->createMock(AggregationService::class);
		$this->builder = new SchemaBuilder($this->aggregationService);
		$this->columns = [
			'status' => $this->column(11, 'status', Column::TYPE_SELECTION),
			'amount' => $this->column(12, 'amount', Column::TYPE_NUMBER),
			'ordered' => $this->column(13, 'ordered', Column::TYPE_DATETIME),
			'notes' => $this->column(14, 'notes', Column::TYPE_TEXT, 'long'),
			'tags' => $this->column(15, 'tags', Column::TYPE_ARRAY, 'text-line'),
			'clock' => $this->column(16, 'clock', Column::TYPE_DATETIME, Column::SUBTYPE_DATETIME_TIME),
		];
	}

	public function testNodesAreNamedAfterTheirSlugs(): void {
		$names = array_keys($this->builder->nameNodes([
			$this->node(2, 'open_orders', Application::NODE_TYPE_VIEW),
			$this->node(1, 'orders'),
			$this->node(3, null),
			$this->node(4, 'application'),
		]));

		$this->assertSame(['table_3', 'table_4', 'open_orders', 'orders'], $names);
	}

	public function testAClashingNodeNameFallsBackToItsId(): void {
		$names = array_keys($this->builder->nameNodes([
			$this->node(7, 'orders', Application::NODE_TYPE_VIEW),
			$this->node(1, 'orders'),
		]));

		$this->assertSame(['orders', 'view_7'], $names);
	}

	public function testColumnsWithoutAValidNameAreNamedAfterTheirId(): void {
		$names = array_keys($this->builder->nameColumns([
			$this->column(5, 'amount', Column::TYPE_NUMBER),
			$this->column(3, null, Column::TYPE_NUMBER),
			$this->column(4, 'true', Column::TYPE_NUMBER),
			$this->column(6, 'createdAt', Column::TYPE_NUMBER),
			$this->column(7, 'amount', Column::TYPE_NUMBER),
		]));

		$this->assertSame(['column_3', 'column_4', 'amount', 'column_6', 'column_7'], $names);
	}

	public function testAColumnNamedAfterTheIdOfAnotherDoesNotTakeItsName(): void {
		$named = $this->builder->nameColumns([
			$this->column(3, 'column_7', Column::TYPE_NUMBER),
			$this->column(7, 'true', Column::TYPE_NUMBER),
			$this->column(9, 'column_9', Column::TYPE_NUMBER),
		]);

		$this->assertSame(['column_3' => 3, 'column_7' => 7, 'column_9' => 9], array_map(static fn (Column $column): int => $column->getId(), $named));
	}

	public function testTheSchemaIsValidAndOffersTheColumnsPerUse(): void {
		$schema = $this->schema();
		$schema->assertValid();

		$this->assertSame(['status', 'amount', 'ordered', 'notes', 'tags', 'clock'], $this->enumValues($schema, 'orders_Column'));
		$this->assertSame(['amount'], $this->enumValues($schema, 'orders_NumberColumn'));
		$this->assertSame(['amount', 'ordered', 'clock'], $this->enumValues($schema, 'orders_RangeColumn'));
		$this->assertSame(['status', 'amount', 'ordered', 'tags', 'clock'], $this->enumValues($schema, 'orders_GroupColumn'));
		$this->assertSame(['ordered', 'createdAt', 'updatedAt'], $this->enumValues($schema, 'orders_TimeColumn'));
	}

	public function testATableWithoutNumbersHasNoSum(): void {
		$schema = $this->builder->build('Sales', 'sales', [$this->node(1, 'notes', Application::NODE_TYPE_TABLE, [$this->columns['notes']])], 'user1');

		$result = GraphQL::executeQuery($schema, '{ notes { value { sum(column: notes) } } }')->toArray();

		$this->assertStringContainsString('Cannot query field "sum"', $result['errors'][0]['message']);
	}

	public function testASumOfATextColumnIsRefusedBeforeItRuns(): void {
		$this->aggregationService->expects($this->never())->method('resolveTarget');

		$result = GraphQL::executeQuery($this->schema(), '{ orders { value { sum(column: notes) } } }')->toArray();

		$this->assertStringContainsString('Value "notes" does not exist in "orders_NumberColumn" enum', $result['errors'][0]['message']);
	}

	public function testValueAsksForTheColumnsOfItsAggregateFieldsOnce(): void {
		$target = $this->target();
		$this->aggregationService->expects($this->once())
			->method('resolveTarget')
			->with(1, null, ['status' => '1', 'amount' => ['is-greater-than' => '5']], 'abc', 'user1')
			->willReturn($target);
		$this->aggregationService->expects($this->once())
			->method('value')
			->with($target, [$this->columns['amount'], $this->columns['ordered']])
			->willReturn(['rows' => 4, 'columns' => [
				12 => ['count' => 3, 'sum' => 30.0, 'min' => '5', 'max' => '20'],
				13 => ['count' => 2, 'sum' => null, 'min' => '2026-01-01 10:00', 'max' => '2026-02-01 00:00'],
			]]);

		$result = GraphQL::executeQuery($this->schema(), <<<'GRAPHQL'
			query ($minimum: String) {
				orders {
					value(filter: {status: "1", amount: {isGreaterThan: $minimum}}, search: "abc") {
						rows: count
						count(column: amount)
						total: sum(column: amount)
						avg(column: amount)
						...dates
					}
				}
			}
			fragment dates on orders_Aggregates { first: min(column: ordered) last: max(column: amount) }
			GRAPHQL, null, null, ['minimum' => '5'])->toArray();

		$this->assertSame(['orders' => ['value' => ['rows' => 4, 'count' => 3, 'total' => 30.0, 'avg' => 10.0, 'first' => '2026-01-01 10:00', 'last' => 20.0]]], $result['data']);
	}

	public function testGroupedPassesItsColumnOrderAndLimit(): void {
		$target = $this->target();
		$this->aggregationService->method('resolveTarget')->willReturn($target);
		$this->aggregationService->expects($this->once())
			->method('grouped')
			->with($target, $this->columns['status'], [$this->columns['amount']], AggregateOrder::VALUE_DESC, 5)
			->willReturn([
				['key' => '1', 'label' => 'Open', 'type' => null, 'rows' => 2, 'columns' => [12 => ['count' => 1, 'sum' => 7.5, 'min' => '7.5', 'max' => '7.5']]],
				['key' => null, 'label' => null, 'type' => null, 'rows' => 1, 'columns' => [12 => ['count' => 0, 'sum' => null, 'min' => null, 'max' => null]]],
			]);

		$result = GraphQL::executeQuery($this->schema(), '{ orders { grouped(by: status, orderBy: VALUE_DESC, limit: 5) { key label count avg(column: amount) } } }')->toArray();

		$this->assertSame([['key' => '1', 'label' => 'Open', 'count' => 2, 'avg' => 7.5], ['key' => null, 'label' => null, 'count' => 1, 'avg' => null]], $result['data']['orders']['grouped']);
	}

	public function testDistinctAsksForValuesOnly(): void {
		$target = $this->target();
		$this->aggregationService->method('resolveTarget')->willReturn($target);
		$this->aggregationService->expects($this->once())
			->method('grouped')
			->with($target, $this->columns['tags'], [], AggregateOrder::COUNT_DESC, AggregationService::DEFAULT_GROUPS, true)
			->willReturn([['key' => 'x', 'label' => null, 'type' => null, 'rows' => 3, 'columns' => []]]);

		$result = GraphQL::executeQuery($this->schema(), '{ orders { distinct(column: tags) { value count } } }')->toArray();

		$this->assertSame([['value' => 'x', 'count' => 3]], $result['data']['orders']['distinct']);
	}

	public function testTimeseriesUsesTheTimezoneOfTheUserOrTheOneAskedFor(): void {
		$target = $this->target();
		$timezone = new DateTimeZone('Europe/Amsterdam');
		$this->aggregationService->method('resolveTarget')->willReturn($target);
		$this->aggregationService->expects($this->once())->method('timezoneFor')->with('user1', 'Europe/Amsterdam')->willReturn($timezone);
		$this->aggregationService->expects($this->once())
			->method('timeseries')
			->with($target, Column::TYPE_META_CREATED_AT, 'WEEK', $timezone, '2026-01-01', null, [$this->columns['amount']])
			->willReturn([['start' => '2025-12-29', 'end' => '2026-01-05', 'rows' => 0, 'columns' => [12 => ['count' => 0, 'sum' => null, 'min' => null, 'max' => null]]]]);

		$result = GraphQL::executeQuery($this->schema(), '{ orders { timeseries(column: createdAt, interval: WEEK, timezone: "Europe/Amsterdam", from: "2026-01-01") { start end count sum(column: amount) } } }')->toArray();

		$this->assertSame([['start' => '2025-12-29', 'end' => '2026-01-05', 'count' => 0, 'sum' => null]], $result['data']['orders']['timeseries']);
	}

	public function testAFailingTimeseriesLeavesTheOtherAggregatesTheirData(): void {
		$this->aggregationService->method('resolveTarget')->willReturn($this->target());
		$this->aggregationService->method('timezoneFor')->willThrowException(new BadRequestError('Mars/Olympus is no IANA timezone.'));
		$this->aggregationService->method('value')->willReturn(['rows' => 4, 'columns' => []]);

		$result = GraphQL::executeQuery($this->schema(), '{ orders { bad: timeseries(column: createdAt, interval: DAY, timezone: "Mars/Olympus") { count } good: value { count } } }')->toArray();

		$this->assertSame(['orders' => ['bad' => null, 'good' => ['count' => 4]]], $result['data']);
		$this->assertCount(1, $result['errors']);
		$this->assertSame('Mars/Olympus is no IANA timezone.', $result['errors'][0]['message']);
		$this->assertSame(['orders', 'bad'], $result['errors'][0]['path']);
	}

	public function testABadRequestIsAnErrorWithItsMessageAndPath(): void {
		$this->aggregationService->method('resolveTarget')->willThrowException(new BadRequestError('nope is not a column of this table or view.'));

		$result = GraphQL::executeQuery($this->schema(), '{ orders { value(filter: {nope: "1"}) { count } } }')->toArray();

		$this->assertSame('nope is not a column of this table or view.', $result['errors'][0]['message']);
		$this->assertSame(['orders', 'value'], $result['errors'][0]['path']);
	}

	public function testATableThatCannotBeReadAnymoreIsNotNamed(): void {
		$this->aggregationService->method('resolveTarget')->willThrowException(new PermissionError('no read access to table id = 1'));

		$result = GraphQL::executeQuery($this->schema(), '{ orders { value { count } } }')->toArray();

		$this->assertSame('This table or view cannot be read.', $result['errors'][0]['message']);
	}

	public function testAnInternalErrorDoesNotShowItsMessage(): void {
		$this->aggregationService->method('resolveTarget')->willThrowException(new InternalError('SQLSTATE secret details'));

		$result = GraphQL::executeQuery($this->schema(), '{ orders { value { count } } }')->toArray();

		$this->assertSame('Internal server error', $result['errors'][0]['message']);
	}

	private function schema(): Schema {
		return $this->builder->build('Sales', 'sales', [$this->node(1, 'orders', Application::NODE_TYPE_TABLE, array_values($this->columns))], 'user1');
	}

	/**
	 * @return list<string>
	 */
	private function enumValues(Schema $schema, string $typeName): array {
		$result = GraphQL::executeQuery($schema, '{ __type(name: "' . $typeName . '") { enumValues { name } } }')->toArray();
		return array_column($result['data']['__type']['enumValues'], 'name');
	}

	private function target(): AggregateTarget {
		$columns = [];
		foreach ($this->columns as $column) {
			$columns[$column->getId()] = $column;
		}
		return new AggregateTarget(1, $columns, [], 'user1', false, 'user1');
	}

	/**
	 * @param Column[] $columns
	 */
	private function node(int $id, ?string $slug, int $nodeType = Application::NODE_TYPE_TABLE, array $columns = []): AggregateNode {
		return new AggregateNode($nodeType, $id, $slug, 'Node ' . $id, $columns);
	}

	private function column(int $id, ?string $technicalName, string $type, string $subtype = ''): Column {
		$column = new Column();
		$column->setId($id);
		$column->setTitle(ucfirst((string)$technicalName));
		$column->setTechnicalName($technicalName);
		$column->setType($type);
		$column->setSubtype($subtype);
		return $column;
	}
}
