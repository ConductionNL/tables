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
 * An advisory edit lock on one row, held by one user until it expires.
 *
 * @method int getRowId()
 * @method void setRowId(int $rowId)
 * @method int getTableId()
 * @method void setTableId(int $tableId)
 * @method string getUserId()
 * @method void setUserId(string $userId)
 * @method \DateTime getExpiresAt()
 * @method void setExpiresAt(\DateTime $expiresAt)
 *
 * @psalm-import-type TablesRowLock from ResponseDefinitions
 */
class RowLock extends Entity implements JsonSerializable {
	protected ?int $rowId = null;
	protected ?int $tableId = null;
	protected ?string $userId = null;
	protected ?\DateTime $expiresAt = null;

	public function __construct() {
		$this->addType('rowId', Types::BIGINT);
		$this->addType('tableId', Types::BIGINT);
		$this->addType('expiresAt', Types::DATETIME);
	}

	public function isExpiredAt(\DateTimeInterface $now): bool {
		return $this->expiresAt === null || $this->expiresAt <= $now;
	}

	/**
	 * @return TablesRowLock
	 */
	public function jsonSerialize(): array {
		return [
			'rowId' => (int)$this->rowId,
			'userId' => (string)$this->userId,
			'expiresAt' => ($this->expiresAt ?? new \DateTime('@0'))->format(\DateTimeInterface::ATOM),
		];
	}
}
