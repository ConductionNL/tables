<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Listener;

use OCA\Tables\Db\RowAuditEntry;
use OCA\Tables\Db\RowAuditEntryMapper;
use OCA\Tables\Event\AbstractRowEvent;
use OCA\Tables\Event\RowAddedEvent;
use OCA\Tables\Event\RowDeletedEvent;
use OCA\Tables\Event\RowUpdatedEvent;
use OCA\Tables\Event\TableDeletedEvent;
use OCA\Tables\RowAudit\CellChanges;
use OCA\Tables\RowAudit\RowAuditScope;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\IUserSession;

/**
 * Keeps the audit trail of rows: one entry per create, update and delete,
 * and removes the entries of a deleted table. A delete entry holds the values
 * the row had. A row created by a bulk import gets an entry without its values.
 * Row entries are recorded by RowWriteTransaction in the transaction of the row
 * write, so a row change and its entry are stored together or not at all.
 *
 * @template-implements IEventListener<Event>
 */
class RowAuditListener implements IEventListener {
	public function __construct(
		private readonly RowAuditEntryMapper $mapper,
		private readonly IUserSession $userSession,
		private readonly ITimeFactory $timeFactory,
		private readonly RowAuditScope $scope,
	) {
	}

	public function handle(Event $event): void {
		if ($event instanceof TableDeletedEvent) {
			$this->mapper->deleteForTable($event->getTable()->getId());
		}
	}

	/**
	 * Stores the audit entry of a row change.
	 *
	 * @throws \OCP\DB\Exception when the entry cannot be stored
	 * @throws \JsonException when the changed values cannot be encoded
	 */
	public function record(AbstractRowEvent $event): void {
		$action = match (true) {
			$event instanceof RowAddedEvent => RowAuditEntry::ACTION_CREATE,
			$event instanceof RowUpdatedEvent => RowAuditEntry::ACTION_UPDATE,
			$event instanceof RowDeletedEvent => RowAuditEntry::ACTION_DELETE,
			default => null,
		};
		if ($action === null) {
			return;
		}

		if ($action === RowAuditEntry::ACTION_UPDATE && $this->scope->isCreation()) {
			$action = RowAuditEntry::ACTION_CREATE;
		}

		$row = $event->getRow();
		$changes = match ($action) {
			RowAuditEntry::ACTION_CREATE => $this->scope->isImport() ? [] : CellChanges::between(null, $row->values),
			RowAuditEntry::ACTION_UPDATE => CellChanges::between($row->previousValues, $row->values),
			RowAuditEntry::ACTION_DELETE => CellChanges::between($row->values, null),
		};
		if ($action === RowAuditEntry::ACTION_UPDATE && $changes === []) {
			return;
		}

		$entry = new RowAuditEntry();
		$entry->setTableId($row->tableId);
		$entry->setRowId($row->rowId);
		$entry->setAction($action);
		$entry->setUserId($this->userSession->getUser()?->getUID());
		$entry->setCreatedAt($this->timeFactory->getDateTime());
		$entry->setChanges(json_encode($changes, JSON_THROW_ON_ERROR));
		$this->mapper->insert($entry);
	}
}
