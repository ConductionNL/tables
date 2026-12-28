<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Listener;

use OCA\Tables\Db\RowCellTagMapper;
use OCA\Tables\Listener\SystemTagDeletedListener;
use OCP\SystemTag\ISystemTag;
use OCP\SystemTag\ManagerEvent;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class SystemTagDeletedListenerTest extends TestCase {
	public function testRemovesADeletedTagFromEveryCell(): void {
		$mapper = $this->createMock(RowCellTagMapper::class);
		$mapper->expects($this->once())->method('deleteAllForTag')->with(7);

		(new SystemTagDeletedListener($mapper, $this->createMock(LoggerInterface::class)))->handle(new ManagerEvent(ManagerEvent::EVENT_DELETE, $this->tag(7)));
	}

	public function testIgnoresOtherTagEvents(): void {
		$mapper = $this->createMock(RowCellTagMapper::class);
		$mapper->expects($this->never())->method('deleteAllForTag');

		(new SystemTagDeletedListener($mapper, $this->createMock(LoggerInterface::class)))->handle(new ManagerEvent(ManagerEvent::EVENT_CREATE, $this->tag(7)));
	}

	private function tag(int $id): ISystemTag {
		$tag = $this->createMock(ISystemTag::class);
		$tag->method('getId')->willReturn((string)$id);
		return $tag;
	}
}
