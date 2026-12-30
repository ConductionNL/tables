<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Listener;

use OCA\Tables\Db\Row2;
use OCA\Tables\Event\RowAddedEvent;
use OCA\Tables\Event\RowDeletedEvent;
use OCA\Tables\Listener\RowTagCleanupListener;
use OCA\Tables\Service\RowTagService;
use PHPUnit\Framework\TestCase;

class RowTagCleanupListenerTest extends TestCase {
	private function row(): Row2 {
		$row = new Row2();
		$row->setId(42);
		$row->setTableId(5);
		return $row;
	}

	public function testADeletedRowLosesItsTags(): void {
		$service = $this->createMock(RowTagService::class);
		$service->expects(self::once())->method('removeAll')->with(42);

		(new RowTagCleanupListener($service))->handle(new RowDeletedEvent($this->row(), []));
	}

	public function testOtherRowEventsLeaveTheTags(): void {
		$service = $this->createMock(RowTagService::class);
		$service->expects(self::never())->method('removeAll');

		(new RowTagCleanupListener($service))->handle(new RowAddedEvent($this->row()));
	}
}
