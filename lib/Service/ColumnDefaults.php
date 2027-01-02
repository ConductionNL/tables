<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Service;

use DateTimeImmutable;
use OCA\Tables\Db\Column;
use OCA\Tables\Model\RowDataInput;
use OCP\IDateTimeZone;

/**
 * The default a column gives a new row that leaves it out, in the shape a row create takes.
 * Dynamic defaults are resolved for the acting user: "now" and "today" in the user's time
 * zone, and a user or group default entry with the id "@me" as that user.
 */
class ColumnDefaults {
	public const ME = '@me';

	public function __construct(
		private readonly IDateTimeZone $dateTimeZone,
	) {
	}

	/**
	 * The cells given, plus the default of every column that has one and is not given.
	 * A column given with an empty value keeps it.
	 *
	 * @param Column[] $columns
	 * @param list<int>|null $givenColumnIds the columns the request named, when that is more
	 *                                       than the cells it kept
	 */
	public function fill(RowDataInput $data, array $columns, ?string $userId, ?array $givenColumnIds = null): RowDataInput {
		foreach ($columns as $column) {
			if ($data->hasColumn($column->getId()) || in_array($column->getId(), $givenColumnIds ?? [], true)) {
				continue;
			}
			$value = $this->valueFor($column, $userId);
			if ($value !== null) {
				$data->add($column->getId(), $value);
			}
		}
		return $data;
	}

	/**
	 * @return array|string|int|float|null the default, or null when the column has none
	 */
	public function valueFor(Column $column, ?string $userId): array|string|int|float|null {
		$subtype = (string)$column->getSubtype();
		return match ($column->getType()) {
			Column::TYPE_TEXT => self::nonEmpty($column->getTextDefault()),
			Column::TYPE_NUMBER => $column->getNumberDefault(),
			Column::TYPE_SELECTION => $this->selectionDefault($column->getSelectionDefault(), $subtype),
			Column::TYPE_DATETIME => $this->datetimeDefault((string)$column->getDatetimeDefault(), $subtype),
			Column::TYPE_USERGROUP => $this->usergroupDefault($column->getUsergroupDefaultArray(), $userId),
			default => null,
		};
	}

	private static function nonEmpty(?string $text): ?string {
		return $text === null || $text === '' ? null : $text;
	}

	/**
	 * A selection default is stored JSON encoded, sometimes twice: an option id, a list of
	 * option ids, or true for a checkbox.
	 *
	 * @return list<int>|string|int|null
	 */
	private function selectionDefault(?string $default, string $subtype): array|string|int|null {
		if ($default === null || $default === '') {
			return null;
		}
		$decoded = json_decode($default, true);
		if (is_string($decoded)) {
			$decoded = json_decode($decoded, true) ?? $decoded;
		}
		if ($subtype === Column::SUBTYPE_SELECTION_CHECK) {
			return $decoded === true || $decoded === 'true' ? 'true' : null;
		}
		if ($subtype === Column::SUBTYPE_MULTI || $subtype === Column::SUBTYPE_SELECTION_MULTI) {
			$ids = is_array($decoded) ? array_values(array_filter($decoded, 'is_numeric')) : [];
			return $ids === [] ? null : array_map('intval', $ids);
		}
		return is_int($decoded) || (is_string($decoded) && ctype_digit($decoded)) ? (int)$decoded : null;
	}

	private function datetimeDefault(string $default, string $subtype): ?string {
		$format = match ($subtype) {
			Column::SUBTYPE_DATETIME_DATE => $default === 'today' ? 'Y-m-d' : null,
			Column::SUBTYPE_DATETIME_TIME => $default === 'now' ? 'H:i' : null,
			default => $default === 'now' ? 'Y-m-d H:i' : null,
		};
		if ($format === null) {
			return null;
		}
		return (new DateTimeImmutable('now', $this->dateTimeZone->getTimeZone()))->format($format);
	}

	/**
	 * @param array<array-key, mixed> $default
	 * @return list<array<string, mixed>>|null
	 */
	private function usergroupDefault(array $default, ?string $userId): ?array {
		$entries = [];
		foreach ($default as $entry) {
			if (!is_array($entry) || !isset($entry['id'])) {
				continue;
			}
			if ($entry['id'] === self::ME) {
				if ($userId === null || $userId === '') {
					continue;
				}
				$entry = ['id' => $userId, 'type' => 0];
			}
			$entries[] = $entry;
		}
		return $entries === [] ? null : $entries;
	}
}
