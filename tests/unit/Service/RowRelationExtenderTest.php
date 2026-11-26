<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Service;

use OCA\Tables\Db\Column;
use OCA\Tables\Db\Row2;
use OCA\Tables\Service\RowObjectSerializer;
use OCA\Tables\Service\RowRelationExtender;
use OCA\Tables\Service\RowService;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class RowRelationExtenderTest extends TestCase {
	private const PEOPLE_TABLE_ID = 40;
	private const TOP_VIEW_ID = 50;

	private RowService&MockObject $rowService;
	private RowObjectSerializer&MockObject $serializer;
	private RowRelationExtender $extender;
	/** @var array<string, Column> */
	private array $columns;

	protected function setUp(): void {
		$this->rowService = $this->createMock(RowService::class);
		$this->serializer = $this->createMock(RowObjectSerializer::class);
		$this->serializer->method('serializeAll')->willReturnCallback(
			static fn (array $rows): array => array_map(static fn (Row2 $row): array => ['@self' => ['rowId' => $row->getId()], 'name' => 'person ' . $row->getId()], $rows),
		);
		$this->extender = new RowRelationExtender($this->rowService, $this->serializer);
		$this->columns = [
			'title' => $this->column(1, 'title', Column::TYPE_TEXT, []),
			'owner' => $this->column(2, 'owner', Column::TYPE_RELATION, [Column::RELATION_TYPE => Column::RELATION_TYPE_TABLE, Column::RELATION_TARGET_ID => self::PEOPLE_TABLE_ID]),
			'reviewer' => $this->column(3, 'reviewer', Column::TYPE_RELATION, [Column::RELATION_TYPE => Column::RELATION_TYPE_TABLE, Column::RELATION_TARGET_ID => self::PEOPLE_TABLE_ID]),
			'top' => $this->column(4, 'top', Column::TYPE_RELATION, [Column::RELATION_TYPE => Column::RELATION_TYPE_VIEW, Column::RELATION_TARGET_ID => self::TOP_VIEW_ID]),
			'unset' => $this->column(5, 'unset', Column::TYPE_RELATION, []),
		];
	}

	private function column(int $id, string $technicalName, string $type, array $customSettings): Column {
		$column = new Column();
		$column->setId($id);
		$column->setTechnicalName($technicalName);
		$column->setType($type);
		$column->setCustomSettings(json_encode($customSettings));
		return $column;
	}

	/**
	 * @param array<string, mixed> $values by technical name
	 */
	private function row(int $id, array $values): Row2 {
		$row = new Row2();
		$row->setId($id);
		$data = [];
		$dataByAlias = [];
		foreach ($values as $name => $value) {
			$data[] = ['columnId' => $this->columns[$name]->getId(), 'value' => $value];
			$dataByAlias[$name] = ['columnId' => $this->columns[$name]->getId(), 'value' => $value];
		}
		$row->setData($data);
		$row->setDataByAlias($dataByAlias);
		$row->setColumnsByAlias($this->columns);
		return $row;
	}

	/**
	 * @return array<int, Row2>
	 */
	private function targetRows(array $rowIds): array {
		$rows = [];
		foreach ($rowIds as $rowId) {
			$rows[$rowId] = $this->row($rowId, []);
		}
		return $rows;
	}

	public function testTheTargetsOfAPageAreLoadedOncePerTargetTableOrView(): void {
		$rows = [];
		for ($rowId = 1; $rowId <= 30; $rowId++) {
			$rows[] = $this->row($rowId, ['owner' => 100 + $rowId, 'reviewer' => 200 + $rowId, 'top' => 300 + $rowId]);
		}
		$this->rowService->expects($this->exactly(2))
			->method('findReadableRows')
			->willReturnCallback(function (array $rowIds, ?int $tableId, ?int $viewId, string $userId): array {
				$this->assertSame('user1', $userId);
				if ($tableId === self::PEOPLE_TABLE_ID) {
					$this->assertNull($viewId);
					$this->assertSame([...range(101, 130), ...range(201, 230)], $rowIds);
				} else {
					$this->assertSame([null, self::TOP_VIEW_ID], [$tableId, $viewId]);
					$this->assertSame(range(301, 330), $rowIds);
				}
				return $this->targetRows($rowIds);
			});
		$this->serializer->expects($this->exactly(2))->method('serializeAll');

		$targets = $this->extender->findTargets($rows, [2, 3, 4], 'user1');

		$this->assertSame('person 101', $targets[2][101]['name']);
		$this->assertSame('person 230', $targets[3][230]['name']);
		$this->assertSame('person 330', $targets[4][330]['name']);
	}

	public function testOnlyTheGivenColumnsAreExtended(): void {
		$this->rowService->expects($this->once())
			->method('findReadableRows')
			->with([11], self::PEOPLE_TABLE_ID, null, 'user1')
			->willReturn($this->targetRows([11]));

		$targets = $this->extender->findTargets([$this->row(1, ['owner' => 11, 'reviewer' => 12, 'top' => 13])], [2], 'user1');

		$this->assertSame([2], array_keys($targets));
	}

	public function testNothingIsLoadedWithoutColumnsToExtend(): void {
		$this->rowService->expects($this->never())->method('findReadableRows');

		$this->assertSame([], $this->extender->findTargets([$this->row(1, ['owner' => 11])], [], 'user1'));
	}

	public function testARelationWithoutTargetIsNotExtended(): void {
		$this->rowService->expects($this->never())->method('findReadableRows');

		$this->assertSame([], $this->extender->findTargets([$this->row(1, ['unset' => 11])], [5], 'user1'));
	}

	public function testAnUnreadableTargetKeepsItsValueInTheObjectShape(): void {
		$rows = [$this->row(1, ['title' => 'a', 'owner' => 11]), $this->row(2, ['title' => 'b', 'owner' => 12]), $this->row(3, ['title' => 'c'])];
		$this->rowService->method('findReadableRows')->willReturn($this->targetRows([11]));
		$objects = [
			['@self' => ['rowId' => 1], 'title' => 'a', 'owner' => 'uuid-11'],
			['@self' => ['rowId' => 2], 'title' => 'b', 'owner' => 'uuid-12'],
			['@self' => ['rowId' => 3], 'title' => 'c', 'owner' => null],
		];

		$extended = $this->extender->extendObjects($objects, $rows, $this->extender->findTargets($rows, [2], 'user1'));

		$this->assertSame(['@self' => ['rowId' => 11], 'name' => 'person 11'], $extended[0]['owner']);
		$this->assertSame('uuid-12', $extended[1]['owner']);
		$this->assertNull($extended[2]['owner']);
		$this->assertSame('a', $extended[0]['title']);
	}

	public function testAnUnreadableTargetKeepsItsValueInTheCellsShape(): void {
		$rows = [$this->row(1, ['title' => 'a', 'owner' => 11]), $this->row(2, ['owner' => 12])];
		$this->rowService->method('findReadableRows')->willReturn($this->targetRows([11]));
		$targets = $this->extender->findTargets($rows, [2], 'user1');

		$first = $this->extender->extendCells($rows[0]->jsonSerialize(), $targets);
		$second = $this->extender->extendCells($rows[1]->jsonSerialize(), $targets);

		$this->assertSame([['columnId' => 1, 'value' => 'a'], ['columnId' => 2, 'value' => ['@self' => ['rowId' => 11], 'name' => 'person 11']]], $first['data']);
		$this->assertSame('person 11', $first['dataByAlias']['owner']['value']['name']);
		$this->assertSame([['columnId' => 2, 'value' => 12]], $second['data']);
		$this->assertSame(12, $second['dataByAlias']['owner']['value']);
	}

	/**
	 * An extender whose targets carry their uuid, uuid-{row id}, as the serializer gives it.
	 */
	private function extenderWithUuids(): RowRelationExtender {
		$serializer = $this->createMock(RowObjectSerializer::class);
		$serializer->method('serializeAll')->willReturnCallback(
			static fn (array $rows): array => array_map(static fn (Row2 $row): array => ['@self' => ['id' => 'uuid-' . $row->getId(), 'rowId' => $row->getId()], 'name' => 'person ' . $row->getId()], $rows),
		);
		$this->columns['parents'] = $this->column(6, 'parents', Column::TYPE_RELATION, [Column::RELATION_TYPE => Column::RELATION_TYPE_TABLE, Column::RELATION_TARGET_ID => self::PEOPLE_TABLE_ID, Column::RELATION_MULTIPLE_ITEMS => true]);
		return new RowRelationExtender($this->rowService, $serializer);
	}

	public function testTheTargetsOfSeveralAreLoadedWithTheOtherTargets(): void {
		$extender = $this->extenderWithUuids();
		$rows = [$this->row(1, ['owner' => 11, 'parents' => [13, 12]]), $this->row(2, ['parents' => [14]])];
		$this->rowService->expects($this->once())
			->method('findReadableRows')
			->with([11, 13, 12, 14], self::PEOPLE_TABLE_ID, null, 'user1')
			->willReturn($this->targetRows([11, 12, 13, 14]));

		$targets = $extender->findTargets($rows, [2, 6], 'user1');

		$this->assertSame([11, 12, 13, 14], array_keys($targets[6]));
	}

	public function testSeveralTargetsBecomeTheListOfTargetsInOrderInTheObjectShape(): void {
		$extender = $this->extenderWithUuids();
		$rows = [$this->row(1, ['parents' => [13, 12, 15]]), $this->row(2, [])];
		// 15 cannot be read
		$this->rowService->method('findReadableRows')->willReturn($this->targetRows([12, 13]));
		$objects = [
			['@self' => ['rowId' => 1], 'parents' => ['uuid-13', 'uuid-12', 'uuid-15']],
			['@self' => ['rowId' => 2], 'parents' => []],
		];

		$extended = $extender->extendObjects($objects, $rows, $extender->findTargets($rows, [6], 'user1'));

		$this->assertSame(['person 13', 'person 12'], array_column(array_slice($extended[0]['parents'], 0, 2), 'name'));
		$this->assertSame('uuid-15', $extended[0]['parents'][2]);
		$this->assertSame([], $extended[1]['parents']);
	}

	public function testSeveralTargetsBecomeTheListOfTargetsInOrderInTheCellsShape(): void {
		$extender = $this->extenderWithUuids();
		$rows = [$this->row(1, ['parents' => [13, 15]])];
		$this->rowService->method('findReadableRows')->willReturn($this->targetRows([13]));

		$cells = $extender->extendCells($rows[0]->jsonSerialize(), $extender->findTargets($rows, [6], 'user1'));

		$this->assertSame('person 13', $cells['data'][0]['value'][0]['name']);
		$this->assertSame(15, $cells['data'][0]['value'][1]);
		$this->assertSame('person 13', $cells['dataByAlias']['parents']['value'][0]['name']);
	}
}
