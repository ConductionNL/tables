<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Service;

use OCA\Tables\AppInfo\Application;
use OCA\Tables\Db\PageMapper;
use OCA\Tables\Db\WidgetMapper;
use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Errors\NotFoundError;
use OCA\Tables\Helper\GroupVisibility;
use OCA\Tables\Helper\UserHelper;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\Config\IUserConfig;

/**
 * The filter a viewer picked in the page filter widget of a page, kept per user and per page
 * as JSON text in the user's config, never in the page itself.
 */
class PageFilterService {
	public const KEY_PREFIX = 'page_filter_';

	public function __construct(
		private readonly PageMapper $pageMapper,
		private readonly GridWidgetTypes $gridWidgetTypes,
		private readonly IUserConfig $userConfig,
		private readonly WidgetMapper $widgetMapper,
		private readonly WidgetColumnGuard $columnGuard,
		private readonly PermissionsService $permissions,
		private readonly UserHelper $userHelper,
	) {
	}

	/**
	 * The kept filter of a user for a page, without the filters that no longer fit: a filter
	 * of the wrong shape, or on a field that is no longer a field of every source the widgets
	 * that follow the page filter read, as after a column was deleted.
	 *
	 * @return list<array{field: string, operator: string, value: string}>
	 * @throws NotFoundError
	 */
	public function get(int $contextId, int $pageId, string $userId): array {
		$this->assertPageVisible($contextId, $pageId, $userId);
		$stored = json_decode($this->userConfig->getValueString($userId, Application::APP_ID, self::key($pageId), '[]', true), true);
		try {
			$filters = $this->gridWidgetTypes->sanitizeFilters('page filter', is_array($stored) ? $stored : []);
		} catch (BadRequestError) {
			return [];
		}
		return array_values(array_filter($filters, function (array $filter) use ($pageId): bool {
			try {
				$this->assertFieldsOfFollowedSources($pageId, [$filter]);
				return true;
			} catch (BadRequestError) {
				return false;
			}
		}));
	}

	/**
	 * Keeps the filter of a user for a page; an empty list forgets it. Every field must be a
	 * field of each source the widgets that follow the page filter read, as the page filter
	 * widget offers them, so a kept filter never leaves a widget without a value.
	 *
	 * @return list<array{field: string, operator: string, value: string}>
	 * @throws BadRequestError
	 * @throws NotFoundError
	 */
	public function set(int $contextId, int $pageId, string $userId, mixed $filters): array {
		$this->assertPageVisible($contextId, $pageId, $userId);
		$sanitized = $this->gridWidgetTypes->sanitizeFilters('page filter', $filters);
		$this->assertFieldsOfFollowedSources($pageId, $sanitized);
		if ($sanitized === []) {
			$this->userConfig->deleteUserConfig($userId, Application::APP_ID, self::key($pageId));
			return [];
		}
		$this->userConfig->setValueString($userId, Application::APP_ID, self::key($pageId), (string)json_encode($sanitized), true);
		return $sanitized;
	}

	/**
	 * Forgets the filters every user kept for the given pages.
	 *
	 * @param int[] $pageIds
	 */
	public function deleteForPages(array $pageIds): void {
		foreach ($pageIds as $pageId) {
			$this->userConfig->deleteKey(Application::APP_ID, self::key($pageId));
		}
	}

	/**
	 * @param list<array{field: string, operator: string, value: string}> $filters
	 * @throws BadRequestError
	 */
	private function assertFieldsOfFollowedSources(int $pageId, array $filters): void {
		if ($filters === []) {
			return;
		}
		$sources = [];
		foreach ($this->widgetMapper->findByPageIds([$pageId]) as $widget) {
			if (($widget->getSettingsArray()['pageFilter'] ?? null) === 'follow' && $widget->getNodeRelId() !== null) {
				$sources[$widget->getNodeRelId()] = true;
			}
		}
		if ($sources === []) {
			throw new BadRequestError('No widget on this page follows the page filter.');
		}
		foreach (array_keys($sources) as $nodeRelId) {
			$fields = $this->columnGuard->fieldsOf($nodeRelId);
			foreach ($filters as $position => $filter) {
				if (!in_array($filter['field'], $fields, true)) {
					throw new BadRequestError('Filter ' . $position . ' of the page filter names ' . $filter['field'] . ', which is not a column every following widget reads.');
				}
			}
		}
	}

	public static function key(int $pageId): string {
		return self::KEY_PREFIX . $pageId;
	}

	/**
	 * @throws NotFoundError
	 */
	/**
	 * Checks that the page belongs to the application and that the user may see it: a page
	 * limited to groups the user is in none of does not exist for them, unless they manage
	 * the application.
	 *
	 * @throws NotFoundError
	 */
	private function assertPageVisible(int $contextId, int $pageId, string $userId): void {
		try {
			$page = $this->pageMapper->findById($pageId);
		} catch (DoesNotExistException) {
			throw new NotFoundError('Page ' . $pageId . ' does not exist');
		}
		if ($page->getContextId() !== $contextId) {
			throw new NotFoundError('Page ' . $pageId . ' does not belong to application ' . $contextId);
		}
		if ($page->getGroupsList() === null || $this->permissions->canManageContextById($contextId, $userId)) {
			return;
		}
		if (!GroupVisibility::allows($page->getGroupsList(), $this->userHelper->getGroupIdsForUser($userId) ?? [])) {
			throw new NotFoundError('Page ' . $pageId . ' does not exist');
		}
	}
}
