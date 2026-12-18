<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Model;

use InvalidArgumentException;

/**
 * The relation columns whose targets are returned in place of their row id, by their name in
 * the object shape, validated but not yet resolved against the columns of a table or view.
 */
final class RowExtension {
	/**
	 * @param list<string> $fields
	 */
	public function __construct(
		public readonly array $fields = [],
	) {
	}

	public function isEmpty(): bool {
		return $this->fields === [];
	}

	/**
	 * Accepts a comma separated list of names; a name given twice is extended once.
	 *
	 * @throws InvalidArgumentException
	 */
	public static function createFromRequest(?string $extend): self {
		if ($extend === null) {
			return new self();
		}
		$fields = array_map(trim(...), explode(',', $extend));
		if (in_array('', $fields, true)) {
			throw new InvalidArgumentException('extend contains an empty entry.');
		}
		return new self(array_values(array_unique($fields)));
	}
}
