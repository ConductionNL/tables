<?php

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Service\ColumnTypes;

use OCA\Tables\Db\Column;
use OCA\Tables\Vendor\Opis\JsonSchema\Errors\ErrorFormatter;
use OCA\Tables\Vendor\Opis\JsonSchema\Exceptions\SchemaException;
use OCA\Tables\Vendor\Opis\JsonSchema\Validator;

/**
 * Checks json cell values against the JSON Schema fragment in a column's settings.
 *
 * The validator resolves no remote or file references: a `$ref` must point inside the fragment.
 */
class JsonSchemaCheck {

	/**
	 * The key of the schema fragment in a json column's custom settings.
	 */
	public const SETTINGS_KEY = 'jsonSchema';

	/**
	 * The largest schema fragment, as JSON text, in bytes. The same limit as a json cell.
	 */
	public const MAX_BYTES = JsonBusiness::MAX_BYTES;

	/**
	 * Keywords whose value is one schema (or, for `items` in older drafts, a list of schemas).
	 */
	private const SCHEMA_KEYWORDS = ['additionalProperties', 'unevaluatedProperties', 'items', 'additionalItems', 'unevaluatedItems', 'contains', 'propertyNames', 'not', 'if', 'then', 'else', 'contentSchema'];

	/**
	 * Keywords whose value is a list of schemas.
	 */
	private const SCHEMA_LIST_KEYWORDS = ['allOf', 'anyOf', 'oneOf', 'prefixItems'];

	/**
	 * Keywords whose value maps names to schemas.
	 */
	private const SCHEMA_MAP_KEYWORDS = ['properties', 'patternProperties', '$defs', 'definitions', 'dependentSchemas', 'dependencies'];

	/**
	 * Why a fragment cannot be used as a JSON Schema, or null when it can.
	 *
	 * Every nested schema is parsed, and every reference must resolve inside the fragment.
	 */
	public function fragmentProblem(mixed $fragment): ?string {
		if (!is_array($fragment) || ($fragment !== [] && array_is_list($fragment))) {
			return 'must be a JSON object';
		}

		$json = json_encode($fragment);
		if ($json === false) {
			return 'is not valid JSON';
		}

		if (strlen($json) > self::MAX_BYTES) {
			return 'holds more than ' . self::MAX_BYTES . ' bytes';
		}

		$root = $this->schemaObject($json);
		$validator = new Validator();
		try {
			$validator->validate(null, $root);
			foreach ($this->subschemas($root) as $subschema) {
				$reference = $this->outsideReference($subschema);
				if ($reference !== null) {
					return 'refers to ' . $reference . ', outside the schema';
				}
				$validator->loader()->loadObjectSchema($subschema)->validate($validator->createContext(null));
			}
		} catch (SchemaException $e) {
			return $e->getMessage();
		}

		return null;
	}

	/**
	 * Why a JSON text does not match the column's fragment, or null when it matches or the column has none.
	 *
	 * A stored fragment that is not usable refuses every value.
	 */
	public function valueProblem(string $jsonText, Column $column): ?string {
		$fragment = $column->getCustomSettingsArray()[self::SETTINGS_KEY] ?? null;
		if ($fragment === null) {
			return null;
		}

		$fragmentProblem = $this->fragmentProblem($fragment);
		if ($fragmentProblem !== null) {
			return 'the JSON Schema of the column is not usable: ' . $fragmentProblem;
		}

		try {
			$result = (new Validator())->validate(json_decode($jsonText, false), $this->schemaObject((string)json_encode($fragment)));
		} catch (SchemaException $e) {
			return 'the JSON Schema of the column is not usable: ' . $e->getMessage();
		}
		if ($result->isValid()) {
			return null;
		}

		$error = $result->error();
		if ($error === null) {
			return 'does not match the schema';
		}

		while ($error->subErrors() !== []) {
			$error = $error->subErrors()[0];
		}

		$path = '/' . implode('/', $error->data()->fullPath());
		return $path . ': ' . (new ErrorFormatter())->formatErrorMessage($error);
	}

	/**
	 * Every schema object nested in a schema, found through the keywords that hold schemas.
	 *
	 * @return list<object>
	 */
	private function subschemas(object $schema): array {
		$found = [];
		foreach ((array)$schema as $keyword => $value) {
			$children = match (true) {
				in_array($keyword, self::SCHEMA_KEYWORDS, true) => is_array($value) ? $value : [$value],
				in_array($keyword, self::SCHEMA_LIST_KEYWORDS, true) => is_array($value) ? $value : [],
				in_array($keyword, self::SCHEMA_MAP_KEYWORDS, true) => is_object($value) ? array_values((array)$value) : [],
				default => [],
			};
			foreach ($children as $child) {
				if (is_object($child)) {
					$found[] = $child;
					array_push($found, ...$this->subschemas($child));
				}
			}
		}
		return $found;
	}

	/**
	 * The reference of a schema object that does not point inside the fragment, or null.
	 */
	private function outsideReference(object $schema): ?string {
		foreach (['$ref', '$dynamicRef', '$recursiveRef'] as $keyword) {
			$reference = $schema->{$keyword} ?? null;
			if (is_string($reference) && !str_starts_with($reference, '#')) {
				return $reference;
			}
		}
		return null;
	}

	/**
	 * The fragment as the object tree the validator reads; an empty top level reads as an empty object.
	 */
	private function schemaObject(string $json): object {
		$decoded = json_decode($json, false);
		return is_object($decoded) ? $decoded : new \stdClass();
	}
}
