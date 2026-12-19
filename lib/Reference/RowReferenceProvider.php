<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Reference;

use OCA\Tables\AppInfo\Application;
use OCA\Tables\Db\Row2;
use OCA\Tables\Service\RowService;
use OCA\Tables\Service\TableService;
use OCP\Collaboration\Reference\IReference;
use OCP\Collaboration\Reference\IReferenceProvider;
use OCP\Collaboration\Reference\Reference;
use OCP\IL10N;
use OCP\IURLGenerator;
use Throwable;

/**
 * A link to a row (`/apps/tables/#/table/<t>/row/<r>`) renders as the row's
 * title and its table, for a user who may read the row. Anyone else gets no
 * preview, so the row's content is never shown to them.
 */
class RowReferenceProvider implements IReferenceProvider {
	public const RICH_OBJECT_TYPE = Application::APP_ID . '_row';

	public function __construct(
		private IURLGenerator $urlGenerator,
		private RowService $rowService,
		private TableService $tableService,
		private IL10N $l10n,
		private ?string $userId,
	) {
	}

	public function matchReference(string $referenceText): bool {
		return $this->rowIdFromLink($referenceText) !== null;
	}

	public function resolveReference(string $referenceText): ?IReference {
		$rowId = $this->rowIdFromLink($referenceText);
		if ($rowId === null || $this->userId === null) {
			return null;
		}
		try {
			$row = $this->rowService->find($rowId);
			$table = $this->tableService->find((int)$row->getTableId(), true, $this->userId);
		} catch (Throwable) {
			return null;
		}

		$title = $this->titleOf($row) ?? $this->l10n->t('Row %s', [(string)$rowId]);
		$tableTitle = trim(($table->getEmoji() ? $table->getEmoji() . ' ' : '') . $table->getTitle());

		$reference = new Reference($referenceText);
		$reference->setTitle($title);
		$reference->setDescription($tableTitle);
		$reference->setUrl($referenceText);
		$reference->setImageUrl($this->urlGenerator->getAbsoluteURL(
			$this->urlGenerator->imagePath(Application::APP_ID, 'app-dark.svg')
		));
		$reference->setRichObject(self::RICH_OBJECT_TYPE, [
			'id' => $rowId,
			'tableId' => (int)$row->getTableId(),
			'title' => $title,
			'tableTitle' => $tableTitle,
			'link' => $referenceText,
			'lastEditAt' => $row->getLastEditAt(),
		]);
		return $reference;
	}

	public function getCachePrefix(string $referenceId): string {
		return (string)($this->rowIdFromLink($referenceId) ?? $referenceId);
	}

	/**
	 * Per user: whether the preview shows depends on who reads it.
	 */
	public function getCacheKey(string $referenceId): ?string {
		return $this->userId ?? '';
	}

	public function rowIdFromLink(string $url): ?int {
		foreach (['/apps/' . Application::APP_ID, '/index.php/apps/' . Application::APP_ID] as $path) {
			$start = preg_quote($this->urlGenerator->getAbsoluteURL($path), '/');
			if (preg_match('/^' . $start . '\/#\/table\/\d+\/row\/(\d+)$/i', $url, $matches) === 1) {
				return (int)$matches[1];
			}
		}
		return null;
	}

	/**
	 * The first non-empty text value of the row, in the order of its cells.
	 */
	private function titleOf(Row2 $row): ?string {
		foreach ($row->getData() ?? [] as $cell) {
			$value = $cell['value'] ?? null;
			if (is_string($value) && trim($value) !== '') {
				$text = trim(strip_tags($value));
				return mb_strlen($text) > 120 ? mb_substr($text, 0, 119) . '…' : $text;
			}
		}
		return null;
	}
}
