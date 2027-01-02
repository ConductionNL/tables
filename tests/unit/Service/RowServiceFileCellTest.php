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
use OCA\Tables\Db\Row2;
use OCA\Tables\Db\Row2Mapper;
use OCA\Tables\Db\Table;
use OCA\Tables\Db\TableMapper;
use OCA\Tables\Db\ViewMapper;
use OCA\Tables\Errors\NotFoundError;
use OCA\Tables\Event\RowAddedEvent;
use OCA\Tables\Event\RowDeletedEvent;
use OCA\Tables\Event\RowUpdatedEvent;
use OCA\Tables\Helper\ColumnsHelper;
use OCA\Tables\Notification\NotificationHelper;
use OCA\Tables\Service\ColumnTypes\FileBusiness;
use OCA\Tables\Service\ColumnTypes\SuperBusiness;
use OCA\Tables\Service\FormatValueValidator;
use OCA\Tables\Service\PermissionsService;
use OCA\Tables\Service\RowLockService;
use OCA\Tables\Service\RowObjectInputConverter;
use OCA\Tables\Service\RowQueryResolver;
use OCA\Tables\Service\RowService;
use OCA\Tables\Service\RowVisibilityService;
use OCA\Tables\Service\SearchIndexService;
use OCA\Tables\Service\TagService;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * A file cell on the write path: what a writer without access to the file sends back keeps
 * the stored file, a file outside the writer's folder is refused, and the row events carry
 * the stored node id only, never the file as the writer reads it.
 */
final class RowServiceFileCellTest extends TestCase {
	private Row2Mapper&MockObject $row2Mapper;
	private Folder&MockObject $userFolder;
	/** @var list<Event> */
	private array $events = [];
	private RowService $rowService;

	protected function setUp(): void {
		$text = new Column();
		$text->setId(1);
		$text->setType(Column::TYPE_TEXT);
		$text->setTitle('Name');
		$file = new Column();
		$file->setId(9);
		$file->setType(Column::TYPE_FILE);
		$file->setTitle('Contract');

		$permissionsService = $this->createMock(PermissionsService::class);
		$permissionsService->method('canReadRowsByElementId')->willReturn(true);
		$permissionsService->method('canUpdateRowsByTableId')->willReturn(true);
		$permissionsService->method('canDeleteRowsByTableId')->willReturn(true);
		$permissionsService->method('canCreateRows')->willReturn(true);
		$columnMapper = $this->createMock(ColumnMapper::class);
		$columnMapper->method('findAllByTable')->willReturn([$text, $file]);
		$columnMapper->method('findAll')->willReturn([$text, $file]);
		$columnMapper->method('find')->willReturnCallback(static fn (int $id): Column => $id === 9 ? $file : $text);
		$tableMapper = $this->createMock(TableMapper::class);
		$table = new Table();
		$table->setId(3);
		$tableMapper->method('find')->willReturn($table);

		$this->userFolder = $this->createMock(Folder::class);
		$rootFolder = $this->createMock(IRootFolder::class);
		$rootFolder->method('getUserFolder')->willReturn($this->userFolder);
		$fileBusiness = new FileBusiness($this->createMock(LoggerInterface::class), $rootFolder);
		$textBusiness = $this->createMock(SuperBusiness::class);
		$textBusiness->method('canBeParsed')->willReturn(true);
		$textBusiness->method('parseValue')->willReturnCallback(static fn ($value): string => json_encode($value));
		$columnsHelper = $this->createMock(ColumnsHelper::class);
		$columnsHelper->method('getColumnBusinessObject')->willReturnCallback(
			static fn (Column $column) => $column->getType() === Column::TYPE_FILE ? $fileBusiness : $textBusiness,
		);

		$this->row2Mapper = $this->createMock(Row2Mapper::class);
		$this->row2Mapper->method('getTableIdForRow')->willReturn(3);
		$this->row2Mapper->method('find')->willReturnCallback(fn (): Row2 => $this->storedRow());
		$this->row2Mapper->method('findStoredFileIds')->with(7)->willReturn([9 => 717]);
		$this->row2Mapper->method('update')->willReturnArgument(0);
		$this->row2Mapper->method('delete')->willReturnArgument(0);

		$dispatcher = $this->createMock(IEventDispatcher::class);
		$dispatcher->method('dispatchTyped')->willReturnCallback(function (Event $event): void {
			$this->events[] = $event;
		});

		$this->rowService = new RowService(
			$this->createMock(LoggerInterface::class),
			'writer',
			$permissionsService,
			$columnMapper,
			$this->createMock(ViewMapper::class),
			$tableMapper,
			$this->row2Mapper,
			$dispatcher,
			$columnsHelper,
			$this->createMock(ActivityManager::class),
			$this->createMock(NotificationHelper::class),
			$this->createMock(RowVisibilityService::class),
			new RowQueryResolver(),
			$this->createMock(RowObjectInputConverter::class),
			$this->createMock(TagService::class),
			$this->createMock(SearchIndexService::class),
			$this->createMock(RowLockService::class),
			$this->createMock(FormatValueValidator::class),
			new \OCA\Tables\Service\ColumnDefaults($this->createMock(\OCP\IDateTimeZone::class)), new \OCA\Tables\RowAudit\RowWriteTransaction($this->createMock(\OCP\IDBConnection::class), $this->createMock(\OCA\Tables\Listener\RowAuditListener::class)),
		);
	}

