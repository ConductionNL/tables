<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\GraphQL;

use OCA\Tables\GraphQL\QuerySize;
use OCA\Tables\Vendor\GraphQL\Language\Parser;
use OCA\Tables\Vendor\GraphQL\Type\Introspection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class QuerySizeTest extends TestCase {
	/**
	 * @return array<string, array{string, int}>
	 */
	public static function queryProvider(): array {
		return [
			'fields' => ['{ orders { value { count sum(column: amount) } } application { name } }', 6],
			'an inline fragment' => ['{ orders { ... on orders_Node { value { count } } } }', 3],
			'a fragment spread twice' => ['{ a: orders { ...v } b: orders { ...v } } fragment v on orders_Node { value { count } }', 6],
			'nested fragments' => ['{ ...a ...a } fragment a on Query { ...b ...b } fragment b on Query { application { name } }', 8],
			'the largest operation' => ['query A { application { name } } query B { application { name slug } }', 3],
			'a fragment inside itself' => ['{ ...a } fragment a on Query { application { name } ...a }', 101],
			'a fragment inside itself through another' => ['{ ...b ...a } fragment a on Query { ...b application } fragment b on Query { ...a name }', 101],
			'an unknown fragment' => ['{ ...a }', 0],
		];
	}

	#[DataProvider('queryProvider')]
	public function testCountsTheFieldsWithEachFragmentEachTimeItIsSpread(string $query, int $count): void {
		$this->assertSame($count, QuerySize::fieldCount(Parser::parse($query), 100));
	}

	public function testStopsCountingAboveTheMaximum(): void {
		$fragments = implode(' ', array_map(static fn (int $level): string => 'fragment f' . $level . ' on Query { ...f' . ($level + 1) . ' ...f' . ($level + 1) . ' }', range(0, 99)));

		$this->assertSame(11, QuerySize::fieldCount(Parser::parse('{ ...f0 } ' . $fragments . ' fragment f100 on Query { application }'), 10));
	}

	public function testTheIntrospectionQueryOfClientsIsWellBelowTheLimit(): void {
		$this->assertLessThan(500, QuerySize::fieldCount(Parser::parse(Introspection::getIntrospectionQuery()), 2000));
	}
}
