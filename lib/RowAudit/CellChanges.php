<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\RowAudit;

/**
 * The cells that differ between two row data lists of {columnId, value}.
 */
final class CellChanges {
	/**
	 * @param array<array{columnId: int, value: mixed}>|null $old
	 * @param array<array{columnId: int, value: mixed}>|null $new
	 * @return list<array{columnId: int, old: mixed, new: mixed}>
	 */
	public static function between(?array $old, ?array $new): array {
		$before = self::byColumn($old ?? []);
		$after = self::byColumn($new ?? []);
		$changes = [];
		foreach (array_unique(array_merge(array_keys($before), array_keys($after))) as $columnId) {
			$was = $before[$columnId] ?? null;
			$is = $after[$columnId] ?? null;
			if ($was !== $is) {
				$changes[] = ['columnId' => (int)$columnId, 'old' => $was, 'new' => $is];
			}
		}
		usort($changes, static fn (array $a, array $b): int => $a['columnId'] <=> $b['columnId']);
		return $changes;
	}

	/**
	 * @param array<array{columnId: int, value: mixed}> $cells
	 * @return array<int, mixed>
	 */
	private static function byColumn(array $cells): array {
		$map = [];
		foreach ($cells as $cell) {
			if (isset($cell['columnId'])) {
				$map[(int)$cell['columnId']] = $cell['value'] ?? null;
			}
		}
		return $map;
	}
}
