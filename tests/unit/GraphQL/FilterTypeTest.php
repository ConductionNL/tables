<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\GraphQL;

use OCA\Tables\GraphQL\FilterType;
use OCA\Tables\Vendor\GraphQL\Error\Error;
use OCA\Tables\Vendor\GraphQL\Language\Parser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class FilterTypeTest extends TestCase {
	private FilterType $type;

	protected function setUp(): void {
		$this->type = new FilterType();
	}

	public function testAFilterFromVariablesKeepsTheShapeOfTheRowsListing(): void {
		$this->assertSame(
			['status' => '1', 'amount' => ['is-greater-than' => '30', 'is-lower-than' => '50.5'], 'done' => 'true'],
			$this->type->parseValue(['status' => '1', 'amount' => ['is-greater-than' => 30, 'is-lower-than' => 50.5], 'done' => true]),
		);
	}

	public function testOperatorsInCamelCaseAreNamedAsInTheRowsListing(): void {
		$literal = Parser::parseValue('{amount: {isGreaterThanOrEqual: 3, isEmpty: ""}, tags: {containsItem: "x"}}');

		$this->assertSame(
			['amount' => ['is-greater-than-or-equal' => '3', 'is-empty' => ''], 'tags' => ['contains-item' => 'x']],
			$this->type->parseLiteral($literal),
		);
	}

	public function testAFilterCanBeAJsonString(): void {
		$literal = Parser::parseValue('"{\\"amount\\": {\\"is-lower-than\\": \\"5\\"}}"');

		$this->assertSame(['amount' => ['is-lower-than' => '5']], $this->type->parseLiteral($literal));
	}

	public function testALiteralReadsItsVariables(): void {
		$literal = Parser::parseValue('{owner: $me}');

		$this->assertSame(['owner' => 'alice'], $this->type->parseLiteral($literal, ['me' => 'alice']));
	}

	/**
	 * @return array<string, array{mixed}>
	 */
	public static function invalidFilters(): array {
		return [
			'a list' => [['a', 'b']],
			'a number' => [3],
			'a nested list' => [['amount' => ['3']]],
			'an empty condition' => [['amount' => []]],
			'a value that is an object' => [['amount' => ['is-equal' => ['x' => 1]]]],
			'null as value' => [['amount' => null]],
			'JSON that is no object' => ['[1]'],
		];
	}

	#[DataProvider('invalidFilters')]
	public function testAnInvalidFilterIsAnError(mixed $filter): void {
		$this->expectException(Error::class);

		$this->type->parseValue($filter);
	}
}
