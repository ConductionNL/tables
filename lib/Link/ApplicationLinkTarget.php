<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Link;

use OCA\Tables\Db\ContextMapper;
use OCA\Tables\Db\Link;
use OCA\Tables\Service\PermissionsService;
use OCP\IURLGenerator;

/**
 * An application built in Tables: open for whoever may access it.
 */
class ApplicationLinkTarget implements ILinkTarget {
	public function __construct(
		private PermissionsService $permissionsService,
		private IURLGenerator $urlGenerator,
		private TablesUrl $tablesUrl,
		private ContextMapper $contextMapper,
	) {
	}

	public function getType(): string {
		return Link::APPLICATION_OBJECT;
	}

	public function canOpen(string $id, string $userId): bool {
		return ctype_digit($id) && $this->permissionsService->canAccessContextById((int)$id, $userId);
	}

	public function getUrl(string $id): string {
		return $this->urlGenerator->linkToRouteAbsolute('tables.page.index') . '#/application/' . (int)$id;
	}

	public function idFromUrl(string $url): ?string {
		$id = $this->tablesUrl->applicationId($url);
		return $id === null ? null : (string)$id;
	}

	public function summary(string $id, string $userId): array {
		try {
			$application = $this->contextMapper->findById((int)$id, $userId, false);
		} catch (\Throwable) {
			return [];
		}
		return ['title' => (string)$application->getName()];
	}
}
