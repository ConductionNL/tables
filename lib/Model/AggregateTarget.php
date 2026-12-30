<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Model;

use OCA\Tables\Db\Column;

/**
 * The rows of a table or view that an aggregation runs over: the table, the columns the
 * user sees, and the filter and search of the rows listing for the same view, filter and
 * search, for the user who reads them.
 */
final class AggregateTarget {
	/**
	 * @param array<int, Column> $columns the columns the user sees, by id
	 * @param array $filter OR groups of filters, as Row2Mapper takes them
	 * @param string $filterUserId the user the filter is resolved for
	 * @param string $userId the user who reads the aggregates
	 * @param RowSearch|null $search the search the rows have to match as well as the filter, as Row2Mapper takes it
	 */
	public function __construct(
		public readonly int $tableId,
		public readonly array $columns,
		public readonly array $filter,
		public readonly string $filterUserId,
		public readonly bool $matchesNothing,
		public readonly string $userId,
		public readonly ?RowSearch $search = null,
	) {
	}

	/**
	 * @throws \InvalidArgumentException for a column the user does not see
	 */
	public function column(int $columnId): Column {
		return $this->columns[$columnId] ?? throw new \InvalidArgumentException('The column ' . $columnId . ' is not shown here.');
	}
}
