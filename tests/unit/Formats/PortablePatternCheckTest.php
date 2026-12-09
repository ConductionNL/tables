<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Formats;

use OCA\Tables\Errors\FormatRuleError;
use OCA\Tables\Formats\FormatRuleEvaluator;
use OCA\Tables\Formats\PortablePatternCheck;
use PHPUnit\Framework\TestCase;

/**
 * tests/frontend/patterns.test.mjs compiles the portable patterns and runs the match vectors as well.
 */
class PortablePatternCheckTest extends TestCase {
	private const VECTORS_FILE = __DIR__ . '/../../formats/pattern-vectors.json';
	private const CORE_FORMATS_FILE = __DIR__ . '/../../../lib/Formats/core-formats.json';

	/**
	 * @dataProvider portablePatterns
	 */
	public function testAcceptsAPatternBothEnginesReadTheSame(string $pattern): void {
		$this->assertNull(PortablePatternCheck::findIncompatibility($pattern));
		(new FormatRuleEvaluator())->assertPortablePattern($pattern);
	}

	/**
	 * @dataProvider refusedPatterns
	 */
	public function testRefusesAPatternOnlyPcreRuns(string $pattern, string $uses): void {
		$this->assertStringContainsString($uses, (string)PortablePatternCheck::findIncompatibility($pattern));
	}

	/**
	 * @dataProvider refusedPatternsWithFlags
	 */
	public function testRefusesAPatternThatOnlyDiffersWithItsFlags(string $pattern, string $flags, string $uses): void {
		$this->assertNull(PortablePatternCheck::findIncompatibility($pattern));
		$this->assertStringContainsString($uses, (string)PortablePatternCheck::findIncompatibility($pattern, $flags));
	}

	public function testTheEvaluatorRefusesAPatternOnlyPcreRuns(): void {
		$this->expectException(FormatRuleError::class);
		$this->expectExceptionMessage('possessive quantifiers');

		(new FormatRuleEvaluator())->assertValidRule(['match' => [['var' => 'value'], '^a++$']]);
	}

	public function testEveryCorePatternIsPortable(): void {
		$definitions = json_decode((string)file_get_contents(self::CORE_FORMATS_FILE), true, flags: JSON_THROW_ON_ERROR);
		foreach ($definitions as $definition) {
			array_walk_recursive($definition['rule'], function (mixed $value) use ($definition): void {
				if (is_string($value) && str_starts_with($value, '^')) {
					$this->assertNull(PortablePatternCheck::findIncompatibility($value), $definition['technicalName']);
				}
			});
		}
	}

	/**
	 * @dataProvider matchVectors
	 */
	public function testMatchesTheWayJavaScriptDoes(string $pattern, string $flags, string $value, bool $matches): void {
		$this->assertSame($matches, (new FormatRuleEvaluator())->evaluate(['match' => [['var' => 'value'], $pattern, $flags]], $value));
	}

	public function testACatastrophicPatternFailsInsteadOfHanging(): void {
		$started = microtime(true);
		try {
			(new FormatRuleEvaluator())->evaluate(['match' => [['var' => 'value'], '^(a+)+$']], str_repeat('a', 5000) . '!');
			$this->fail('A pattern that hits the backtrack limit has to fail');
		} catch (FormatRuleError $e) {
			$this->assertStringContainsString('cannot be used', $e->getMessage());
		}
		$this->assertLessThan(5, microtime(true) - $started);
	}

	/**
	 * @return iterable<string, array{string}>
	 */
	public static function portablePatterns(): iterable {
		foreach (self::vectors()['portable'] as $pattern) {
			yield $pattern => [$pattern];
		}
	}

	/**
	 * @return iterable<string, array{string, string}>
	 */
	public static function refusedPatterns(): iterable {
		foreach (self::vectors()['refused'] as $vector) {
			yield $vector['pattern'] => [$vector['pattern'], $vector['uses']];
		}
	}

	/**
	 * @return iterable<string, array{string, string, string}>
	 */
	public static function refusedPatternsWithFlags(): iterable {
		foreach (self::vectors()['refusedWithFlags'] as $vector) {
			yield $vector['pattern'] . ' /' . $vector['flags'] => [$vector['pattern'], $vector['flags'], $vector['uses']];
		}
	}

	/**
	 * @return iterable<string, array{string, string, string, bool}>
	 */
	public static function matchVectors(): iterable {
		foreach (self::vectors()['matches'] as $vector) {
			yield json_encode([$vector['pattern'], $vector['flags'], $vector['value']], JSON_THROW_ON_ERROR) => [$vector['pattern'], $vector['flags'], $vector['value'], $vector['matches']];
		}
	}

	/**
	 * @return array{portable: list<string>, refused: list<array{pattern: string, uses: string}>, matches: list<array{pattern: string, flags: string, value: string, matches: bool}>, refusedWithFlags: list<array{pattern: string, flags: string, uses: string}>}
	 */
	private static function vectors(): array {
		return json_decode((string)file_get_contents(self::VECTORS_FILE), true, flags: JSON_THROW_ON_ERROR);
	}
}
