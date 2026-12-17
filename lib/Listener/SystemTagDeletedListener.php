<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Listener;

use OCA\Tables\Db\RowCellTagMapper;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\SystemTag\ManagerEvent;
use Psr\Log\LoggerInterface;

/**
 * Removes a deleted system tag from every tag cell. Listens to the ManagerEvent that every
 * supported Nextcloud version dispatches; TagDeletedEvent replaces it once 35 is the minimum.
 *
 * @template-implements IEventListener<Event>
 */
final class SystemTagDeletedListener implements IEventListener {
	public function __construct(
		private readonly RowCellTagMapper $cellMapper,
		private readonly LoggerInterface $logger,
	) {
	}

	public function handle(Event $event): void {
		if (!$event instanceof ManagerEvent || $event->getEvent() !== ManagerEvent::EVENT_DELETE) {
			return;
		}
		$tag = $event->getTag();
		try {
			$this->cellMapper->deleteAllForTag((int)$tag->getId());
		} catch (\OCP\DB\Exception $e) {
			$this->logger->error('Could not remove deleted tag ' . $tag->getId() . ' from tag cells', ['exception' => $e]);
		}
	}
}
