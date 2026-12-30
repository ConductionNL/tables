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
 * Checks that a file a widget shows is of a type the widget can show, such as an image for
 * the image widget. A file the saver cannot read is left to the check when the page is
 * shown, so a page can still be saved by someone else than who picked the file.
 */
class WidgetFileTypes {
	public function __construct(
		private readonly IRootFolder $rootFolder,
		private readonly GridWidgetTypes $gridWidgetTypes,
	) {
	}

	/**
	 * @param list<mixed> $widgets widgets as a page save sends them
	 * @throws BadRequestError for a file of a type its widget does not show
	 */
	public function assertFileTypes(array $widgets, string $userId): void {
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
				if ($property['type'] !== 'file' || !isset($property['mimeTypes']) || !is_scalar($fileId) || !ctype_digit((string)$fileId)) {
					continue;
				}
				$mimeType = $this->mimeType($userId, (int)$fileId);
				if ($mimeType !== null && !in_array($mimeType, $property['mimeTypes'], true)) {
					throw new BadRequestError('The file of widget ' . $index . ' is ' . $mimeType . ', which it cannot show; it takes ' . implode(', ', $property['mimeTypes']) . '.');
				}
			}
		}
	}

	private function mimeType(string $userId, int $fileId): ?string {
		try {
			$node = $this->rootFolder->getUserFolder($userId)->getFirstNodeById($fileId);
		} catch (NotPermittedException) {
			return null;
		}
		return $node instanceof Node ? $node->getMimetype() : null;
	}
}
