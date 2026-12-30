<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace unit\Listener;

use DateTime;
use OCA\Tables\Db\Row2;
use OCA\Tables\Db\RowAuditEntry;
use OCA\Tables\Db\RowAuditEntryMapper;
use OCA\Tables\Db\Table;
use OCA\Tables\Event\RowAddedEvent;
use OCA\Tables\Event\RowDeletedEvent;
use OCA\Tables\Event\RowUpdatedEvent;
use OCA\Tables\Event\TableDeletedEvent;
use OCA\Tables\Listener\RowAuditListener;
use OCA\Tables\RowAudit\RowAuditScope;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\EventDispatcher\Event;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

final class RowAuditListenerTest extends TestCase {
	private RowAuditEntryMapper&MockObject $mapper;
	private RowAuditListener $listener;
	private RowAuditScope $scope;
	/** @var list<RowAuditEntry> */
	private array $inserted = [];

	protected function setUp(): void {
		$this->mapper = $this->createMock(RowAuditEntryMapper::class);
		$this->mapper->method('insert')->willReturnCallback(function (RowAuditEntry $entry): RowAuditEntry {
			$this->inserted[] = $entry;
			return $entry;
		});
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('alice');
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($user);
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getDateTime')->willReturn(new DateTime('2026-12-18T10:00:00+00:00'));
		$this->scope = new RowAuditScope();
		$this->listener = new RowAuditListener($this->mapper, $session, $time, $this->scope);
	}

	private function row(array $data): Row2 {
		$row = new Row2();
		$row->setId(7);
		$row->setTableId(3);
		foreach ($data as $cell) {
			$row->insertOrUpdateCell($cell);
		}
		return $row;
	}

	public function testACreateDuringAnImportWritesOneEntryWithoutValues(): void {
		$row = $this->row([['columnId' => 1, 'value' => 'Jane']]);

		$this->scope->asImport(fn () => $this->listener->handle(new RowAddedEvent($row)));

		$this->assertCount(1, $this->inserted);
		$this->assertSame(RowAuditEntry::ACTION_CREATE, $this->inserted[0]->getAction());
		$this->assertSame([], $this->inserted[0]->getChangeList());
		$this->assertFalse($this->scope->isImport());
	}

	public function testACreateWritesOneEntryWithTheNewValues(): void {
		$this->listener->handle(new RowAddedEvent($this->row([['columnId' => 1, 'value' => 'a']])));

		$this->assertCount(1, $this->inserted);
		$entry = $this->inserted[0];
		$this->assertSame(RowAuditEntry::ACTION_CREATE, $entry->getAction());
		$this->assertSame(3, $entry->getTableId());
		$this->assertSame(7, $entry->getRowId());
		$this->assertSame('alice', $entry->getUserId());
		$this->assertSame([['columnId' => 1, 'old' => null, 'new' => 'a']], $entry->getChangeList());
	}

	public function testAnUpdateWritesTheChangedCellsWithOldAndNewValue(): void {
		$event = new RowUpdatedEvent(
			$this->row([['columnId' => 1, 'value' => 'b'], ['columnId' => 2, 'value' => 'same']]),
			[['columnId' => 1, 'value' => 'a'], ['columnId' => 2, 'value' => 'same']],
		);

		$this->listener->handle($event);

		$this->assertCount(1, $this->inserted);
		$this->assertSame(RowAuditEntry::ACTION_UPDATE, $this->inserted[0]->getAction());
		$this->assertSame([['columnId' => 1, 'old' => 'a', 'new' => 'b']], $this->inserted[0]->getChangeList());
	}

	public function testAnUpdateThatChangesNothingWritesNoEntry(): void {
		$cells = [['columnId' => 1, 'value' => 'a']];

		$this->listener->handle(new RowUpdatedEvent($this->row($cells), $cells));

		$this->assertSame([], $this->inserted);
	}

	public function testADeleteWritesAnEntryWithTheOldValues(): void {
		$cells = [['columnId' => 1, 'value' => 'a'], ['columnId' => 2, 'value' => 5]];

		$this->listener->handle(new RowDeletedEvent($this->row($cells), $cells));

		$this->assertCount(1, $this->inserted);
		$this->assertSame(RowAuditEntry::ACTION_DELETE, $this->inserted[0]->getAction());
		$this->assertSame([
			['columnId' => 1, 'old' => 'a', 'new' => null],
			['columnId' => 2, 'old' => 5, 'new' => null],
		], $this->inserted[0]->getChangeList());
	}

	public function testTheFirstValuesOfARowInsertedEmptyAreItsCreateEntry(): void {
		$event = new RowUpdatedEvent($this->row([['columnId' => 1, 'value' => 'Jane']]), []);

		$this->scope->asCreation(fn () => $this->listener->handle($event));

		$this->assertCount(1, $this->inserted);
		$this->assertSame(RowAuditEntry::ACTION_CREATE, $this->inserted[0]->getAction());
		$this->assertSame([['columnId' => 1, 'old' => null, 'new' => 'Jane']], $this->inserted[0]->getChangeList());
		$this->assertFalse($this->scope->isCreation());
	}

	public function testADeletedTableTakesItsEntriesWithIt(): void {
		$table = new Table();
		$table->setId(3);
		$this->mapper->expects($this->once())->method('deleteForTable')->with(3);

		$this->listener->handle(new TableDeletedEvent($table));

		$this->assertSame([], $this->inserted);
	}

	public function testOtherEventsAreIgnored(): void {
		$this->mapper->expects($this->never())->method('deleteForTable');

		$this->listener->handle(new Event());

		$this->assertSame([], $this->inserted);
	}
}
