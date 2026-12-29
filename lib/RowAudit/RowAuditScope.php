<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\RowAudit;

/**
 * Tells the audit listener that rows are written by a bulk import, whose entries are
 * kept without the cell values so that an import of many rows stays cheap.
 */
class RowAuditScope {
	private int $imports = 0;

	/**
	 * Runs the callback as a bulk import and returns its result.
	 *
	 * @template T
	 * @param callable(): T $callback
	 * @return T
	 */
	public function asImport(callable $callback): mixed {
		$this->imports++;
		try {
			return $callback();
		} finally {
			$this->imports--;
		}
	}

	public function isImport(): bool {
		return $this->imports > 0;
	}
}
