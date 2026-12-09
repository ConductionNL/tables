<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Formats;

/**
 * Finds what in a pattern only PCRE understands, or understands differently from JavaScript, and
 * rewrites what both understand so that PCRE reads it the way JavaScript does.
 *
 * Browsers compile patterns as `new RegExp(pattern, 'u')`, which accepts far less than PCRE. The
 * server checks every pattern it stores against that dialect, as imports through occ, JSON Schema
 * or manifests have no browser to try them in. Only constructs both engines can run are let
 * through; PCRE then still has to compile the pattern.
 *
 * Some constructs compile in both engines but match different characters: `.`, `\s`, `\S`, `^`
 * and `$` with the m flag, `\w`, `\W`, `\b` and `\B` with the i flag, and back-references to
 * groups that did not take part in the match.
 * toPcre() rewrites those to JavaScript's meaning, so the server and the browser agree on every
 * value. tests/formats/pattern-vectors.json holds the cases both engines run.
 */
class PortablePatternCheck {
	/** Escapes with the same meaning in both engines, outside and inside a character class */
	private const PORTABLE_ESCAPES = ['d', 'D', 'w', 'W', 's', 'S', 't', 'n', 'f', 'r'];
	/** Characters that only mean themselves once escaped */
	private const SYNTAX_CHARACTERS = '^$\\.*+?()[]{}|/';
	/** The groups JavaScript knows besides named ones */
	private const PORTABLE_GROUP_OPENERS = ['(?:', '(?=', '(?!', '(?<=', '(?<!'];
	private const LOOKAROUND_OPENERS = ['(?=', '(?!', '(?<=', '(?<!'];
	/** How far ahead names such as (?<name> and \p{…} are read */
	private const LOOKAHEAD = 256;
	/** What JavaScript counts as the end of a line, for . and for ^ and $ with the m flag */
	private const LINE_TERMINATORS = '\n\r\x{2028}\x{2029}';
	/** What \s matches in JavaScript; PCRE without (*UCP) only knows the ASCII part */
	private const WHITESPACE = '\t\n\x{0b}\f\r \x{a0}\x{1680}\x{2000}-\x{200a}\x{2028}\x{2029}\x{202f}\x{205f}\x{3000}\x{feff}';
	/** What \w matches in JavaScript with the i flag: also ſ and the Kelvin sign, which fold to s and k */
	private const CASELESS_WORD = '\w\x{017f}\x{212a}';
	/** General categories by their short names: JavaScript also knows the long ones, PCRE does not */
	private const GENERAL_CATEGORIES = [
		'C', 'Cc', 'Cf', 'Cn', 'Co', 'Cs', 'L', 'LC', 'Ll', 'Lm', 'Lo', 'Lt', 'Lu', 'M', 'Mc', 'Me', 'Mn',
		'N', 'Nd', 'Nl', 'No', 'P', 'Pc', 'Pd', 'Pe', 'Pf', 'Pi', 'Po', 'Ps', 'S', 'Sc', 'Sk', 'Sm', 'So',
		'Z', 'Zl', 'Zp', 'Zs',
	];
	/** The binary properties JavaScript knows; PCRE refuses the ones it does not know when compiling */
	private const BINARY_PROPERTIES = [
		'ASCII', 'ASCII_Hex_Digit', 'AHex', 'Alphabetic', 'Alpha', 'Any', 'Assigned', 'Bidi_Control', 'Bidi_C',
		'Bidi_Mirrored', 'Bidi_M', 'Case_Ignorable', 'CI', 'Cased', 'Changes_When_Casefolded', 'CWCF',
		'Changes_When_Casemapped', 'CWCM', 'Changes_When_Lowercased', 'CWL', 'Changes_When_NFKC_Casefolded',
		'CWKCF', 'Changes_When_Titlecased', 'CWT', 'Changes_When_Uppercased', 'CWU', 'Dash',
		'Default_Ignorable_Code_Point', 'DI', 'Deprecated', 'Dep', 'Diacritic', 'Dia', 'Emoji', 'Emoji_Component',
		'EComp', 'Emoji_Modifier', 'EMod', 'Emoji_Modifier_Base', 'EBase', 'Emoji_Presentation', 'EPres',
		'Extended_Pictographic', 'ExtPict', 'Extender', 'Ext', 'Grapheme_Base', 'Gr_Base', 'Grapheme_Extend',
		'Gr_Ext', 'Hex_Digit', 'Hex', 'IDS_Binary_Operator', 'IDSB', 'IDS_Trinary_Operator', 'IDST',
		'ID_Continue', 'IDC', 'ID_Start', 'IDS', 'Ideographic', 'Ideo', 'Join_Control', 'Join_C',
		'Logical_Order_Exception', 'LOE', 'Lowercase', 'Lower', 'Math', 'Noncharacter_Code_Point', 'NChar',
		'Pattern_Syntax', 'Pat_Syn', 'Pattern_White_Space', 'Pat_WS', 'Quotation_Mark', 'QMark', 'Radical',
		'Regional_Indicator', 'RI', 'Sentence_Terminal', 'STerm', 'Soft_Dotted', 'SD', 'Terminal_Punctuation',
		'Term', 'Unified_Ideograph', 'UIdeo', 'Uppercase', 'Upper', 'Variation_Selector', 'VS', 'White_Space',
		'space', 'XID_Continue', 'XIDC', 'XID_Start', 'XIDS',
	];
	/**
	 * Scripts as Script=Latin or sc=Latn. PCRE also takes them without Script= and in any case,
	 * JavaScript only in the exact spelling.
	 */
	private const SCRIPT_PROPERTY = '/^(?:Script|sc|Script_Extensions|scx)=(?:[A-Z][a-z]{3}|[A-Z][a-z]+(?:_[A-Z][a-z]*)*)$/D';

