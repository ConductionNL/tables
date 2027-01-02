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
		ApplicationLinkTarget $application,
		TaskLinkTarget $task,
	) {
		foreach ([$row, $table, $file, $application, $task] as $target) {
			$this->add($target);
		}
	}

	public function add(ILinkTarget $target): void {
		$this->targets[$target->getType()] = $target;
	}

	/**
	 * The type and id of the object a URL of this instance opens, or null when
	 * no kind Tables knows claims the URL.
	 *
	 * @return array{0: string, 1: string}|null
	 */
	public function fromUrl(string $url): ?array {
		foreach ($this->targets as $type => $target) {
			$id = $target->idFromUrl($url);
			if ($id !== null) {
				return [$type, $id];
			}
		}
		return null;
	}

	/**
	 * Whether a user may link to the object: for a kind Tables knows, only
	 * when the user may open it. Any other kind is left to the app it belongs to.
	 */
	public function mayLink(string $type, string $id, string $userId): bool {
		$target = $this->targets[$type] ?? null;
		return $target === null || $target->canOpen($id, $userId);
	}

	/**
	 * The title fields of the object as this user sees it now, empty for a
	 * kind Tables does not know.
	 *
	 * @return array<string, string>
	 */
	public function summary(string $type, string $id, string $userId): array {
		$target = $this->targets[$type] ?? null;
		return $target === null ? [] : $target->summary($id, $userId);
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
