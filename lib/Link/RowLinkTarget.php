<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Link;

use OCA\Tables\Db\Link;
use OCA\Tables\Db\Row2Mapper;
use OCA\Tables\Service\PermissionsService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\MultipleObjectsReturnedException;
use OCP\DB\Exception;
use OCP\IURLGenerator;

/**
 * A row of a table: open for whoever may read the rows of its table.
 */
class RowLinkTarget implements ILinkTarget {
	public function __construct(
		private Row2Mapper $rowMapper,
		private PermissionsService $permissionsService,
		private IURLGenerator $urlGenerator,
	) {
	}

	public function getType(): string {
		return Link::ROW_OBJECT;
	}

	public function canOpen(string $id, string $userId): bool {
		$tableId = $this->tableIdOf($id);
		return $tableId !== null && $this->permissionsService->canReadRowsByElementId($tableId, 'table', $userId);
	}

	public function getUrl(string $id): string {
		return $this->urlGenerator->linkToRouteAbsolute('tables.page.index')
			. '#/table/' . ($this->tableIdOf($id) ?? 0) . '/row/' . (int)$id;
	}

	public function idFromUrl(string $url): ?string {
		foreach (['/apps/tables', '/index.php/apps/tables'] as $path) {
			$start = preg_quote($this->urlGenerator->getAbsoluteURL($path), '/');
			if (preg_match('/^' . $start . '\/#\/table\/\d+\/row\/(\d+)$/i', $url, $matches) === 1) {
				return $matches[1];
			}
		}
		return null;
	}

	private function tableIdOf(string $id): ?int {
		if (!ctype_digit($id)) {
			return null;
		}
		try {
			return $this->rowMapper->getTableIdForRow((int)$id);
		} catch (DoesNotExistException|MultipleObjectsReturnedException|Exception) {
			return null;
		}
	}
}
