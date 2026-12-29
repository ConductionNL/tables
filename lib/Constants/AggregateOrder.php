<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Constants;

/**
 * The order of the groups of an aggregation: by the number of rows, ties broken by value,
 * or by value. The group without a value comes last either way.
 */
enum AggregateOrder: string {
	case COUNT_DESC = 'COUNT_DESC';
	case COUNT_ASC = 'COUNT_ASC';
	case VALUE_ASC = 'VALUE_ASC';
	case VALUE_DESC = 'VALUE_DESC';

	public function isByCount(): bool {
		return $this === self::COUNT_DESC || $this === self::COUNT_ASC;
	}

	public function isDescending(): bool {
		return $this === self::COUNT_DESC || $this === self::VALUE_DESC;
	}
}
