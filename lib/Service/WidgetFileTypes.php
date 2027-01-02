<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Service;

use OCA\Tables\Errors\BadRequestError;
use OCP\Files\IRootFolder;
use OCP\Files\Node;
use OCP\Files\NotPermittedException;

/**
 * Checks the files that the widgets of a page save show. A file that is new to the page must be
 * one the saver can read, of a type the widget can show, such as an image for the image widget.
 * A file the page already shows in the same kind of widget is kept as it is, so a page can still
 * be saved by someone else than who picked the file.
 */
class WidgetFileTypes {
	public function __construct(
		private readonly IRootFolder $rootFolder,
		private readonly GridWidgetTypes $gridWidgetTypes,
		private readonly WidgetService $widgetService,
	) {
	}

	/**
	 * @param list<mixed> $widgets widgets as a page save sends them
	 * @param int $pageId the page they are saved to
	 * @throws BadRequestError for a new file the saver cannot read, or of a type its widget does not show
	 */
	public function assertFileTypes(array $widgets, string $userId, int $pageId): void {
		$stored = null;
		foreach (array_values($widgets) as $index => $widget) {
			if (!is_array($widget) || !is_string($widget['type'] ?? null) || !is_array($widget['settings'] ?? null)) {
				continue;
			}
			try {
				$properties = $this->gridWidgetTypes->get($widget['type'])['settings'];
			} catch (BadRequestError) {
				continue;
			}
			foreach ($properties as $name => $property) {
				$fileId = $widget['settings'][$name] ?? null;
				if ($property['type'] !== 'file' || !is_scalar($fileId) || !ctype_digit((string)$fileId)) {
					continue;
				}
				$stored ??= $this->storedFiles($pageId);
				if (isset($stored[self::key($widget['type'], (string)$name, (string)$fileId)])) {
					continue;
				}
				$node = $this->readableNode($userId, (int)$fileId);
				if ($node === null) {
					throw new BadRequestError('The file of widget ' . $index . ' cannot be read by you.');
				}
				$mimeType = $node->getMimetype();
				if (isset($property['mimeTypes']) && !in_array($mimeType, $property['mimeTypes'], true)) {
					throw new BadRequestError('The file of widget ' . $index . ' is ' . $mimeType . ', which it cannot show; it takes ' . implode(', ', $property['mimeTypes']) . '.');
				}
			}
		}
	}

	/**
	 * The files the widgets of the page show now, as keys of widget type, setting and file id.
	 *
	 * @return array<string, true>
	 */
	private function storedFiles(int $pageId): array {
		$files = [];
		foreach ($this->widgetService->findByPageIds([$pageId])[$pageId] ?? [] as $widget) {
			foreach ($widget['settings'] ?? [] as $name => $value) {
				if (is_scalar($value) && ctype_digit((string)$value)) {
					$files[self::key((string)$widget['type'], (string)$name, (string)$value)] = true;
				}
			}
		}
		return $files;
	}

	private static function key(string $type, string $setting, string $fileId): string {
		return $type . '/' . $setting . '/' . ltrim($fileId, '0');
	}

	private function readableNode(string $userId, int $fileId): ?Node {
		try {
			$node = $this->rootFolder->getUserFolder($userId)->getFirstNodeById($fileId);
		} catch (NotPermittedException) {
			return null;
		}
		return $node instanceof Node && $node->isReadable() ? $node : null;
	}
}
