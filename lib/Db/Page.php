<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Db;

use OCA\Tables\Validation\TechnicalNameValidator;
use OCP\AppFramework\Db\Entity;

/**
 * @method getContextId(): int
 * @method setContextId(int $value): void
 * @method getPageType(): string
 * @method setPageType(string $value): void
 * @method getSlug(): ?string
 * @method setSlug(?string $value): void
 * @method getTitle(): ?string
 * @method setTitle(?string $value): void
 * @method getIcon(): ?string
 * @method setIcon(?string $value): void
 * @method getDescription(): ?string
 * @method setDescription(?string $value): void
 * @method getSettings(): ?string
 * @method setSettings(?string $value): void
 * @method getVersion(): int
 * @method setVersion(int $value): void
 */
class Page extends Entity implements \JsonSerializable {
	public const TYPE_STARTPAGE = 'startpage';
	public const TYPE_GRID = 'grid';
	public const TYPE_ROADMAP = 'roadmap';
	public const START_PAGE_SLUG = 'dashboard';
	public const DEFAULT_SLUG_PREFIX = 'page_';

	protected ?int $contextId = null;
	protected ?string $pageType = null;
	protected ?string $slug = null;
	protected ?string $title = null;
	protected ?string $icon = null;
	protected ?string $description = null;
	protected ?string $settings = null;
	protected ?int $version = null;

	public function __construct() {
		$this->addType('id', 'integer');
		$this->addType('contextId', 'integer');
		$this->addType('version', 'integer');
	}

	/**
	 * Whether a slug has the reserved form of the automatic `page_<id>`.
	 */
	public static function isDefaultSlug(string $slug): bool {
		return TechnicalNameValidator::isDefaultName($slug, self::DEFAULT_SLUG_PREFIX);
	}

	public function jsonSerialize(): array {
		return [
			'id' => $this->getId(),
			'contextId' => $this->getContextId(),
			'pageType' => $this->getPageType(),
			'slug' => $this->getSlug(),
			'title' => $this->getTitle(),
			'icon' => $this->getIcon(),
			'description' => $this->getDescription(),
			'settings' => self::decodeSettings($this->getSettings()),
			'version' => (int)$this->getVersion(),
		];
	}

	/**
	 * Settings as stored: JSON in a text column, null when a page has none or the JSON is not an object.
	 *
	 * @return array<string, mixed>|null
	 */
	public static function decodeSettings(mixed $stored): ?array {
		if (!is_string($stored) || $stored === '') {
			return null;
		}
		$decoded = json_decode($stored, true);
		return is_array($decoded) ? $decoded : null;
	}
}
