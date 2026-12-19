<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Link;

use OCP\Files\IRootFolder;
use OCP\Files\NotPermittedException;
use OCP\IURLGenerator;

/**
 * A file: open for a user who finds it by id in their own files.
 */
class FileLinkTarget implements ILinkTarget {
	public const TYPE = 'file';

	public function __construct(
		private IRootFolder $rootFolder,
		private IURLGenerator $urlGenerator,
	) {
	}

	public function getType(): string {
		return self::TYPE;
	}

	public function canOpen(string $id, string $userId): bool {
		if (!ctype_digit($id)) {
			return false;
		}
		try {
			return $this->rootFolder->getUserFolder($userId)->getFirstNodeById((int)$id) !== null;
		} catch (NotPermittedException) {
			return false;
		}
	}

	public function getUrl(string $id): string {
		return $this->urlGenerator->linkToRouteAbsolute('files.viewcontroller.showFile', ['fileid' => (int)$id]);
	}
}
