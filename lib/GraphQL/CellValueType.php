<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\GraphQL;

use OCA\Tables\Vendor\GraphQL\Error\Error;
use OCA\Tables\Vendor\GraphQL\Language\AST\Node;
use OCA\Tables\Vendor\GraphQL\Type\Definition\ScalarType;

/**
 * The minimum or maximum of a column: a number for a number column, and for a date and
 * time column the text it stores, YYYY-MM-DD HH:MM, YYYY-MM-DD or HH:MM.
 */
class CellValueType extends ScalarType {
	public string $name = 'TablesCellValue';
	public ?string $description = 'A number for a number column; for a date and time column the text it stores: YYYY-MM-DD HH:MM, YYYY-MM-DD or HH:MM.';

	public function serialize($value): int|float|string {
		if (is_int($value) || is_float($value) || is_string($value)) {
			return $value;
		}
		throw new Error('A cell value is a number or a text.');
	}

	public function parseValue($value): never {
		throw new Error('TablesCellValue is an output type.');
	}

	public function parseLiteral(Node $valueNode, ?array $variables = null): never {
		throw new Error('TablesCellValue is an output type.');
	}
}
