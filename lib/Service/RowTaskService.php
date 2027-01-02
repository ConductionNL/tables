<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Service;

use DateTimeImmutable;
use OCA\Tables\Db\Link;
use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Errors\InternalError;
use OCA\Tables\Errors\NotFoundError;
use OCA\Tables\Errors\PermissionError;
use OCA\Tables\Link\TaskLinkTarget;
use OCA\Tables\Link\TaskReader;
use OCP\AppFramework\Utility\ITimeFactory;

/**
 * The tasks of the Tasks app that a row links to, for the tasks card of a detail page.
 * A task is linked like any other object (see LinkService); this reads what the card shows.
 */
class RowTaskService {
	public const LIMIT = 5;

	public function __construct(
		private LinkService $linkService,
		private RowService $rowService,
		private TaskReader $taskReader,
		private ITimeFactory $timeFactory,
	) {
	}

	/**
	 * Up to five open tasks linked from the row, by due date with the ones without a date last,
	 * overdue ones marked. A task the user cannot read shows the title kept with the link and no
	 * URL; a task that is done is left out.
	 *
	 * @return list<array{linkId: int, title: string, due: string|null, overdue: bool, completed: bool, url: string|null}>
	 * @throws NotFoundError|PermissionError|InternalError|BadRequestError when the row is not in the table or view, or the user may not read it
	 */
	public function findForRow(int $rowId, ?int $tableId, ?int $viewId, string $userId): array {
		$this->rowService->findInNode($rowId, $tableId, $viewId, $userId);
		$links = array_values(array_filter(
			$this->linkService->findForRow($rowId, $userId),
			static fn (Link $link): bool => $link->getDirection() === Link::DIRECTION_OUTGOING && $link->getTargetType() === TaskLinkTarget::TYPE,
		));
		$refs = [];
		foreach ($links as $link) {
			$parts = TaskLinkTarget::split((string)$link->getTargetId());
			if ($parts !== null) {
				$refs[] = $parts;
			}
		}
		$tasks = $this->taskReader->findMany($userId, $refs);
		$now = $this->timeFactory->getDateTime('now')->getTimestamp();

		$rows = [];
		foreach ($links as $link) {
			$task = $tasks[$link->getTargetId()] ?? null;
			if ($task !== null && $task['completed']) {
				continue;
			}
			$due = $task['due'] ?? null;
			$rows[] = [
				'linkId' => (int)$link->getId(),
				'title' => $task['title'] ?? (string)($link->getSummaryArray()['title'] ?? ''),
				'due' => $due,
				'overdue' => $due !== null && (new DateTimeImmutable($due))->getTimestamp() < $now,
				'completed' => false,
				'url' => $link->getOpenUrl(),
			];
		}
		usort($rows, static fn (array $a, array $b): int => ($a['due'] === null) <=> ($b['due'] === null)
			?: strcmp((string)$a['due'], (string)$b['due'])
			?: $a['linkId'] <=> $b['linkId']);
		return array_slice($rows, 0, self::LIMIT);
	}
}
