<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Model;

use InvalidArgumentException;
use JsonException;
use JsonSerializable;
use OCA\Tables\ResponseDefinitions;
use OCP\Server;
use Psr\Log\LoggerInterface;

/**
 * The fields of a form page: the columns of its table it asks for, grouped into steps
 * in the order they are shown, and what the page does after a row was created.
 *
 * @psalm-import-type TablesFormConfig from ResponseDefinitions
 */
final class FormConfig implements JsonSerializable {
	public const AFTER_SUBMIT_CONFIRM = 'confirm';
	public const AFTER_SUBMIT_OPEN_ROW = 'open';
	public const MAX_STEPS = 20;
	public const MAX_COLUMNS = 100;
	public const STEP_TITLE_MAX_LENGTH = 200;
	public const CONFIRMATION_MAX_LENGTH = 2000;

	/**
	 * @param list<array{title: ?string, columns: list<int>}> $steps
	 */
	private function __construct(
		private readonly array $steps,
		private readonly string $afterSubmit,
		private readonly ?string $confirmation,
	) {
	}

	/**
	 * @throws InvalidArgumentException
	 */
	public static function createFromInputArray(mixed $input): self {
		if (!is_array($input)) {
			throw new InvalidArgumentException('The form configuration is an object with steps.');
		}
		$rawSteps = $input['steps'] ?? null;
		if (!is_array($rawSteps) || !array_is_list($rawSteps) || $rawSteps === []) {
			throw new InvalidArgumentException('A form has 1 to ' . self::MAX_STEPS . ' steps.');
		}
		if (count($rawSteps) > self::MAX_STEPS) {
			throw new InvalidArgumentException('A form has 1 to ' . self::MAX_STEPS . ' steps.');
		}

		$steps = [];
		$seen = [];
		foreach ($rawSteps as $index => $rawStep) {
			$number = $index + 1;
			if (!is_array($rawStep)) {
				throw new InvalidArgumentException('Step ' . $number . ' is an object with columns.');
			}
			$columns = $rawStep['columns'] ?? null;
			if (!is_array($columns) || !array_is_list($columns) || $columns === []) {
				throw new InvalidArgumentException('Step ' . $number . ' lists at least one column.');
			}
			foreach ($columns as $columnId) {
				if (!is_int($columnId) || $columnId < 1) {
					throw new InvalidArgumentException('Step ' . $number . ' lists a column that is not a column id.');
				}
				if (isset($seen[$columnId])) {
					throw new InvalidArgumentException('Column ' . $columnId . ' is listed more than once in the form.');
				}
				$seen[$columnId] = true;
			}
			$steps[] = ['title' => self::optionalText($rawStep['title'] ?? null, self::STEP_TITLE_MAX_LENGTH, 'The title of step ' . $number), 'columns' => $columns];
		}
		if (count($seen) > self::MAX_COLUMNS) {
			throw new InvalidArgumentException('A form lists at most ' . self::MAX_COLUMNS . ' columns.');
		}

		$afterSubmit = $input['afterSubmit'] ?? self::AFTER_SUBMIT_CONFIRM;
		if ($afterSubmit !== self::AFTER_SUBMIT_CONFIRM && $afterSubmit !== self::AFTER_SUBMIT_OPEN_ROW) {
			throw new InvalidArgumentException('After a submit a form shows a confirmation (' . self::AFTER_SUBMIT_CONFIRM . ') or opens the row (' . self::AFTER_SUBMIT_OPEN_ROW . ').');
		}

		return new self($steps, $afterSubmit, self::optionalText($input['confirmation'] ?? null, self::CONFIRMATION_MAX_LENGTH, 'The confirmation'));
	}

	/**
	 * Reads the stored text of a page. Stored text was validated when it was written; use
	 * decode() where a stale or broken text must not fail the caller.
	 *
	 * @throws JsonException when the text is not JSON
	 * @throws InvalidArgumentException when it no longer passes the rules
	 */
	public static function fromJson(string $json): self {
		return self::createFromInputArray(json_decode($json, true, 8, JSON_THROW_ON_ERROR));
	}

	/**
	 * Reads the stored text of a page for a response or a cleanup: text that is empty, is not
	 * JSON or no longer passes the rules gives null and a warning in the log, so one stale form
	 * does not fail the read of everything around it.
	 *
	 * @param int|null $pageId the page the text belongs to, named in the warning
	 */
	public static function decode(?string $json, ?int $pageId = null): ?self {
		if ($json === null || $json === '') {
			return null;
		}
		try {
			return self::fromJson($json);
		} catch (\JsonException|InvalidArgumentException $e) {
			Server::get(LoggerInterface::class)->warning('The stored form of page {pageId} no longer reads and is skipped: {reason}', [
				'app' => 'tables',
				'pageId' => $pageId ?? 'unknown',
				'reason' => $e->getMessage(),
			]);
			return null;
		}
	}

	/**
	 * @return list<int> the column ids in the order the form shows them
	 */
	public function getColumnIds(): array {
		return array_merge(...array_map(static fn (array $step): array => $step['columns'], $this->steps));
	}

	/**
	 * A copy without the given columns, and without the steps that are left empty. Null
	 * when no column is left.
	 *
	 * @param list<int> $columnIds
	 */
	public function withoutColumns(array $columnIds): ?self {
		$steps = [];
		foreach ($this->steps as $step) {
			$columns = array_values(array_diff($step['columns'], $columnIds));
			if ($columns !== []) {
				$steps[] = ['title' => $step['title'], 'columns' => $columns];
			}
		}
		return $steps === [] ? null : new self($steps, $this->afterSubmit, $this->confirmation);
	}

	/**
	 * A copy whose column ids are swapped for the ids they map to, as after an import. A
	 * column without a new id is left out, a step left empty goes, and null is returned
	 * when no column is left.
	 *
	 * @param array<array-key, int> $newIds new column ids by old column id
	 */
	public function withColumnsMapped(array $newIds): ?self {
		$steps = [];
		foreach ($this->steps as $step) {
			$columns = [];
			foreach ($step['columns'] as $columnId) {
				if (isset($newIds[$columnId])) {
					$columns[] = $newIds[$columnId];
				}
			}
			if ($columns !== []) {
				$steps[] = ['title' => $step['title'], 'columns' => $columns];
			}
		}
		return $steps === [] ? null : new self($steps, $this->afterSubmit, $this->confirmation);
	}

	public function toJson(): string {
		return json_encode($this->jsonSerialize(), JSON_THROW_ON_ERROR);
	}

	/**
	 * @return TablesFormConfig
	 */
	public function jsonSerialize(): array {
		return ['steps' => $this->steps, 'afterSubmit' => $this->afterSubmit, 'confirmation' => $this->confirmation];
	}

	/**
	 * @throws InvalidArgumentException
	 */
	private static function optionalText(mixed $value, int $maxLength, string $what): ?string {
		if ($value === null) {
			return null;
		}
		if (!is_string($value) || mb_strlen($value) > $maxLength) {
			throw new InvalidArgumentException($what . ' is text of at most ' . $maxLength . ' characters.');
		}
		$value = trim($value);
		return $value === '' ? null : $value;
	}
}
