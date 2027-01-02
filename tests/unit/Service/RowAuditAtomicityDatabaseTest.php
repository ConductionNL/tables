<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2027 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Service;

use OCA\Tables\Activity\ActivityManager;
use OCA\Tables\Db\Column;
use OCA\Tables\Db\ColumnMapper;
use OCA\Tables\Db\Row2Mapper;
use OCA\Tables\Db\RowAuditEntry;
use OCA\Tables\Db\RowAuditEntryMapper;
use OCA\Tables\Db\RowSleeveMapper;
use OCA\Tables\Db\SearchIndexMapper;
use OCA\Tables\Db\Table;
use OCA\Tables\Db\TableMapper;
use OCA\Tables\Db\ViewMapper;
use OCA\Tables\Event\AbstractRowEvent;
use OCA\Tables\Helper\CircleHelper;
use OCA\Tables\Helper\ColumnsHelper;
use OCA\Tables\Helper\UserHelper;
use OCA\Tables\Listener\RowAuditListener;
use OCA\Tables\Notification\NotificationHelper;
use OCA\Tables\RowAudit\RowAuditScope;
use OCA\Tables\RowAudit\RowWriteTransaction;
use OCA\Tables\Service\ColumnDefaults;
use OCA\Tables\Service\FormatValueValidator;
use OCA\Tables\Service\PermissionsService;
use OCA\Tables\Service\RowLockService;
use OCA\Tables\Service\RowObjectInputConverter;
use OCA\Tables\Service\RowQueryResolver;
use OCA\Tables\Service\RowService;
use OCA\Tables\Service\RowVisibilityService;
use OCA\Tables\Service\SearchIndexService;
use OCA\Tables\Service\TagService;
use OCA\Tables\Tests\Unit\Database\DatabaseTestCase;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IDateTimeZone;
use OCP\IUserSession;
use Psr\Log\LoggerInterface;

/**
 * A row change and its audit entry are stored together or not at all, on the real database.
 */
class RowAuditAtomicityDatabaseTest extends DatabaseTestCase {
	private const USER = 'user1';

	private RowService $rowService;
	private RowWriteTransaction $rowWrites;
	private Column $column;
	private int $tableId;
	private bool $auditFails = false;
	/** @var list<RowAuditEntry> */
	private array $auditEntries = [];
	/** @var list<AbstractRowEvent> */
	private array $dispatched = [];

	protected function setUp(): void {
		parent::setUp();
		$this->tableId = $this->createTestTable(['ownership' => self::USER])['id'];
		$columnId = $this->createTestColumn($this->tableId, ['title' => 'name', 'type' => Column::TYPE_TEXT, 'subtype' => 'line'])['id'];
		$this->column = new Column();
		$this->column->setId($columnId);
		$this->column->setTableId($this->tableId);
		$this->column->setTitle('name');
		$this->column->setType(Column::TYPE_TEXT);
		$this->column->setSubtype('line');

		$logger = $this->createMock(LoggerInterface::class);
		$userHelper = $this->createMock(UserHelper::class);
		$columnsHelper = new ColumnsHelper($userHelper, $this->createMock(CircleHelper::class));
		$columnMapper = $this->createMock(ColumnMapper::class);
		$columnMapper->method('find')->willReturnCallback(
			fn (int $id): Column => $id === $this->column->getId() ? $this->column : throw new DoesNotExistException('No column ' . $id),
		);
		$columnMapper->method('findAll')->willReturn([$this->column]);
		$columnMapper->method('findAllByTable')->willReturn([$this->column]);
		$viewMapper = $this->createMock(ViewMapper::class);
		$permissions = $this->createMock(PermissionsService::class);
		foreach (['canCreateRows', 'canReadRowsByElementId', 'canUpdateRowsByTableId', 'canDeleteRowsByTableId', 'canUpdateRows', 'canUpdateRowsByViewId'] as $method) {
			if (method_exists(PermissionsService::class, $method)) {
				$permissions->method($method)->willReturn(true);
			}
		}
		$row2Mapper = new Row2Mapper(self::USER, $this->connectionAdapter, $logger, $userHelper, new RowSleeveMapper($this->connectionAdapter, $logger), $columnsHelper, $columnMapper, $viewMapper, $permissions, new SearchIndexMapper($this->connectionAdapter));
		$tableMapper = $this->createMock(TableMapper::class);
		$tableMapper->method('find')->willReturnCallback(function (int $id): Table {
			$table = new Table();
			$table->setId($id);
			$table->setOwnership(self::USER);
			return $table;
		});

		$auditMapper = $this->createMock(RowAuditEntryMapper::class);
		$auditMapper->method('insert')->willReturnCallback(function (RowAuditEntry $entry): RowAuditEntry {
			if ($this->auditFails) {
				throw new \OCP\DB\Exception('The audit entry could not be stored.');
			}
			$this->auditEntries[] = $entry;
			return $entry;
		});
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getDateTime')->willReturn(new \DateTime('2027-01-02T10:00:00+00:00'));
		$auditListener = new RowAuditListener($auditMapper, $this->createMock(IUserSession::class), $time, new RowAuditScope());
		$dispatcher = $this->createMock(IEventDispatcher::class);
		$dispatcher->method('dispatchTyped')->willReturnCallback(function (Event $event): void {
			if ($event instanceof AbstractRowEvent) {
				$this->dispatched[] = $event;
			}
		});

		$timeZone = $this->createMock(IDateTimeZone::class);
		$timeZone->method('getTimeZone')->willReturn(new \DateTimeZone('UTC'));
		$this->rowService = new RowService(
			$logger,
			self::USER,
			$permissions,
			$columnMapper,
			$viewMapper,
			$tableMapper,
			$row2Mapper,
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
			new ColumnDefaults($timeZone),
			$this->rowWrites = new RowWriteTransaction($this->connectionAdapter, $auditListener),
		);
	}

