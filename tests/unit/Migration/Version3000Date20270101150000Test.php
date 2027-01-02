<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2027 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Migration;

use OCA\Tables\Migration\Version3000Date20270101150000;
use OCA\Tables\Tests\Unit\Database\DatabaseTestCase;
use OCP\DB\ISchemaWrapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\Migration\IOutput;

class Version3000Date20270101150000Test extends DatabaseTestCase {
	private const FLAGS = ['permission_read', 'permission_create', 'permission_update', 'permission_delete', 'permission_manage'];

	protected function setUp(): void {
		parent::setUp();
		// the step changes every share it matches; rolling back keeps the instance as it was
		$this->connectionAdapter->beginTransaction();
	}

	protected function tearDown(): void {
		$this->connectionAdapter->rollBack();
		parent::tearDown();
	}

	public function testApplicationSharesWithoutRightsGetTheDataRightsAndOthersStayAsTheyAre(): void {
		$none = $this->share('context', [false, false, false, false, false]);
		$unset = $this->share('context', [null, null, null, null, null]);
		$readOnly = $this->share('context', [true, false, false, false, false]);
		$withManageOnly = $this->share('context', [false, false, false, false, true]);
		$table = $this->share('table', [false, false, false, false, false]);

		$this->runStep();

		$this->assertSame([true, true, true, true, false], $this->flags($none));
		$this->assertSame([true, true, true, true, false], $this->flags($unset));
		$this->assertSame([true, false, false, false, false], $this->flags($readOnly));
		// manage gave no data rights of its own: the node permissions did, and this share keeps exactly those
		$this->assertSame([true, true, true, true, false], $this->flags($withManageOnly));
		$this->assertSame([false, false, false, false, false], $this->flags($table));
	}

	public function testASecondRunChangesNothing(): void {
		$readOnly = $this->share('context', [true, false, false, false, false]);
		$this->runStep();

		$this->runStep();

		$this->assertSame([true, false, false, false, false], $this->flags($readOnly));
	}

	private function runStep(): void {
		(new Version3000Date20270101150000($this->connectionAdapter))
			->postSchemaChange($this->createMock(IOutput::class), fn () => $this->createMock(ISchemaWrapper::class), []);
	}

	/**
	 * @param list<?bool> $flags read, create, update, delete, manage
	 */
	private function share(string $nodeType, array $flags): int {
		$qb = $this->connectionAdapter->getQueryBuilder();
		$values = [
			'sender' => $qb->createNamedParameter('builder'),
			'receiver' => $qb->createNamedParameter('reader'),
			'receiver_type' => $qb->createNamedParameter('user'),
			'node_id' => $qb->createNamedParameter(987654, IQueryBuilder::PARAM_INT),
			'node_type' => $qb->createNamedParameter($nodeType),
			'created_at' => $qb->createNamedParameter('2026-01-01 00:00:00'),
			'last_edit_at' => $qb->createNamedParameter('2026-01-01 00:00:00'),
		];
		foreach (self::FLAGS as $i => $column) {
			$values[$column] = $flags[$i] === null
				? $qb->createNamedParameter(null, IQueryBuilder::PARAM_NULL)
				: $qb->createNamedParameter($flags[$i], IQueryBuilder::PARAM_BOOL);
		}
		$qb->insert('tables_shares')->values($values)->executeStatement();
		return $qb->getLastInsertId();
	}

	/**
	 * @return list<bool>
	 */
	private function flags(int $shareId): array {
		$qb = $this->connectionAdapter->getQueryBuilder();
		$qb->select(...self::FLAGS)
			->from('tables_shares')
			->where($qb->expr()->eq('id', $qb->createNamedParameter($shareId, IQueryBuilder::PARAM_INT)));
		$result = $qb->executeQuery();
		$row = $result->fetch();
		$result->closeCursor();
		return array_map(static fn (string $column): bool => (bool)$row[$column], self::FLAGS);
	}
}
