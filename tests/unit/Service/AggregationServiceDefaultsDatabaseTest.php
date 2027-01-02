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

/**
 * A row without a cell has the default of the column, as the filter of the rows listing
 * reads it: for text lines, selections and numbers. An empty cell stays empty.
 */
class AggregationServiceDefaultsDatabaseTest extends DatabaseTestCase {
	use Row2MapperTestDependencies;

	private int $tableId;
	/** @var array<string, Column> */
	private array $columns = [];
	private AggregationService $service;
	private RowQueryResolver $resolver;

	protected function setUp(): void {
		parent::setUp();
		$this->setupDependencies();
		$this->cleanupTablesData();

		$this->tableId = $this->createTestTable(['title' => 'Defaults test'])['id'];
		$this->givenColumn('amount', Column::TYPE_NUMBER, '', static fn (Column $column) => $column->setNumberDefault(7.0));
		$this->givenColumn('size', Column::TYPE_NUMBER, '');
		$this->givenColumn('status', Column::TYPE_SELECTION, '', static function (Column $column): void {
			$column->setSelectionOptions(json_encode([['id' => 1, 'label' => 'Open'], ['id' => 2, 'label' => 'Closed'], ['id' => 3, 'label' => 'On hold']]));
			$column->setSelectionDefault(json_encode(2));
		});
		$this->givenColumn('labels', Column::TYPE_SELECTION, 'multi', static function (Column $column): void {
			$column->setSelectionOptions(json_encode([['id' => 1, 'label' => 'Red'], ['id' => 2, 'label' => 'Blue']]));
			$column->setSelectionDefault(json_encode('[1]'));
		});
		$this->givenColumn('done', Column::TYPE_SELECTION, Column::SUBTYPE_SELECTION_CHECK, static fn (Column $column) => $column->setSelectionDefault(json_encode(true)));
		$this->givenColumn('note', Column::TYPE_TEXT, Column::SUBTYPE_TEXT_LINE, static fn (Column $column) => $column->setTextDefault('n/a'));
		$this->givenColumn('due', Column::TYPE_DATETIME, Column::SUBTYPE_DATETIME_DATE, static fn (Column $column) => $column->setDatetimeDefault('today'));
		$this->columnMapper->method('find')->willReturnCallback(function (int $id): Column {
			foreach ($this->columns as $column) {
				if ($column->getId() === $id) {
					return $column;
				}
			}
			throw new DoesNotExistException('test');
		});

		$this->givenRow(['amount' => 10, 'size' => 1, 'status' => '1', 'labels' => [2], 'done' => 'false', 'note' => 'x', 'due' => '2026-01-10']);
		$this->givenRow(['size' => 2]);
		$this->givenRow(['amount' => 3, 'status' => '3', 'note' => '']);

		$instanceTimezone = $this->createMock(InstanceTimezone::class);
		$instanceTimezone->method('get')->willReturn(new DateTimeZone('UTC'));
		$this->service = new AggregationService(
			$this->createMock(RowService::class),
			new RowAggregateMapper($this->connectionAdapter, $this->mapper, $this->logger),
			$instanceTimezone,
			$this->createMock(IUserConfig::class),
			$this->createMock(UserHelper::class),
			$this->createMock(GroupHelper::class),
			$this->createMock(CircleHelper::class),
			$this->logger,
		);
		$this->resolver = new RowQueryResolver();
	}

	protected function tearDown(): void {
		$this->cleanupTablesData();
		parent::tearDown();
	}

	public function testANumberWithoutACellCountsAsTheDefault(): void {
		$value = $this->service->value($this->target(), [$this->columns['amount'], $this->columns['size']]);

		$this->assertSame(['count' => 3, 'sum' => 20.0, 'min' => '3', 'max' => '10'], $value['columns'][$this->columns['amount']->getId()]);
		$this->assertSame(['count' => 2, 'sum' => 3.0, 'min' => '1', 'max' => '2'], $value['columns'][$this->columns['size']->getId()]);
	}

	public function testTheRowsOfAComparisonThatMatchesTheDefaultAreSummedWithIt(): void {
		$filter = ['amount' => ['is-greater-than' => '6']];
		$value = $this->service->value($this->target($filter), [$this->columns['amount']]);

		$this->assertSame($this->listingCount($filter), $value['rows']);
		$this->assertSame(2, $value['rows']);
		$this->assertSame(17.0, $value['columns'][$this->columns['amount']->getId()]['sum']);
	}

