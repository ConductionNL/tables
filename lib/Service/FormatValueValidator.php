<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Service;

use OCA\Tables\Db\Column;
use OCA\Tables\Db\Format;
use OCA\Tables\Db\Row2Mapper;
use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Errors\FormatRuleError;
use OCA\Tables\Formats\FormatRuleEvaluator;
use OCA\Tables\Service\ColumnTypes\JsonBusiness;
use OCP\DB\Exception;
use OCP\IL10N;
use Psr\Log\LoggerInterface;

/**
 * Checks values of columns that have a format against that format, and against the
 * column's allowed pattern for text, and json values against the JSON Schema of their column.
 * Columns without a format, and broken columns, are not checked here, so they behave as before.
 * The row service skips these checks for a value the row already holds.
 */
class FormatValueValidator {
	private readonly JsonBusiness $jsonBusiness;

	public function __construct(
		private readonly FormatService $formatService,
		private readonly FormatRuleEvaluator $evaluator,
		private readonly Row2Mapper $row2Mapper,
		private readonly IL10N $l,
		private readonly LoggerInterface $logger,
		?JsonBusiness $jsonBusiness = null,
	) {
		$this->jsonBusiness = $jsonBusiness ?? new JsonBusiness($logger, $l);
	}

	/**
	 * @throws BadRequestError when the value does not satisfy the column's format
	 * @throws Exception
	 */
	public function validate(Column $column, mixed $value): void {
		if ($column->getType() === Column::TYPE_JSON) {
			$this->jsonBusiness->validateSchema($value, $column);
			return;
		}
		if ($column->isArrayColumn() && is_array($value)) {
			$this->validateElements($column, $value);
			return;
		}
		$failure = $this->findFailure($column, $value);
		if ($failure !== null) {
			throw $failure;
		}
	}

	/**
	 * Checks every element of an array cell; the error names the property and the index of the
	 * first element that fails, such as emails[2].
	 *
	 * @param array<array-key, mixed> $elements
	 * @throws BadRequestError
	 * @throws Exception
	 */
	private function validateElements(Column $column, array $elements): void {
		$elementColumn = $column->getElementColumn();
		foreach (array_values($elements) as $index => $element) {
			$failure = $this->findFailure($elementColumn, $element);
			if ($failure !== null) {
				$message = $column->objectShapeName() . '[' . $index . ']: ' . ($failure->translatedMessage ?: $failure->getMessage());
				throw new BadRequestError($message, 0, $failure, $message);
			}
		}
	}

	/**
	 * How many cells of an array column hold more elements than the column now allows. They
	 * are kept as they are, and refused only when they are written again.
	 *
	 * @throws Exception
	 */
	public function countCellsOverTheLimit(Column $column): int {
		return $this->row2Mapper->countCellsWithMoreElementsThan($column, $column->getArrayMaxItems());
	}

	/**
	 * How many stored values of the column, the elements for an array column, do not satisfy
	 * its format, or null when the column is not checked against a format.
	 *
	 * @throws Exception
	 */
	public function countFailingValues(Column $column): ?int {
		if ($this->findFormat($column) === null) {
			return null;
		}
		$checkedColumn = $column->isArrayColumn() ? $column->getElementColumn() : $column;
		$count = 0;
		foreach ($this->row2Mapper->findStoredValues($column) as $value) {
			if ($this->findFailure($checkedColumn, $value) !== null) {
				$count++;
			}
		}
		return $count;
	}

	/**
	 * @throws BadRequestError when the pattern cannot be used to check values
	 */
	public function assertPatternIsUsable(string $pattern): void {
		try {
			$this->evaluator->evaluate(self::patternRule($pattern), '');
		} catch (FormatRuleError $e) {
			$translatedMessage = $this->l->t('The allowed pattern %1$s cannot be used: %2$s', [$pattern, $e->getMessage()]);
			throw new BadRequestError($translatedMessage, 0, $e, $translatedMessage);
		}
	}

	/**
	 * @throws Exception
	 */
	private function findFailure(Column $column, mixed $value): ?BadRequestError {
		if ($value === null || $value === '') {
			return null;
		}
		$format = $this->findFormat($column);
		if ($format === null) {
			return null;
		}

		$pattern = $column->getType() === Column::TYPE_TEXT ? (string)$column->getTextAllowedPattern() : '';
		if ($pattern !== '' && !$this->satisfies($column, $format, self::patternRule($pattern), $value)) {
			$translatedMessage = $this->l->t('Validation failed: %1$s did not match the pattern %2$s', [$column->getTitle(), $pattern]);
			return new BadRequestError($translatedMessage, 0, null, $translatedMessage);
		}
		if (!$this->satisfies($column, $format, $format->getRuleAsArray(), $value)) {
			return $this->formatMismatch($column, $format);
		}
		return null;
	}

	/**
	 * @throws Exception
	 */
	private function findFormat(Column $column): ?Format {
		$formatName = $column->getFormat();
		return $formatName === null ? null : $this->formatService->findUsableFormat($formatName, $column->getStorageType());
	}

	/**
	 * A rule that cannot be evaluated does not let values through: the administrator has to fix
	 * the format, or the column's pattern, first.
	 *
	 * @param array<string, mixed> $rule
	 */
	private function satisfies(Column $column, Format $format, array $rule, mixed $value): bool {
		try {
			return $this->evaluator->evaluate($rule, $value);
		} catch (FormatRuleError $e) {
			$this->logger->error('Format ' . $format->getTechnicalName() . ' cannot check values of column ' . $column->getId(), ['exception' => $e]);
			return false;
		}
	}

	private function formatMismatch(Column $column, Format $format): BadRequestError {
		$example = $format->getExample();
		$translatedMessage = $example === null || $example === ''
			? $this->l->t('Validation failed: %1$s did not match the criteria for %2$s', [$column->getTitle(), $format->getLabel()])
			: $this->l->t('Validation failed: %1$s did not match the criteria for %2$s, such as %3$s', [$column->getTitle(), $format->getLabel(), $example]);
		return new BadRequestError($translatedMessage, 0, null, $translatedMessage);
	}

	/**
	 * @return array<string, mixed>
	 */
	private static function patternRule(string $pattern): array {
		return ['match' => [['var' => 'value'], $pattern]];
	}
}
