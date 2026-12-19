<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Db;

use JsonSerializable;
use OCA\Tables\ResponseDefinitions;
use OCP\AppFramework\Db\Entity;
use OCP\DB\Types;

/**
 * One change to one row: who, when, and the changed cells with old and new value.
 *
 * @method int getTableId()
 * @method void setTableId(int $tableId)
 * @method int getRowId()
 * @method void setRowId(int $rowId)
 * @method string getAction()
 * @method void setAction(string $action)
 * @method string|null getUserId()
 * @method void setUserId(?string $userId)
 * @method \DateTime getCreatedAt()
 * @method void setCreatedAt(\DateTime $createdAt)
 * @method string|null getChanges()
 * @method void setChanges(?string $changes)
 *
 * @psalm-import-type TablesRowAuditEntry from ResponseDefinitions
 * @psalm-import-type TablesRowAuditChange from ResponseDefinitions
 */
class RowAuditEntry extends Entity implements JsonSerializable {
	public const ACTION_CREATE = 'create';
	public const ACTION_UPDATE = 'update';
	public const ACTION_DELETE = 'delete';

	protected ?int $tableId = null;
	protected ?int $rowId = null;
	protected ?string $action = null;
	protected ?string $userId = null;
	protected ?\DateTime $createdAt = null;
	protected ?string $changes = null;

	public function __construct() {
		$this->addType('tableId', Types::BIGINT);
		$this->addType('rowId', Types::BIGINT);
		$this->addType('createdAt', Types::DATETIME);
	}

	/**
	 * @return list<TablesRowAuditChange>
	 */
	public function getChangeList(): array {
		$decoded = json_decode($this->changes ?? '[]', true);
		return is_array($decoded) ? array_values($decoded) : [];
	}

	/**
	 * @return TablesRowAuditEntry
	 */
	public function jsonSerialize(): array {
		/** @var 'create'|'update'|'delete' $action */
		$action = (string)$this->action;
		return [
			'id' => $this->id,
			'tableId' => (int)$this->tableId,
			'rowId' => (int)$this->rowId,
			'action' => $action,
			'userId' => $this->userId,
			'createdAt' => ($this->createdAt ?? new \DateTime('@0'))->format(\DateTimeInterface::ATOM),
			'changes' => $this->getChangeList(),
		];
	}
}
