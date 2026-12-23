<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Formats;

use OCA\Tables\Errors\FormatRuleError;
use OCA\Tables\Vendor\JWadhams\JsonLogic;
use Throwable;

/**
 * Evaluates format rules against a value, which rules read as {"var": "value"}.
 *
 * Rules are JSON Logic with three extra operations, match, chars and indexOf. substr, === and !==
 * are replaced so that they give the same results as src/shared/utils/formatRules.js: strings are
 * sequences of Unicode code points and an integer equals the same float. Both evaluators run the
 * vectors in tests/formats/format-vectors.json. The log operation is refused.
 *
 * This evaluator is authoritative; the one in the browser only gives early feedback. Patterns
 * mean the same in both: assertValidRule() and assertPortablePattern() refuse a pattern that
 * PortablePatternCheck finds JavaScript cannot run the same way, such as \A, POSIX classes and
 * inline flags, and matching rewrites a pattern with PortablePatternCheck::toPcre(), so that ., \s
 * and the other constructs PCRE reads differently match what they match in JavaScript. The library
 * operations ==, in, %, /, cat, max and var with a dotted path into a string differ: they
 * follow PHP's rules here and JavaScript's there. Rules other than the shipped ones have to stay
 * within what the vectors cover for those.
 */
class FormatRuleEvaluator {
	private const PATTERN_DELIMITER = "\x01";
	private const ALLOWED_PATTERN_FLAGS = '/^(?!.*(.).*\1)[ims]*$/';
	/**
	 * Patterns come from administrators and from anyone who manages a column, and run on every
	 * stored value when a column's criteria change, so a pattern that backtracks without end
	 * fails a value after at most this many steps instead of after PHP's default of a million.
	 */
	private const PATTERN_BACKTRACK_LIMIT = 100000;
	/**
	 * Operations a stored rule may use. log has side effects, and the method operation of
	 * json-logic-js calls arbitrary methods in the browser, so neither is allowed.
	 */
	private const ALLOWED_OPERATIONS = [
		'==', '===', '!=', '!==', '>', '>=', '<', '<=', '!!', '!', 'and', 'or', 'if', '?:',
		'+', '-', '*', '/', '%', 'min', 'max',
		'var', 'missing', 'missing_some', 'in', 'cat', 'substr', 'merge',
		'map', 'filter', 'reduce', 'all', 'none', 'some',
		'match', 'chars', 'indexOf',
	];

	private static bool $operationsRegistered = false;

	/**
	 * @param array<string, mixed> $rule
	 * @throws FormatRuleError
	 */
	public function evaluate(array $rule, mixed $value): bool {
		return JsonLogic::truthy($this->apply($rule, $value));
	}

	/**
	 * Returns what the rule evaluates to, without reducing it to a boolean.
	 *
	 * @param array<string, mixed> $rule
	 * @throws FormatRuleError
	 */
	public function apply(array $rule, mixed $value): mixed {
		// registered here rather than in a constructor: the server may hand out a lazy instance whose
		// constructor only runs once a property is read, and this class has none
		self::registerOperations();
		try {
			return JsonLogic::apply($rule, ['value' => $value]);
		} catch (FormatRuleError $e) {
			throw $e;
		} catch (Throwable $e) {
			throw new FormatRuleError('The format rule cannot be evaluated: ' . $e->getMessage(), 0, $e);
		}
	}

	/**
	 * A rule has to be a JSON Logic object that only uses allowed operations, with patterns
	 * that compile. Whether it accepts the right values is up to its author.
	 *
	 * @param array<array-key, mixed> $rule
	 * @throws FormatRuleError
	 */
	public function assertValidRule(array $rule): void {
		if (!JsonLogic::is_logic($rule)) {
			throw new FormatRuleError('A rule has to be an object with exactly one operation.');
		}
		$this->assertValidLogic($rule);
	}

	/**
	 * A pattern has to mean the same in the browser and on the server, and compile in both.
	 *
	 * @throws FormatRuleError
	 */
	public function assertPortablePattern(string $pattern, string $flags = ''): void {
		$incompatibility = PortablePatternCheck::findIncompatibility($pattern, $flags);
		if ($incompatibility !== null) {
			throw new FormatRuleError('The pattern ' . $pattern . ' uses ' . $incompatibility . ', which browsers cannot run the same way.');
		}
		self::matchPattern('', $pattern, $flags);
	}

