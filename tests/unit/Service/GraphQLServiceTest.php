<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Service;

use OCA\Tables\AppInfo\Application;
use OCA\Tables\Db\Application as ApplicationEntity;
use OCA\Tables\Db\Column;
use OCA\Tables\Db\ColumnMapper;
use OCA\Tables\Db\Table;
use OCA\Tables\Db\TableMapper;
use OCA\Tables\Db\View;
use OCA\Tables\Db\ViewMapper;
use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Errors\InternalError;
use OCA\Tables\Errors\NotFoundError;
use OCA\Tables\GraphQL\SchemaBuilder;
use OCA\Tables\Model\AggregateTarget;
use OCA\Tables\Service\AggregationService;
use OCA\Tables\Service\ApplicationService;
use OCA\Tables\Service\FederationService;
use OCA\Tables\Service\GraphQLService;
use OCA\Tables\Service\PermissionsService;
use OCA\Tables\Vendor\GraphQL\Type\Introspection;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class GraphQLServiceTest extends TestCase {
	private ApplicationService&MockObject $contextService;
	private AggregationService&MockObject $aggregationService;
	private LoggerInterface&MockObject $logger;
	/** @var array<string, bool> readable nodes as type:id */
	private array $readable = ['table:1' => true, 'table:2' => false, 'view:3' => true];
	private GraphQLService $service;

	protected function setUp(): void {
		$this->contextService = $this->createMock(ApplicationService::class);
		$context = new ApplicationEntity();
		$context->setName('Sales');
		$context->setSlug('sales');
		$context->setNodes([
			1 => ['id' => 1, 'node_id' => 1, 'node_type' => Application::NODE_TYPE_TABLE, 'permissions' => 1, 'slug' => 'orders'],
			2 => ['id' => 2, 'node_id' => 2, 'node_type' => Application::NODE_TYPE_TABLE, 'permissions' => 1, 'slug' => 'salaries'],
			3 => ['id' => 3, 'node_id' => 3, 'node_type' => Application::NODE_TYPE_VIEW, 'permissions' => 1, 'slug' => 'open_orders'],
		]);
		$this->contextService->method('findBySlug')->willReturnCallback(fn (string $slug): ApplicationEntity => $slug === 'sales' ? $context : throw new NotFoundError('No application with the slug ' . $slug . ' found.'));

		$permissionsService = $this->createMock(PermissionsService::class);
		$permissionsService->method('canReadRowsByElementId')->willReturnCallback(fn (int $id, string $type): bool => $this->readable[$type . ':' . $id] ?? false);
		$tableMapper = $this->createMock(TableMapper::class);
		$tableMapper->method('find')->willReturnCallback(static function (int $id): Table {
			$table = new Table();
			$table->setTitle('Table ' . $id);
			return $table;
		});
		$view = new View();
		$view->setTitle('Open orders');
		$view->setColumns(json_encode([11]));
		$viewMapper = $this->createMock(ViewMapper::class);
		$viewMapper->method('find')->willReturn($view);
		$columnMapper = $this->createMock(ColumnMapper::class);
		$columnMapper->method('findAllByTable')->willReturnCallback(fn (int $tableId): array => [$this->column($tableId * 10 + 1, 'amount')]);
		$columnMapper->method('findAll')->willReturn([$this->column(11, 'amount')]);

		$this->aggregationService = $this->createMock(AggregationService::class);
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->service = new GraphQLService(
			$this->contextService,
			$permissionsService,
			$this->createMock(FederationService::class),
			$tableMapper,
			$viewMapper,
			$columnMapper,
			new SchemaBuilder($this->aggregationService),
			$this->logger,
		);
	}

	public function testATableTheUserCannotReadIsNoPartOfTheSchema(): void {
		$this->aggregationService->expects($this->never())->method('resolveTarget');

		$fields = $this->service->execute('sales', '{ __schema { queryType { fields { name } } } }', null, null, 'user1');
		$query = $this->service->execute('sales', '{ salaries { value { count } } }', null, null, 'user1');

		$this->assertSame(['application', 'open_orders', 'orders'], array_column($fields['data']['__schema']['queryType']['fields'], 'name'));
		$this->assertSame('Cannot query field "salaries" on type "Query".', $query['errors'][0]['message']);
		$this->assertArrayNotHasKey('data', $query);
	}

	public function testATableTheUserCannotReadHasNoTypesEither(): void {
		$result = $this->service->execute('sales', '{ __type(name: "salaries_Node") { name } }', null, null, 'user1');

		$this->assertNull($result['data']['__type']);
	}

	public function testAViewIsQueriedByItsId(): void {
		$this->aggregationService->expects($this->once())
			->method('resolveTarget')
			->with(null, 3, null, null, 'user1')
			->willReturn(new AggregateTarget(1, [], [], 'user1', false, 'user1'));
		$this->aggregationService->method('value')->willReturn(['rows' => 2, 'columns' => []]);

		$result = $this->service->execute('sales', '{ open_orders { value { count } } }', null, null, 'user1');

		$this->assertSame(['open_orders' => ['value' => ['count' => 2]]], $result['data']);
	}

	public function testAFailingAggregationLeavesTheOthersTheirData(): void {
		$this->aggregationService->method('resolveTarget')->willReturnCallback(
			static fn (?int $tableId, ?int $viewId, mixed $filter): AggregateTarget => $filter === null
				? new AggregateTarget(1, [], [], 'user1', false, 'user1')
				: throw new BadRequestError('The filter is not valid.'),
		);
		$this->aggregationService->method('value')->willReturn(['rows' => 2, 'columns' => []]);

		$result = $this->service->execute('sales', '{ orders { bad: value(filter: {nope: 1}) { count } good: value { count } } }', null, null, 'user1');

		$this->assertSame(['orders' => ['bad' => null, 'good' => ['count' => 2]]], $result['data']);
		$this->assertCount(1, $result['errors']);
		$this->assertSame('The filter is not valid.', $result['errors'][0]['message']);
		$this->assertSame(['orders', 'bad'], $result['errors'][0]['path']);
	}

	public function testAnUnknownApplicationIsNotFound(): void {
		$this->expectException(NotFoundError::class);

		$this->service->execute('other', '{ application { name } }', null, null, 'user1');
	}

	public function testTheIntrospectionQueryOfClientsIsWithinTheLimits(): void {
		$result = $this->service->execute('sales', Introspection::getIntrospectionQuery(), null, null, 'user1');

		$this->assertArrayNotHasKey('errors', $result);
		$this->assertNotEmpty($result['data']['__schema']['types']);
	}

	public function testATooDeepQueryIsRefused(): void {
		$query = '{ __schema { types { fields { type' . str_repeat(' { ofType', 13) . ' { name }' . str_repeat(' }', 13) . ' } } } }';

		$result = $this->service->execute('sales', $query, null, null, 'user1');

		$this->assertStringStartsWith('Max query depth should be ' . GraphQLService::MAX_QUERY_DEPTH, $result['errors'][0]['message']);
		$this->assertArrayNotHasKey('data', $result);
	}

	public function testATooComplexQueryIsRefused(): void {
		$query = '{' . implode(' ', array_map(static fn (int $index): string => 'a' . $index . ': application { name slug }', range(1, 400))) . ' }';

		$result = $this->service->execute('sales', $query, null, null, 'user1');

		$this->assertStringStartsWith('Max query complexity should be ' . GraphQLService::MAX_QUERY_COMPLEXITY, $result['errors'][0]['message']);
	}

	public function testTooManyAggregationsAreRefusedBeforeAnyRuns(): void {
		$this->aggregationService->expects($this->never())->method('resolveTarget');
		$query = '{ orders { ' . implode(' ', array_map(static fn (int $index): string => 'v' . $index . ': value { count }', range(1, GraphQLService::MAX_AGGREGATIONS + 1))) . ' } }';

		$result = $this->service->execute('sales', $query, null, null, 'user1');

		$this->assertSame('The query asks for 11 aggregations, at most 10 are allowed.', $result['errors'][0]['message']);
	}

	public function testAggregateFieldsInAFragmentCountEachTimeItIsSpread(): void {
		$this->aggregationService->expects($this->never())->method('resolveTarget');
		$fields = implode(' ', array_map(static fn (int $index): string => 'c' . $index . ': count', range(1, 10)));
		$query = '{ orders { ' . implode(' ', array_map(static fn (int $index): string => 'v' . $index . ': value { ...counts }', range(1, 6))) . ' } } fragment counts on orders_Aggregates { ' . $fields . ' }';

		$result = $this->service->execute('sales', $query, null, null, 'user1');

		$this->assertSame('The query asks for 60 aggregate fields, at most 50 are allowed.', $result['errors'][0]['message']);
	}

	public function testAQueryWithinTheLimitsRuns(): void {
		$this->aggregationService->method('resolveTarget')->willReturn(new AggregateTarget(1, [], [], 'user1', false, 'user1'));
		$this->aggregationService->expects($this->exactly(GraphQLService::MAX_AGGREGATIONS))->method('value')->willReturn(['rows' => 1, 'columns' => []]);
		$query = '{ orders { ' . implode(' ', array_map(static fn (int $index): string => 'v' . $index . ': value { count }', range(1, GraphQLService::MAX_AGGREGATIONS))) . ' } }';

		$result = $this->service->execute('sales', $query, null, null, 'user1');

		$this->assertArrayNotHasKey('errors', $result);
	}

	public function testFragmentsThatDoubleAtEachLevelAreRefusedBeforeTheyAreExpanded(): void {
		$this->aggregationService->expects($this->never())->method('resolveTarget');
		$this->contextService->expects($this->never())->method('findBySlug');
		$fragments = implode(' ', array_map(static fn (int $level): string => 'fragment f' . $level . ' on Query { ...f' . ($level + 1) . ' ...f' . ($level + 1) . ' }', range(0, 20)));
		$query = '{ ...f0 } ' . $fragments . ' fragment f21 on Query { application { name } }';

		$start = microtime(true);
		$result = $this->service->execute('sales', $query, null, null, 'user1');

		$this->assertLessThan(1.0, microtime(true) - $start);
		$this->assertSame([['message' => 'The query asks for more than 2000 fields, counting a fragment each time it is spread.']], $result['errors']);
		$this->assertArrayNotHasKey('data', $result);
	}

	public function testFragmentsAroundACycleAreRefusedBeforeTheyAreExpanded(): void {
		$doubling = implode(' ', array_map(static fn (int $level): string => 'fragment d' . $level . ' on Query { ...d' . ($level - 1) . ' ...d' . ($level - 1) . ' }', range(1, 20)));
		$query = '{ ...a ' . str_repeat('...b ', 900) . '} fragment a on Query { ...b ...d20 } fragment b on Query { ...a application { name } } ' . $doubling . ' fragment d0 on Query { application { name } }';

		$start = microtime(true);
		$result = $this->service->execute('sales', $query, null, null, 'user1');

		$this->assertLessThan(1.0, microtime(true) - $start);
		$this->assertSame('The query asks for more than 2000 fields, counting a fragment each time it is spread.', $result['errors'][0]['message']);
	}

	public function testRepeatedIntrospectionIsRefused(): void {
		$query = '{' . implode(' ', array_map(static fn (int $index): string => 's' . $index . ': __schema { types { name } }', range(1, 700))) . ' }';

		$result = $this->service->execute('sales', $query, null, null, 'user1');

		$this->assertSame('The query asks for more than 2000 fields, counting a fragment each time it is spread.', $result['errors'][0]['message']);
		$this->assertArrayNotHasKey('data', $result);
	}

	public function testAnInternalErrorIsLoggedAndNotShown(): void {
		$this->aggregationService->method('resolveTarget')->willThrowException(new InternalError('SQLSTATE secret details'));
		$this->logger->expects($this->once())->method('error')->with($this->stringContains('SQLSTATE secret details'));

		$result = $this->service->execute('sales', '{ orders { value { count } } }', null, null, 'user1');

		$this->assertSame('Internal server error', $result['errors'][0]['message']);
		$this->assertSame(['orders', 'value'], $result['errors'][0]['path']);
	}

	public function testASyntaxErrorIsAnError(): void {
		$result = $this->service->execute('sales', '{ orders {', null, null, 'user1');

		$this->assertStringStartsWith('Syntax Error', $result['errors'][0]['message']);
	}

	private function column(int $id, string $technicalName): Column {
		$column = new Column();
		$column->setId($id);
		$column->setTitle(ucfirst($technicalName));
		$column->setTechnicalName($technicalName);
		$column->setType(Column::TYPE_NUMBER);
		$column->setSubtype('');
		return $column;
	}
}
