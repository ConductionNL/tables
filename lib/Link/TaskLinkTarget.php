<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Link;

use OCP\IURLGenerator;

/**
 * A task in the Tasks app (a calendar to-do). Its id is the calendar uri and the task uri
 * joined by a slash; it is open for a user who can read it in their calendars.
 */
class TaskLinkTarget implements ILinkTarget {
	public const TYPE = 'task';

	public function __construct(
		private TaskReader $taskReader,
		private IURLGenerator $urlGenerator,
	) {
	}

	public function getType(): string {
		return self::TYPE;
	}

	public function canOpen(string $id, string $userId): bool {
		$parts = self::split($id);
		return $parts !== null && $this->taskReader->find($userId, $parts[0], $parts[1]) !== null;
	}

	public function getUrl(string $id): string {
		return $this->urlGenerator->getAbsoluteURL('/apps/tasks/#/calendars/' . $id);
	}

	/**
	 * A task opened in the Tasks app: /apps/tasks/#/calendars/<calendar>/tasks/<task>.
	 */
	public function idFromUrl(string $url): ?string {
		foreach (['', '/index.php'] as $index) {
			$base = preg_quote(rtrim($this->urlGenerator->getAbsoluteURL($index), '/'), '/');
			if (preg_match('/^' . $base . '\/apps\/tasks\/?#\/calendars\/([^\/?#]+)\/tasks\/([^\/?#]+)$/', $url, $matches) === 1) {
				return rawurldecode($matches[1]) . '/' . rawurldecode($matches[2]);
			}
		}
		return null;
	}

	public function summary(string $id, string $userId): array {
		$parts = self::split($id);
		$task = $parts === null ? null : $this->taskReader->find($userId, $parts[0], $parts[1]);
		return $task === null ? [] : ['title' => $task['title']];
	}

	/**
	 * @return array{0: string, 1: string}|null the calendar uri and the task uri
	 */
	public static function split(string $id): ?array {
		$parts = explode('/', $id, 2);
		return count($parts) === 2 && $parts[0] !== '' && $parts[1] !== '' ? [$parts[0], $parts[1]] : null;
	}
}
