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
 * Takes a deleted group out of the groups that menu items and pages of applications are limited to.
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
			$this->pageService->removeGroup($groupId);
		} catch (\OCP\DB\Exception $e) {
			$this->logger->error('Could not remove deleted group ' . $groupId . ' from menu items and pages', ['exception' => $e]);
		}
	}
}
