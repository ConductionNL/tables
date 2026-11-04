<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Model;

/**
 * A search through the search index: a row matches when every token is in one of the columns.
 */
final class RowSearch {
	/**
	 * @param non-empty-list<string> $tokens
	 * @param non-empty-list<int> $columnIds
	 */
	public function __construct(
		public readonly array $tokens,
		public readonly array $columnIds,
	) {
	}
}
