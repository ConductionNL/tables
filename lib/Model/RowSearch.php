<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Model;

/**
 * A search through the search index: a row matches when every token is in one of the columns.
 *
 * When the tokens leave out words of the search, a row also has to hold the whole search as a
 * phrase in a text cell or selection label (one of the phrase filters), or have every token in
 * one of its user and group cells, whose display names only the index knows.
 *
 * @psalm-import-type ResolvedFilter from \OCA\Tables\Service\RowQueryResolver
 */
final class RowSearch {
	/**
	 * @param non-empty-list<string> $tokens
	 * @param non-empty-list<int> $columnIds
	 * @param list<ResolvedFilter>|null $phraseFilters null when the tokens cover the whole search
	 * @param list<int> $phraseExemptColumnIds the user and group columns, found by tokens alone
	 */
	public function __construct(
		public readonly array $tokens,
		public readonly array $columnIds,
		public readonly ?array $phraseFilters = null,
		public readonly array $phraseExemptColumnIds = [],
	) {
	}
}
