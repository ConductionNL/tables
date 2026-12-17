<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Service;

use OCA\Tables\Activity\ActivityManager;
use OCA\Tables\Db\Column;
use OCA\Tables\Db\ColumnMapper;
use OCA\Tables\Db\RowCellRelationMapper;
use OCA\Tables\Db\Table;
use OCA\Tables\Db\TableMapper;
use OCA\Tables\Dto\Column as ColumnDto;
use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Helper\UserHelper;
use OCA\Tables\Notification\NotificationHelper;
use OCA\Tables\Service\ColumnService;
use OCA\Tables\Service\FailingValuesCounter;
use OCA\Tables\Service\FormatService;
use OCA\Tables\Service\FormatValueValidator;
use OCA\Tables\Service\PermissionsService;
use OCA\Tables\Service\RowService;
use OCA\Tables\Service\Support\AuditLogServiceInterface;
use OCA\Tables\Service\ViewService;
use OCA\Tables\Validation\ColumnDtoValidator;
use OCP\IL10N;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * A relation holds one target, or a list of targets with relationMultipleItems. It can
 * switch to a list at any time, and back to one target only while no row holds more.
 */
class ColumnServiceMultiRelationTest extends TestCase {
	private const TABLE_ID = 7;
	private const TARGET = [Column::RELATION_TYPE => Column::RELATION_TYPE_TABLE, Column::RELATION_TARGET_ID => 40, Column::RELATION_LABEL_COLUMN => 41];

	private ColumnMapper&MockObject $columnMapper;
	private RowCellRelationMapper&MockObject $rowCellRelationMapper;
	private ColumnService $service;

	protected function setUp(): void {
		$this->columnMapper = $this->createMock(ColumnMapper::class);
		$this->columnMapper->method('findAllByTable')->willReturn([]);
		$this->columnMapper->method('insert')->willReturnArgument(0);
		$this->columnMapper->method('update')->willReturnArgument(0);
		$this->rowCellRelationMapper = $this->createMock(RowCellRelationMapper::class);

		$permissionsService = $this->createMock(PermissionsService::class);
		$permissionsService->method('canCreateColumns')->willReturn(true);
		$permissionsService->method('canUpdateColumnsByTableId')->willReturn(true);
		$permissionsService->method('canReadRelationTarget')->willReturn(true);
		$permissionsService->method('canDeleteRowsInRelationTarget')->willReturn(true);

		$table = new Table();
		$table->setId(self::TABLE_ID);
		$tableMapper = $this->createMock(TableMapper::class);
		$tableMapper->method('find')->willReturn($table);

		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(static fn (string $text, array $parameters = []): string => vsprintf($text, $parameters));

		$this->service = new ColumnService(
			$permissionsService,
			$this->createMock(LoggerInterface::class),
			'alice',
			$this->columnMapper,
			$tableMapper,
			$this->createMock(ViewService::class),
			$this->createMock(RowService::class),
			$this->createMock(ActivityManager::class),
			$this->createMock(NotificationHelper::class),
			$l10n,
			$this->createMock(UserHelper::class),
			new ColumnDtoValidator(),
			$this->createMock(AuditLogServiceInterface::class),
			$this->createMock(FormatService::class),
			$this->createMock(FormatValueValidator::class),
			$this->rowCellRelationMapper,
			$this->createMock(FailingValuesCounter::class),
		);
	}

	public function testARelationIsCreatedWithSeveralTargets(): void {
		$labelColumn = new Column();
		$labelColumn->setId(41);
		$labelColumn->setTableId(40);
		$this->columnMapper->method('find')->willReturn($labelColumn);

		$column = $this->service->create('alice', self::TABLE_ID, null, $this->dto([Column::RELATION_MULTIPLE_ITEMS => true]));

		$this->assertTrue($column->isMultiRelation());
		$this->assertTrue($column->holdsList());
	}

	public function testANonBooleanSettingIsABadRequest(): void {
		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage('Multiple relation targets must be a boolean value.');

		$this->service->create('alice', self::TABLE_ID, null, $this->dto([Column::RELATION_MULTIPLE_ITEMS => 'yes']));
	}