	/** @var array<string, ?string> */
	private static array $translated = [];

	/**
	 * A description of the first construct JavaScript cannot run the same way, or null.
	 */
	public static function findIncompatibility(string $pattern, string $flags = ''): ?string {
		$caseless = str_contains($flags, 'i');
		$characters = mb_str_split($pattern, 1, 'UTF-8');
		$count = count($characters);
		$inClass = false;
		$classStart = 0;
		$previousWasQuantifier = false;
		$previousWasAssertion = false;
		/** @var list<bool> $groupIsLookaround */
		$groupIsLookaround = [];

		for ($i = 0; $i < $count; $i++) {
			$character = $characters[$i];
			if ($character === '\\') {
				$problem = self::checkEscape($characters, $i, $inClass, $caseless);
				if ($problem !== null) {
					return $problem;
				}
				$previousWasAssertion = !$inClass && in_array($characters[$i + 1], ['b', 'B'], true);
				$i += self::escapeLength($characters, $i) - 1;
				$previousWasQuantifier = false;
				continue;
			}

			if ($inClass) {
				if ($character === '[' && ($characters[$i + 1] ?? '') === ':') {
					return 'POSIX character classes such as [:alpha:]';
				}
				if ($character === ']' && $i > $classStart) {
					$inClass = false;
				}
				continue;
			}

			$isQuantifier = in_array($character, ['*', '+', '?'], true)
				|| ($character === '{' && self::quantifierLength($characters, $i) > 0);
			if ($isQuantifier && $previousWasAssertion) {
				return 'a quantifier after an assertion such as ^, \\b or (?=…)';
			}
			$previousWasAssertion = false;

			if ($character === '[') {
				$classStart = ($characters[$i + 1] ?? '') === '^' ? $i + 2 : $i + 1;
				if (($characters[$classStart] ?? '') === ']') {
					return 'an empty character class, or ] as its first character';
				}
				$inClass = true;
				$previousWasQuantifier = false;
				continue;
			}
			if ($character === '(') {
				$problem = self::checkGroup($characters, $i);
				if ($problem !== null) {
					return $problem;
				}
				$groupIsLookaround[] = self::opensLookaround($characters, $i);
				$previousWasQuantifier = false;
				continue;
			}
			if ($character === ')') {
				$previousWasAssertion = array_pop($groupIsLookaround) === true;
				$previousWasQuantifier = false;
				continue;
			}
			if ($character === '^' || $character === '$') {
				$previousWasAssertion = true;
				$previousWasQuantifier = false;
				continue;
			}
			if (in_array($character, ['*', '+', '?'], true)) {
				if ($previousWasQuantifier && $character === '+') {
					return 'possessive quantifiers such as a++';
				}
				// a ? after a quantifier makes it lazy, which both engines know
				$previousWasQuantifier = !($previousWasQuantifier && $character === '?');
				continue;
			}
			if ($character === '{') {
				$length = self::quantifierLength($characters, $i);
				if ($length === 0) {
					return 'a { that does not start a quantifier such as {2,4}; escape it as \\{';
				}
				$i += $length - 1;
				$previousWasQuantifier = true;
				continue;
			}
			if ($character === '}' || $character === ']') {
				return 'an unescaped ' . $character . '; escape it as \\' . $character;
			}
			$previousWasQuantifier = false;
		}
		return $inClass ? 'a character class that is not closed' : null;
	}

