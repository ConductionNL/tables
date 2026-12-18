<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Service\ColumnTypes;

use OCA\Tables\Db\Column;
use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Helper\ColumnsHelper;
use OCA\Tables\Service\RowObjectInputConverter;
use Psr\Log\LoggerInterface;

/**
 * An array cell is a list of elements of the column's element type, in order and with
 * duplicates; every element is parsed and validated by the business class of that type.
 * Errors name the property, and the index of the element, such as emails[2].
 */
class ArrayBusiness extends SuperBusiness {
	private const ELEMENT_DESCRIPTIONS = [
		'text-line' => 'a text',
		'number' => 'a number',
		'datetime' => 'a date and time, such as 2026-10-16 14:30',
		'datetime-date' => 'a date, such as 2026-10-16',
		'datetime-time' => 'a time, such as 14:30',
	];

	public function __construct(
		LoggerInterface $logger,
		private readonly ColumnsHelper $columnsHelper,
	) {
		parent::__construct($logger);
	}

	/**
	 * @return false|string the parsed elements as a JSON list
	 */
	public function parseValue($value, Column $column): string|false {
		$elementColumn = $column->getElementColumn();
		$elementBusiness = $this->columnsHelper->getColumnBusinessObject($elementColumn);
		$elements = [];
		foreach (self::listOf($value) ?? [] as $element) {
			$parsed = $this->parseElement($element, $elementColumn, $elementBusiness);
			if ($parsed !== null) {
				$elements[] = $parsed;
			}
		}
		return json_encode($elements);
	}

	public function canBeParsed($value, Column $column): bool {
		if ($value === null || $value === '') {
			return true;
		}
		$elements = self::listOf($value);
		if ($elements === null) {
			return false;
		}
		$elementColumn = $column->getElementColumn();
		$elementBusiness = $this->columnsHelper->getColumnBusinessObject($elementColumn);
		foreach ($elements as $element) {
			if ($this->parseElement($element, $elementColumn, $elementBusiness) === null) {
				return false;
			}
		}
		return true;
	}

	/**
	 * @throws BadRequestError
	 */
	public function validateValue(mixed $value, Column $column, string $userId, int $tableId, ?int $rowId): void {
		// an empty string clears the cell, as it does for the other column types
		if ($value === null || $value === '') {
			return;
		}
		$name = RowObjectInputConverter::nameOf($column);
		$elements = self::listOf($value);
		if ($elements === null) {
			throw new BadRequestError(sprintf('%s takes a list of values.', $name));
		}
		$maxItems = $column->getArrayMaxItems();
		if (count($elements) > $maxItems) {
			throw new BadRequestError(sprintf('%s can hold at most %d elements.', $name, $maxItems));
		}

		$elementColumn = $column->getElementColumn();
		$elementBusiness = $this->columnsHelper->getColumnBusinessObject($elementColumn);
		foreach ($elements as $index => $element) {
			$elementName = $name . '[' . $index . ']';
			if ($this->parseElement($element, $elementColumn, $elementBusiness) === null) {
				throw new BadRequestError(sprintf('%s: Expected %s.', $elementName, self::ELEMENT_DESCRIPTIONS[$column->getSubtype()] ?? 'a value'));
			}
			try {
				$elementBusiness->validateValue($element, $elementColumn, $userId, $tableId, $rowId);
			} catch (BadRequestError $e) {
				$message = $elementName . ': ' . ($e->translatedMessage ?: $e->getMessage());
				throw new BadRequestError($message, 0, $e, $message);
			}
		}
	}

	/**
	 * An imported array cell is a JSON list.
	 */
	public function canBeParsedDisplayValue($value, Column $column): bool {
		$elements = self::decodeList($value);
		return $elements !== null && $this->canBeParsed($elements, $column);
	}

	/**
	 * @return false|string
	 */
	public function parseDisplayValue($value, Column $column): string|false {
		return $this->parseValue(self::decodeList($value) ?? [], $column);
	}

	/**
	 * The element as its type stores it, or null when it is empty or its type cannot parse it.
	 */
	private function parseElement(mixed $element, Column $elementColumn, IColumnTypeBusiness $elementBusiness): string|int|float|null {
		if ((!is_string($element) && !is_int($element) && !is_float($element)) || $element === '') {
			return null;
		}
		if (!$elementBusiness->canBeParsed($element, $elementColumn)) {
			return null;
		}
		$parsed = json_decode((string)$elementBusiness->parseValue($element, $elementColumn), true);
		if ((!is_string($parsed) && !is_int($parsed) && !is_float($parsed)) || $parsed === '') {
			return null;
		}
		return $elementColumn->getType() === Column::TYPE_TEXT ? (string)$parsed : $parsed;
	}

	/**
	 * @return list<mixed>|null
	 */
	private static function listOf(mixed $value): ?array {
		return is_array($value) && array_is_list($value) ? $value : null;
	}

	/**
	 * @return list<mixed>|null
	 */
	private static function decodeList(mixed $value): ?array {
		if (!is_string($value)) {
			return self::listOf($value);
		}
		return self::listOf(json_decode($value, true));
	}
}
