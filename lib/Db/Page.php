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
 * @method getVersion(): int
 * @method setVersion(int $value): void
 * @method getSettings(): ?string
 * @method setSettings(?string $value): void
 */
class Page extends Entity implements \JsonSerializable {
	public const TYPE_STARTPAGE = 'startpage';
	public const TYPE_GRID = 'grid';
	public const TYPE_LINKS = 'links';
	public const START_PAGE_SLUG = 'dashboard';
	public const DEFAULT_SLUG_PREFIX = 'page_';

	protected ?int $contextId = null;
	protected ?string $pageType = null;
	protected ?string $slug = null;
	protected ?string $title = null;
	protected ?string $icon = null;
	protected ?string $description = null;
	protected ?int $version = null;
	protected ?string $settings = null;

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

	/**
	 * The page type's settings, or null for a page type without settings.
	 *
	 * @return array<string, mixed>|null
	 */
	public function getSettingsArray(): ?array {
		if ($this->settings === null || $this->settings === '') {
			return null;
		}
		$settings = json_decode($this->settings, true);
		return is_array($settings) ? $settings : null;
	}

	/**
	 * @param array<string, mixed>|null $settings
	 */
	public function setSettingsArray(?array $settings): void {
		$this->setSettings($settings === null ? null : json_encode($settings, JSON_THROW_ON_ERROR));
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
			'version' => (int)$this->getVersion(),
			'settings' => $this->getSettingsArray(),
		];
	}
}
