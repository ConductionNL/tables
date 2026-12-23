<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Model;

/**
 * The search of a rows listing, which a row has to match as well as the filter.
 *
 * Through the search index, a row matches when every token is in one of the columns. When the
 * tokens leave out words of the search, a row also has to hold the whole search as a phrase in a
 * text cell or selection label (one of the phrase filters), or have every token in one of its
 * user and group cells, whose display names only the index knows.
 *
 * Without the search index there are no tokens: a row has to match one of the phrase filters,
 * the search as written in each searchable column.
 *
 * @psalm-import-type ResolvedFilter from \OCA\Tables\Service\RowQueryResolver
 */
final class RowSearch {
	/**
	 * @param list<string> $tokens empty for a search without the index
	 * @param list<int> $columnIds the columns the tokens are looked up in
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

	/**
	 * @param non-empty-list<ResolvedFilter> $filters
	 */
	public static function withoutIndex(array $filters): self {
		return new self([], [], $filters);
	}
}