	/**
	 * Row 7 as the writer reads it: the file cell holds a file the writer may not open.
	 */
	private function storedRow(): Row2 {
		$row = new Row2();
		$row->setId(7);
		$row->setTableId(3);
		$row->setData([
			['columnId' => 1, 'value' => 'a'],
			['columnId' => 9, 'value' => ['accessible' => false]],
		]);
		$row->markAsLoaded();
		return $row;
	}

	public function testAFileCellSentBackAsNoAccessKeepsTheStoredFile(): void {
		$this->userFolder->expects($this->never())->method('getFirstNodeById');
		$this->row2Mapper->expects($this->once())->method('update')->willReturnCallback(function (Row2 $row): Row2 {
			$this->assertSame([['columnId' => 1, 'value' => 'b']], $row->getChangedCells());
			return $row;
		});

		$this->rowService->updateSet(7, null, [
			['columnId' => 1, 'value' => 'b'],
			['columnId' => 9, 'value' => ['accessible' => false]],
		], 'writer', 3);
	}

	public function testAFileOutsideTheWritersFolderIsNotFound(): void {
		$this->userFolder->method('getFirstNodeById')->with(718)->willReturn(null);
		$this->row2Mapper->expects($this->never())->method('update');

		$this->expectException(NotFoundError::class);
		$this->rowService->updateSet(7, null, [['columnId' => 9, 'value' => 718]], 'writer', 3);
	}

	public function testTheUpdateEventCarriesTheStoredNodeIdOfAFileCell(): void {
		$this->rowService->updateSet(7, null, [['columnId' => 1, 'value' => 'b']], 'writer', 3);

		$event = $this->events[0];
		$this->assertInstanceOf(RowUpdatedEvent::class, $event);
		$this->assertSame([['columnId' => 1, 'value' => 'a'], ['columnId' => 9, 'value' => 717]], $event->getRow()->previousValues);
		$this->assertSame([['columnId' => 1, 'value' => 'b'], ['columnId' => 9, 'value' => 717]], $event->getRow()->values);
		$this->assertFileCellByAliasIsNodeId($event->getRow()->dataByAlias);
	}

	public function testTheCreateEventCarriesTheStoredNodeIdOfAFileCell(): void {
		$this->row2Mapper->method('insert')->willReturnCallback(static function (Row2 $row): Row2 {
			$row->setId(7);
			$row->presentCellValue(9, ['id' => 717, 'name' => 'contract-smith.pdf', 'mimetype' => 'application/pdf']);
			return $row;
		});
		$node = $this->createMock(\OCP\Files\File::class);
		$node->method('isReadable')->willReturn(true);
		$node->method('getMimetype')->willReturn('application/pdf');
		$this->userFolder->method('getFirstNodeById')->willReturn($node);

		$this->rowService->create(3, null, [['columnId' => 1, 'value' => 'a'], ['columnId' => 9, 'value' => 717]]);

		$event = $this->events[0];
		$this->assertInstanceOf(RowAddedEvent::class, $event);
		$this->assertStringNotContainsString('contract-smith', json_encode($event->getRow()->values, JSON_THROW_ON_ERROR));
		$this->assertContains(['columnId' => 9, 'value' => 717], $event->getRow()->values);
		$this->assertStringNotContainsString('contract-smith', json_encode($event->getRow()->dataByAlias, JSON_THROW_ON_ERROR));
		$this->assertFileCellByAliasIsNodeId($event->getRow()->dataByAlias);
	}

	public function testTheDeleteEventCarriesTheStoredNodeIdOfAFileCell(): void {
		$this->rowService->delete(7, null, 'writer');

		$event = $this->events[0];
		$this->assertInstanceOf(RowDeletedEvent::class, $event);
		$this->assertSame([['columnId' => 1, 'value' => 'a'], ['columnId' => 9, 'value' => 717]], $event->getRow()->values);
		$this->assertFileCellByAliasIsNodeId($event->getRow()->dataByAlias);
	}

	/**
	 * @param array<string, array{columnId: int, value: mixed}>|null $dataByAlias
	 */
	private function assertFileCellByAliasIsNodeId(?array $dataByAlias): void {
		$fileCells = array_values(array_filter($dataByAlias ?? [], static fn (array $cell): bool => $cell['columnId'] === 9));
		$this->assertSame([['columnId' => 9, 'value' => 717]], $fileCells);
	}
}