	protected function tearDown(): void {
		$qb = $this->connection->getQueryBuilder();
		$qb->delete('tables_row_cells_text')
			->where($qb->expr()->eq('column_id', $qb->createNamedParameter($this->column->getId(), IQueryBuilder::PARAM_INT)))
			->executeStatement();
		foreach (['tables_row_sleeves' => 'table_id', 'tables_columns' => 'table_id', 'tables_tables' => 'id'] as $table => $tableIdColumn) {
			$qb = $this->connection->getQueryBuilder();
			$qb->delete($table)
				->where($qb->expr()->eq($tableIdColumn, $qb->createNamedParameter($this->tableId, IQueryBuilder::PARAM_INT)))
				->executeStatement();
		}
		parent::tearDown();
	}

	private function rowCount(): int {
		$qb = $this->connection->getQueryBuilder();
		$qb->select($qb->func()->count('*', 'n'))
			->from('tables_row_sleeves')
			->where($qb->expr()->eq('table_id', $qb->createNamedParameter($this->tableId, IQueryBuilder::PARAM_INT)));
		return (int)$qb->executeQuery()->fetchOne();
	}

	private function storedName(int $rowId): ?string {
		$qb = $this->connection->getQueryBuilder();
		$qb->select('value')
			->from('tables_row_cells_text')
			->where($qb->expr()->eq('row_id', $qb->createNamedParameter($rowId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('column_id', $qb->createNamedParameter($this->column->getId(), IQueryBuilder::PARAM_INT)));
		$value = $qb->executeQuery()->fetchOne();
		return $value === false ? null : (string)$value;
	}

	private function createRow(string $name): int {
		return $this->rowService->create($this->tableId, null, [['columnId' => $this->column->getId(), 'value' => $name]], self::USER)->getId();
	}

	public function testACreateAndItsAuditEntryAreStoredTogether(): void {
		$rowId = $this->createRow('Jane');

		$this->assertSame(1, $this->rowCount());
		$this->assertSame('Jane', $this->storedName($rowId));
		$this->assertCount(1, $this->auditEntries);
		$this->assertCount(1, $this->dispatched);
	}

	public function testACreateIsNotStoredWhenItsAuditEntryFails(): void {
		$this->auditFails = true;

		try {
			$this->createRow('Jane');
			$this->fail('A create whose audit entry fails must fail.');
		} catch (\Throwable) {
		}

		$this->assertSame(0, $this->rowCount());
		$this->assertSame([], $this->dispatched, 'No listener hears of a create that was rolled back.');
	}

	public function testAnUpdateIsNotStoredWhenItsAuditEntryFails(): void {
		$rowId = $this->createRow('Jane');
		$this->dispatched = [];
		$this->auditFails = true;

		try {
			$this->rowService->updateSet($rowId, null, [['columnId' => $this->column->getId(), 'value' => 'John']], self::USER, $this->tableId);
			$this->fail('An update whose audit entry fails must fail.');
		} catch (\Throwable) {
		}

		$this->assertSame('Jane', $this->storedName($rowId));
		$this->assertSame([], $this->dispatched, 'No listener hears of an update that was rolled back.');
	}

	public function testADeleteIsNotStoredWhenItsAuditEntryFails(): void {
		$rowId = $this->createRow('Jane');
		$this->dispatched = [];
		$this->auditFails = true;

		try {
			$this->rowService->delete($rowId, null, self::USER, $this->tableId);
			$this->fail('A delete whose audit entry fails must fail.');
		} catch (\Throwable) {
		}

		$this->assertSame(1, $this->rowCount());
		$this->assertSame('Jane', $this->storedName($rowId));
		$this->assertSame([], $this->dispatched, 'No listener hears of a delete that was rolled back.');
	}

	public function testInsideAnOpenTransactionTheCreateIsAnnouncedAfterItsCommit(): void {
		$this->connectionAdapter->beginTransaction();
		$this->createRow('Jane');
		$this->assertSame([], $this->dispatched);
		$this->connectionAdapter->commit();
		$this->rowWrites->flush();

		$this->assertSame(1, $this->rowCount());
		$this->assertCount(1, $this->dispatched);
	}

	public function testACreateInsideATransactionThatIsRolledBackIsNeverAnnounced(): void {
		$this->connectionAdapter->beginTransaction();
		$this->createRow('Jane');
		$this->connectionAdapter->rollBack();
		$this->rowWrites->discard();
		$this->rowWrites->flush();

		$this->assertSame(0, $this->rowCount());
		$this->assertSame([], $this->dispatched);
	}
}
