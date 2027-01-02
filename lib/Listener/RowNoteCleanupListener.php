<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Listener;

use OCA\Tables\Event\RowDeletedEvent;
use OCA\Tables\Service\RowNoteService;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;

/**
 * Removes the notes of a deleted row, so a new row that gets its id never shows them.
 *
 * @template-implements IEventListener<Event|RowDeletedEvent>
 */
final class RowNoteCleanupListener implements IEventListener {
	public function __construct(
		private readonly RowNoteService $rowNoteService,
	) {
	}

	public function handle(Event $event): void {
		if (!($event instanceof RowDeletedEvent)) {
			return;
		}
		$this->rowNoteService->removeAll($event->getRow()->rowId);
	}
}
