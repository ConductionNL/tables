<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Helper;

/**
 * The rule for a UID that a cell keeps to point at an item elsewhere, such as a calendar
 * item (RFC 5545) or a contact (RFC 6350). Both make a UID free text or a URI.
 */
final class UidHelper {
	public const MAX_LENGTH = 255;

	/**
	 * Whether a value can be a UID: a non-empty string of at most MAX_LENGTH bytes.
	 * Whitespace and angle brackets are allowed; the value is escaped wherever it is shown.
	 */
	public static function isWellFormed(mixed $uid): bool {
		return is_string($uid)
			&& $uid !== ''
			&& strlen($uid) <= self::MAX_LENGTH;
	}

	/**
	 * The UID a cell value names: the value itself, or the `uid` of an item as a cell reads
	 * it (`{uid, available, ...}`), so a cell can be written back as it reads.
	 */
	public static function of(mixed $value): mixed {
		return is_array($value) && is_string($value['uid'] ?? null) ? $value['uid'] : $value;
	}
}
