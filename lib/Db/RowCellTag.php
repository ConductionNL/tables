<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Db;

/**
 * One system tag of a tag cell.
 *
 * @template-extends RowCellSuper<RowCellTag>
 */
class RowCellTag extends RowCellSuper {
	protected ?int $value = null;

	public function __construct() {
		parent::__construct();
		$this->addType('value', 'integer');
	}

	/**
	 * The tag ids of a cell value: a list of ids or of tags as cells read them, or such a list as JSON.
	 *
	 * @return list<int>|null null when the value is not a list of tag ids
	 */
	public static function idsOf(mixed $value): ?array {
		if ($value === null || $value === '') {
			return [];
		}
		if (is_string($value)) {
			$value = json_decode($value, true);
		}
		if (!is_array($value) || !array_is_list($value)) {
			return null;
		}
		$tagIds = [];
		foreach ($value as $tagId) {
			if (is_array($tagId) && array_key_exists('id', $tagId)) {
				$tagId = $tagId['id'];
			}
			if (is_string($tagId) && ctype_digit($tagId)) {
				$tagId = (int)$tagId;
			}
			if (!is_int($tagId) || $tagId <= 0) {
				return null;
			}
			$tagIds[] = $tagId;
		}
		return array_values(array_unique($tagIds));
	}

	public function jsonSerialize(): array {
		return parent::jsonSerializePreparation($this->value);
	}
}
