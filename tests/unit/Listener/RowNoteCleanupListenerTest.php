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
use OCA\Tables\Listener\RowNoteCleanupListener;
use OCA\Tables\Service\RowNoteService;
use PHPUnit\Framework\TestCase;

class RowNoteCleanupListenerTest extends TestCase {
	private function row(): Row2 {
		$row = new Row2();
		$row->setId(42);
		$row->setTableId(5);
		return $row;
	}

	public function testADeletedRowLosesItsNotes(): void {
		$service = $this->createMock(RowNoteService::class);
		$service->expects(self::once())->method('removeAll')->with(42);

		(new RowNoteCleanupListener($service))->handle(new RowDeletedEvent($this->row(), []));
	}

	public function testOtherRowEventsLeaveTheNotes(): void {
		$service = $this->createMock(RowNoteService::class);
		$service->expects(self::never())->method('removeAll');

		(new RowNoteCleanupListener($service))->handle(new RowAddedEvent($this->row()));
	}
}
