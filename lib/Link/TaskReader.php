<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Link;

use DateTimeInterface;
use OCP\Calendar\IManager;
use Throwable;

/**
 * Reads the tasks (calendar to-dos) a user can see through the calendar manager, so
 * a task is only ever read with the rights of the user who asks.
 */
class TaskReader {
	public function __construct(
		private IManager $calendarManager,
	) {
	}

	/**
	 * The task as the user sees it, or null when it does not exist or the user may not read it.
	 *
	 * @return array{title: string, due: string|null, completed: bool}|null
	 */
	public function find(string $userId, string $calendarUri, string $taskUri): ?array {
		foreach ($this->search($userId, $calendarUri) as $result) {
			if (($result['uri'] ?? null) === $taskUri) {
				return $this->read($result);
			}
		}
		return null;
	}

	/**
	 * The given tasks as the user sees them; a task the user cannot read is left out.
	 *
	 * @param list<array{0: string, 1: string}> $refs calendar uri and task uri of each task
	 * @return array<string, array{title: string, due: string|null, completed: bool}> keyed by "calendar/task"
	 */
	public function findMany(string $userId, array $refs): array {
		$wanted = [];
		foreach ($refs as [$calendarUri, $taskUri]) {
			$wanted[$calendarUri][$taskUri] = true;
		}
		$found = [];
		foreach ($wanted as $calendarUri => $taskUris) {
			foreach ($this->search($userId, (string)$calendarUri) as $result) {
				$uri = (string)($result['uri'] ?? '');
				if (isset($taskUris[$uri])) {
					$found[$calendarUri . '/' . $uri] = $this->read($result);
				}
			}
		}
		return $found;
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	private function search(string $userId, string $calendarUri): array {
		try {
			$query = $this->calendarManager->newQuery('principals/users/' . $userId);
			$query->addSearchCalendar($calendarUri);
			$query->addType('VTODO');
			return array_values($this->calendarManager->searchForPrincipal($query));
		} catch (Throwable) {
			return [];
		}
	}

	/**
	 * @param array<string, mixed> $result
	 * @return array{title: string, due: string|null, completed: bool}
	 */
	private function read(array $result): array {
		$object = $result['objects'][0] ?? [];
		$due = $object['DUE'][0][0] ?? null;
		$status = strtoupper((string)($object['STATUS'][0][0] ?? ''));
		return [
			'title' => (string)($object['SUMMARY'][0][0] ?? ''),
			'due' => $due instanceof DateTimeInterface ? $due->format(DateTimeInterface::ATOM) : null,
			'completed' => $status === 'COMPLETED' || isset($object['COMPLETED']),
		];
	}
}
