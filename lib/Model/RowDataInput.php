<?php

/**
 * SPDX-FileCopyrightText: 2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Model;

use ArrayAccess;
use Iterator;
use OCA\Tables\Errors\BadRequestError;
use function array_key_exists;
use function ctype_digit;
use function current;
use function key;
use function next;
use function reset;
use function sprintf;

/**
 * @template-implements ArrayAccess<mixed, array{'columnId': int, 'value': mixed}>
 * @template-implements Iterator<mixed, array{'columnId': int, 'value': mixed}>
 */
class RowDataInput implements ArrayAccess, Iterator {
	protected const DATA_KEY = 'columnId';
	protected const DATA_VAL = 'value';
	/** @psalm-var array<array{'columnId': int, 'value': mixed}> */
	protected array $data = [];

	/**
	 * @param array|float|int|null|string $value
	 */
	public function add(int $columnId, array|string|int|float|null $value): self {
		$this->data[] = [self::DATA_KEY => $columnId, self::DATA_VAL => $value];
		return $this;
	}

	public function offsetExists(mixed $offset): bool {
		foreach ($this->data as $data) {
			if ($data[self::DATA_KEY] === $offset[self::DATA_KEY]) {
				return true;
			}
		}
		return false;
	}

	public function offsetGet(mixed $offset): mixed {
		return $this->data[$offset];
	}

	public function offsetSet(mixed $offset, mixed $value): void {
		$this->data[$offset] = $value;
	}

	public function offsetUnset(mixed $offset): void {
		if (isset($this->data[$offset])) {
			unset($this->data[$offset]);
		}
	}

	public function hasColumn(int $columnId): bool {
		foreach ($this->data as $data) {
			if ($data[self::DATA_KEY] === $columnId) {
				return true;
			}
		}
		return false;
	}

	public function current(): mixed {
		return current($this->data);
	}

	public function next(): void {
		next($this->data);
	}

	public function key(): mixed {
		return key($this->data);
	}

	public function valid(): bool {
		return $this->key() !== null;
	}

	public function rewind(): void {
		reset($this->data);
	}

	/**
	 * Takes the cells either as a list of {columnId, value} objects, or keyed by column id
	 * as row create and the OpenAPI document describe them. The form is decided once for the
	 * whole array, so a keyed value that happens to hold a columnId key stays that value.
	 *
	 * @throws BadRequestError when a key is no column id
	 */
	public static function fromArray(array $data): self {
		$newRowData = new RowDataInput();
		if (self::isListForm($data)) {
			foreach ($data as $entry) {
				$newRowData->add((int)$entry[self::DATA_KEY], $entry[self::DATA_VAL] ?? null);
			}
			return $newRowData;
		}
		foreach ($data as $key => $value) {
			if (!is_int($key) && !ctype_digit($key)) {
				throw new BadRequestError(sprintf('%s is not a column id.', $key));
			}
			$newRowData->add((int)$key, $value);
		}
		return $newRowData;
	}

	/**
	 * Whether the cells are a list in which every entry is a {columnId, value} object.
	 */
	private static function isListForm(array $data): bool {
		if ($data === [] || !array_is_list($data)) {
			return false;
		}
		foreach ($data as $entry) {
			if (!is_array($entry) || !array_key_exists(self::DATA_KEY, $entry)) {
				return false;
			}
		}
		return true;
	}
}