	/**
	 * @throws FormatRuleError
	 */
	private function assertValidLogic(mixed $logic): void {
		if (!is_array($logic)) {
			return;
		}
		if (!JsonLogic::is_logic($logic)) {
			foreach ($logic as $item) {
				$this->assertValidLogic($item);
			}
			return;
		}
		$operation = (string)array_key_first($logic);
		if (!in_array($operation, self::ALLOWED_OPERATIONS, true)) {
			throw new FormatRuleError('The operation ' . $operation . ' cannot be used in a rule.');
		}
		$arguments = is_array($logic[$operation]) && !JsonLogic::is_logic($logic[$operation]) ? $logic[$operation] : [$logic[$operation]];
		if ($operation === 'match' && isset($arguments[1]) && is_string($arguments[1])) {
			$this->assertPortablePattern($arguments[1], is_string($arguments[2] ?? null) ? $arguments[2] : '');
		}
		foreach ($arguments as $argument) {
			$this->assertValidLogic($argument);
		}
	}

	private static function registerOperations(): void {
		if (self::$operationsRegistered) {
			return;
		}
		JsonLogic::add_operation('match', self::matchPattern(...));
		JsonLogic::add_operation('chars', self::chars(...));
		JsonLogic::add_operation('indexOf', self::indexOf(...));
		JsonLogic::add_operation('substr', self::substr(...));
		JsonLogic::add_operation('===', self::strictEquals(...));
		JsonLogic::add_operation('!==', static fn (mixed $a, mixed $b): bool => !self::strictEquals($a, $b));
		// the library's log writes its argument to the server log, which a stored rule must not do
		JsonLogic::add_operation('log', static function (): never {
			throw new FormatRuleError('Unrecognized operation log');
		});
		self::$operationsRegistered = true;
	}

	/**
	 * Whether a string value matches an unanchored pattern, the way JavaScript matches it: a
	 * portable pattern is rewritten by PortablePatternCheck::toPcre() first. $ only matches at the
	 * very end unless the m flag is given. Values that are not strings never match.
	 *
	 * @throws FormatRuleError
	 */
	private static function matchPattern(mixed $value, mixed $pattern, mixed $flags = ''): bool {
		if (!is_string($pattern) || str_contains($pattern, self::PATTERN_DELIMITER)) {
			throw new FormatRuleError('match expects a pattern string');
		}
		if (!is_string($flags) || preg_match(self::ALLOWED_PATTERN_FLAGS, $flags) !== 1) {
			throw new FormatRuleError('match only accepts the flags i, m and s, each at most once');
		}
		if (!is_string($value)) {
			return false;
		}

		[$pcrePattern, $pcreFlags] = PortablePatternCheck::toPcre($pattern, $flags) ?? [$pattern, $flags];
		$previousBacktrackLimit = ini_get('pcre.backtrack_limit');
		$backtrackLimit = $previousBacktrackLimit === false ? self::PATTERN_BACKTRACK_LIMIT : min((int)$previousBacktrackLimit, self::PATTERN_BACKTRACK_LIMIT);
		ini_set('pcre.backtrack_limit', (string)$backtrackLimit);
		try {
			$result = @preg_match(self::PATTERN_DELIMITER . '(*UTF)' . $pcrePattern . self::PATTERN_DELIMITER . 'D' . $pcreFlags, $value);
		} finally {
			if ($previousBacktrackLimit !== false) {
				ini_set('pcre.backtrack_limit', $previousBacktrackLimit);
			}
		}
		if ($result === false) {
			if (preg_last_error() === PREG_BAD_UTF8_ERROR) {
				return false;
			}
			throw new FormatRuleError('The pattern ' . $pattern . ' cannot be used: ' . preg_last_error_msg());
		}
		return $result === 1;
	}

	/**
	 * @return list<string>
	 */
	private static function chars(mixed $value): array {
		return is_string($value) ? mb_str_split($value, 1, 'UTF-8') : [];
	}

	/**
	 * Position of the needle in a string (counted in code points) or in a list, or -1.
	 */
	private static function indexOf(mixed $haystack, mixed $needle): int {
		if (is_string($haystack)) {
			if (!is_string($needle)) {
				return -1;
			}
			$position = mb_strpos($haystack, $needle, 0, 'UTF-8');
			return $position === false ? -1 : $position;
		}
		if (is_array($haystack)) {
			foreach (array_values($haystack) as $index => $item) {
				if (self::strictEquals($item, $needle)) {
					return $index;
				}
			}
		}
		return -1;
	}

	/**
	 * A negative start counts from the end; a negative length leaves that many code points off the end.
	 * Sources other than strings and numbers count as an empty string.
	 */
	private static function substr(mixed $source, mixed $start = 0, mixed $length = null): string {
		$string = is_string($source) || is_int($source) || is_float($source) ? (string)$source : '';
		return mb_substr($string, (int)$start, $length === null ? null : (int)$length, 'UTF-8');
	}

	private static function strictEquals(mixed $a, mixed $b): bool {
		if ((is_int($a) || is_float($a)) && (is_int($b) || is_float($b))) {
			return $a == $b;
		}
		return $a === $b;
	}
}