	/**
	 * @return array<string, array{string, mixed}>
	 */
	public static function invalidDeleteBehaviourProvider(): array {
		return [
			'unknown on delete' => [Column::RELATION_ON_DELETE, 'trash'],
			'unknown on target delete' => [Column::RELATION_ON_TARGET_DELETE, 'CASCADE'],
			'not a string' => [Column::RELATION_ON_DELETE, true],
			'null' => [Column::RELATION_ON_TARGET_DELETE, null],
		];
	}

	/**
	 * @dataProvider invalidDeleteBehaviourProvider
	 */
	public function testAnUnknownDeleteBehaviourIsABadRequestOnCreate(string $setting, mixed $value): void {
		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage($setting . ' must be one of unlink, cascade, restrict.');

		$this->service->create('alice', self::TABLE_ID, null, $this->dto([$setting => $value]));
	}

	/**
	 * @dataProvider invalidDeleteBehaviourProvider
	 */
	public function testAnUnknownDeleteBehaviourIsABadRequestOnUpdate(string $setting, mixed $value): void {
		$this->givenStoredRelation(false);
		$this->columnMapper->expects($this->never())->method('update');

		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage($setting . ' must be one of unlink, cascade, restrict.');

		$this->service->update(1, 'alice', $this->dto([$setting => $value]));
	}

	public function testTheDeleteBehavioursAreStoredOnCreate(): void {
		$labelColumn = new Column();
		$labelColumn->setId(41);
		$labelColumn->setTableId(40);
		$this->columnMapper->method('find')->willReturn($labelColumn);

		$column = $this->service->create('alice', self::TABLE_ID, null, $this->dto([Column::RELATION_ON_DELETE => 'cascade', Column::RELATION_ON_TARGET_DELETE => 'restrict']));

		$this->assertSame(Column::RELATION_DELETE_CASCADE, $column->getRelationDeleteBehaviour(Column::RELATION_ON_DELETE));
		$this->assertSame(Column::RELATION_DELETE_RESTRICT, $column->getRelationDeleteBehaviour(Column::RELATION_ON_TARGET_DELETE));
	}

	public function testTheDeleteBehavioursAreStoredOnUpdate(): void {
		$this->givenStoredRelation(false);

		$column = $this->service->update(1, 'alice', $this->dto([Column::RELATION_ON_DELETE => 'restrict', Column::RELATION_ON_TARGET_DELETE => 'cascade']));

		$this->assertSame(Column::RELATION_DELETE_RESTRICT, $column->getRelationDeleteBehaviour(Column::RELATION_ON_DELETE));
		$this->assertSame(Column::RELATION_DELETE_CASCADE, $column->getRelationDeleteBehaviour(Column::RELATION_ON_TARGET_DELETE));
	}

	public function testAnImportedRelationKeepsItsDeleteBehaviours(): void {
		$this->columnMapper->expects($this->once())->method('insert')->with($this->callback(
			static fn (Column $column): bool => $column->getRelationDeleteBehaviour(Column::RELATION_ON_DELETE) === Column::RELATION_DELETE_CASCADE
				&& $column->getRelationDeleteBehaviour(Column::RELATION_ON_TARGET_DELETE) === Column::RELATION_DELETE_RESTRICT,
		))->willReturnCallback(static function (Column $column): Column {
			$column->setId(9);
			$column->setTechnicalName('owner');
			return $column;
		});

		$this->assertSame(9, $this->service->importColumn($this->table(), $this->importedRelation([Column::RELATION_ON_DELETE => 'cascade', Column::RELATION_ON_TARGET_DELETE => 'restrict'])));
	}

	public function testAnImportedRelationWithAnUnknownDeleteBehaviourIsABadRequest(): void {
		$this->columnMapper->expects($this->never())->method('insert');

		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage('relationOnDelete must be one of unlink, cascade, restrict.');

		$this->service->importColumn($this->table(), $this->importedRelation([Column::RELATION_ON_DELETE => 'trash']));
	}

