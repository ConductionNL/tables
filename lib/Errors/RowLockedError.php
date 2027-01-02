<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Errors;

use OCA\Tables\Db\RowLock;

/**
 * A row is locked by another user.
 */
class RowLockedError extends \Exception {
	public function __construct(
		public readonly RowLock $lock,
	) {
		parent::__construct('The row is locked by ' . $lock->getUserId() . '.');
	}
}