	/**
	 * The pattern as PCRE has to read it to match what JavaScript matches, with the flags to pass
	 * along (m is taken care of in the pattern), or null when the pattern is not portable.
	 *
	 * @return array{string, string}|null
	 */
	public static function toPcre(string $pattern, string $flags): ?array {
		$key = $flags . "\x01" . $pattern;
		if (!array_key_exists($key, self::$translated)) {
			if (count(self::$translated) >= 256) {
				self::$translated = [];
			}
			self::$translated[$key] = self::findIncompatibility($pattern, $flags) === null ? self::translate($pattern, $flags) : null;
		}
		$translated = self::$translated[$key];
		return $translated === null ? null : [$translated, str_replace('m', '', $flags)];
	}

	private static function translate(string $pattern, string $flags): string {
		$characters = mb_str_split($pattern, 1, 'UTF-8');
		$count = count($characters);
		$dotAll = str_contains($flags, 's');
		$multiline = str_contains($flags, 'm');
		$caseless = str_contains($flags, 'i');
		$inClass = false;
		$classStart = 0;
		$translated = '';

		for ($i = 0; $i < $count; $i++) {
			$character = $characters[$i];
			if ($character === '\\') {
				$length = self::escapeLength($characters, $i);
				$escape = implode('', array_slice($characters, $i, $length));
				$translated .= self::translateEscape($escape, $inClass, $caseless);
				$i += $length - 1;
				continue;
			}
			if ($inClass) {
				if ($character === ']' && $i > $classStart) {
					$inClass = false;
				}
				$translated .= $character;
				continue;
			}
			if ($character === '[') {
				$classStart = ($characters[$i + 1] ?? '') === '^' ? $i + 2 : $i + 1;
				$inClass = true;
				$translated .= $character;
				continue;
			}
			$translated .= match (true) {
				$character === '.' && !$dotAll => '[^' . self::LINE_TERMINATORS . ']',
				$character === '^' && $multiline => '(?<![^' . self::LINE_TERMINATORS . '])',
				$character === '$' && $multiline => '(?![^' . self::LINE_TERMINATORS . '])',
				default => $character,
			};
		}
		return $translated;
	}

