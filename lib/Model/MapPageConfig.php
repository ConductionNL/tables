<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Model;

use OCA\Tables\Db\Page;
use OCA\Tables\Errors\BadRequestError;

/**
 * The config of a map page: the table or view it shows (`nodeRelId`, null while none is
 * chosen) and the settings of the map widget it draws, which the page service checks
 * against the same schema as a map widget on a grid page.
 */
final class MapPageConfig implements PageConfig {
	private const SHAPE = 'The config of a map page is {nodeRelId, map}: the nodeRelId of a table or view of the application or null, and the settings of a map as an object.';

	/**
	 * @param array<string, mixed> $map
	 */
	private function __construct(
		public readonly ?int $nodeRelId,
		public readonly array $map,
	) {
	}

	/**
	 * @throws BadRequestError
	 */
	public static function fromInputArray(mixed $config): self {
		if (!is_array($config) || !array_key_exists('nodeRelId', $config) || array_diff(array_keys($config), ['nodeRelId', 'map']) !== []) {
			throw new BadRequestError(self::SHAPE);
		}
		$nodeRelId = $config['nodeRelId'];
		if ($nodeRelId !== null && (!is_int($nodeRelId) || $nodeRelId < 1)) {
			throw new BadRequestError(self::SHAPE);
		}
		$map = $config['map'] ?? [];
		if (!is_array($map) || ($map !== [] && array_is_list($map))) {
			throw new BadRequestError(self::SHAPE);
		}
		return new self($nodeRelId, $map);
	}

	/**
	 * The config as stored, or null when it does not read as map config.
	 *
	 * @param array<string, mixed>|null $stored
	 */
	public static function fromStored(?array $stored): ?self {
		try {
			return $stored === null ? null : self::fromInputArray($stored);
		} catch (BadRequestError) {
			return null;
		}
	}

	public static function empty(): self {
		return new self(null, []);
	}

	/**
	 * The same config with the map settings the page service sanitized.
	 *
	 * @param array<string, mixed> $map
	 */
	public function withMap(array $map): self {
		return new self($this->nodeRelId, $map);
	}

	public function withNodeRelId(?int $nodeRelId): self {
		return new self($nodeRelId, $this->map);
	}

	public function pageType(): string {
		return Page::TYPE_MAP;
	}

	public function toArray(): array {
		return ['nodeRelId' => $this->nodeRelId, 'map' => $this->map];
	}
}
