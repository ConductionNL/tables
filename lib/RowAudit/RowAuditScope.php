<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\RowAudit;

/**
 * Tells the audit listener how rows are written: by a bulk import, whose entries are
 * kept without the cell values so that an import of many rows stays cheap, or as the
 * first values of rows that were inserted without them, whose update is their creation.
 */
class RowAuditScope {
	private int $imports = 0;
	private int $creations = 0;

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

	/**
	 * Runs the callback as the creation of rows: an update of a row in it is recorded as its create
	 * entry. Use it for rows that are inserted empty and get their first values by an update.
	 *
	 * @template T
	 * @param callable(): T $callback
	 * @return T
	 */
	public function asCreation(callable $callback): mixed {
		$this->creations++;
		try {
			return $callback();
		} finally {
			$this->creations--;
		}
	}

	public function isCreation(): bool {
		return $this->creations > 0;
	}
}
