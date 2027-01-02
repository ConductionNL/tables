<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Reference;

use OCA\Tables\AppInfo\Application as AppInfo;
use OCA\Tables\Db\ApplicationNodeRelationMapper;
use OCA\Tables\Db\Page;
use OCA\Tables\Db\Row2;
use OCA\Tables\Service\ApplicationService;
use OCA\Tables\Service\ColumnService;
use OCA\Tables\Service\PageService;
use OCA\Tables\Service\RowService;
use OCA\Tables\Service\TableService;
use OCP\Collaboration\Reference\IReference;
use OCP\Collaboration\Reference\IReferenceProvider;
use OCP\Collaboration\Reference\Reference;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\IUserManager;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Resolves the address of a row on a detail page
 * (`/apps/tables/#/application/<id>/page/<id>/row/<id>`) to a link preview of that row.
 * A user who may not read the application or the row gets no preview.
 */
class RowReferenceProvider implements IReferenceProvider {
	private const RICH_OBJECT_TYPE = AppInfo::APP_ID . '_link';

	public function __construct(
		private readonly IURLGenerator $urlGenerator,
		private readonly ApplicationService $applicationService,
		private readonly PageService $pageService,
		private readonly ApplicationNodeRelationMapper $nodeRelationMapper,
		private readonly RowService $rowService,
		private readonly TableService $tableService,
		private readonly ColumnService $columnService,
		private readonly IUserManager $userManager,
		private readonly IL10N $l10n,
		private readonly LoggerInterface $logger,
		private readonly ?string $userId,
	) {
	}

	public function matchReference(string $referenceText): bool {
		return $this->userId !== null && $this->parse($referenceText) !== null;
	}

	public function resolveReference(string $referenceText): ?IReference {
		$ids = $this->parse($referenceText);
		if ($ids === null || $this->userId === null) {
			return null;
		}
		[$contextId, $pageId, $rowId] = $ids;
		try {
			$this->applicationService->findById($contextId, $this->userId, false);
			$page = $this->pageService->find($contextId, $pageId, $this->userId);
			if (($page['pageType'] ?? null) !== Page::TYPE_DETAIL || ($page['nodeRelId'] ?? null) === null) {
				return null;
			}
			$relation = $this->nodeRelationMapper->findById((int)$page['nodeRelId']);
			if ($relation->getNodeType() !== AppInfo::NODE_TYPE_TABLE || $relation->getContextId() !== $contextId) {
				return null;
			}
			$tableId = $relation->getNodeId();
			$row = $this->rowService->findInNode($rowId, $tableId, null, $this->userId);
			$table = $this->tableService->find($tableId, true, $this->userId);
			$rowTitle = $this->rowTitle($row, $tableId);
		} catch (Throwable $e) {
			$this->logger->debug('No preview for row address ' . $referenceText, ['exception' => $e]);
			return null;
		}

		$reference = new Reference($referenceText);
		$reference->setTitle($rowTitle);
		$reference->setDescription(trim(($table->getEmoji() ?? '') . ' ' . $table->getTitle()));
		$reference->setUrl($referenceText);
		$reference->setImageUrl($this->urlGenerator->getAbsoluteURL($this->urlGenerator->imagePath(AppInfo::APP_ID, 'app-dark.svg')));
		$reference->setRichObject(self::RICH_OBJECT_TYPE, [
			'type' => 'row',
			'link' => $referenceText,
			'title' => $rowTitle,
			'emoji' => $table->getEmoji() ?? '',
			'tableTitle' => $table->getTitle(),
			'rowId' => $rowId,
			'ownership' => $row->getCreatedBy() ?? '',
			'ownerDisplayName' => $this->ownerDisplayName($row),
			'lastEditAt' => $row->getLastEditAt(),
		]);
		return $reference;
	}

	public function getCachePrefix(string $referenceId): string {
		return $this->userId ?? '';
	}

	public function getCacheKey(string $referenceId): ?string {
		return $referenceId;
	}

	/**
	 * @return array{0: int, 1: int, 2: int}|null application, page and row id
	 */
	private function parse(string $url): ?array {
		foreach (['/apps/', '/index.php/apps/'] as $prefix) {
			$start = $this->urlGenerator->getAbsoluteURL($prefix . AppInfo::APP_ID);
			if (preg_match('/^' . preg_quote($start, '/') . '\/#\/application\/(\d+)\/page\/(\d+)\/row\/(\d+)$/i', $url, $matches) === 1) {
				return [(int)$matches[1], (int)$matches[2], (int)$matches[3]];
			}
		}
		return null;
	}

	/**
	 * The display name of the user who created the row, or their user id when the account is gone.
	 */
	private function ownerDisplayName(Row2 $row): string {
		$owner = $row->getCreatedBy() ?? '';
		return $owner === '' ? '' : ($this->userManager->getDisplayName($owner) ?? $owner);
	}

	/**
	 * The first one-line text value of the row, or "Row <id>" in the user's language.
	 */
	private function rowTitle(Row2 $row, int $tableId): string {
		$values = [];
		foreach ($row->getData() ?? [] as $cell) {
			$values[(int)($cell['columnId'] ?? 0)] = $cell['value'] ?? null;
		}
		foreach ($this->columnService->findAllByTable($tableId, $this->userId) as $column) {
			$value = $values[$column->getId()] ?? null;
			if ($column->getType() === 'text' && $column->getSubtype() === 'line' && is_string($value) && trim($value) !== '') {
				return trim($value);
			}
		}
		return $this->l10n->t('Row %s', [(string)$row->getId()]);
	}
}
