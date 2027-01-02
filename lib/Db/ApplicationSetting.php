<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Db;

use OCP\AppFramework\Db\Entity;

/**
 * The settings of one application: the schema its managers declared and the values they set,
 * both stored as JSON text.
 *
 * @method getContextId(): int
 * @method setContextId(int $value): void
 * @method getSettingsSchema(): ?string
 * @method setSettingsSchema(?string $value): void
 * @method getSettingValues(): ?string
 * @method setSettingValues(?string $value): void
 * @method getLastEditBy(): ?string
 * @method setLastEditBy(?string $value): void
 */
class ApplicationSetting extends Entity implements \JsonSerializable {
	protected ?int $contextId = null;
	protected ?string $settingsSchema = null;
	protected ?string $settingValues = null;
	protected ?string $lastEditBy = null;

	public function __construct() {
		$this->addType('contextId', 'integer');
	}

	/**
	 * @return array<string, mixed>
	 */
	public function getSchemaArray(): array {
		return self::decode($this->getSettingsSchema());
	}

	/**
	 * @return array<string, mixed>
	 */
	public function getValuesArray(): array {
		return self::decode($this->getSettingValues());
	}

	/**
	 * The schema as JSON objects, so an empty object in it stays one in the output.
	 */
	public function getSchemaObject(): \stdClass {
		return self::decodeObject($this->getSettingsSchema());
	}

	/**
	 * The values as JSON objects, so an empty object in them stays one in the output.
	 */
	public function getValuesObject(): \stdClass {
		return self::decodeObject($this->getSettingValues());
	}

	private static function decodeObject(?string $json): \stdClass {
		$decoded = $json === null || $json === '' ? null : json_decode($json);
		return $decoded instanceof \stdClass ? $decoded : new \stdClass();
	}

	/**
	 * @return array<string, mixed>
	 */
	private static function decode(?string $json): array {
		if ($json === null || $json === '') {
			return [];
		}
		$decoded = json_decode($json, true);
		return is_array($decoded) ? $decoded : [];
	}

	public function jsonSerialize(): array {
		return [
			'contextId' => $this->getContextId(),
			'schema' => $this->getSchemaObject(),
			'values' => $this->getValuesObject(),
		];
	}

	/**
	 * An empty map, which JSON would give as an empty list, as an empty object.
	 *
	 * @param array<string, mixed> $map
	 * @return array<string, mixed>|\stdClass
	 */
	public static function asObject(array $map): array|\stdClass {
		return $map === [] ? new \stdClass() : $map;
	}
}
