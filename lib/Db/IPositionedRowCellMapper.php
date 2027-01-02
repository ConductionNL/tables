<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Db;

use OCP\DB\Exception;

/**
 * A mapper of a cell table that also holds the elements of array cells.
 */
interface IPositionedRowCellMapper {
	/**
	 * @param Column $elementColumn the array column as it describes one element
	 * @param list<mixed> $elements
	 * @throws Exception
	 */
	public function insertElements(Column $elementColumn, int $rowId, array $elements, string $lastEditAt, string $lastEditBy): void;
}
