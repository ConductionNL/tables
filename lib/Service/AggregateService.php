<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Service;

use OCA\Tables\Db\Column;
use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Errors\InternalError;
use OCA\Tables\Errors\NotFoundError;
use OCA\Tables\Errors\PermissionError;
use OCA\Tables\Model\AggregateTarget;

/**
 * One number over the rows of a table or view that a user may read: how many rows match,
 * or the sum, average, lowest or highest value of one column over them. It reads through
 * AggregationService, so it selects the same rows as the rows listing, and the view's own
 * filter always applies.
 */
class AggregateService {
	public const COUNT = 'count';
	public const SUM = 'sum';
	public const AVG = 'avg';
	public const MIN = 'min';
	public const MAX = 'max';
	public const AGGREGATES = [self::COUNT, self::SUM, self::AVG, self::MIN, self::MAX];

	public function __construct(
		private readonly AggregationService $aggregationService,
	) {
	}

	/**
	 * @param mixed $filter as the filter parameter of the rows listing
	 * @param string|null $field technical name or column id, required for every aggregate but count
	 * @return array{aggregate: string, field: ?string, value: int|float|null, rows: int, format: ?array{prefix: string, suffix: string, decimals: ?int}}
	 * @throws BadRequestError
	 * @throws InternalError
	 * @throws NotFoundError
	 * @throws PermissionError
	 */
	public function value(?int $tableId, ?int $viewId, mixed $filter, ?string $search, string $userId, string $aggregate, ?string $field): array {
		if (!in_array($aggregate, self::AGGREGATES, true)) {
			throw new BadRequestError('aggregate must be one of: ' . implode(', ', self::AGGREGATES) . '.');
		}
		$field = $field === null || trim($field) === '' ? null : trim($field);
		if ($aggregate !== self::COUNT && $field === null) {
			throw new BadRequestError('The ' . $aggregate . ' aggregate needs a field.');
		}

		$target = $this->aggregationService->resolveTarget($tableId, $viewId, $filter, $search, $userId);
		if ($aggregate === self::COUNT) {
			$rows = $this->aggregationService->value($target, [])['rows'];
			return ['aggregate' => $aggregate, 'field' => $field, 'value' => $rows, 'rows' => $rows, 'format' => null];
		}

		$column = self::findColumn($target, (string)$field);
		$result = $this->aggregationService->value($target, [$column]);
		$measured = $result['columns'][$column->getId()] ?? ['count' => 0, 'sum' => null, 'min' => null, 'max' => null];
		return [
			'aggregate' => $aggregate,
			'field' => $field,
			'value' => self::pick($aggregate, $measured),
			'rows' => $result['rows'],
			'format' => self::format($column),
		];
	}

	/**
	 * The prefix, suffix and decimals a number column shows its values with, so a value computed over it reads the same.
	 *
	 * @return ?array{prefix: string, suffix: string, decimals: ?int}
	 */
	public static function format(Column $column): ?array {
		if ($column->getType() !== Column::TYPE_NUMBER) {
			return null;
		}
		return [
			'prefix' => (string)$column->getNumberPrefix(),
			'suffix' => (string)$column->getNumberSuffix(),
			'decimals' => $column->getNumberDecimals(),
		];
	}

	/**
	 * @param array{count: int, sum: ?float, min: ?string, max: ?string} $measured
	 */
	public static function pick(string $aggregate, array $measured): int|float|null {
		return match ($aggregate) {
			self::SUM => $measured['sum'] ?? 0,
			self::AVG => $measured['count'] > 0 && $measured['sum'] !== null ? $measured['sum'] / $measured['count'] : null,
			self::MIN => self::number($measured['min']),
			self::MAX => self::number($measured['max']),
			default => null,
		};
	}

	private static function number(?string $value): int|float|null {
		return $value !== null && is_numeric($value) ? $value + 0 : null;
	}

	/**
	 * @throws BadRequestError
	 */
	private static function findColumn(AggregateTarget $target, string $field): Column {
		foreach ($target->columns as $column) {
			if ($column->getTechnicalName() === $field || (ctype_digit($field) && $column->getId() === (int)$field)) {
				return $column;
			}
		}
		throw new BadRequestError('The field ' . $field . ' is not a column of this table or view.');
	}
}
