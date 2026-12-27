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
	 * Why a fragment cannot be used as a JSON Schema, or null when it can.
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

		try {
			(new Validator())->validate(null, $this->schemaObject($json));
		} catch (SchemaException $e) {
			return $e->getMessage();
		}

		return null;
	}

	/**
	 * Why a JSON text does not match the column's fragment, or null when it matches or the column has none.
	 */
	public function valueProblem(string $jsonText, Column $column): ?string {
		$fragment = $column->getCustomSettingsArray()[self::SETTINGS_KEY] ?? null;
		if ($fragment === null || $this->fragmentProblem($fragment) !== null) {
			return null;
		}

		$result = (new Validator())->validate(json_decode($jsonText, false), $this->schemaObject((string)json_encode($fragment)));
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
	 * The fragment as the object tree the validator reads; an empty top level reads as an empty object.
	 */
	private function schemaObject(string $json): object {
		$decoded = json_decode($json, false);
		return is_object($decoded) ? $decoded : new \stdClass();
	}
}
