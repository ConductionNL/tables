<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Service;

use OCA\Tables\Db\AppTemplate;
use OCA\Tables\Db\AppTemplateMapper;
use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Errors\InternalError;
use OCA\Tables\Errors\NotFoundError;
use OCA\Tables\Errors\PermissionError;
use OCA\Tables\Helper\TextHelper;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\MultipleObjectsReturnedException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\Exception;
use OCP\IGroupManager;

/**
 * Applications saved as templates. A template is the manifest of an application at
 * the moment it was saved, owned by the user who saved it. An admin can make a template
 * instance-wide, so every user can create applications from it.
 */
class AppTemplateService {
	public function __construct(
		private readonly AppTemplateMapper $mapper,
		private readonly ManifestService $manifestService,
		private readonly ManifestImportService $importService,
		private readonly ITimeFactory $timeFactory,
		private readonly IGroupManager $groupManager,
	) {
	}

	/**
	 * Saves an application as a template of the user. The manifest export refuses a
	 * user who may not manage the application.
	 *
	 * @param list<string> $rowsOf slugs of the tables whose rows the template carries
	 * @return array{id: int, name: string, ownerId: string, createdAt: int, instanceWide: bool}
	 * @throws BadRequestError when the name is empty or too long, or `$rowsOf` names a table the application does not have
	 * @throws PermissionError when the user may not manage the application
	 * @throws InternalError
	 * @throws DoesNotExistException
	 * @throws MultipleObjectsReturnedException
	 * @throws Exception
	 */
	public function save(int $contextId, string $userId, string $name, array $rowsOf = []): array {
		$name = TextHelper::title($name, 'a template');
		if ($name === null) {
			throw new BadRequestError('A template has a name.');
		}
		$manifest = $this->manifestService->export($contextId, $userId, $rowsOf);

		$template = new AppTemplate();
		$template->setName($name);
		$template->setOwnerId($userId);
		$template->setCreatedAt($this->timeFactory->getTime());
		$template->setManifestArray($manifest);
		return $this->mapper->insert($template)->jsonSerialize();
	}

	/**
	 * The templates a user may use: the ones they saved and the instance-wide ones,
	 * newest first.
	 *
	 * @return list<array{id: int, name: string, ownerId: string, createdAt: int, instanceWide: bool}>
	 * @throws Exception
	 */
	public function findForUser(string $userId): array {
		return array_map(static fn (AppTemplate $template): array => $template->jsonSerialize(), $this->mapper->findUsable($userId));
	}

	/**
	 * The manifest of a template the user may use.
	 *
	 * @return array<string, mixed>
	 * @throws NotFoundError when the user may not use a template with that id
	 * @throws Exception
	 */
	public function manifest(int $templateId, string $userId): array {
		try {
			return $this->mapper->findUsableById($templateId, $userId)->getManifestArray();
		} catch (DoesNotExistException|MultipleObjectsReturnedException $e) {
			throw new NotFoundError('Template ' . $templateId . ' does not exist', 0, $e);
		}
	}

	/**
	 * Creates an application of the user from a template: its tables, pages, widgets and
	 * menu, and rows only when the template carries them. Without a name the application
	 * is named as the one the template was saved from.
	 *
	 * @return array{context: int, plan: array<string, mixed>, tables: array<string, int>, menuSkipped: list<array{index: int, title: ?string, reason: string}>, missingGroups: list<string>, rows?: array{inserted: int, kept: int, unresolved: list<array{table: string, row: string, column: string, target: string}>}}
	 * @throws NotFoundError when the user may not use a template with that id
	 * @throws BadRequestError when the name is too long or the manifest no longer imports
	 * @throws InternalError
	 * @throws Exception
	 */
	public function createApplication(int $templateId, string $userId, ?string $name = null): array {
		$manifest = $this->manifest($templateId, $userId);
		$name = TextHelper::title($name, 'an application');
		if ($name !== null && is_array($manifest['application'] ?? null)) {
			$manifest['application']['name'] = $name;
		}
		return $this->importService->importNew($manifest, $userId);
	}

	/**
	 * Deletes a template of the user; nothing else is removed.
	 *
	 * @return array{id: int, name: string, ownerId: string, createdAt: int, instanceWide: bool}
	 * @throws NotFoundError when the user has no template with that id
	 * @throws Exception
	 */
	public function delete(int $templateId, string $userId): array {
		$template = $this->findOwned($templateId, $userId);
		$this->mapper->delete($template);
		return $template->jsonSerialize();
	}

	/**
	 * Makes a template instance-wide, or takes that back. Only an admin may.
	 *
	 * @return array{id: int, name: string, ownerId: string, createdAt: int, instanceWide: bool}
	 * @throws PermissionError when the user is not an admin
	 * @throws NotFoundError when there is no template with that id
	 * @throws Exception
	 */
	public function setInstanceWide(int $templateId, string $userId, bool $instanceWide): array {
		if (!$this->groupManager->isAdmin($userId)) {
			throw new PermissionError('Only an admin can make a template instance-wide.');
		}
		try {
			$template = $this->mapper->findById($templateId);
		} catch (DoesNotExistException|MultipleObjectsReturnedException $e) {
			throw new NotFoundError('Template ' . $templateId . ' does not exist', 0, $e);
		}
		$template->setInstanceWide($instanceWide);
		return $this->mapper->update($template)->jsonSerialize();
	}

	/**
	 * Removes the templates of a deleted user, the instance-wide ones included.
	 *
	 * @throws Exception
	 */
	public function deleteForUser(string $userId): int {
		return $this->mapper->deleteByOwner($userId);
	}

	/**
	 * @throws NotFoundError
	 * @throws Exception
	 */
	private function findOwned(int $templateId, string $userId): AppTemplate {
		try {
			return $this->mapper->findOwned($templateId, $userId);
		} catch (DoesNotExistException|MultipleObjectsReturnedException $e) {
			throw new NotFoundError('Template ' . $templateId . ' does not exist', 0, $e);
		}
	}
}
