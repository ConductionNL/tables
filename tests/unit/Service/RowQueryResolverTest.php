<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Service;

use OCA\Tables\Db\Column;
use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Model\RowExtension;
use OCA\Tables\Model\RowListQuery;
use OCA\Tables\Model\RowSearch;
use OCA\Tables\Service\RowQueryResolver;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class RowQueryResolverTest extends TestCase {
	private RowQueryResolver $resolver;
	/** @var Column[] */
	private array $columns;

	protected function setUp(): void {
		$this->resolver = new RowQueryResolver();
		$this->columns = [
			$this->column(1, 'name', Column::TYPE_TEXT),
			$this->column(2, 'age', Column::TYPE_NUMBER),
			$this->column(3, 'status', Column::TYPE_SELECTION, '', [['id' => 0, 'label' => 'Active'], ['id' => 1, 'label' => 'Inactive']]),
			$this->column(4, 'tags', Column::TYPE_SELECTION, 'multi', [['id' => 5, 'label' => 'Urgent'], ['id' => 6, 'label' => 'Later']]),
			$this->column(5, 'owner', Column::TYPE_USERGROUP),
			$this->column(6, 'done', Column::TYPE_SELECTION, Column::SUBTYPE_SELECTION_CHECK),
		];
	}

	private function column(int $id, string $technicalName, string $type, string $subtype = '', ?array $options = null): Column {
		$column = new Column();
		$column->setId($id);
		$column->setTechnicalName($technicalName);
		$column->setType($type);
		$column->setSubtype($subtype);
		if ($options !== null) {
			$column->setSelectionOptions(json_encode($options));
		}
		return $column;
	}

	private function relationColumn(int $id, string $technicalName, string $relationType, int $targetId): Column {
		$column = $this->column($id, $technicalName, Column::TYPE_RELATION);
		$column->setCustomSettings(json_encode([Column::RELATION_TYPE => $relationType, Column::RELATION_TARGET_ID => $targetId, Column::RELATION_LABEL_COLUMN => 1]));
		return $column;
	}

	private function resolve(array $parameters, array $viewFilter = [], array $defaultSort = [], ?array $columns = null): array {
		$query = RowListQuery::createFromRequest(
			$parameters['page'] ?? null,
			$parameters['offset'] ?? null,
			$parameters['limit'] ?? null,
			$parameters['sort'] ?? null,
			$parameters['search'] ?? null,
			$parameters['fields'] ?? null,
			$parameters['filter'] ?? null,
			$parameters['extend'] ?? null,
			$parameters['filterGroups'] ?? null,
		);
		return $this->resolver->resolve($query, $columns ?? $this->columns, $viewFilter, $defaultSort);
	}

	public function testWithoutParametersEverythingVisibleIsReturned(): void {
		$criteria = $this->resolve([], [], [['columnId' => 2, 'mode' => 'ASC']]);

		$this->assertSame([1, 2, 3, 4, 5, 6], $criteria['columnIds']);
		$this->assertSame([], $criteria['filter']);
		$this->assertSame([['columnId' => 2, 'mode' => 'ASC']], $criteria['sort']);
		$this->assertFalse($criteria['matchesNothing']);
	}

	public function testFieldsByTechnicalNameAndIdKeepTheColumnOrder(): void {
		$criteria = $this->resolve(['fields' => 'age,1']);

		$this->assertSame([1, 2], $criteria['columnIds']);
	}

	public function testMetaFieldsAreAcceptedButNotLoadedAsColumns(): void {
		$this->assertSame([], $this->resolve(['fields' => 'id,createdAt'])['columnIds']);
	}

	public function testAnUnknownFieldIsRejected(): void {
		$this->expectException(BadRequestError::class);
		$this->resolve(['fields' => 'salary']);
	}

	public function testAColumnOutsideTheVisibleColumnsIsRejected(): void {
		$this->expectException(BadRequestError::class);
		$this->resolve(['filter' => ['99' => 'x']]);
	}

	public function testUuidIsReserved(): void {
		$this->expectException(BadRequestError::class);
		$this->resolve(['sort' => 'uuid']);
	}

	public function testSortReplacesTheDefaultSort(): void {
		$criteria = $this->resolve(['sort' => '-updatedAt,name'], [], [['columnId' => 2, 'mode' => 'ASC']]);

		$this->assertSame([
			['columnId' => Column::TYPE_META_UPDATED_AT, 'mode' => 'DESC'],
			['columnId' => 1, 'mode' => 'ASC'],
		], $criteria['sort']);
	}

	public static function repeatedSortFieldProvider(): array {
		return [
			'the same name' => ['name,name'],
			'both directions' => ['name,-name'],
			'a technical name and its column id' => ['name,1'],
			'a meta field' => ['-id,id'],
		];
	}

	#[DataProvider('repeatedSortFieldProvider')]
	public function testARepeatedSortFieldIsABadRequest(string $sort): void {
		$this->expectException(BadRequestError::class);
		$this->resolve(['sort' => $sort]);
	}

	public function testAFilterWithoutOperatorChecksEquality(): void {
		$criteria = $this->resolve(['filter' => ['name' => 'jane']]);

		$this->assertSame([[['columnId' => 1, 'operator' => 'is-equal', 'value' => 'jane', 'literal' => true]]], $criteria['filter']);
	}

	public function testAFilterWithoutOperatorOnAMultiValueColumnChecksForTheItem(): void {
		$criteria = $this->resolve(['filter' => ['tags' => '5', 'owner' => 'jane']]);

		$this->assertSame([[
			['columnId' => 4, 'operator' => 'contains-item', 'value' => '5', 'literal' => true],
			['columnId' => 5, 'operator' => 'contains-item', 'value' => 'jane', 'literal' => true],
		]], $criteria['filter']);
	}

	public function testAFilterWithoutOperatorOnATagColumnChecksForTheTag(): void {
		$criteria = $this->resolve(['filter' => ['labels' => '7']], columns: [$this->column(7, 'labels', Column::TYPE_TAG)]);

		$this->assertSame([[['columnId' => 7, 'operator' => 'contains-item', 'value' => '7', 'literal' => true]]], $criteria['filter']);
	}

	public function testATagColumnIsFilteredByTagId(): void {
		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage('labels is filtered by tag id, Urgent is not one.');

		$this->resolve(['filter' => ['labels' => 'Urgent']], columns: [$this->column(7, 'labels', Column::TYPE_TAG)]);
	}

	public function testATagColumnRefusesComparisons(): void {
		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage('labels does not support the is-greater-than operator.');

		$this->resolve(['filter' => ['labels' => ['is-greater-than' => '7']]], columns: [$this->column(7, 'labels', Column::TYPE_TAG)]);
	}

	public function testATagColumnCanBeCheckedForEmptiness(): void {
		$criteria = $this->resolve(['filter' => ['labels' => ['is-empty' => '']]], columns: [$this->column(7, 'labels', Column::TYPE_TAG)]);

		$this->assertSame('is-empty', $criteria['filter'][0][0]['operator']);
	}

	public function testRequestFiltersAreAddedToEveryGroupOfTheViewFilter(): void {
		$viewFilter = [
			[['columnId' => 2, 'operator' => 'is-greater-than', 'value' => '18']],
			[['columnId' => 3, 'operator' => 'is-equal', 'value' => '0']],
		];

		$criteria = $this->resolve(['filter' => ['name' => ['begins-with' => 'j']]], $viewFilter);

		$requestFilter = ['columnId' => 1, 'operator' => 'begins-with', 'value' => 'j', 'literal' => true];
		$this->assertSame([
			[$viewFilter[0][0], $requestFilter],
			[$viewFilter[1][0], $requestFilter],
		], $criteria['filter']);
	}

	public function testMetaFieldsCanBeFiltered(): void {
		$criteria = $this->resolve(['filter' => ['createdBy' => 'jane', 'createdAt' => ['is-greater-than' => '2026-01-01']]]);

		$this->assertSame([[
			['columnId' => Column::TYPE_META_CREATED_BY, 'operator' => 'is-equal', 'value' => 'jane', 'literal' => true],
			['columnId' => Column::TYPE_META_CREATED_AT, 'operator' => 'is-greater-than', 'value' => '2026-01-01', 'literal' => true],
		]], $criteria['filter']);
	}

	public function testAMetaDateFilterNeedsADate(): void {
		$this->expectException(BadRequestError::class);
		$this->resolve(['filter' => ['createdAt' => 'yesterday-ish']]);
	}

	public function testTheIdFilterNeedsAnInteger(): void {
		$this->expectException(BadRequestError::class);
		$this->resolve(['filter' => ['id' => 'abc']]);
	}

	public static function filterThatDoesNotFitProvider(): array {
		return [
			'contains on a number' => [['age' => ['contains' => '3']]],
			'begins-with on a number' => [['age' => ['begins-with' => '3']]],
			'contains on a relation' => [['parent' => ['contains' => '3']]],
			'is-greater-than on text' => [['name' => ['is-greater-than' => 'b']]],
			'contains on a checkbox' => [['done' => ['contains' => 'true']]],
			'contains on createdAt' => [['createdAt' => ['contains' => '2026']]],
			'ends-with on updatedAt' => [['updatedAt' => ['ends-with' => '01']]],
			'contains on id' => [['id' => ['contains' => '1']]],
			'contains-item on a meta field' => [['createdBy' => ['contains-item' => 'jane']]],
			'a number that is no number' => [['age' => 'thirty']],
			'a date that is no date' => [['due' => ['is-greater-than' => 'soon']]],
			'a relation that is no row id' => [['parent' => 'abc']],
			'a relation by the uuid of its target' => [['parent' => '0199e3a0-1f2b-7c3d-8e4f-5a6b7c8d9e0f']],
			'a relation with a negative row id' => [['parent' => '-1']],
			'an id that is no integer' => [['id' => 'abc']],
			'an id with decimals' => [['id' => '2.5']],
			'an id in exponent notation' => [['id' => '1e3']],
			'an id beyond the INTEGER column' => [['id' => '99999999999999999999']],
			'a relation beyond the INTEGER column' => [['parent' => '2147483648']],
			'a number in exponent notation' => [['age' => '1e999']],
			'a number beyond the precision' => [['age' => '1234567890123456']],
			'a relative date' => [['due' => ['is-greater-than' => 'tomorrow']]],
			'a relative date on a meta field' => [['createdAt' => ['is-greater-than' => 'now']]],
			'an impossible date' => [['due' => '2026-02-30']],
			'a time on a date column' => [['due' => '2026-01-01 10:00']],
			'a date and time with an offset' => [['stamp' => '2026-01-01T10:00:00+00:00']],
			'a date and time in UTC' => [['stamp' => '2026-01-01T10:00:00Z']],
			'a date and time with fractions of a second' => [['stamp' => '2026-01-01T10:00:00.000']],
			'a date and time with seconds' => [['stamp' => '2026-01-01 10:00:30']],
			'only a date on a date and time column' => [['stamp' => '2026-01-01']],
			'a time with seconds' => [['at' => '10:00:30']],
			'a time that does not exist' => [['at' => '25:00']],
			'a time without a leading zero' => [['at' => '9:00']],
			'a selection option by its label' => [['status' => 'Active']],
			'a multi selection item by its label' => [['tags' => 'Urgent']],
			'a checkbox that is not true or false' => [['done' => 'yes']],
			'contains on a single selection' => [['status' => ['contains' => '1']]],
			'a multi selection contains by label' => [['tags' => ['contains' => 'Urgent']]],
			'long text without an operator' => [['notes' => 'x']],
			'a selection option id with a leading zero' => [['status' => '01']],
			'a multi selection item id with a leading zero' => [['tags' => '01']],
			'a meta date with a T but no time' => [['createdAt' => '2026-01-01T']],
			'a meta date without a time but with an offset' => [['createdAt' => '2026-01-01+02:00']],
			'a meta date with Z but no time' => [['createdAt' => '2026-01-01Z']],
			'a meta date with fractions but no seconds' => [['createdAt' => '2026-01-01T08:30.5']],
			'a meta date with a point but no fractions' => [['createdAt' => '2026-01-01T08:30:00.']],
			'a meta date with a lowercase z' => [['createdAt' => '2026-01-01T08:30z']],
			'a meta date with an offset without a colon' => [['createdAt' => '2026-01-01T08:30+0200']],
			'a meta date with an offset beyond 14 hours' => [['createdAt' => '2026-01-01T08:30+15:00']],
			'a meta date with an offset of 14 hours and some minutes' => [['createdAt' => '2026-01-01T08:30+14:30']],
			'a meta date with an impossible time and an offset' => [['createdAt' => '2026-01-01T25:00+00:00']],
			'an offset on a datetime cell' => [['stamp' => '2026-01-01 10:00+00:00']],
		];
	}

	#[DataProvider('filterThatDoesNotFitProvider')]
	public function testAFilterThatDoesNotFitTheFieldIsABadRequest(array $filter): void {
		$this->expectException(BadRequestError::class);
		$this->resolve(['filter' => $filter], [], [], $this->columnsWithDateAndRelation());
	}

	public function testFiltersThatFitTheirFieldsAreAccepted(): void {
		$criteria = $this->resolve(['filter' => [
			'age' => ['is-greater-than' => '-2.5'],
			'due' => ['is-lower-than' => '2026-12-31'],
			'parent' => '42',
			'createdAt' => ['is-greater-than-or-equal' => '2026-01-01 08:30'],
			'updatedAt' => ['is-lower-than' => '2026-01-01 08:30:15'],
			'createdBy' => ['begins-with' => 'ja'],
			'name' => ['ends-with' => 'ne'],
			'id' => '2147483647',
			'at' => ['is-greater-than' => '09:30'],
			'stamp' => ['is-lower-than' => '2026-01-01 10:00'],
			'status' => '0',
			'tags' => '5',
			'done' => 'true',
		]], [], [], $this->columnsWithDateAndRelation());

		$this->assertSame([
			['columnId' => 2, 'operator' => 'is-greater-than', 'value' => '-2.5', 'literal' => true],
			['columnId' => 7, 'operator' => 'is-lower-than', 'value' => '2026-12-31', 'literal' => true],
			['columnId' => 8, 'operator' => 'is-equal', 'value' => '42', 'literal' => true],
			['columnId' => Column::TYPE_META_CREATED_AT, 'operator' => 'is-greater-than-or-equal', 'value' => '2026-01-01 08:30', 'literal' => true],
			['columnId' => Column::TYPE_META_UPDATED_AT, 'operator' => 'is-lower-than', 'value' => '2026-01-01 08:30:15', 'literal' => true],
			['columnId' => Column::TYPE_META_CREATED_BY, 'operator' => 'begins-with', 'value' => 'ja', 'literal' => true],
			['columnId' => 1, 'operator' => 'ends-with', 'value' => 'ne', 'literal' => true],
			['columnId' => Column::TYPE_META_ID, 'operator' => 'is-equal', 'value' => '2147483647', 'literal' => true],
			['columnId' => 9, 'operator' => 'is-greater-than', 'value' => '09:30', 'literal' => true],
			['columnId' => 10, 'operator' => 'is-lower-than', 'value' => '2026-01-01 10:00', 'literal' => true],
			['columnId' => 3, 'operator' => 'is-equal', 'value' => '0', 'literal' => true],
			['columnId' => 4, 'operator' => 'contains-item', 'value' => '5', 'literal' => true],
			['columnId' => 6, 'operator' => 'is-equal', 'value' => 'true', 'literal' => true],
		], $criteria['filter'][0]);
	}

	public static function isoDatetimeProvider(): array {
		return [
			'with seconds' => ['2026-12-23T10:00:00', '2026-12-23 10:00'],
			'without seconds' => ['2026-12-23T10:00', '2026-12-23 10:00'],
			'with seconds that are not zero' => ['2026-12-23T10:00:30', '2026-12-23 10:00:30'],
			'as stored' => ['2026-12-23 10:00', '2026-12-23 10:00'],
		];
	}

	/**
	 * A datetime column accepts a value in ISO 8601 without an offset, as the object shape
	 * reads it, and compares it as the cells store it.
	 */
	#[DataProvider('isoDatetimeProvider')]
	public function testADatetimeColumnAcceptsIsoWithoutAnOffset(string $value, string $expected): void {
		$criteria = $this->resolve(['filter' => ['stamp' => ['is-lower-than-or-equal' => $value]]], [], [], $this->columnsWithDateAndRelation());

		$this->assertSame([['columnId' => 10, 'operator' => 'is-lower-than-or-equal', 'value' => $expected, 'literal' => true]], $criteria['filter'][0]);
	}

	public function testMetaDatesAcceptAnIsoTimeSeparator(): void {
		$criteria = $this->resolve(['filter' => [
			'createdAt' => ['is-greater-than' => '2026-01-01T08:30'],
			'updatedAt' => ['is-lower-than' => '2026-01-01T08:30:15'],
		]]);

		$this->assertSame([
			['columnId' => Column::TYPE_META_CREATED_AT, 'operator' => 'is-greater-than', 'value' => '2026-01-01T08:30', 'literal' => true],
			['columnId' => Column::TYPE_META_UPDATED_AT, 'operator' => 'is-lower-than', 'value' => '2026-01-01T08:30:15', 'literal' => true],
		], $criteria['filter'][0]);
	}

	public function testAMetaDateDropsFractionsOfASecond(): void {
		$criteria = $this->resolve(['filter' => ['createdAt' => ['is-greater-than' => '2026-12-24T13:00:00.5']]]);

		$this->assertSame('2026-12-24T13:00:00', $criteria['filter'][0][0]['value']);
	}

	public static function metaDateWithAnOffsetProvider(): array {
		return [
			'Z' => ['2026-10-16T12:30:00Z', '2026-10-16 12:30:00'],
			'a zero offset, as the object shape returns it' => ['2026-10-16T12:30:00+00:00', '2026-10-16 12:30:00'],
			'a positive offset' => ['2026-10-16T14:30:00+02:00', '2026-10-16 12:30:00'],
			'a negative offset across midnight' => ['2026-10-15T19:00-05:30', '2026-10-16 00:30:00'],
			'a space and minutes only' => ['2026-01-01 00:15+01:00', '2025-12-31 23:15:00'],
			'the largest offset' => ['2026-01-01T14:00+14:00', '2026-01-01 00:00:00'],
			'milliseconds and Z, as JavaScript writes it' => ['2026-12-24T13:00:00.000Z', '2026-12-24 13:00:00'],
			'fractions and an offset' => ['2026-12-24T13:00:00.123+00:00', '2026-12-24 13:00:00'],
		];
	}

	#[DataProvider('metaDateWithAnOffsetProvider')]
	public function testAMetaDateWithAnOffsetIsFilteredInUtc(string $given, string $inUtc): void {
		$criteria = $this->resolve(['filter' => [
			'createdAt' => ['is-greater-than' => $given],
			'updatedAt' => ['is-lower-than' => $given],
		]]);

		$this->assertSame([
			['columnId' => Column::TYPE_META_CREATED_AT, 'operator' => 'is-greater-than', 'value' => $inUtc, 'literal' => true],
			['columnId' => Column::TYPE_META_UPDATED_AT, 'operator' => 'is-lower-than', 'value' => $inUtc, 'literal' => true],
		], $criteria['filter'][0]);
	}

	public function testADateInADaylightSavingGapIsAccepted(): void {
		$timeZone = date_default_timezone_get();
		date_default_timezone_set('Europe/Amsterdam');
		try {
			$criteria = $this->resolve(['filter' => ['stamp' => '2026-03-29 02:30']], [], [], $this->columnsWithDateAndRelation());
		} finally {
			date_default_timezone_set($timeZone);
		}

		$this->assertSame('2026-03-29 02:30', $criteria['filter'][0][0]['value']);
	}

	/**
	 * @return Column[]
	 */
	private function columnsWithDateAndRelation(): array {
		return [
			...$this->columns,
			$this->column(7, 'due', Column::TYPE_DATETIME, Column::SUBTYPE_DATETIME_DATE),
			$this->column(8, 'parent', Column::TYPE_RELATION),
			$this->column(9, 'at', Column::TYPE_DATETIME, Column::SUBTYPE_DATETIME_TIME),
			$this->column(10, 'stamp', Column::TYPE_DATETIME),
			$this->column(11, 'notes', Column::TYPE_TEXT, 'long'),
		];
	}

	public function testMetaFieldsDoNotSupportContainsItem(): void {
		$this->expectException(BadRequestError::class);
		$this->resolve(['filter' => ['createdBy' => ['contains-item' => 'jane']]]);
	}

	public function testAMetaFieldNameWinsOverATechnicalName(): void {
		$columns = [$this->column(7, 'id', Column::TYPE_TEXT)];

		$criteria = $this->resolve(['filter' => ['id' => '3', '7' => 'x']], [], [], $columns);

		$this->assertSame([[
			['columnId' => Column::TYPE_META_ID, 'operator' => 'is-equal', 'value' => '3', 'literal' => true],
			['columnId' => 7, 'operator' => 'is-equal', 'value' => 'x', 'literal' => true],
		]], $criteria['filter']);
	}

	public function testWithoutASearchThereIsNoSearch(): void {
		$criteria = $this->resolve(['filter' => ['name' => 'jane']]);

		$this->assertNull($criteria['search']);
		$this->assertFalse($criteria['matchesNothing']);
	}

	public function testSearchMatchesTextCellsAndSelectionLabels(): void {
		$criteria = $this->resolve(['search' => 'act']);

		$this->assertSame([], $criteria['filter']);
		$this->assertEquals(RowSearch::withoutIndex([
			['columnId' => 1, 'operator' => 'contains', 'value' => 'act', 'literal' => true],
			['columnId' => 3, 'operator' => 'contains-item', 'value' => '["0","1"]', 'literal' => true],
		]), $criteria['search']);
	}

	public function testSearchOnAMultiSelectionMatchesTheItem(): void {
		$criteria = $this->resolve(['search' => 'urg', 'fields' => 'tags'], [], [], [$this->columns[3]]);

		$this->assertEquals(RowSearch::withoutIndex([['columnId' => 4, 'operator' => 'contains-item', 'value' => '["5"]', 'literal' => true]]), $criteria['search']);
	}

	public function testASearchMatchesAllOptionsOfASelectionInOneCondition(): void {
		$options = array_map(static fn (int $id): array => ['id' => $id, 'label' => 'Option ' . $id], range(1, 1000));
		$columns = [$this->column(7, 'many', Column::TYPE_SELECTION, '', $options), $this->column(8, 'tags', Column::TYPE_SELECTION, 'multi', $options)];

		$criteria = $this->resolve(['search' => 'o'], [], [], $columns);

		$allIds = json_encode(array_map('strval', range(1, 1000)));
		$this->assertEquals(RowSearch::withoutIndex([
			['columnId' => 7, 'operator' => 'contains-item', 'value' => $allIds, 'literal' => true],
			['columnId' => 8, 'operator' => 'contains-item', 'value' => $allIds, 'literal' => true],
		]), $criteria['search']);
	}

	public function testSearchIsKeptApartFromTheViewFilterAndTheRequestFilters(): void {
		$viewFilter = [
			[['columnId' => 2, 'operator' => 'is-greater-than', 'value' => '18']],
			[['columnId' => 2, 'operator' => 'is-lower-than', 'value' => '5']],
		];

		$criteria = $this->resolve(['search' => 'later', 'filter' => ['name' => 'jane']], $viewFilter);

		$this->assertSame([[
			['columnId' => 2, 'operator' => 'is-greater-than', 'value' => '18'],
			['columnId' => 1, 'operator' => 'is-equal', 'value' => 'jane', 'literal' => true],
		], [
			['columnId' => 2, 'operator' => 'is-lower-than', 'value' => '5'],
			['columnId' => 1, 'operator' => 'is-equal', 'value' => 'jane', 'literal' => true],
		]], $criteria['filter']);
		$this->assertEquals(RowSearch::withoutIndex([
			['columnId' => 1, 'operator' => 'contains', 'value' => 'later', 'literal' => true],
			['columnId' => 4, 'operator' => 'contains-item', 'value' => '["6"]', 'literal' => true],
		]), $criteria['search']);
	}

	public function testAJsonColumnCannotBeSorted(): void {
		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage('settings holds JSON values, which cannot be sorted on.');

		$this->resolve(['sort' => 'settings'], columns: [$this->column(9, 'settings', Column::TYPE_JSON)]);
	}

	public function testAJsonColumnCannotBeGroupedBy(): void {
		$this->assertSame(1, $this->resolver->resolveField('name', $this->columns));

		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage('settings holds JSON values, which cannot be grouped by.');
		$this->resolver->resolveField('settings', [$this->column(9, 'settings', Column::TYPE_JSON)]);
	}

	public function testAJsonColumnCannotBeFiltered(): void {
		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage('settings does not support the is-equal operator.');

		$this->resolve(['filter' => ['settings' => '{}']], columns: [$this->column(9, 'settings', Column::TYPE_JSON)]);
	}

	public function testASearchDoesNotLookIntoJsonCells(): void {
		$criteria = $this->resolve(['search' => 'anything'], [], [], [$this->column(9, 'settings', Column::TYPE_JSON)]);

		$this->assertNull($criteria['search']);
		$this->assertTrue($criteria['matchesNothing']);
	}

	public function testASearchNoColumnCanMatchMatchesNothing(): void {
		$criteria = $this->resolve(['search' => 'anything'], [], [], [$this->columns[1]]);

		$this->assertNull($criteria['search']);
		$this->assertTrue($criteria['matchesNothing']);
	}

	public function testARelationIsFilteredByTheRowIdOfItsTarget(): void {
		$criteria = $this->resolve(['filter' => ['parent' => '42']], [], [], [$this->relationColumn(8, 'parent', Column::RELATION_TYPE_TABLE, 40)]);

		$this->assertSame([[['columnId' => 8, 'operator' => 'is-equal', 'value' => '42', 'literal' => true]]], $criteria['filter']);
	}

	public function testARelationIsSortedLikeAnyColumn(): void {
		$criteria = $this->resolve(['sort' => '-parent'], [], [], [$this->relationColumn(8, 'parent', Column::RELATION_TYPE_TABLE, 40)]);

		$this->assertSame([['columnId' => 8, 'mode' => 'DESC']], $criteria['sort']);
	}

	public function testNothingIsExtendedByDefault(): void {
		$this->assertSame([], $this->resolve([])['extendColumnIds']);
	}

	public function testRelationsAreExtendedByTheirNameInTheObjectShape(): void {
		$unnamed = $this->relationColumn(9, '', Column::RELATION_TYPE_TABLE, 40);
		$columns = [$this->columns[0], $this->relationColumn(8, 'parent', Column::RELATION_TYPE_TABLE, 40), $unnamed];

		$criteria = $this->resolve(['extend' => 'column_9,parent'], [], [], $columns);

		$this->assertSame([9, 8], $criteria['extendColumnIds']);
	}

	public function testAColumnIdIsNoNameToExtend(): void {
		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage('8 is not a column of this table or view.');

		$this->resolve(['extend' => '8'], [], [], [$this->relationColumn(8, 'parent', Column::RELATION_TYPE_TABLE, 40)]);
	}

	public function testAnUnknownFieldCannotBeExtended(): void {
		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage('salary is not a column of this table or view.');

		$this->resolve(['extend' => 'salary']);
	}

	public function testAColumnThatIsNoRelationCannotBeExtended(): void {
		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage('name is not a relation, only relations can be extended.');

		$this->resolve(['extend' => 'name']);
	}

	public function testARelationThatIsNotAmongTheFieldsCannotBeExtended(): void {
		$columns = [$this->columns[0], $this->relationColumn(8, 'parent', Column::RELATION_TYPE_TABLE, 40)];

		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage('parent is not among the fields, only a returned relation can be extended.');

		$this->resolve(['fields' => 'name', 'extend' => 'parent'], [], [], $columns);
	}

	public function testARelationAmongTheFieldsIsExtended(): void {
		$columns = [$this->columns[0], $this->relationColumn(8, 'parent', Column::RELATION_TYPE_TABLE, 40)];

		$criteria = $this->resolve(['fields' => 'parent', 'extend' => 'parent'], [], [], $columns);

		$this->assertSame([8], $criteria['extendColumnIds']);
	}

	public function testTheExtensionOfASingleRowIsResolvedAgainstItsColumns(): void {
		$columns = [$this->relationColumn(8, 'parent', Column::RELATION_TYPE_TABLE, 40)];

		$this->assertSame([8], $this->resolver->resolveExtension(new RowExtension(['parent']), $columns));
		$this->assertSame([], $this->resolver->resolveExtension(new RowExtension(), $columns));
	}

	/**
	 * @return Column[]
	 */
	private function arrayColumns(): array {
		return [
			$this->column(11, 'emails', Column::TYPE_ARRAY, 'text-line'),
			$this->column(12, 'scores', Column::TYPE_ARRAY, 'number'),
			$this->column(13, 'days', Column::TYPE_ARRAY, 'datetime-date'),
			$this->column(14, 'stamps', Column::TYPE_ARRAY, 'datetime'),
			$this->column(15, 'times', Column::TYPE_ARRAY, 'datetime-time'),
		];
	}

	public function testAFilterWithoutOperatorOnAnArrayChecksForTheElement(): void {
		$criteria = $this->resolve(['filter' => ['emails' => 'a@example.org', 'scores' => '3']], [], [], $this->arrayColumns());

		$this->assertSame([[
			['columnId' => 11, 'operator' => 'contains-item', 'value' => 'a@example.org', 'literal' => true],
			['columnId' => 12, 'operator' => 'contains-item', 'value' => '3', 'literal' => true],
		]], $criteria['filter']);
	}

	public function testArrayFiltersTakeTheOperatorsOfTheirElements(): void {
		$criteria = $this->resolve(['filter' => [
			'emails' => ['does-not-contain' => 'spam', 'begins-with' => 'a', 'is-not-equal' => 'b@example.org', 'is-empty' => ''],
			'scores' => ['is-greater-than' => '2.5', 'is-not-equal' => '3'],
			'days' => ['is-lower-than-or-equal' => '2026-12-31'],
			'stamps' => ['is-greater-than' => '2026-01-01 10:00'],
			'times' => ['is-equal' => '09:30'],
		]], [], [], $this->arrayColumns());

		$this->assertSame(
			['does-not-contain', 'begins-with', 'is-not-equal', 'is-empty', 'is-greater-than', 'is-not-equal', 'is-lower-than-or-equal', 'is-greater-than', 'is-equal'],
			array_column($criteria['filter'][0], 'operator'),
		);
	}

	/**
	 * @return array<string, array{array}>
	 */
	public static function arrayFilterThatDoesNotFitProvider(): array {
		return [
			'is-greater-than on a text array' => [['emails' => ['is-greater-than' => 'b']]],
			'contains on a number array' => [['scores' => ['contains' => '3']]],
			'a number that is no number' => [['scores' => 'many']],
			'a date that is no date' => [['days' => ['is-greater-than' => 'soon']]],
			'a date and time with an offset' => [['stamps' => '2026-01-01T10:00+02:00']],
			'a time with seconds' => [['times' => '10:00:30']],
			'an item of a date array that is no date' => [['days' => ['contains-item' => 'tomorrow']]],
		];
	}

	/**
	 * @dataProvider arrayFilterThatDoesNotFitProvider
	 */
	public function testAnArrayFilterThatDoesNotFitItsElementsIsABadRequest(array $filter): void {
		$this->expectException(BadRequestError::class);
		$this->resolve(['filter' => $filter], [], [], $this->arrayColumns());
	}

	public function testSortingByAnArrayIsABadRequest(): void {
		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage('emails holds a list and cannot be sorted by.');
		$this->resolve(['sort' => 'emails'], [], [], $this->arrayColumns());
	}

	public function testSearchMatchesTheElementsOfTextArrays(): void {
		$criteria = $this->resolve(['search' => 'exa'], [], [], $this->arrayColumns());

		$this->assertSame([], $criteria['filter']);
		$this->assertEquals(RowSearch::withoutIndex([['columnId' => 11, 'operator' => 'contains', 'value' => 'exa', 'literal' => true]]), $criteria['search']);
	}

	public function testAnEmptyViewGroupDoesNotWidenTheView(): void {
		$viewFilter = [[['columnId' => 2, 'operator' => 'is-greater-than', 'value' => '18']], []];

		$this->assertSame([[
			['columnId' => 2, 'operator' => 'is-greater-than', 'value' => '18'],
		]], $this->resolve([], $viewFilter)['filter']);
		$this->assertSame([[
			['columnId' => 2, 'operator' => 'is-greater-than', 'value' => '18'],
			['columnId' => 1, 'operator' => 'is-equal', 'value' => 'jane', 'literal' => true],
		]], $this->resolve(['filter' => ['name' => 'jane']], $viewFilter)['filter']);
		$this->assertSame([[
			['columnId' => 2, 'operator' => 'is-greater-than', 'value' => '18'],
		]], $this->resolve(['search' => 'later'], $viewFilter)['filter']);
	}

	public function testAViewWithOnlyEmptyGroupsHasNoFilter(): void {
		$this->assertSame([], $this->resolve([], [[], []])['filter']);
		$this->assertSame([[
			['columnId' => 1, 'operator' => 'is-equal', 'value' => 'jane', 'literal' => true],
		]], $this->resolve(['filter' => ['name' => 'jane']], [[], []])['filter']);
		$this->assertSame([], $this->resolve(['search' => 'act'], [[]])['filter']);
	}

	private function multiRelationColumn(): Column {
		$column = $this->relationColumn(9, 'parents', Column::RELATION_TYPE_TABLE, 40);
		$column->setCustomSettings(json_encode($column->getCustomSettingsArray() + [Column::RELATION_MULTIPLE_ITEMS => true]));
		return $column;
	}

	public function testAFilterWithoutOperatorOnSeveralTargetsChecksForTheTarget(): void {
		$criteria = $this->resolve(['filter' => ['parents' => '12']], [], [], [$this->multiRelationColumn()]);

		$this->assertSame([[['columnId' => 9, 'operator' => 'contains-item', 'value' => '12', 'literal' => true]]], $criteria['filter']);
	}

	/**
	 * @return array<string, array{string}>
	 */
	public static function targetOperatorProvider(): array {
		return [
			'contains-item' => ['contains-item'],
			'contains' => ['contains'],
			'is-equal' => ['is-equal'],
		];
	}

	/**
	 * @dataProvider targetOperatorProvider
	 */
	public function testSeveralTargetsAreFilteredByTheRowIdOfATarget(string $operator): void {
		$criteria = $this->resolve(['filter' => ['parents' => [$operator => '12']]], [], [], [$this->multiRelationColumn()]);

		$this->assertSame([[['columnId' => 9, 'operator' => $operator, 'value' => '12', 'literal' => true]]], $criteria['filter']);
	}

	public function testSeveralTargetsAreFilteredByEmptiness(): void {
		$criteria = $this->resolve(['filter' => ['parents' => ['is-empty' => '']]], [], [], [$this->multiRelationColumn()]);

		$this->assertSame([[['columnId' => 9, 'operator' => 'is-empty', 'value' => '', 'literal' => true]]], $criteria['filter']);
	}

	/**
	 * @return array<string, array{string}>
	 */
	public static function lackedTargetOperatorProvider(): array {
		return [
			'does-not-contain' => ['does-not-contain'],
			'is-not-equal' => ['is-not-equal'],
		];
	}

	/**
	 * @dataProvider lackedTargetOperatorProvider
	 */
	public function testSeveralTargetsHaveNoOperatorForALackedTarget(string $operator): void {
		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage(sprintf('parents does not support the %s operator.', $operator));

		$this->resolve(['filter' => ['parents' => [$operator => '12']]], [], [], [$this->multiRelationColumn()]);
	}

	/**
	 * @return array<string, array{string}>
	 */
	public static function noRowIdProvider(): array {
		return [
			'a label' => ['Alpha'],
			'a uuid' => ['0199f1a0-7c3e-7d2a-9b1e-4f5a6b7c8d9e'],
		];
	}

	/**
	 * @dataProvider noRowIdProvider
	 */
	public function testATargetOfSeveralIsARowId(string $value): void {
		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage('parents can only be filtered by a row id.');

		$this->resolve(['filter' => ['parents' => ['contains' => $value]]], [], [], [$this->multiRelationColumn()]);
	}

	public function testARelationWithOneTargetTakesNoContains(): void {
		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage('parent does not support the contains operator.');

		$this->resolve(['filter' => ['parent' => ['contains' => '12']]], [], [], [$this->relationColumn(8, 'parent', Column::RELATION_TYPE_TABLE, 40)]);
	}

	public function testSortingBySeveralTargetsIsABadRequest(): void {
		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage('parents holds a list and cannot be sorted by.');

		$this->resolve(['sort' => '-parents'], [], [], [$this->multiRelationColumn()]);
	}

	public function testSeveralTargetsCanBeExtended(): void {
		$this->assertSame([9], $this->resolve(['extend' => 'parents'], [], [], [$this->multiRelationColumn()])['extendColumnIds']);
	}

	public function testFilterGroupsNarrowEveryViewGroupAndTheRequestFiltersApplyToEach(): void {
		$viewFilter = [[['columnId' => 2, 'operator' => 'is-greater-than', 'value' => '18']]];
		$groups = [
			[['columnId' => 3, 'operator' => 'is-equal', 'value' => '@selection-id-0']],
			[['columnId' => 1, 'operator' => 'begins-with', 'value' => 'a'], ['columnId' => Column::TYPE_META_CREATED_BY, 'operator' => 'is-equal', 'value' => 'jane']],
		];

		$criteria = $this->resolve(['filter' => ['name' => ['contains' => 'x']], 'filterGroups' => json_encode($groups)], $viewFilter);

		$requestFilter = ['columnId' => 1, 'operator' => 'contains', 'value' => 'x', 'literal' => true];
		$this->assertSame([
			[$viewFilter[0][0], $groups[0][0], $requestFilter],
			[$viewFilter[0][0], $groups[1][0], $groups[1][1], $requestFilter],
		], $criteria['filter']);
	}

	public function testFilterGroupsOnAnUnknownColumnOrWithAnOperatorTheTypeLacksAreRefused(): void {
		foreach ([
			[[['columnId' => 99, 'operator' => 'is-equal', 'value' => 'x']]],
			[[['columnId' => 2, 'operator' => 'contains', 'value' => 'x']]],
		] as $groups) {
			try {
				$this->resolve(['filterGroups' => json_encode($groups)]);
				$this->fail('filter groups ' . json_encode($groups) . ' were accepted');
			} catch (BadRequestError) {
				$this->addToAssertionCount(1);
			}
		}
	}
}