	private static function translateEscape(string $escape, bool $inClass, bool $caseless): string {
		$letter = substr($escape, 1, 1);
		if ($caseless && $letter === 'w') {
			return $inClass ? self::CASELESS_WORD : '[' . self::CASELESS_WORD . ']';
		}
		if ($caseless && !$inClass && in_array($letter, ['W', 'b', 'B'], true)) {
			$word = '[' . self::CASELESS_WORD . ']';
			return match ($letter) {
				// findIncompatibility() refuses \W inside a class with the i flag
				'W' => '[^' . self::CASELESS_WORD . ']',
				'b' => '(?:(?<=' . $word . ')(?!' . $word . ')|(?<!' . $word . ')(?=' . $word . '))',
				'B' => '(?:(?<=' . $word . ')(?=' . $word . ')|(?<!' . $word . ')(?!' . $word . '))',
			};
		}
		if ($letter === 's') {
			return $inClass ? self::WHITESPACE : '[' . self::WHITESPACE . ']';
		}
		if ($letter === 'S') {
			// findIncompatibility() refuses \S inside a class
			return '[^' . self::WHITESPACE . ']';
		}
		// a back-reference to a group that did not take part matches the empty string in JavaScript
		if (!$inClass && preg_match('/^\\\\([1-9])$/', $escape, $match) === 1) {
			return '(?(' . $match[1] . ')' . $escape . '|)';
		}
		if (!$inClass && preg_match('/^\\\\k<([A-Za-z_][A-Za-z0-9_]*)>$/', $escape, $match) === 1) {
			return '(?(<' . $match[1] . '>)' . $escape . '|)';
		}
		return $escape;
	}

	/**
	 * @param list<string> $characters
	 */
	private static function checkEscape(array $characters, int $i, bool $inClass, bool $caseless): ?string {
		$next = $characters[$i + 1] ?? '';
		if ($next === '') {
			return 'a \\ at the end of the pattern';
		}
		if ($caseless && ($next === 'p' || $next === 'P')) {
			return '\\' . $next . '{…} with the i flag, which only JavaScript applies to properties';
		}
		if ($caseless && $next === 'W' && $inClass) {
			return '\\W inside a character class with the i flag; write the characters it should not match as [^…]';
		}
		if ($next === 'S' && $inClass) {
			return '\\S inside a character class; write the characters it should not match as [^…]';
		}
		if (in_array($next, self::PORTABLE_ESCAPES, true) || str_contains(self::SYNTAX_CHARACTERS, $next)) {
			return null;
		}
		if ($next === '-' && $inClass) {
			return null;
		}
		// \b is a word boundary outside a class and a backspace inside one, in both engines
		if ($next === 'b' || ($next === 'B' && !$inClass)) {
			return null;
		}
		if ($next === 'c' && preg_match('/^[A-Za-z]$/', $characters[$i + 2] ?? '') === 1) {
			return null;
		}
		if ($next === '0' && preg_match('/^[0-9]$/', $characters[$i + 2] ?? '') !== 1) {
			return null;
		}
		if (!$inClass && preg_match('/^[1-9]$/', $next) === 1) {
			// \10 is a back-reference in JavaScript and may be an octal escape in PCRE
			return preg_match('/^[0-9]$/', $characters[$i + 2] ?? '') === 1
				? 'a back-reference followed by a digit such as \\10; use a named group and \\k<name>'
				: null;
		}
		if ($next === 'x') {
			return self::followedBy($characters, $i + 2, '/^[0-9A-Fa-f]{2}/') ? null : '\\x{…} or \\x without two hexadecimal digits; write the character itself';
		}
		if ($next === 'u') {
			return '\\u, which only JavaScript knows; write the character itself';
		}
		if ($next === 'p' || $next === 'P') {
			return self::checkProperty($characters, $i);
		}
		if ($next === 'k' && !$inClass) {
			return self::followedBy($characters, $i + 2, '/^<[A-Za-z_][A-Za-z0-9_]*>/') ? null : '\\k without <name>';
		}
		return 'the escape \\' . $next . ', which only PCRE knows or reads differently';
	}