	private function table(): Table {
		$table = new Table();
		$table->setId(self::TABLE_ID);
		$table->setOwnership('alice');
		return $table;
	}

	/**
	 * @return array<string, mixed> a relation column as an application scheme holds it
	 */
	private function importedRelation(array $settings): array {
		return [
			'title' => 'Owner', 'technicalName' => 'owner', 'createdAt' => '2026-11-27 10:00:00', 'lastEditAt' => '2026-11-27 10:00:00',
			'type' => Column::TYPE_RELATION, 'subtype' => '', 'mandatory' => false, 'description' => '',
			'numberDefault' => null, 'numberMin' => null, 'numberMax' => null, 'numberDecimals' => null, 'numberPrefix' => '', 'numberSuffix' => '',
			'textDefault' => '', 'textAllowedPattern' => '', 'textMaxLength' => null, 'textUnique' => false,
			'selectionOptions' => [], 'selectionDefault' => '', 'datetimeDefault' => '',
			'usergroupDefault' => [], 'usergroupMultipleItems' => null, 'usergroupSelectUsers' => null, 'usergroupSelectGroups' => null, 'usergroupSelectTeams' => null, 'showUserStatus' => null,
			'customSettings' => $settings,
		];
	}

	public function testASingleRelationBecomesAListWithItsTargetFirst(): void {
		$this->givenStoredRelation(false);
		$this->rowCellRelationMapper->expects($this->never())->method('hasRowWithSeveralTargets');
		$this->rowCellRelationMapper->expects($this->once())->method('setPositionForColumn')->with(1, 0);

		$column = $this->service->update(1, 'alice', $this->dto([Column::RELATION_MULTIPLE_ITEMS => true]));

		$this->assertTrue($column->isMultiRelation());
	}

	public function testAListWithAtMostOneTargetPerRowBecomesASingleRelation(): void {
		$this->givenStoredRelation(true);
		$this->rowCellRelationMapper->method('hasRowWithSeveralTargets')->with(1)->willReturn(false);
		$this->rowCellRelationMapper->expects($this->once())->method('setPositionForColumn')->with(1, null);

		$column = $this->service->update(1, 'alice', $this->dto([Column::RELATION_MULTIPLE_ITEMS => false]));

		$this->assertFalse($column->isMultiRelation());
	}

	public function testAListWithSeveralTargetsInARowCannotBecomeASingleRelation(): void {
		$this->givenStoredRelation(true);
		$this->rowCellRelationMapper->method('hasRowWithSeveralTargets')->with(1)->willReturn(true);
		$this->rowCellRelationMapper->expects($this->never())->method('setPositionForColumn');
		$this->columnMapper->expects($this->never())->method('update');

		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage('The relation cannot hold a single target, because some rows hold more than one. Remove the extra targets first.');

		$this->service->update(1, 'alice', $this->dto([]));
	}

	public function testKeepingTheNumberOfTargetsLeavesThePositionsAlone(): void {
		$this->givenStoredRelation(true);
		$this->rowCellRelationMapper->expects($this->never())->method('setPositionForColumn');

		$this->service->update(1, 'alice', $this->dto([Column::RELATION_MULTIPLE_ITEMS => true]));
	}

	private function dto(array $settings): ColumnDto {
		return new ColumnDto(title: 'Parents', technicalName: 'parents', type: Column::TYPE_RELATION, subtype: '', customSettings: json_encode(self::TARGET + $settings));
	}

	private function givenStoredRelation(bool $multiple): void {
		$column = new Column();
		$column->setId(1);
		$column->setTableId(self::TABLE_ID);
		$column->setTitle('Parents');
		$column->setCreatedBy('alice');
		$column->setType(Column::TYPE_RELATION);
		$column->setSubtype('');
		$column->setCustomSettings(json_encode(self::TARGET + [Column::RELATION_TARGET_SET_BY => 'alice'] + ($multiple ? [Column::RELATION_MULTIPLE_ITEMS => true] : [])));
		$this->columnMapper->method('find')->willReturn($column);
	}
}
