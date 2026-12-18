<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Errors;

use OCA\Tables\ResponseDefinitions;

/**
 * An import into a table that would remove columns the caller did not confirm, or change installed
 * formats without a choice to keep or replace each of them.
 *
 * @psalm-import-type TablesFormatPackItem from ResponseDefinitions
 */
class SchemaImportConflictError extends \Exception {
	/**
	 * @param list<TablesFormatPackItem> $conflicts formats that would change and have no resolution
	 * @param list<string> $removeColumns technical names of the columns the import would remove
	 * @param bool $removalConfirmed whether the caller confirmed exactly those columns
	 */
	public function __construct(
		public readonly array $conflicts,
		public readonly array $removeColumns,
		public readonly bool $removalConfirmed,
	) {
		parent::__construct('The import into the table needs a confirmation: '
			. ($removalConfirmed ? '' : 'it removes ' . implode(', ', $removeColumns) . '. ')
			. ($conflicts === [] ? '' : 'it changes installed formats: ' . implode(', ', array_column($conflicts, 'technicalName')) . '.'));
	}
}
