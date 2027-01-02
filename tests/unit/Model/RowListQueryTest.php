<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Model;

use InvalidArgumentException;
use OCA\Tables\Constants\FilterOperator;
use OCA\Tables\Model\RowListQuery;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class RowListQueryTest extends TestCase {
	private function query(
		?string $page = null,
		?string $offset = null,
		?string $limit = null,
		?string $sort = null,
		?string $search = null,
		?string $fields = null,
		mixed $filter = null,
		?string $extend = null,
	): RowListQuery {
		return RowListQuery::createFromRequest($page, $offset, $limit, $sort, $search, $fields, $filter, $extend);
	}

	public function testDefaults(): void {
		$query = $this->query();

		$this->assertSame(25, $query->limit);
		$this->assertSame(0, $query->offset);
		$this->assertSame(1, $query->getPage());
		$this->assertSame([], $query->sort);
		$this->assertNull($query->search);
		$this->assertNull($query->fields);
		$this->assertSame([], $query->filters);
		$this->assertTrue($query->extend->isEmpty());
	}

	public function testExtendIsAListOfNames(): void {
		$this->assertSame(['owner', 'column_7'], $this->query(extend: 'owner, column_7')->extend->fields);
	}

	public function testExtendWithAnEmptyEntryIsRejected(): void {
		$this->expectException(InvalidArgumentException::class);
		$this->query(extend: 'owner,');
	}

	public function testPageIsConvertedToAnOffset(): void {
		$query = $this->query(page: '3', limit: '10');

		$this->assertSame(20, $query->offset);
		$this->assertSame(3, $query->getPage());
	}

	public function testOffsetReportsThePageOfItsFirstRow(): void {
		$query = $this->query(offset: '30', limit: '25');

		$this->assertSame(30, $query->offset);
		$this->assertSame(2, $query->getPage());
	}

	public function testLimitAboveTheMaximumIsLowered(): void {
		$query = $this->query(limit: '10000');

		$this->assertSame(RowListQuery::MAX_LIMIT, $query->limit);
	}

	public function testPageUsesTheLoweredLimit(): void {
		$query = $this->query(page: '2', limit: '1000');

		$this->assertSame(RowListQuery::MAX_LIMIT, $query->offset);
		$this->assertSame(2, $query->getPage());
	}

	public function testLimitAtTheMaximumIsKept(): void {
		$query = $this->query(limit: '500');

		$this->assertSame(500, $query->limit);
	}

	public static function invalidPagingProvider(): array {
		return [
			'page 0' => ['0', null, null],
			'negative page' => ['-1', null, null],
			'page not a number' => ['abc', null, null],
			'page with trailing text' => ['2abc', null, null],
			'limit 0' => [null, null, '0'],
			'negative limit' => [null, null, '-5'],
			'limit not a number' => [null, null, 'all'],
			'negative offset' => [null, '-1', null],
			'page and offset' => ['1', '0', null],
			'page whose offset overflows' => ['99999999999999999', null, '500'],
			'page beyond the integer range' => ['99999999999999999999', null, null],
			'offset beyond the integer range' => [null, '99999999999999999999', null],
			'page with a trailing newline' => ["5\n", null, null],
		];
	}

	#[DataProvider('invalidPagingProvider')]
	public function testInvalidPagingIsRejected(?string $page, ?string $offset, ?string $limit): void {
		$this->expectException(InvalidArgumentException::class);
		$this->query(page: $page, offset: $offset, limit: $limit);
	}

	public function testLeadingZerosAreAccepted(): void {
		$query = $this->query(page: '002', limit: '010');

		$this->assertSame(10, $query->offset);
	}

	public function testALimitBeyondTheIntegerRangeIsLoweredToTheMaximum(): void {
		$this->assertSame(500, $this->query(limit: '99999999999999999999')->limit);
	}

	public function testTheLargestPageThatFitsIsAccepted(): void {
		$query = $this->query(page: (string)(intdiv(PHP_INT_MAX, 500) + 1), limit: '500');

		$this->assertSame(intdiv(PHP_INT_MAX, 500) * 500, $query->offset);
	}

	public function testSortIsParsedWithDirections(): void {
		$query = $this->query(sort: '-createdAt, name');

		$this->assertSame([
			['field' => 'createdAt', 'mode' => 'DESC'],
			['field' => 'name', 'mode' => 'ASC'],
		], $query->sort);
	}

	public function testSortWithAnEmptyEntryIsRejected(): void {
		$this->expectException(InvalidArgumentException::class);
		$this->query(sort: 'name,,age');
	}

	public function testSortWithOnlyAMinusIsRejected(): void {
		$this->expectException(InvalidArgumentException::class);
		$this->query(sort: '-');
	}

	public function testSortWithTheMaximumNumberOfFieldsIsAccepted(): void {
		$this->assertCount(10, $this->query(sort: 'a,b,c,d,e,f,g,h,i,j')->sort);
	}

	public function testSortWithMoreThanTheMaximumNumberOfFieldsIsRejected(): void {
		$this->expectException(InvalidArgumentException::class);
		$this->query(sort: 'a,b,c,d,e,f,g,h,i,j,k');
	}

	public function testFieldsAreParsed(): void {
		$this->assertSame(['name', '12'], $this->query(fields: 'name, 12')->fields);
	}

	public function testABlankSearchIsIgnored(): void {
		$this->assertNull($this->query(search: '   ')->search);
		$this->assertSame('jane', $this->query(search: ' jane ')->search);
	}

	public function testAFilterWithoutOperator(): void {
		$query = $this->query(filter: ['name' => 'jane']);

		$this->assertSame([['field' => 'name', 'operator' => null, 'value' => 'jane']], $query->filters);
	}

	public function testFiltersWithOperators(): void {
		$query = $this->query(filter: ['age' => ['is-greater-than' => '20', 'is-lower-than' => '30'], '12' => 'x']);

		$this->assertSame([
			['field' => 'age', 'operator' => FilterOperator::IS_GREATER_THAN, 'value' => '20'],
			['field' => 'age', 'operator' => FilterOperator::IS_LESS_THAN, 'value' => '30'],
			['field' => '12', 'operator' => null, 'value' => 'x'],
		], $query->filters);
	}

	public function testAnOperatorWithAListOfValuesMatchesEachOfThem(): void {
		$query = $this->query(filter: ['status' => ['is-equal' => ['1', '2']]]);

		$this->assertSame([
			['field' => 'status', 'operator' => FilterOperator::IS_EQUAL, 'value' => '1'],
			['field' => 'status', 'operator' => FilterOperator::IS_EQUAL, 'value' => '2'],
		], $query->filters);
	}

	public static function invalidFilterProvider(): array {
		return [
			'not an array' => ['name=jane'],
			'unknown operator' => [['name' => ['like' => 'jane']]],
			'nested value' => [['name' => ['is-equal' => [['jane']]]]],
			'empty list of values' => [['name' => ['is-equal' => []]]],
			'keyed values' => [['name' => ['is-equal' => ['a' => 'jane']]]],
			'no value' => [['name' => []]],
		];
	}

	#[DataProvider('invalidFilterProvider')]
	public function testInvalidFiltersAreRejected(mixed $filter): void {
		$this->expectException(InvalidArgumentException::class);
		$this->query(filter: $filter);
	}

	public function testFilterGroupsAreReadFromJson(): void {
		$query = RowListQuery::createFromRequest(null, null, null, null, null, null, null, null, '[[{"columnId":3,"operator":"is-equal","value":"x"}],[]]');

		$this->assertSame([[['columnId' => 3, 'operator' => 'is-equal', 'value' => 'x']]], $query->filterGroups);
	}

	public function testInvalidFilterGroupsAreRejected(): void {
		foreach (['{"a":1}', '[[{"columnId":"3","operator":"is-equal","value":"x"}]]', '[[{"columnId":3,"operator":"like","value":"x"}]]', 'not json'] as $groups) {
			try {
				RowListQuery::createFromRequest(null, null, null, null, null, null, null, null, $groups);
				$this->fail('accepted ' . $groups);
			} catch (InvalidArgumentException) {
				$this->addToAssertionCount(1);
			}
		}
	}
}
