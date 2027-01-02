<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Service;

use OCA\Tables\AppInfo\Application as AppInfo;
use OCA\Tables\Db\ApplicationNodeRelation;
use OCA\Tables\Db\ApplicationNodeRelationMapper;
use OCA\Tables\Db\Column;
use OCA\Tables\Db\ColumnMapper;
use OCA\Tables\Db\View;
use OCA\Tables\Db\ViewMapper;
use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Model\WidgetInput;
use OCA\Tables\Service\GridWidgetTypes;
use OCA\Tables\Service\WidgetColumnGuard;
use OCP\AppFramework\Db\DoesNotExistException;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class WidgetColumnGuardTest extends TestCase {
	private ApplicationNodeRelationMapper&MockObject $nodeRelMapper;
	private ColumnMapper&MockObject $columnMapper;
	private ViewMapper&MockObject $viewMapper;
	private WidgetColumnGuard $guard;

	protected function setUp(): void {
		$types = $this->createMock(GridWidgetTypes::class);
		$types->method('columnSettings')->willReturnCallback(static fn (string $type): array => $type === 'stat' ? ['column'] : []);
		$types->method('filterSettings')->willReturnCallback(static fn (string $type): array => $type === 'stat' ? ['filter'] : []);
		$types->method('namedFields')->willReturnCallback(static fn (string $type, array $settings): array => $type === 'stat' && is_string($settings['field'] ?? null) ? [['field', $settings['field']]] : []);
		$this->nodeRelMapper = $this->createMock(ApplicationNodeRelationMapper::class);
		$this->columnMapper = $this->createMock(ColumnMapper::class);
		$this->viewMapper = $this->createMock(ViewMapper::class);
		$this->guard = new WidgetColumnGuard($types, $this->nodeRelMapper, $this->columnMapper, $this->viewMapper);
	}

	private static function widget(string $type, array $settings, ?int $nodeRelId): WidgetInput {
		return new WidgetInput(null, $type, null, null, null, 0, 0, 4, 2, $settings, $nodeRelId);
	}

	private function source(int $nodeRelId, int $nodeType, int $nodeId): void {
		$relation = new ApplicationNodeRelation();
		$relation->setNodeType($nodeType);
		$relation->setNodeId($nodeId);
		$this->nodeRelMapper->method('findById')->with($nodeRelId)->willReturn($relation);
	}

	public function testAColumnOfTheSourceTableIsAccepted(): void {
		$this->source(5, AppInfo::NODE_TYPE_TABLE, 30);
		$this->columnMapper->expects($this->once())->method('findAllByTable')->with(30)->willReturn([self::column(11, 'name'), self::column(12, 'status')]);

		$this->guard->assertColumnsOfSources([self::widget('stat', ['column' => 12], 5), self::widget('stat', ['column' => 11], 5)]);
		$this->addToAssertionCount(1);
	}

	public function testAColumnOfAnotherTableIsRefused(): void {
		$this->source(5, AppInfo::NODE_TYPE_TABLE, 30);
		$this->columnMapper->method('findAllByTable')->willReturn([self::column(11, 'name'), self::column(12, 'status')]);

		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage('Widget 0 names column 99 in column, which is not a column of its source.');
		$this->guard->assertColumnsOfSources([self::widget('stat', ['column' => 99], 5)]);
	}

	public function testOnlyTheColumnsAViewShowsAreAccepted(): void {
		$view = new View();
		$view->setColumns(json_encode([11]));
		$this->source(6, AppInfo::NODE_TYPE_VIEW, 40);
		$this->viewMapper->method('find')->with(40)->willReturn($view);
		$this->columnMapper->method('findAll')->with([11])->willReturn([self::column(11, 'amount')]);
		$this->guard->assertColumnsOfSources([self::widget('stat', ['column' => 11], 6)]);

		$this->expectException(BadRequestError::class);
		$this->guard->assertColumnsOfSources([self::widget('stat', ['column' => 12], 6)]);
	}

	public function testAColumnWithoutASourceIsRefused(): void {
		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage('has no source');
		$this->guard->assertColumnsOfSources([self::widget('stat', ['column' => 11], null)]);
	}

	public function testAMissingSourceAcceptsNoColumn(): void {
		$this->nodeRelMapper->method('findById')->willThrowException(new DoesNotExistException('gone'));

		$this->expectException(BadRequestError::class);
		$this->guard->assertColumnsOfSources([self::widget('stat', ['column' => 11], 7)]);
	}

	public function testWidgetsWithoutColumnSettingsOrWithAnEmptyColumnNeedNoLookup(): void {
		$this->nodeRelMapper->expects($this->never())->method('findById');

		$this->guard->assertColumnsOfSources([self::widget('header', ['column' => 3], null), self::widget('stat', ['column' => null], 5)]);
		$this->addToAssertionCount(1);
	}

	public function testAFilterOnColumnsOfTheSourceAndOnMetaColumnsIsAccepted(): void {
		$this->source(5, AppInfo::NODE_TYPE_TABLE, 30);
		$this->columnMapper->method('findAllByTable')->willReturn([self::column(11, 'name'), self::column(12, 'status')]);

		$this->guard->assertColumnsOfSources([self::widget('stat', ['filter' => [[['columnId' => 11, 'operator' => 'is-equal', 'value' => 'x']], [['columnId' => -3, 'operator' => 'is-not-empty', 'value' => '']]]], 5)]);
		$this->addToAssertionCount(1);
	}

	public function testAFilterConditionOnAColumnOutsideTheSourceIsRefused(): void {
		$this->source(5, AppInfo::NODE_TYPE_TABLE, 30);
		$this->columnMapper->method('findAllByTable')->willReturn([self::column(11, 'name'), self::column(12, 'status')]);

		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage('names column 77 in filter');
		$this->guard->assertColumnsOfSources([self::widget('stat', ['filter' => [[['columnId' => 11, 'operator' => 'is-equal', 'value' => 'x'], ['columnId' => 77, 'operator' => 'is-empty', 'value' => '']]]], 5)]);
	}

	private static function column(int $id, string $technicalName): Column {
		$column = new Column();
		$column->setId($id);
		$column->setTechnicalName($technicalName);
		$column->setType(Column::TYPE_TEXT);
		$column->setSubtype('line');
		return $column;
	}

	public function testAFieldNamedByTechnicalNameIdOrMetaFieldOfTheSourceIsAccepted(): void {
		$this->source(5, AppInfo::NODE_TYPE_TABLE, 30);
		$this->columnMapper->expects($this->once())->method('findAllByTable')->with(30)->willReturn([self::column(11, 'amount'), self::column(12, 'status')]);

		$this->guard->assertColumnsOfSources([
			self::widget('stat', ['field' => 'amount'], 5),
			self::widget('stat', ['field' => '12'], 5),
			self::widget('stat', ['field' => 'createdAt'], 5),
		]);
		$this->addToAssertionCount(1);
	}

	public function testAFieldOfAnotherTableIsRefused(): void {
		$this->source(5, AppInfo::NODE_TYPE_TABLE, 30);
		$this->columnMapper->method('findAllByTable')->willReturn([self::column(11, 'amount')]);

		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage('Widget 0 names the field n in field, which is not a column of its source.');
		$this->guard->assertColumnsOfSources([self::widget('stat', ['field' => 'n'], 5)]);
	}

	public function testAFieldAViewDoesNotShowIsRefused(): void {
		$view = new View();
		$view->setColumns(json_encode([11]));
		$this->source(6, AppInfo::NODE_TYPE_VIEW, 40);
		$this->viewMapper->method('find')->with(40)->willReturn($view);
		$this->columnMapper->method('findAll')->with([11])->willReturn([self::column(11, 'amount')]);
		$this->guard->assertColumnsOfSources([self::widget('stat', ['field' => 'amount'], 6)]);

		$this->expectException(BadRequestError::class);
		$this->guard->assertColumnsOfSources([self::widget('stat', ['field' => 'status'], 6)]);
	}

	public function testAFilterWithAnOperatorItsColumnLacksIsRefusedNamingTheWidget(): void {
		$this->source(5, AppInfo::NODE_TYPE_TABLE, 30);
		$amount = self::column(11, 'amount');
		$amount->setType(Column::TYPE_NUMBER);
		$amount->setSubtype('');
		$this->columnMapper->method('findAllByTable')->willReturn([$amount]);

		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage('Widget "Open orders", filter:');
		$this->guard->assertColumnsOfSources([new WidgetInput(null, 'stat', 'Open orders', null, null, 0, 0, 4, 2, ['filter' => [[['columnId' => 11, 'operator' => 'begins-with', 'value' => 'x']]]], 5)]);
	}
}
