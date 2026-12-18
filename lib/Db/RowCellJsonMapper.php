<?php

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Db;

use OCP\IDBConnection;

/**
 * Json cells are stored as text in the text cell table, never in a database
 * JSON column, and are never filtered, sorted or searched.
 */
class RowCellJsonMapper extends RowCellTextMapper {

	public function __construct(IDBConnection $db) {
		parent::__construct($db);
		$this->entityClass = RowCellJson::class;
	}
}
