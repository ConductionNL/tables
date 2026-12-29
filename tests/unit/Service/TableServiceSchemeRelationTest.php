<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Service;

use OCA\Tables\Activity\ActivityManager;
use OCA\Tables\Db\Column;
use OCA\Tables\Db\Table;
use OCA\Tables\Db\TableMapper;
use OCA\Tables\Db\View;
use OCA\Tables\Helper\UserHelper;
use OCA\Tables\Service\ColumnService;
use OCA\Tables\Service\ContextService;
use OCA\Tables\Service\FavoritesService;
use OCA\Tables\Service\FederationService;
use OCA\Tables\Service\PermissionsService;
use OCA\Tables\Service\RelationTargetService;
use OCA\Tables\Service\RowService;
use OCA\Tables\Service\ShareService;
use OCA\Tables\Service\Support\AuditLogServiceInterface;
use OCA\Tables\Service\TableService;
use OCA\Tables\Service\TableTemplateService;
use OCA\Tables\Service\ViewService;
use OCP\App\IAppManager;
use OCP\Defaults;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IDBConnection;
use OCP\IL10N;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Relation targets in table schemes: exported by reference, resolved when a scheme is imported
 * into an existing table.
 */
final class TableServiceSchemeRelationTest extends TestCase {
	private const PEOPLE_UUID = '0192a6e4-0000-7000-8000-00000000a001';
	private const REFERENCE = ['type' => 'table', 'uuid' => self::PEOPLE_UUID];

	private const TOP_PEOPLE_UUID = '0192a6e4-0000-7000-8000-00000000b001';

	private ColumnService&MockObject $columnService;
	private ViewService&MockObject $viewService;
	private RelationTargetService&MockObject $relationTargetService;
	private TableService $service;
	/** @var list<string> */
	private array $events = [];

	protected function setUp(): void {
		parent::setUp();

		$permissionsService = $this->createMock(PermissionsService::class);
		$permissionsService->method('preCheckUserId')->willReturn('alice');
		$permissionsService->method('canReadTable')->willReturn(true);
		$permissionsService->method('canManageTable')->willReturn(true);
		$mapper = $this->createMock(TableMapper::class);
		$table = new Table();
		$table->setId(7);
		$table->setTitle('Tasks');
		$table->setOwnership('alice');
		$mapper->method('find')->willReturn($table);
		$mapper->method('update')->willReturnArgument(0);
		$this->columnService = $this->createMock(ColumnService::class);
		$this->relationTargetService = $this->createMock(RelationTargetService::class);
		$this->viewService = $this->createMock(ViewService::class);

		$this->service = new TableService(
			$permissionsService,
			$this->createMock(LoggerInterface::class),
			'alice',
			$mapper,
			$this->createMock(TableTemplateService::class),
			$this->columnService,
			$this->createMock(RowService::class),
			$this->viewService,
			$this->createMock(ShareService::class),
			$this->createMock(UserHelper::class),
			$this->createMock(FavoritesService::class),
			$this->createMock(IEventDispatcher::class),
			$this->createMock(ContextService::class),
			$this->createMock(IAppManager::class),
			$this->createMock(IDBConnection::class),
			$this->createMock(IL10N::class),
			$this->createMock(Defaults::class),
			$this->createMock(ActivityManager::class),
			$this->createMock(FederationService::class),
			$this->createMock(AuditLogServiceInterface::class),
			$this->relationTargetService,
		);
	}

	public function testTheSchemeCarriesTheTargetOfARelationByReference(): void {
		$this->columnService->method('findAllByTable')->willReturn([$this->relationColumn()]);
		$this->relationTargetService->expects($this->once())->method('exportSettings')->with($this->anything(), 'alice', 3)
			->willReturn(['width' => 200, 'relationTarget' => self::REFERENCE]);

		$scheme = $this->service->getScheme(7, 'alice', 3)->jsonSerialize();

		$this->assertSame(['width' => 200, 'relationTarget' => self::REFERENCE], $scheme['columns'][0]['customSettings']);
		$this->assertSame('contact', $scheme['columns'][0]['technicalName']);
	}

