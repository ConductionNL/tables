<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Service;

use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Errors\InternalError;
use OCA\Tables\Errors\NotFoundError;
use OCA\Tables\Errors\PermissionError;
use OCA\Tables\Model\RowListQuery;

/**
 * One number over the rows of a table or view that a user may read: how many rows match,
 * or the sum, average, lowest or highest value of one column over them. The view's own
 * filter always applies, so a view source never counts rows outside it.
 */
class AggregateService {
	public const COUNT = 'count';
	public const SUM = 'sum';
	public const AVG = 'avg';
	public const MIN = 'min';
	public const MAX = 'max';
	public const AGGREGATES = [self::COUNT, self::SUM, self::AVG, self::MIN, self::MAX];

	/** The most rows a value over a column reads. */
	public const MAX_ROWS = 10000;

	public function __construct(
		private readonly RowService $rowService,
	) {
	}

	/**
	 * @param RowListQuery $query filters and search as for the rows listing; its fields, sort and page are ignored
	 * @param string|null $field technical name or column id, required for every aggregate but count
	 * @return array{aggregate: string, field: ?string, value: int|float|null, rows: int}
	 * @throws BadRequestError
	 * @throws InternalError
	 * @throws NotFoundError
	 * @throws PermissionError
	 */
	public function value(RowListQuery $query, ?int $tableId, ?int $viewId, string $userId, string $aggregate, ?string $field): array {
		if (!in_array($aggregate, self::AGGREGATES, true)) {
			throw new BadRequestError('aggregate must be one of: ' . implode(', ', self::AGGREGATES) . '.');
		}
		$field = $field === null || trim($field) === '' ? null : trim($field);
		if ($aggregate === self::COUNT) {
			$found = $this->rowService->findPage($this->page($query, [], 1, 0), $tableId, $viewId, $userId);
			return ['aggregate' => $aggregate, 'field' => $field, 'value' => $found['total'], 'rows' => $found['total']];
		}
		if ($field === null) {
			throw new BadRequestError('The ' . $aggregate . ' aggregate needs a field.');
		}

		$values = [];
		$offset = 0;
		do {
			$found = $this->rowService->findPage($this->page($query, [$field], RowListQuery::MAX_LIMIT, $offset), $tableId, $viewId, $userId);
			if ($found['total'] > self::MAX_ROWS) {
				throw new BadRequestError('A ' . $aggregate . ' reads at most ' . self::MAX_ROWS . ' rows; narrow the filter.');
			}
			foreach ($found['rows'] as $row) {
				foreach ($row->getData() ?? [] as $cell) {
					if (is_int($cell['value'] ?? null) || is_float($cell['value'] ?? null) || (is_string($cell['value'] ?? null) && is_numeric($cell['value']))) {
						$values[] = (float)$cell['value'];
					}
				}
			}
			$offset += RowListQuery::MAX_LIMIT;
		} while ($offset < $found['total']);

		return ['aggregate' => $aggregate, 'field' => $field, 'value' => self::reduce($aggregate, $values), 'rows' => $found['total']];
	}

	/**
	 * @param list<float> $values
	 */
	public static function reduce(string $aggregate, array $values): int|float|null {
		if ($aggregate === self::COUNT) {
			return count($values);
		}
		if ($values === []) {
			return $aggregate === self::SUM ? 0 : null;
		}
		return match ($aggregate) {
			self::SUM => array_sum($values),
			self::AVG => array_sum($values) / count($values),
			self::MIN => min($values),
			self::MAX => max($values),
			default => null,
		};
	}

	/**
	 * @param list<string> $fields
	 */
	private function page(RowListQuery $query, array $fields, int $limit, int $offset): RowListQuery {
		return new RowListQuery($limit, $offset, [], $query->search, $fields, $query->filters);
	}
}
