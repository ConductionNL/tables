<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Listener;

use OCA\Tables\Event\RowDeletedEvent;
use OCA\Tables\Service\RowTagService;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;

/**
 * Takes the system tags off a deleted row, so a new row that gets its id never shows them.
 *
 * @template-implements IEventListener<Event|RowDeletedEvent>
 */
final class RowTagCleanupListener implements IEventListener {
	public function __construct(
		private readonly RowTagService $rowTagService,
	) {
	}

	public function handle(Event $event): void {
		if (!($event instanceof RowDeletedEvent)) {
			return;
		}
		$this->rowTagService->removeAll($event->getRow()->rowId);
	}
}
