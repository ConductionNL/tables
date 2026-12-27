<?php

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Service\ColumnTypes;

use OCA\Tables\Db\Column;
use OCA\Tables\Errors\BadRequestError;
use OCP\IL10N;
use Psr\Log\LoggerInterface;

class JsonBusiness extends SuperBusiness {

	/**
	 * The largest json cell, as JSON text, in bytes. The same limit as widget settings.
	 */
	public const MAX_BYTES = 60000;

	public function __construct(
		LoggerInterface $logger,
		private readonly IL10N $n,
		private readonly JsonSchemaCheck $schemaCheck = new JsonSchemaCheck(),
	) {
		parent::__construct($logger);
	}

	/**
	 * A string must hold JSON; any other value is already a JSON value.
	 */
	public function canBeParsed($value, Column $column): bool {
		return $this->jsonText($value) !== null;
	}

	public function validateValue(mixed $value, Column $column, string $userId, int $tableId, ?int $rowId): void {
		$json = $this->jsonText($value);
		if ($json === null) {
			throw new BadRequestError(
				'Column "' . $column->getTitle() . '" needs a valid JSON value.',
				translatedMessage: $this->n->t('Column "%s" needs a valid JSON value.', [$column->getTitle()]),
			);
		}

		if (strlen($json) > self::MAX_BYTES) {
			throw new BadRequestError(
				'Column "' . $column->getTitle() . '" holds at most ' . self::MAX_BYTES . ' bytes of JSON.',
				translatedMessage: $this->n->t('Column "%1$s" holds at most %2$s bytes of JSON.', [$column->getTitle(), (string)self::MAX_BYTES]),
			);
		}

		$problem = $this->schemaCheck->valueProblem($json, $column);
		if ($problem !== null) {
			throw new BadRequestError(
				'Column "' . $column->getTitle() . '" does not match its JSON Schema: ' . $problem,
				translatedMessage: $this->n->t('Column "%1$s" does not match its JSON Schema: %2$s', [$column->getTitle(), $problem]),
			);
		}
	}

	/**
	 * The value as JSON text, or null when a string does not parse as JSON.
	 */
	private function jsonText(mixed $value): ?string {
		if (is_string($value)) {
			json_decode($value);
			return json_last_error() === JSON_ERROR_NONE ? $value : null;
		}

		$json = json_encode($value);
		return $json === false ? null : $json;
	}
}
