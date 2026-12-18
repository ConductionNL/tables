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
use OCA\Tables\Errors\PermissionError;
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
 * A relation that cascades or restricts when its targets are deleted decides over deletes in
 * the target, so only a user who may delete rows there may set it or point it elsewhere.
 */
class ColumnRelationTargetDeletePermissionTest extends TestCase {
	private const TABLE_ID = 7;
	private const TARGET = [Column::RELATION_TYPE => Column::RELATION_TYPE_TABLE, Column::RELATION_TARGET_ID => 40, Column::RELATION_LABEL_COLUMN => 41];

	private ColumnMapper&MockObject $columnMapper;
	private ColumnService $service;
	private bool $canDeleteInTarget = false;

	protected function setUp(): void {
		$this->columnMapper = $this->createMock(ColumnMapper::class);
		$this->columnMapper->method('findAllByTable')->willReturn([]);
		$this->columnMapper->method('insert')->willReturnCallback(static function (Column $column): Column {
			$column->setId(9);
			$column->setTechnicalName('owner');
			return $column;
		});
		$this->columnMapper->method('update')->willReturnArgument(0);

		$permissionsService = $this->createMock(PermissionsService::class);
		$permissionsService->method('canCreateColumns')->willReturn(true);
		$permissionsService->method('canUpdateColumnsByTableId')->willReturn(true);
		$permissionsService->method('canReadRelationTarget')->willReturn(true);
		$permissionsService->method('canDeleteRowsInRelationTarget')->willReturnCallback(
			fn (string $type, int $targetId): bool => $type === Column::RELATION_TYPE_TABLE && $targetId === 40 && $this->canDeleteInTarget,
		);

		$tableMapper = $this->createMock(TableMapper::class);
		$tableMapper->method('find')->willReturn($this->table());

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
			$this->createMock(RowCellRelationMapper::class),
			$this->createMock(FailingValuesCounter::class),
		);
	}

	/**
	 * @return array<string, array{string}>
	 */
	public static function constrainingBehaviourProvider(): array {
		return ['cascade' => [Column::RELATION_DELETE_CASCADE], 'restrict' => [Column::RELATION_DELETE_RESTRICT]];
	}

	/**
	 * @dataProvider constrainingBehaviourProvider
	 */
	public function testCreatingARelationThatConstrainsTargetDeletesNeedsDeletePermissionInTheTarget(string $behaviour): void {
		$this->givenLabelColumn();
		$this->columnMapper->expects($this->never())->method('insert');

		$this->expectException(PermissionError::class);
		$this->expectExceptionMessage('The relation column "Owner" may only cascade or restrict when its targets are deleted if you may delete rows in its target.');

		$this->service->create('alice', self::TABLE_ID, null, $this->dto([Column::RELATION_ON_TARGET_DELETE => $behaviour]));
	}

	public function testCreatingARelationThatConstrainsTargetDeletesWorksWithDeletePermissionInTheTarget(): void {
		$this->givenLabelColumn();
		$this->canDeleteInTarget = true;

		$column = $this->service->create('alice', self::TABLE_ID, null, $this->dto([Column::RELATION_ON_TARGET_DELETE => Column::RELATION_DELETE_RESTRICT]));

		$this->assertSame(Column::RELATION_DELETE_RESTRICT, $column->getRelationDeleteBehaviour(Column::RELATION_ON_TARGET_DELETE));
	}

	public function testCascadingToTheTargetsNeedsNoDeletePermissionInTheTarget(): void {
		$this->givenLabelColumn();

		$column = $this->service->create('alice', self::TABLE_ID, null, $this->dto([Column::RELATION_ON_DELETE => Column::RELATION_DELETE_CASCADE]));

		$this->assertSame(Column::RELATION_DELETE_CASCADE, $column->getRelationDeleteBehaviour(Column::RELATION_ON_DELETE));
	}

	public function testUpdatingARelationToRestrictTargetDeletesNeedsDeletePermissionInTheTarget(): void {
		$this->givenStoredRelation([]);
		$this->columnMapper->expects($this->never())->method('update');

		$this->expectException(PermissionError::class);

		$this->service->update(1, 'alice', $this->dto([Column::RELATION_ON_TARGET_DELETE => Column::RELATION_DELETE_RESTRICT]));
	}

	public function testAnotherChangeKeepsAStoredRestrictWithoutDeletePermissionInTheTarget(): void {
		$this->givenStoredRelation([Column::RELATION_ON_TARGET_DELETE => Column::RELATION_DELETE_RESTRICT]);

		$column = $this->service->update(1, 'alice', $this->dto([Column::RELATION_ON_TARGET_DELETE => Column::RELATION_DELETE_RESTRICT, 'width' => 300]));

		$this->assertSame(Column::RELATION_DELETE_RESTRICT, $column->getRelationDeleteBehaviour(Column::RELATION_ON_TARGET_DELETE));
	}

	public function testPointingARestrictingRelationElsewhereNeedsDeletePermissionInTheNewTarget(): void {
		$this->givenStoredRelation([Column::RELATION_ON_TARGET_DELETE => Column::RELATION_DELETE_RESTRICT]);
		$this->canDeleteInTarget = true;

		$this->expectException(PermissionError::class);

		$this->service->update(1, 'alice', new ColumnDto(
			title: 'Owner',
			customSettings: json_encode([Column::RELATION_TARGET_ID => 50, Column::RELATION_LABEL_COLUMN => 51] + self::TARGET + [Column::RELATION_ON_TARGET_DELETE => Column::RELATION_DELETE_RESTRICT]),
		));
	}

	public function testAnImportedRelationThatConstrainsTargetDeletesNeedsDeletePermissionInTheTarget(): void {
		$this->columnMapper->expects($this->never())->method('insert');

		$this->expectException(PermissionError::class);
		$this->expectExceptionMessage('The relation column "Owner"');

		$this->service->importColumn($this->table(), $this->importedRelation(self::TARGET + [Column::RELATION_ON_TARGET_DELETE => Column::RELATION_DELETE_CASCADE]));
	}

	private function table(): Table {
		$table = new Table();
		$table->setId(self::TABLE_ID);
		$table->setOwnership('alice');
		return $table;
	}

	private function dto(array $settings): ColumnDto {
		return new ColumnDto(title: 'Owner', technicalName: 'owner', type: Column::TYPE_RELATION, subtype: '', customSettings: json_encode(self::TARGET + $settings));
	}

	private function givenLabelColumn(): void {
		$labelColumn = new Column();
		$labelColumn->setId(41);
		$labelColumn->setTableId(40);
		$this->columnMapper->method('find')->willReturn($labelColumn);
	}

	private function givenStoredRelation(array $settings): void {
		$column = new Column();
		$column->setId(1);
		$column->setTableId(self::TABLE_ID);
		$column->setTitle('Owner');
		$column->setCreatedBy('alice');
		$column->setType(Column::TYPE_RELATION);
		$column->setSubtype('');
		$column->setCustomSettings(json_encode(self::TARGET + [Column::RELATION_TARGET_SET_BY => 'alice'] + $settings));
		$otherLabelColumn = new Column();
		$otherLabelColumn->setId(51);
		$otherLabelColumn->setTableId(50);
		$this->columnMapper->method('find')->willReturnCallback(static fn (int $id): Column => $id === 51 ? $otherLabelColumn : $column);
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
}
