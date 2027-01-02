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

	/**
	 * A value given as a JSON value rather than as JSON text is stored as its JSON text, and an
	 * empty text as null.
	 */
	public function applyDataToEntity(Column $column, RowCellSuper $cell, $data): void {
		if (is_string($data) && trim($data) === '') {
			$data = null;
		}
		$cell->setValue(is_string($data) || $data === null ? $data : json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
	}
}
