<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Link;

use OCA\Tables\Db\ColumnMapper;
use OCA\Tables\Db\Link;
use OCA\Tables\Db\Row2Mapper;
use OCA\Tables\Db\TableMapper;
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
		private TablesUrl $tablesUrl,
		private ColumnMapper $columnMapper,
		private TableMapper $tableMapper,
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
		$id = $this->tablesUrl->rowId($url);
		return $id === null ? null : (string)$id;
	}

	public function summary(string $id, string $userId): array {
		$tableId = $this->tableIdOf($id);
		if ($tableId === null) {
			return [];
		}
		try {
			$row = $this->rowMapper->find((int)$id, $this->columnMapper->findAllByTable($tableId));
			$table = $this->tableMapper->find($tableId);
		} catch (\Throwable) {
			return [];
		}
		return array_filter([
			'title' => RowTitle::of($row) ?? '',
			'table' => trim(($table->getEmoji() ? $table->getEmoji() . ' ' : '') . $table->getTitle()),
		], static fn (string $value) => $value !== '');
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
