<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Link;

/**
 * The kinds of object Tables knows how to open. A link to any other kind, or
 * to an object the reader may not open, shows its summary without a URL.
 */
class LinkTargets {
	/** @var array<string, ILinkTarget> */
	private array $targets = [];

	public function __construct(
		RowLinkTarget $row,
		TableLinkTarget $table,
		FileLinkTarget $file,
	) {
		foreach ([$row, $table, $file] as $target) {
			$this->add($target);
		}
	}

	public function add(ILinkTarget $target): void {
		$this->targets[$target->getType()] = $target;
	}

	/**
	 * The URL that opens the object for this user, or null when the user may
	 * not open it or Tables does not know the kind.
	 */
	public function openUrl(string $type, string $id, string $userId): ?string {
		$target = $this->targets[$type] ?? null;
		if ($target === null || !$target->canOpen($id, $userId)) {
			return null;
		}
		return $target->getUrl($id);
	}
}
