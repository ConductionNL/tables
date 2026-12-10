<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Model;

use OCA\Tables\Db\Column;

/**
 * What the rows are grouped by when they are aggregated: the stored values of a column, or
 * the time of a meta field, optionally cut to their first characters, as a timeseries
 * groups a date and time by its day or hour.
 *
 * A row counts in the group of each of its values. A row without a value counts in the
 * group null, unless only rows with a value in the range from (inclusive) to (exclusive)
 * are wanted. from and to are written as the column stores its values, and in UTC for a
 * meta field.
 */
final class AggregateKey {
	private function __construct(
		public readonly ?Column $column,
		public readonly ?int $metaColumnId,
		public readonly ?int $prefixLength,
		public readonly bool $onlyWithValue,
		public readonly ?string $from,
		public readonly ?string $to,
	) {
	}

	public static function ofColumn(Column $column): self {
		return new self($column, null, null, false, null, null);
	}

	/**
	 * The first characters of the stored dates and times of a column, of the rows with a
	 * value in the range.
	 */
	public static function ofColumnPrefix(Column $column, int $prefixLength, ?string $from, ?string $to): self {
		return new self($column, null, $prefixLength, true, $from, $to);
	}

	/**
	 * The first characters of a meta time (createdAt or updatedAt) as YYYY-MM-DD HH:MM:SS
	 * in UTC, of the rows in the range.
	 */
	public static function ofMetaPrefix(int $metaColumnId, int $prefixLength, ?string $from, ?string $to): self {
		return new self(null, $metaColumnId, $prefixLength, true, $from, $to);
	}
}