	/**
	 * @param list<string> $characters
	 */
	private static function checkProperty(array $characters, int $i): ?string {
		$next = $characters[$i + 1];
		$rest = implode('', array_slice($characters, $i + 2, self::LOOKAHEAD));
		if (preg_match('/^\{([A-Za-z_=]+)\}/', $rest, $match) !== 1) {
			return '\\' . $next . ' without {…}, such as \\' . $next . 'L';
		}
		$property = $match[1];
		if (in_array($property, self::GENERAL_CATEGORIES, true)
			|| in_array($property, self::BINARY_PROPERTIES, true)
			|| preg_match(self::SCRIPT_PROPERTY, $property) === 1) {
			return null;
		}
		return 'the property \\' . $next . '{' . $property . '}; use a short category such as \\' . $next . '{L} or a script such as \\' . $next . '{Script=Latin}';
	}

	/**
	 * How many characters the escape starting at $i takes, including the backslash.
	 *
	 * @param list<string> $characters
	 */
	private static function escapeLength(array $characters, int $i): int {
		$next = $characters[$i + 1] ?? '';
		$rest = implode('', array_slice($characters, $i + 2, self::LOOKAHEAD));
		return match (true) {
			$next === 'c' => 3,
			$next === 'x' => 4,
			($next === 'p' || $next === 'P') && preg_match('/^\{[A-Za-z_=]+\}/', $rest, $match) === 1 => 2 + strlen($match[0]),
			$next === 'k' && preg_match('/^<[A-Za-z_][A-Za-z0-9_]*>/', $rest, $match) === 1 => 2 + strlen($match[0]),
			default => 2,
		};
	}

	/**
	 * @param list<string> $characters
	 */
	private static function checkGroup(array $characters, int $i): ?string {
		$next = $characters[$i + 1] ?? '';
		if ($next === '*') {
			return 'verbs such as (*UCP) or (*SKIP)';
		}
		if ($next !== '?') {
			return null;
		}
		$opener = implode('', array_slice($characters, $i, 4));
		foreach (self::PORTABLE_GROUP_OPENERS as $portable) {
			if (str_starts_with($opener, $portable)) {
				return null;
			}
		}
		if (self::followedBy($characters, $i + 2, '/^<[A-Za-z_][A-Za-z0-9_]*>/')) {
			return null;
		}
		return match ($characters[$i + 2] ?? '') {
			'<' => 'a group name with other characters than A-Z, a-z, digits and _',
			'>' => 'atomic groups such as (?>…)',
			'P' => 'Python-style named groups such as (?P<name>…); use (?<name>…)',
			'\'' => 'named groups in quotes; use (?<name>…)',
			'#' => 'comments such as (?#…)',
			'|' => 'branch reset groups such as (?|…)',
			'(' => 'conditional groups such as (?(1)…)',
			'R', '&', '+', '-', '0', '1', '2', '3', '4', '5', '6', '7', '8', '9' => 'recursion and subroutine calls such as (?R)',
			default => 'inline flags such as (?i); use the flags argument of match',
		};
	}

	/**
	 * @param list<string> $characters
	 */
	private static function opensLookaround(array $characters, int $i): bool {
		$opener = implode('', array_slice($characters, $i, 4));
		foreach (self::LOOKAROUND_OPENERS as $lookaround) {
			if (str_starts_with($opener, $lookaround)) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The length of a quantifier {n}, {n,} or {n,m} starting at $i, or 0 when there is none.
	 *
	 * @param list<string> $characters
	 */
	private static function quantifierLength(array $characters, int $i): int {
		$rest = implode('', array_slice($characters, $i, 24));
		return preg_match('/^\{[0-9]+(?:,[0-9]*)?\}/', $rest, $match) === 1 ? strlen($match[0]) : 0;
	}

	/**
	 * @param list<string> $characters
	 */
	private static function followedBy(array $characters, int $from, string $pattern): bool {
		return preg_match($pattern, implode('', array_slice($characters, $from, self::LOOKAHEAD))) === 1;
	}
}
