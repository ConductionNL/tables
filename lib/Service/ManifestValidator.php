<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Service;

/**
 * Checks a value against the subset of JSON Schema the manifest schema uses:
 * `type` (one or a list), `required`, `properties`, `additionalProperties` (false or a
 * schema), `items`, `enum`, `const`, `pattern`, `minimum`, `maxLength`, `$ref` to
 * `#/$defs/...` and `oneOf`. Any other keyword is ignored.
 */
class ManifestValidator {
	/**
	 * @param array<string, mixed> $schema
	 * @return list<string> the errors, each prefixed with the JSON pointer of the value
	 */
	public function validate(mixed $value, array $schema): array {
		$errors = [];
		$this->check(self::normalize($value), $schema, $schema, '', $errors);
		return $errors;
	}

	/**
	 * Objects as arrays with string keys, so `(object)[]` and `[]` read alike.
	 */
	private static function normalize(mixed $value): mixed {
		if ($value instanceof \stdClass) {
			$value = (array)$value;
			return ['__object' => true] + array_map(self::normalize(...), $value);
		}
		if (is_array($value)) {
			return array_map(self::normalize(...), $value);
		}
		return $value;
	}

	/**
	 * @param array<string, mixed> $schema
	 * @param array<string, mixed> $root
	 * @param list<string> $errors
	 */
	private function check(mixed $value, array $schema, array $root, string $path, array &$errors): void {
		if (isset($schema['$ref'])) {
			$name = substr((string)$schema['$ref'], strlen('#/$defs/'));
			$schema = ($root['$defs'][$name] ?? []) + array_diff_key($schema, ['$ref' => true]);
		}
		if (isset($schema['oneOf'])) {
			$matches = 0;
			foreach ($schema['oneOf'] as $option) {
				$sub = [];
				$this->check($value, $option, $root, $path, $sub);
				$matches += $sub === [] ? 1 : 0;
			}
			if ($matches !== 1) {
				$errors[] = ($path ?: '/') . ': must match exactly one of ' . count($schema['oneOf']) . ' options, matches ' . $matches;
				return;
			}
		}
		if (isset($schema['type'])) {
			$types = (array)$schema['type'];
			$actual = $value === [] && in_array('object', $types, true) ? 'object' : self::typeOf($value);
			if (!in_array($actual, $types, true) && !($actual === 'integer' && in_array('number', $types, true))) {
				$errors[] = ($path ?: '/') . ': expected ' . implode('|', $types) . ', got ' . $actual;
				return;
			}
		}
		if (array_key_exists('const', $schema) && $value !== $schema['const']) {
			$errors[] = ($path ?: '/') . ': must be ' . json_encode($schema['const']);
		}
		if (isset($schema['enum']) && !in_array($value, $schema['enum'], true)) {
			$errors[] = ($path ?: '/') . ': must be one of ' . json_encode($schema['enum']);
		}
		if (is_string($value)) {
			if (isset($schema['pattern']) && !preg_match('/' . str_replace('/', '\/', $schema['pattern']) . '/u', $value)) {
				$errors[] = ($path ?: '/') . ': does not match ' . $schema['pattern'];
			}
			if (isset($schema['maxLength']) && mb_strlen($value) > $schema['maxLength']) {
				$errors[] = ($path ?: '/') . ': longer than ' . $schema['maxLength'];
			}
		}
		if ((is_int($value) || is_float($value)) && isset($schema['minimum']) && $value < $schema['minimum']) {
			$errors[] = ($path ?: '/') . ': below ' . $schema['minimum'];
		}
		if (self::typeOf($value) === 'object') {
			$object = array_diff_key((array)$value, ['__object' => true]);
			foreach ($schema['required'] ?? [] as $key) {
				if (!array_key_exists($key, $object)) {
					$errors[] = ($path ?: '/') . ': missing ' . $key;
				}
			}
			foreach ($object as $key => $item) {
				$sub = $path . '/' . $key;
				if (isset($schema['properties'][$key])) {
					$this->check($item, $schema['properties'][$key], $root, $sub, $errors);
				} elseif (($schema['additionalProperties'] ?? true) === false) {
					$errors[] = $sub . ': not allowed';
				} elseif (is_array($schema['additionalProperties'] ?? null)) {
					$this->check($item, $schema['additionalProperties'], $root, $sub, $errors);
				}
			}
		}
		if (self::typeOf($value) === 'array' && isset($schema['items'])) {
			foreach ($value as $index => $item) {
				$this->check($item, $schema['items'], $root, $path . '/' . $index, $errors);
			}
		}
	}

	private static function typeOf(mixed $value): string {
		return match (true) {
			$value === null => 'null',
			is_bool($value) => 'boolean',
			is_int($value) => 'integer',
			is_float($value) => 'number',
			is_string($value) => 'string',
			is_array($value) && isset($value['__object']) => 'object',
			is_array($value) && ($value === [] || array_is_list($value)) => 'array',
			is_array($value) => 'object',
			default => 'unknown',
		};
	}
}
