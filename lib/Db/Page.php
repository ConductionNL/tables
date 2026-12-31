<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Db;

use OCA\Tables\Helper\GroupVisibility;
use OCA\Tables\Helper\PageListSettings;
use OCA\Tables\Helper\PageSidebar;
use OCA\Tables\Model\FormConfig;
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
 * @method getVisibleGroups(): ?string
 * @method setVisibleGroups(?string $value): void
 * @method getNodeRelId(): ?int
 * @method setNodeRelId(?int $value): void
 * @method getSidebar(): ?string
 * @method setSidebar(?string $value): void
 * @method getFormConfig(): ?string
 * @method setFormConfig(?string $value): void
 * @method getListSettings(): ?string
 * @method setListSettings(?string $value): void
 */
class Page extends Entity implements \JsonSerializable {
	public const TYPE_STARTPAGE = 'startpage';
	public const TYPE_GRID = 'grid';
	/** A page that shows the settings of its application as a form; at most one per application */
	public const TYPE_SETTINGS = 'settings';
	public const TYPE_DETAIL = 'detail';
	public const TYPE_FORM = 'form';
	/** Lists the rows of one table or view of the application, with its own list settings */
	public const TYPE_LIST = 'list';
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
	protected ?string $visibleGroups = null;
	/** The table node of the application a detail or form page shows one row of; null on other pages and once that node is gone */
	protected ?int $nodeRelId = null;
	protected ?string $sidebar = null;
	/** The steps and columns of a form page as JSON text; null on other pages */
	protected ?string $formConfig = null;
	/** How a table or view page lists its rows, as JSON text; null for the view's own list */
	protected ?string $listSettings = null;

	public function __construct() {
		$this->addType('id', 'integer');
		$this->addType('contextId', 'integer');
		$this->addType('version', 'integer');
		$this->addType('nodeRelId', 'integer');
	}

	/**
	 * @return array{columns: list<int>, sort: list<array{columnId: int, mode: 'ASC'|'DESC'}>, quickFilters: list<int>, opensDetail: bool}|null
	 */
	public function getListSettingsList(): ?array {
		return PageListSettings::decode($this->getListSettings());
	}

	/**
	 * @param array{columns: list<int>, sort: list<array{columnId: int, mode: 'ASC'|'DESC'}>, quickFilters: list<int>, opensDetail: bool}|null $settings
	 * @throws \JsonException
	 */
	public function setListSettingsList(?array $settings): void {
		$this->setListSettings(PageListSettings::encode($settings));
	}

	/**
	 * Whether a slug has the reserved form of the automatic `page_<id>`.
	 */
	public static function isDefaultSlug(string $slug): bool {
		return TechnicalNameValidator::isDefaultName($slug, self::DEFAULT_SLUG_PREFIX);
	}

	/**
	 * The groups that see the page, or null for everyone.
	 *
	 * @return list<string>|null
	 */
	public function getGroupsList(): ?array {
		return GroupVisibility::decode($this->visibleGroups);
	}

	/**
	 * @param list<string>|null $groups
	 */
	public function setGroupsList(?array $groups): void {
		$this->setVisibleGroups(GroupVisibility::encode($groups));
	}

	/**
	 * @return list<array{tab: string, visible: bool, columnIds: list<int>}>|null
	 */
	public function getSidebarList(): ?array {
		return PageSidebar::decode($this->getSidebar());
	}

	/**
	 * @param list<array{tab: string, visible: bool, columnIds: list<int>}>|null $tabs
	 * @throws \JsonException
	 */
	public function setSidebarList(?array $tabs): void {
		$this->setSidebar(PageSidebar::encode($tabs));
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
			'nodeRelId' => $this->getNodeRelId(),
			'sidebar' => PageSidebar::effective($this->getSidebarList()),
			'form' => $this->getFormConfig() === null ? null : FormConfig::fromJson($this->getFormConfig())->jsonSerialize(),
			'listSettings' => $this->getListSettingsList(),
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
