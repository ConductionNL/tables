<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Listener;

use OCA\Tables\Service\MenuService;
use OCA\Tables\Service\PageService;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\Group\Events\GroupDeletedEvent;
use Psr\Log\LoggerInterface;

/**
 * Takes a deleted group out of the groups that menu items, pages and widgets of applications are
 * limited to. The menu and the pages are cleaned independently, so a failure in one leaves the other clean.
 *
 * @template-implements IEventListener<Event>
 */
final class GroupVisibilityCleanupListener implements IEventListener {
	public function __construct(
		private readonly MenuService $menuService,
		private readonly PageService $pageService,
		private readonly LoggerInterface $logger,
	) {
	}

	public function handle(Event $event): void {
		if (!$event instanceof GroupDeletedEvent) {
			return;
		}
		$groupId = $event->getGroup()->getGID();
		try {
			$this->menuService->removeGroup($groupId);
		} catch (\OCP\DB\Exception $e) {
			$this->logger->error('Could not remove deleted group ' . $groupId . ' from menu items', ['exception' => $e]);
		}
		try {
			$this->pageService->removeGroup($groupId);
		} catch (\OCP\DB\Exception $e) {
			$this->logger->error('Could not remove deleted group ' . $groupId . ' from pages and widgets', ['exception' => $e]);
		}
	}
}
