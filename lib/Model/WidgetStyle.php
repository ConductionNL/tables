<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Model;

use InvalidArgumentException;
use JsonSerializable;

/**
 * A widget's background and border, each a colour of the Nextcloud theme or none.
 * Free colour values are refused so pages stay in the theme and keep its contrast.
 */
final class WidgetStyle implements JsonSerializable {
	public const THEME_COLORS = ['primary', 'success', 'warning', 'error', 'background-dark'];

	private const PARTS = ['background', 'border'];

	private function __construct(
		public readonly ?string $background,
		public readonly ?string $border,
	) {
	}

	/**
	 * @param mixed $input `{background?, border?}` with theme colour names or null
	 * @throws InvalidArgumentException when the input is not an object of known parts and theme colours
	 */
	public static function createFromInputArray(mixed $input): self {
		if ($input === null) {
			return new self(null, null);
		}
		if (!is_array($input) || ($input !== [] && array_is_list($input))) {
			throw new InvalidArgumentException('A widget style must be an object.');
		}
		$unknown = array_diff(array_keys($input), self::PARTS);
		if ($unknown !== []) {
			throw new InvalidArgumentException('A widget style has no part ' . implode(', ', $unknown) . '.');
		}
		return new self(
			self::themeColor('background', $input['background'] ?? null),
			self::themeColor('border', $input['border'] ?? null),
		);
	}

	/**
	 * Reads a stored style; a stored value that is no longer valid reads as no style,
	 * since a style only changes how a widget is drawn.
	 */
	public static function fromStored(?string $json): self {
		if ($json === null || $json === '') {
			return new self(null, null);
		}
		try {
			return self::createFromInputArray(json_decode($json, true, 4, JSON_THROW_ON_ERROR));
		} catch (\JsonException|InvalidArgumentException) {
			return new self(null, null);
		}
	}

	public function isEmpty(): bool {
		return $this->background === null && $this->border === null;
	}

	/**
	 * @return array{background: ?string, border: ?string}
	 */
	public function jsonSerialize(): array {
		return ['background' => $this->background, 'border' => $this->border];
	}

	private static function themeColor(string $part, mixed $value): ?string {
		if ($value === null || $value === '') {
			return null;
		}
		if (!is_string($value) || !in_array($value, self::THEME_COLORS, true)) {
			throw new InvalidArgumentException('The widget ' . $part . ' must be one of the theme colours ' . implode(', ', self::THEME_COLORS) . '.');
		}
		return $value;
	}
}
