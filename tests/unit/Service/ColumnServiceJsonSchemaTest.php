<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Service;

use OCA\Tables\Activity\ActivityManager;
use OCA\Tables\Db\ColumnMapper;
use OCA\Tables\Db\PageMapper;
use OCA\Tables\Db\Table;
use OCA\Tables\Db\TableMapper;
use OCA\Tables\Dto\Column as ColumnDto;
use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Helper\UserHelper;
use OCA\Tables\Notification\NotificationHelper;
use OCA\Tables\Service\ColumnService;
use OCA\Tables\Service\PermissionsService;
use OCA\Tables\Service\RowService;
use OCA\Tables\Service\Support\AuditLogServiceInterface;
use OCA\Tables\Service\ViewService;
use OCA\Tables\Validation\ColumnDtoValidator;
use OCP\BackgroundJob\IJobList;
use OCP\IDBConnection;
use OCP\IL10N;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class ColumnServiceJsonSchemaTest extends TestCase {
	private ColumnMapper&MockObject $mapper;
	private PermissionsService&MockObject $permissionsService;
	private ColumnService $service;

	protected function setUp(): void {
		parent::setUp();

		$table = new Table();
		$table->setId(5);
		$tableMapper = $this->createMock(TableMapper::class);
		$tableMapper->method('find')->with(5)->willReturn($table);
		$this->permissionsService = $this->createMock(PermissionsService::class);
		$this->permissionsService->method('canCreateColumns')->willReturn(true);
		$this->mapper = $this->createMock(ColumnMapper::class);
		$this->mapper->method('findAllByTable')->willReturn([]);
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(static fn (string $text, array $parameters = []): string => vsprintf($text, $parameters));

		$this->service = new ColumnService(
			$this->permissionsService,
			$this->createMock(LoggerInterface::class),
			'alice',
			$this->mapper,
			$tableMapper,
			$this->createMock(ViewService::class),
			$this->createMock(RowService::class),
			$this->createMock(ActivityManager::class),
			$this->createMock(NotificationHelper::class),
			$l10n,
			$this->createMock(UserHelper::class),
			$this->createMock(ColumnDtoValidator::class),
			$this->createMock(AuditLogServiceInterface::class),
			$this->createMock(IJobList::class),
			$this->createMock(PageMapper::class),
			$this->createMock(IDBConnection::class),
			$this->createMock(\OCA\Tables\Service\FormatService::class),
			$this->createMock(\OCA\Tables\Service\FormatValueValidator::class),
			$this->createMock(\OCA\Tables\Db\RowCellRelationMapper::class),
			$this->createMock(\OCA\Tables\Service\FailingValuesCounter::class),
			$this->createMock(\OCA\Tables\Service\PageListService::class),
		);
	}

	public function testAnUnusableSchemaFragmentIsRefusedBeforeInsert(): void {
		$this->mapper->expects($this->never())->method('insert');

		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage('The JSON Schema of the column is not usable: must be a JSON object');
		$this->service->create('alice', 5, null, new ColumnDto(
			title: 'Payload',
			type: 'json',
			customSettings: json_encode(['jsonSchema' => ['type', 'object']]),
		));
	}

	public function testAnUnresolvableReferenceIsRefusedBeforeInsert(): void {
		$this->mapper->expects($this->never())->method('insert');

		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage('Unresolved reference: https://example.com/schema.json#');
		$this->service->create('alice', 5, null, new ColumnDto(
			title: 'Payload',
			type: 'json',
			customSettings: json_encode(['jsonSchema' => ['$ref' => 'https://example.com/schema.json']]),
		));
	}

	public function testAnUpdateWithAnUnusableSchemaIsRefusedBeforeTheColumnIsSaved(): void {
		$column = new \OCA\Tables\Db\Column();
		$column->setId(9);
		$column->setTableId(5);
		$column->setTitle('Payload');
		$column->setType('json');
		$column->setCustomSettings(json_encode(['jsonSchema' => ['type' => 'object']]));
		$this->mapper->method('find')->with(9)->willReturn($column);
		$this->permissionsService->method('canUpdateColumnsByTableId')->willReturn(true);
		$this->mapper->expects($this->never())->method('update');

		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage('The JSON Schema of the column is not usable: must be a JSON object');
		$this->service->update(9, 'alice', new ColumnDto(
			customSettings: json_encode(['jsonSchema' => ['type', 'object']]),
		));
	}

	public function testAnImportedColumnWithAnUnusableSchemaIsRefusedBeforeInsert(): void {
		$this->mapper->expects($this->never())->method('insert');
		$table = new \OCA\Tables\Db\Table();
		$table->setId(5);
		$table->setOwnership('alice');

		$this->expectException(BadRequestError::class);
		$this->expectExceptionMessage('The JSON Schema of the column is not usable: ');
		$this->service->importColumn($table, [
			'title' => 'Payload', 'technicalName' => 'payload', 'createdAt' => '2026-01-01 00:00:00', 'lastEditAt' => '2026-01-01 00:00:00',
			'type' => 'json', 'subtype' => '', 'mandatory' => false, 'description' => '',
			'numberDefault' => null, 'numberMin' => null, 'numberMax' => null, 'numberDecimals' => null, 'numberPrefix' => null, 'numberSuffix' => null,
			'textDefault' => null, 'textAllowedPattern' => null, 'textMaxLength' => null, 'textUnique' => false,
			'selectionOptions' => [], 'selectionDefault' => null, 'datetimeDefault' => null, 'usergroupDefault' => [],
			'usergroupMultipleItems' => false, 'usergroupSelectUsers' => false, 'usergroupSelectGroups' => false, 'usergroupSelectTeams' => false,
			'showUserStatus' => false, 'customSettings' => ['jsonSchema' => ['properties' => ['a' => ['type' => 'nonsense']]]],
		]);
	}
}
