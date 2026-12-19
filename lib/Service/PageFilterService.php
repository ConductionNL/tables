<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Service;

use OCA\Tables\AppInfo\Application;
use OCA\Tables\Db\PageMapper;
use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Errors\NotFoundError;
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
	) {
	}

	/**
	 * @return list<array{field: string, operator: string, value: string}>
	 * @throws NotFoundError
	 */
	public function get(int $contextId, int $pageId, string $userId): array {
		$this->assertPageOfApplication($contextId, $pageId);
		$stored = json_decode($this->userConfig->getValueString($userId, Application::APP_ID, self::key($pageId), '[]', true), true);
		try {
			return $this->gridWidgetTypes->sanitizeFilters('page filter', is_array($stored) ? $stored : []);
		} catch (BadRequestError) {
			return [];
		}
	}

	/**
	 * Keeps the filter of a user for a page; an empty list forgets it.
	 *
	 * @return list<array{field: string, operator: string, value: string}>
	 * @throws BadRequestError
	 * @throws NotFoundError
	 */
	public function set(int $contextId, int $pageId, string $userId, mixed $filters): array {
		$this->assertPageOfApplication($contextId, $pageId);
		$sanitized = $this->gridWidgetTypes->sanitizeFilters('page filter', $filters);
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

	public static function key(int $pageId): string {
		return self::KEY_PREFIX . $pageId;
	}

	/**
	 * @throws NotFoundError
	 */
	private function assertPageOfApplication(int $contextId, int $pageId): void {
		try {
			$page = $this->pageMapper->findById($pageId);
		} catch (DoesNotExistException) {
			throw new NotFoundError('Page ' . $pageId . ' does not exist');
		}
		if ($page->getContextId() !== $contextId) {
			throw new NotFoundError('Page ' . $pageId . ' does not belong to application ' . $contextId);
		}
	}
}
