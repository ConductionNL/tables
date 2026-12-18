<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Model;

use OCA\Tables\Db\Column;

/**
 * What the rows are grouped by when they are aggregated: the stored values of a column.
 *
 * A row counts in the group of each of its values. A row without a value counts in the
 * group null.
 */
final class AggregateKey {
	private function __construct(
		public readonly Column $column,
	) {
	}

	public static function ofColumn(Column $column): self {
		return new self($column);
	}
}
