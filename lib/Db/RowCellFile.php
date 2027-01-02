<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Db;

/**
 * The cell of a file column: the id of a node in Files.
 *
 * @template-extends RowCellSuper<RowCellFile>
 */
class RowCellFile extends RowCellSuper {
	protected ?int $value = null;

	public function __construct() {
		parent::__construct();
		$this->addType('value', 'integer');
	}

	/**
	 * How a file cell reads for a user who may not open its file, or whose file is gone: it
	 * says the cell holds a file without giving away its name or id.
	 */
	public const NO_ACCESS = ['accessible' => false];

	/**
	 * Whether a cell value is the one a file the user may not open reads as.
	 */
	public static function isNoAccess(mixed $value): bool {
		return is_array($value) && ($value['accessible'] ?? null) === false && !array_key_exists('id', $value);
	}

	/**
	 * The node id of a cell value: an id, a numeric string, or a file as cells read it.
	 *
	 * @return int|false|null null for an empty value, false when the value is not a node id
	 */
	public static function idOf(mixed $value): int|false|null {
		if ($value === null || $value === '') {
			return null;
		}
		if (is_array($value) && array_key_exists('id', $value)) {
			$value = $value['id'];
		}
		if (is_string($value) && ctype_digit($value)) {
			$value = (int)$value;
		}
		if (!is_int($value) || $value <= 0) {
			return false;
		}
		return $value;
	}

	public function jsonSerialize(): array {
		return parent::jsonSerializePreparation($this->value);
	}
}
