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

	/**
	 * A file link (/f/<id>) or a file opened in Files (?fileid=<id> or
	 * /apps/files/files/<id>).
	 */
	public function idFromUrl(string $url): ?string {
		foreach (['', '/index.php'] as $index) {
			$base = preg_quote(rtrim($this->urlGenerator->getAbsoluteURL($index), '/'), '/');
			if (preg_match('/^' . $base . '\/f\/(\d+)$/', $url, $matches) === 1
				|| preg_match('/^' . $base . '\/apps\/files\/files\/(\d+)(?:[?#].*)?$/', $url, $matches) === 1
				|| preg_match('/^' . $base . '\/apps\/files\/[^#]*[?&]fileid=(\d+)(?:[&#].*)?$/', $url, $matches) === 1) {
				return $matches[1];
			}
		}
		return null;
	}

	public function summary(string $id, string $userId): array {
		try {
			$node = ctype_digit($id) ? $this->rootFolder->getUserFolder($userId)->getFirstNodeById((int)$id) : null;
		} catch (NotPermittedException) {
			$node = null;
		}
		return $node === null ? [] : ['title' => $node->getName(), 'mimetype' => $node->getMimetype()];
	}
}
