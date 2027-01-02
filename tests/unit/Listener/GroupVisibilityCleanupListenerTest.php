<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Listener;

use OCA\Tables\Listener\GroupVisibilityCleanupListener;
use OCA\Tables\Service\MenuService;
use OCA\Tables\Service\PageService;
use OCP\DB\Exception;
use OCP\EventDispatcher\Event;
use OCP\Group\Events\GroupCreatedEvent;
use OCP\Group\Events\GroupDeletedEvent;
use OCP\IGroup;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class GroupVisibilityCleanupListenerTest extends TestCase {
	public function testADeletedGroupLeavesMenuItemsPagesAndWidgets(): void {
		$menuService = $this->createMock(MenuService::class);
		$menuService->expects($this->once())->method('removeGroup')->with('caseworkers');
		$pageService = $this->createMock(PageService::class);
		$pageService->expects($this->once())->method('removeGroup')->with('caseworkers');

		$this->listener($menuService, $pageService)->handle(new GroupDeletedEvent($this->group('caseworkers')));
	}

	public function testOtherEventsChangeNothing(): void {
		$menuService = $this->createMock(MenuService::class);
		$menuService->expects($this->never())->method('removeGroup');
		$pageService = $this->createMock(PageService::class);
		$pageService->expects($this->never())->method('removeGroup');
		$listener = $this->listener($menuService, $pageService);

		$listener->handle(new GroupCreatedEvent($this->group('caseworkers')));
		$listener->handle(new Event());
	}

	public function testAFailedMenuCleanupIsLoggedAndThePagesAreStillCleaned(): void {
		$menuService = $this->createMock(MenuService::class);
		$menuService->method('removeGroup')->willThrowException(new Exception('database gone'));
		$pageService = $this->createMock(PageService::class);
		$pageService->expects($this->once())->method('removeGroup')->with('caseworkers');
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('error')->with($this->stringContains('caseworkers'));

		$this->listener($menuService, $pageService, $logger)->handle(new GroupDeletedEvent($this->group('caseworkers')));
	}

	private function listener(MenuService $menuService, PageService $pageService, ?LoggerInterface $logger = null): GroupVisibilityCleanupListener {
		return new GroupVisibilityCleanupListener($menuService, $pageService, $logger ?? $this->createMock(LoggerInterface::class));
	}

	private function group(string $gid): IGroup {
		$group = $this->createMock(IGroup::class);
		$group->method('getGID')->willReturn($gid);
		return $group;
	}
}
