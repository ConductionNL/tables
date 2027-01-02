<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Link;

use OCA\Tables\Db\Row2;

/**
 * The text a row is named by: its first non-empty text value, in the order
 * of its cells, without markup and at most 120 characters.
 */
class RowTitle {
	public const MAX_LENGTH = 120;

	public static function of(Row2 $row): ?string {
		foreach ($row->getData() ?? [] as $cell) {
			$value = $cell['value'] ?? null;
			if (is_string($value) && trim(strip_tags($value)) !== '') {
				$text = trim(strip_tags($value));
				return mb_strlen($text) > self::MAX_LENGTH ? mb_substr($text, 0, self::MAX_LENGTH - 1) . '…' : $text;
			}
		}
		return null;
	}
}
