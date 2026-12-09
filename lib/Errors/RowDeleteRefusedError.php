<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Errors;

/**
 * A row delete that was refused as a whole because of the delete behaviour of a relation:
 * a link that restricts it, a cascade into rows the user may not delete, or a cascade that
 * goes too deep or reaches too many rows. The message is translated and meant for the user.
 */
class RowDeleteRefusedError extends \Exception {
	public const REASON_RESTRICTED = 'restricted';
	public const REASON_NO_PERMISSION = 'no-permission';
	public const REASON_TOO_DEEP = 'too-deep';
	public const REASON_TOO_MANY = 'too-many';

	/**
	 * @param self::REASON_* $reason
	 */
	public function __construct(
		public readonly string $reason,
		string $message,
	) {
		parent::__construct($message);
	}

	public function isPermissionRefusal(): bool {
		return $this->reason === self::REASON_NO_PERMISSION;
	}
}