	/**
	 * @return array<string, array{string, string, list<array{?string, int}>}>
	 */
	public static function groupProvider(): array {
		return [
			'a selection' => ['status', '2', [['1', 1], ['2', 1], ['3', 1]]],
			'a checkbox' => ['done', 'true', [['true', 2], ['false', 1]]],
			'a text line, an empty cell stays empty' => ['note', 'n/a', [['n/a', 1], ['x', 1], [null, 1]]],
		];
	}

	/**
	 * @param list<array{?string, int}> $expectedGroups
	 */
	#[DataProvider('groupProvider')]
	public function testARowWithoutACellIsInTheGroupOfTheDefault(string $columnName, string $default, array $expectedGroups): void {
		$groups = $this->service->grouped($this->target(), $this->columns[$columnName], [], AggregateOrder::VALUE_ASC, 100);
		$defaultGroup = array_values(array_filter($groups, static fn (array $group): bool => $group['key'] === $default))[0];

		$this->assertEqualsCanonicalizing($expectedGroups, array_map(static fn (array $group): array => [$group['key'], $group['rows']], $groups));
		$this->assertSame($this->listingCount([$columnName => $default]), $defaultGroup['rows']);
	}

	public function testARowWithoutANumberIsInTheGroupOfTheDefault(): void {
		// the listing does not match a number default with is-equal, so compare with a range
		$groups = $this->service->grouped($this->target(), $this->columns['amount'], [], AggregateOrder::VALUE_ASC, 100);

		$this->assertSame([['3', 1], ['7', 1], ['10', 1]], array_map(static fn (array $group): array => [$group['key'], $group['rows']], $groups));
		$this->assertSame(1, $this->listingCount(['amount' => ['is-greater-than' => '6', 'is-lower-than' => '8']]));
	}

	public function testASelectionOfSeveralOptionsWithoutACellHoldsTheDefaultOptions(): void {
		$groups = $this->service->grouped($this->target(), $this->columns['labels'], [$this->columns['amount']], AggregateOrder::VALUE_ASC, 100);

		$this->assertSame([['1', 2, 10.0], ['2', 1, 10.0]], array_map(fn (array $group): array => [$group['key'], $group['rows'], $group['columns'][$this->columns['amount']->getId()]['sum']], $groups));
	}

	public function testDistinctValuesHoldTheDefault(): void {
		$values = $this->service->grouped($this->target(), $this->columns['note'], [], AggregateOrder::VALUE_ASC, 10, true);

		$this->assertSame([['n/a', 1], ['x', 1]], array_map(static fn (array $group): array => [$group['key'], $group['rows']], $values));
	}

	public function testADateDefaultIsNotApplied(): void {
		$value = $this->service->value($this->target(), [$this->columns['due']]);
		$series = $this->service->timeseries($this->target(), $this->columns['due'], 'MONTH', new DateTimeZone('UTC'), null, null, []);

		$this->assertSame(1, $value['columns'][$this->columns['due']->getId()]['count']);
		$this->assertSame([['2026-01-01', 1]], array_map(static fn (array $bucket): array => [$bucket['start'], $bucket['rows']], $series));
	}

	/**
	 * @param array<string, mixed> $filter
	 */
	private function target(array $filter = []): AggregateTarget {
		$criteria = $this->resolver->resolve(RowListQuery::createFromRequest(null, null, null, null, null, null, $filter), array_values($this->columns), [], []);
		$columns = [];
		foreach ($this->columns as $column) {
			$columns[$column->getId()] = $column;
		}
		return new AggregateTarget($this->tableId, $columns, $criteria['filter'], 'user1', $criteria['matchesNothing'], 'user1');
	}

	/**
	 * @param array<string, mixed> $filter
	 */
	private function listingCount(array $filter): int {
		$target = $this->target($filter);
		return count($this->mapper->findAll(array_keys($target->columns), $this->tableId, null, null, $target->filter ?: null, null, 'user1'));
	}

	/**
	 * @param ?callable(Column): void $configure
	 */
	private function givenColumn(string $name, string $type, string $subtype, ?callable $configure = null): void {
		$column = new Column();
		$column->setId($this->createTestColumn($this->tableId, ['title' => ucfirst($name), 'type' => $type, 'subtype' => $subtype])['id']);
		$column->setTableId($this->tableId);
		$column->setTitle(ucfirst($name));
		$column->setTechnicalName($name);
		$column->setType($type);
		$column->setSubtype($subtype);
		if ($configure !== null) {
			$configure($column);
		}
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
