<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\GraphQL;

use OCA\Tables\Vendor\GraphQL\Error\Error;
use OCA\Tables\Vendor\GraphQL\Language\AST\ListValueNode;
use OCA\Tables\Vendor\GraphQL\Language\AST\Node;
use OCA\Tables\Vendor\GraphQL\Language\AST\ObjectValueNode;
use OCA\Tables\Vendor\GraphQL\Language\AST\StringValueNode;
use OCA\Tables\Vendor\GraphQL\Language\AST\VariableNode;
use OCA\Tables\Vendor\GraphQL\Type\Definition\ScalarType;
use OCA\Tables\Vendor\GraphQL\Utils\AST;

/**
 * The filter of the rows listing as one input value: an object with a property per field,
 * whose value is the value to compare with, or an object with a property per operator.
 *
 * Operators are named as in the rows listing (is-greater-than), or in camel case
 * (isGreaterThan), since a name with a dash cannot be written in a GraphQL object literal.
 * Numbers and booleans are compared as the text they stand for. A filter can also be given
 * as a string holding the object as JSON.
 */
class FilterType extends ScalarType {
	public string $name = 'TablesFilter';
	public ?string $description = 'The filter of the rows listing: {field: value} or {field: {operator: value}}, all of which must match. Operators as in the rows listing (is-greater-than) or in camel case (isGreaterThan).';

	public function serialize($value): mixed {
		throw new Error('TablesFilter is an input type.');
	}

	/**
	 * @return array<string, string|array<string, string>>
	 * @throws Error
	 */
	public function parseValue($value): array {
		if (is_string($value)) {
			$value = json_decode($value, true);
		}
		if (!is_array($value) || ($value !== [] && array_is_list($value))) {
			throw new Error('A filter is an object with a property per field.');
		}
		$filter = [];
		foreach ($value as $field => $condition) {
			$field = (string)$field;
			if (!is_array($condition)) {
				$filter[$field] = $this->scalarText($field, $condition);
				continue;
			}
			if ($condition === [] || array_is_list($condition)) {
				throw new Error(sprintf('The filter on %s is a value or an object with a property per operator.', $field));
			}
			$operators = [];
			foreach ($condition as $operator => $operand) {
				$operators[$this->operatorName((string)$operator)] = $this->scalarText($field, $operand);
			}
			$filter[$field] = $operators;
		}
		return $filter;
	}

	/**
	 * @return array<string, string|array<string, string>>
	 * @throws Error
	 */
	public function parseLiteral(Node $valueNode, ?array $variables = null): array {
		// validation reads a literal without the values of its variables, the execution checks it again with them
		if ($variables === null && $this->holdsVariable($valueNode)) {
			return [];
		}
		if ($valueNode instanceof StringValueNode) {
			return $this->parseValue($valueNode->value);
		}
		return $this->parseValue(AST::valueFromASTUntyped($valueNode, $variables));
	}

	private function holdsVariable(Node $valueNode): bool {
		if ($valueNode instanceof VariableNode) {
			return true;
		}
		if ($valueNode instanceof ObjectValueNode) {
			foreach ($valueNode->fields as $field) {
				if ($this->holdsVariable($field->value)) {
					return true;
				}
			}
		}
		if ($valueNode instanceof ListValueNode) {
			foreach ($valueNode->values as $value) {
				if ($this->holdsVariable($value)) {
					return true;
				}
			}
		}
		return false;
	}

	private function operatorName(string $operator): string {
		return strtolower((string)preg_replace('/[A-Z]/', '-$0', $operator));
	}

	/**
	 * @throws Error
	 */
	private function scalarText(string $field, mixed $value): string {
		return match (true) {
			is_string($value) => $value,
			is_bool($value) => $value ? 'true' : 'false',
			is_int($value), is_float($value) => (string)$value,
			default => throw new Error(sprintf('The filter on %s has a value that is no text, number or boolean.', $field)),
		};
	}
}
