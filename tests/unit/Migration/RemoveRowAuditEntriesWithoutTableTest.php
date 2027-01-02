<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Migration;

use DateTime;
use OCA\Tables\Db\RowAuditEntry;
use OCA\Tables\Db\RowAuditEntryMapper;
use OCA\Tables\Migration\RemoveRowAuditEntriesWithoutTable;
use OCA\Tables\Tests\Unit\Database\DatabaseTestCase;
use OCP\IAppConfig;
use OCP\Migration\IOutput;

/**
 * Removing the audit entries of deleted tables, against the database.
 */
class RemoveRowAuditEntriesWithoutTableTest extends DatabaseTestCase {
	private RowAuditEntryMapper $mapper;

	protected function setUp(): void {
		parent::setUp();
		$this->connectionAdapter->beginTransaction();
		$this->mapper = new RowAuditEntryMapper($this->connectionAdapter);
	}

	protected function tearDown(): void {
		$this->connectionAdapter->rollBack();
		parent::tearDown();
	}

	public function testEntriesOfADeletedTableAreRemovedOnce(): void {
		$tableId = $this->createTestTable()['id'];
		$deletedTableId = $tableId + 1000;
		$this->entry($tableId, 1);
		$this->entry($deletedTableId, 2);
		$this->entry($deletedTableId, 3);

		$done = false;
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getValueBool')->willReturnCallback(static function () use (&$done): bool {
			return $done;
		});
		$appConfig->expects($this->once())->method('setValueBool')->willReturnCallback(static function () use (&$done): bool {
			$done = true;
			return true;
		});
		$step = new RemoveRowAuditEntriesWithoutTable($this->mapper, $appConfig);

		$output = $this->createMock(IOutput::class);
		$output->expects($this->once())->method('info')->with('2 row audit entries of deleted tables removed.');
		$step->run($output);
		$step->run($this->createMock(IOutput::class));

		$this->assertSame(1, $this->mapper->countForRow(1));
		$this->assertSame(0, $this->mapper->countForRow(2));
		$this->assertSame(0, $this->mapper->countForRow(3));
		$this->assertSame($tableId, $this->mapper->findTableIdForRow(1));
		$this->assertNull($this->mapper->findTableIdForRow(2));
	}

	private function entry(int $tableId, int $rowId): void {
		$entry = new RowAuditEntry();
		$entry->setTableId($tableId);
		$entry->setRowId($rowId);
		$entry->setAction(RowAuditEntry::ACTION_CREATE);
		$entry->setUserId('user1');
		$entry->setCreatedAt(new DateTime());
		$entry->setChanges('[]');
		$this->mapper->insert($entry);
	}
}