	public function testAnAddedRelationIsPointedAtItsTargetOnceAllColumnsAndViewsExist(): void {
		$this->columnService->method('importColumn')->willReturnCallback(function (Table $table, array $column): int {
			$this->events[] = 'column:' . $column['title'];
			$this->assertSame(['width' => 200], $column['customSettings']);
			return 40 + count($this->events);
		});
		$this->columnService->method('findAllByTable')->willReturn([]);
		$this->viewService->method('importView')->willReturnCallback(function (): View {
			$this->events[] = 'view:Top';
			$view = new View();
			$view->setId(70);
			return $view;
		});
		$imported = ['table:' . self::PEOPLE_UUID => 9];
		$toView = ['type' => 'view', 'uuid' => self::TOP_PEOPLE_UUID];
		$this->relationTargetService->expects($this->exactly(2))->method('attach')
			->willReturnCallback(function (int $columnId, array $reference, string $userId, array $importedNodes) use ($imported, $toView): bool {
				$this->assertSame($imported + ['view:' . self::TOP_PEOPLE_UUID => 70], $importedNodes, 'a view this import adds is a target');
				$this->assertSame([41 => self::REFERENCE, 43 => $toView][$columnId], $reference);
				$this->events[] = 'attach';
				return true;
			});

		$this->service->updateTableStructure(7, [
			'addColumns' => [
				['title' => 'Contact', 'type' => Column::TYPE_RELATION, 'customSettings' => ['targetId' => 3, 'width' => 200, 'relationTarget' => self::REFERENCE]],
				['title' => 'Name', 'type' => Column::TYPE_TEXT, 'customSettings' => ['width' => 200, 'relationTarget' => self::REFERENCE]],
				['title' => 'Top contact', 'type' => Column::TYPE_RELATION, 'customSettings' => ['width' => 200, 'relationTarget' => $toView]],
			],
			'removeColumns' => [],
			'modifyColumns' => [],
		], [
			'addViews' => [['uuid' => self::TOP_PEOPLE_UUID, 'title' => 'Top', 'emoji' => null, 'columnSettings' => [], 'sort' => [], 'filter' => []]],
			'removeViews' => [],
			'modifyViews' => [],
		], userId: 'alice', importedNodes: $imported);

		$this->assertSame(['column:Contact', 'column:Name', 'column:Top contact', 'view:Top', 'attach', 'attach'], $this->events, 'a text column gets no target');
	}

	public function testAChangedRelationToAnAddedViewIsResolvedOnceTheViewExists(): void {
		$stored = $this->relationColumn();
		$this->columnService->method('find')->willReturn($stored);
		$this->columnService->method('findAllByTable')->willReturn([]);
		$this->viewService->method('importView')->willReturnCallback(function (): View {
			$this->events[] = 'view:Top';
			$view = new View();
			$view->setId(70);
			return $view;
		});
		$toView = ['type' => 'view', 'uuid' => self::TOP_PEOPLE_UUID];
		$this->relationTargetService->expects($this->once())->method('importSettings')
			->with(['width' => 300, 'relationTarget' => $toView], $stored->getCustomSettingsArray(), 'alice', ['view:' . self::TOP_PEOPLE_UUID => 70])
			->willReturn(['width' => 300, 'relationType' => 'view', 'targetId' => 70, 'labelColumn' => 12]);
		$this->columnService->expects($this->once())->method('update')
			->willReturnCallback(function (): Column {
				$this->events[] = 'update';
				return new Column();
			});

		$this->service->updateTableStructure(7, [
			'addColumns' => [],
			'removeColumns' => [],
			'modifyColumns' => [['from' => ['id' => 80], 'to' => ['title' => 'Contact', 'customSettings' => ['width' => 300, 'relationTarget' => $toView]]]],
		], [
			'addViews' => [['uuid' => self::TOP_PEOPLE_UUID, 'title' => 'Top', 'emoji' => null, 'columnSettings' => [], 'sort' => [], 'filter' => []]],
			'removeViews' => [],
			'modifyViews' => [],
		], userId: 'alice');

		$this->assertSame(['view:Top', 'update'], $this->events);
	}

	public function testAChangedRelationGetsItsReferenceResolved(): void {
		$stored = $this->relationColumn();
		$this->columnService->method('find')->willReturn($stored);
		$this->columnService->method('findAllByTable')->willReturn([]);
		$this->relationTargetService->expects($this->once())->method('importSettings')
			->with(['width' => 300, 'relationTarget' => self::REFERENCE], $stored->getCustomSettingsArray(), 'alice', [])
			->willReturn(['width' => 300, 'relationType' => 'table', 'targetId' => 9]);
		$this->columnService->expects($this->once())->method('update')
			->with(80, 'alice', $this->callback(static fn ($dto): bool => json_decode((string)$dto->getCustomSettings(), true) === ['width' => 300, 'relationType' => 'table', 'targetId' => 9]));

		$this->service->updateTableStructure(7, [
			'addColumns' => [],
			'removeColumns' => [],
			'modifyColumns' => [['from' => ['id' => 80], 'to' => ['title' => 'Contact', 'customSettings' => ['width' => 300, 'relationTarget' => self::REFERENCE]]]],
		], ['addViews' => [], 'removeViews' => [], 'modifyViews' => []], userId: 'alice');
	}

	private function relationColumn(): Column {
		$column = new Column();
		$column->setId(80);
		$column->setTableId(7);
		$column->setTitle('Contact');
		$column->setTechnicalName('contact');
		$column->setType(Column::TYPE_RELATION);
		$column->setCustomSettings(json_encode(['relationType' => 'table', 'targetId' => 3, 'labelColumn' => 12, 'width' => 200]));
		return $column;
	}
}
