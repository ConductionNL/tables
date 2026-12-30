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
 *
 * @template-implements IEventListener<Event>
 */
final class RowAuditListener implements IEventListener {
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
			return;
		}

		$action = match (true) {
			$event instanceof RowAddedEvent => RowAuditEntry::ACTION_CREATE,
			$event instanceof RowUpdatedEvent => RowAuditEntry::ACTION_UPDATE,
			$event instanceof RowDeletedEvent => RowAuditEntry::ACTION_DELETE,
			default => null,
		};
		if ($action === null || !($event instanceof AbstractRowEvent)) {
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
