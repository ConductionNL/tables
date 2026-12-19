<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Link;

use OCA\Tables\AppInfo\Application;
use OCA\Tables\Db\Link;
use OCA\Tables\Service\PermissionsService;
use OCP\IURLGenerator;

/**
 * A table: open for whoever may access the table node.
 */
class TableLinkTarget implements ILinkTarget {
	public function __construct(
		private PermissionsService $permissionsService,
		private IURLGenerator $urlGenerator,
	) {
	}

	public function getType(): string {
		return Link::TABLE_OBJECT;
	}

	public function canOpen(string $id, string $userId): bool {
		return ctype_digit($id) && $this->permissionsService->canAccessNodeById(Application::NODE_TYPE_TABLE, (int)$id, $userId);
	}

	public function getUrl(string $id): string {
		return $this->urlGenerator->linkToRouteAbsolute('tables.page.index') . '#/table/' . (int)$id;
	}

	public function idFromUrl(string $url): ?string {
		foreach (['/apps/tables', '/index.php/apps/tables'] as $path) {
			$start = preg_quote($this->urlGenerator->getAbsoluteURL($path), '/');
			if (preg_match('/^' . $start . '\/#\/table\/(\d+)$/i', $url, $matches) === 1) {
				return $matches[1];
			}
		}
		return null;
	}
}
