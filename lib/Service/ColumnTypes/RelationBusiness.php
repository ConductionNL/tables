<?php

/**
 * SPDX-FileCopyrightText: 2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Service\ColumnTypes;

use OCA\Tables\Db\Column;
use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Service\RelationService;
use OCA\Tables\Service\RowObjectInputConverter;
use Psr\Log\LoggerInterface;

/**
 * A relation holds a row of its target table or view, given by its label or row id. A
 * relation with several targets holds a list of them, in order and without duplicates.
 */
class RelationBusiness extends SuperBusiness implements IColumnTypeBusiness {

	public function __construct(
		LoggerInterface $logger,
		private readonly RelationService $relationService,
	) {
		parent::__construct($logger);
	}

	/**
	 * @param mixed $value (array|string|null)
	 * @param Column|null $column
	 *
	 * @return false|string
	 */
	public function parseValue($value, ?Column $column = null): string|false {
		if (!$column) {
			$this->logger->warning('No column given, but expected on ' . __FUNCTION__ . ' within ' . self::class, ['exception' => new \Exception()]);
			return '';
		}

		if ($column->isMultiRelation()) {
			return json_encode($this->findTargetIds(self::listOf($value) ?? [], $column));
		}

		$relationData = $this->relationService->getRelationData($column);
		// try to find value by label
		$matchingRelation = array_filter($relationData, fn (array $relation) => $relation['label'] === $value);
		if (!empty($matchingRelation)) {
			return json_encode(reset($matchingRelation)['id']);
		}

		// if not found, try to find by id
		if (is_numeric($value) && isset($relationData[(int)$value])) {
			return json_encode($value);
		}

		return '';
	}

	/**
	 * @param mixed $value (array|string|null)
	 * @param Column|null $column
	 * @return bool
	 */
	public function canBeParsed($value, ?Column $column = null): bool {
		if (!$column) {
			$this->logger->warning('No column given, but expected on ' . __FUNCTION__ . ' within ' . self::class, ['exception' => new \Exception()]);
			return false;
		}
		if ($value === null) {
			return true;
		}
		if ($column->isMultiRelation()) {
			$targets = self::listOf($value);
			return $targets !== null && count($this->findTargetIds($targets, $column)) === count($targets);
		}

		$relationData = $this->relationService->getRelationData($column);
		// try to find value by label
		$matchingRelation = array_filter($relationData, fn (array $relation) => $relation['label'] === $value);
		if (!empty($matchingRelation)) {
			return true;
		}
		// if not found, try to find by id
		if (is_numeric($value) && isset($relationData[(int)$value])) {
			return true;
		}

		return false;
	}

	public function validateValue(mixed $value, Column $column, string $userId, int $tableId, ?int $rowId): void {
		if ($value === null || $value === '') {
			return;
		}
		if ($column->isMultiRelation()) {
			$this->validateTargets($value, $column);
			return;
		}
		// Validate that the value exists in the target table/view
		$relationData = $this->relationService->getRelationData($column);

		// Try to find value by label first
		$matchingRelation = array_filter($relationData, fn (array $relation) => $relation['label'] === $value);
		if (!empty($matchingRelation)) {
			return;
		}

		// If not found by label, try to find by id
		if (is_numeric($value) && isset($relationData[(int)$value])) {
			return;
		}

		throw new BadRequestError('Relation value does not exist in the target table/view');
	}

	/**
	 * A list of targets, each of which exists in the target table or view, at most the number
	 * a relation can hold and each at most once. Errors name the property, and the index of
	 * the target, such as parents[2].
	 *
	 * @throws BadRequestError
	 */
	private function validateTargets(mixed $value, Column $column): void {
		$name = RowObjectInputConverter::nameOf($column);
		$targets = self::listOf($value);
		if ($targets === null) {
			throw new BadRequestError(sprintf('%s takes a list of targets.', $name));
		}
		$maxItems = $column->getArrayMaxItems();
		if (count($targets) > $maxItems) {
			throw new BadRequestError(sprintf('%s can hold at most %d targets.', $name, $maxItems));
		}
		$relationData = $this->relationService->getRelationData($column);
		$seen = [];
		foreach ($targets as $index => $target) {
			$targetId = $this->findTargetId($target, $relationData);
			if ($targetId === null) {
				throw new BadRequestError(sprintf('%s[%d]: Relation value does not exist in the target table/view', $name, $index));
			}
			if (isset($seen[$targetId])) {
				throw new BadRequestError(sprintf('%s[%d]: The target is already in the list.', $name, $index));
			}
			$seen[$targetId] = true;
		}
	}

	/**
	 * An imported relation with several targets is a JSON list, or a single target.
	 */
	public function canBeParsedDisplayValue($value, Column $column): bool {
		if (!$column->isMultiRelation()) {
			return parent::canBeParsedDisplayValue($value, $column);
		}
		return $value === null || $value === '' || $this->canBeParsed(self::displayedTargets($value), $column);
	}

	/**
	 * @return false|string
	 */
	public function parseDisplayValue($value, Column $column): string|false {
		if (!$column->isMultiRelation()) {
			return parent::parseDisplayValue($value, $column);
		}
		return $this->parseValue($value === null || $value === '' ? [] : self::displayedTargets($value), $column);
	}

	/**
	 * @return list<mixed>
	 */
	private static function displayedTargets(mixed $value): array {
		if (is_string($value)) {
			$decoded = json_decode($value, true);
			if (is_array($decoded) && array_is_list($decoded)) {
				return $decoded;
			}
		}
		return self::listOf($value) ?? [$value];
	}

	/**
	 * The row ids of the targets that exist in the target table or view, in order.
	 *
	 * @param list<mixed> $targets
	 * @return list<int>
	 */
	private function findTargetIds(array $targets, Column $column): array {
		$relationData = $this->relationService->getRelationData($column);
		$targetIds = [];
		foreach ($targets as $target) {
			$targetId = $this->findTargetId($target, $relationData);
			if ($targetId !== null) {
				$targetIds[] = $targetId;
			}
		}
		return $targetIds;
	}

	/**
	 * The row id of a target given by its label or row id, as for a relation with one target.
	 *
	 * @param array<int, array{id: int, label: string}> $relationData
	 */
	private function findTargetId(mixed $target, array $relationData): ?int {
		if (!is_string($target) && !is_int($target)) {
			return null;
		}
		foreach ($relationData as $relation) {
			if ($relation['label'] === $target) {
				return $relation['id'];
			}
		}
		if (is_numeric($target) && isset($relationData[(int)$target])) {
			return (int)$target;
		}
		return null;
	}

	/**
	 * @return list<mixed>|null
	 */
	private static function listOf(mixed $value): ?array {
		return is_array($value) && array_is_list($value) ? $value : null;
	}
}
