<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2027 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Db;

use DateTime;
use OCA\Tables\Db\RowLock;
use OCA\Tables\Db\RowLockMapper;
use OCA\Tables\Tests\Unit\Database\DatabaseTestCase;

/**
 * Runs against the database.
 */
class RowLockMapperTest extends DatabaseTestCase {
	private const ROW = 990301;
	private const NOW = '2026-12-19T10:00:00+00:00';

	private RowLockMapper $mapper;

	protected function setUp(): void {
		parent::setUp();
		$this->mapper = new RowLockMapper($this->connectionAdapter);
		$this->mapper->deleteForRow(self::ROW);
	}

	protected function tearDown(): void {
		$this->mapper->deleteForRow(self::ROW);
		parent::tearDown();
	}

	public function testOnlyOneCallerTakesOverAnExpiredLock(): void {
		$expired = $this->store('carol', '2026-12-19T09:00:00+00:00');
		// both callers read the expired lock before either writes
		$readByAlice = $this->mapper->findForRow(self::ROW);
		$readByBob = $this->mapper->findForRow(self::ROW);

		$aliceWins = $this->mapper->takeOver($readByAlice, 'alice', new DateTime('2026-12-19T10:05:00+00:00'), new DateTime(self::NOW));
		$bobWins = $this->mapper->takeOver($readByBob, 'bob', new DateTime('2026-12-19T10:05:00+00:00'), new DateTime(self::NOW));

		$this->assertTrue($aliceWins);
		$this->assertFalse($bobWins);
		$this->assertSame('alice', $this->mapper->findForRow(self::ROW)?->getUserId());
		$this->assertSame($expired->getId(), $this->mapper->findForRow(self::ROW)?->getId());
	}

	public function testTheHolderRenewsALockThatHasNotExpired(): void {
		$lock = $this->store('alice', '2026-12-19T10:02:00+00:00');

		$this->assertTrue($this->mapper->takeOver($lock, 'alice', new DateTime('2026-12-19T10:10:00+00:00'), new DateTime(self::NOW)));
		$this->assertFalse($this->mapper->takeOver($lock, 'bob', new DateTime('2026-12-19T10:10:00+00:00'), new DateTime(self::NOW)));
		$this->assertEquals(new DateTime('2026-12-19T10:10:00+00:00'), $this->mapper->findForRow(self::ROW)?->getExpiresAt());
	}

	private function store(string $userId, string $expiresAt): RowLock {
		$lock = new RowLock();
		$lock->setRowId(self::ROW);
		$lock->setTableId(990300);
		$lock->setUserId($userId);
		$lock->setExpiresAt(new DateTime($expiresAt));
		return $this->mapper->insert($lock);
	}
}
