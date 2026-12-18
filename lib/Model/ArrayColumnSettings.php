<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Model;

use InvalidArgumentException;
use OCA\Tables\Db\Column;

/**
 * What an array column holds: the type of its elements, as its subtype, and how many
 * elements a cell can hold, as the custom setting arrayMaxItems.
 */
final class ArrayColumnSettings {
	private function __construct(
		public readonly string $elementType,
		public readonly int $maxItems,
	) {
	}

	/**
	 * @param array<array-key, mixed> $customSettings
	 * @throws InvalidArgumentException
	 */
	public static function createFromInput(?string $subtype, array $customSettings): self {
		if ($subtype === null || !isset(Column::ARRAY_ELEMENT_TYPES[$subtype])) {
			throw new InvalidArgumentException(sprintf(
				'The subtype of an array column is the type of its elements, one of %s.',
				implode(', ', array_keys(Column::ARRAY_ELEMENT_TYPES)),
			));
		}
		$maxItems = $customSettings[Column::ARRAY_MAX_ITEMS] ?? Column::ARRAY_DEFAULT_MAX_ITEMS;
		if (!is_int($maxItems) || $maxItems < 1 || $maxItems > Column::ARRAY_MAX_ITEMS_LIMIT) {
			throw new InvalidArgumentException(sprintf(
				'%s must be a whole number from 1 to %d.',
				Column::ARRAY_MAX_ITEMS,
				Column::ARRAY_MAX_ITEMS_LIMIT,
			));
		}
		return new self($subtype, $maxItems);
	}
}
