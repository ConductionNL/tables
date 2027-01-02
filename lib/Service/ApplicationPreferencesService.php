<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Service;

use OCA\Tables\AppInfo\Application;
use OCA\Tables\Db\ApplicationSetting;
use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Errors\NotFoundError;
use OCA\Tables\ResponseDefinitions;
use OCP\Config\IUserConfig;

/**
 * @psalm-import-type TablesApplicationPreferences from ResponseDefinitions
 *
 * Preferences of one user in one application, kept in the server's user preferences (app
 * `tables`, one key per application), so deleting a user and the user migrator handle them.
 * Only the user reads and writes them, and only for applications they can open.
 */
class ApplicationPreferencesService {
	/** The largest encoded preferences object one user keeps per application */
	public const MAX_BYTES = 16_384;

	private const KEY_PREFIX = 'context_preferences_';

	public function __construct(
		private readonly IUserConfig $userConfig,
		private readonly PermissionsService $permissions,
	) {
	}

	/**
	 * @return TablesApplicationPreferences
	 * @throws NotFoundError
	 */
	public function get(int $contextId, string $userId): array {
		$this->assertCanOpen($contextId, $userId);
		return [
			'contextId' => $contextId,
			'preferences' => ApplicationSetting::asObject($this->userConfig->getValueArray($userId, Application::APP_ID, self::key($contextId), [], true)),
		];
	}

	/**
	 * Replaces the preferences of the user in the application; an empty object removes them.
	 *
	 * @param array<string, mixed> $preferences
	 * @return TablesApplicationPreferences
	 * @throws NotFoundError
	 * @throws BadRequestError
	 */
	public function set(int $contextId, array $preferences, string $userId): array {
		$this->assertCanOpen($contextId, $userId);
		if ($preferences !== [] && array_is_list($preferences)) {
			throw new BadRequestError('Preferences must be an object of named values');
		}
		if ($preferences === []) {
			$this->userConfig->deleteUserConfig($userId, Application::APP_ID, self::key($contextId));
			return ['contextId' => $contextId, 'preferences' => new \stdClass()];
		}
		if (strlen(json_encode($preferences, JSON_THROW_ON_ERROR)) > self::MAX_BYTES) {
			throw new BadRequestError('Preferences may take at most ' . self::MAX_BYTES . ' bytes');
		}
		$this->userConfig->setValueArray($userId, Application::APP_ID, self::key($contextId), $preferences, true);
		return ['contextId' => $contextId, 'preferences' => ApplicationSetting::asObject($preferences)];
	}

	/**
	 * Removes the preferences every user keeps for an application; called inside the
	 * transaction that deletes it.
	 */
	public function deleteForContext(int $contextId): void {
		$this->userConfig->deleteKey(Application::APP_ID, self::key($contextId));
	}

	/**
	 * Preferences are personal, so someone who cannot open the application learns nothing
	 * about it: "not found" rather than "permission denied".
	 *
	 * @throws NotFoundError
	 */
	private function assertCanOpen(int $contextId, string $userId): void {
		if (!$this->permissions->canAccessContextById($contextId, $userId)) {
			throw new NotFoundError('Application not found');
		}
	}

	private static function key(int $contextId): string {
		return self::KEY_PREFIX . $contextId;
	}
}
