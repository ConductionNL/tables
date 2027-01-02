<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2027 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Db;

use OCA\Tables\Db\ApplicationMapper;
use OCA\Tables\Helper\CircleHelper;
use OCA\Tables\Helper\GroupHelper;
use OCA\Tables\Helper\UserHelper;
use OCA\Tables\Tests\Unit\Database\DatabaseTestCase;
use OCP\DB\QueryBuilder\IQueryBuilder;

/**
 * Runs against the database: the rights of each share as an application lists them.
 */
class ApplicationMapperSharingTest extends DatabaseTestCase {
	private const OWNER = 'sharing-test-owner';

	private ApplicationMapper $mapper;

	protected function setUp(): void {
		parent::setUp();
		$this->connectionAdapter->beginTransaction();
		$userHelper = $this->createMock(UserHelper::class);
		$userHelper->method('getGroupIdsForUser')->willReturn([]);
		$userHelper->method('getUserDisplayName')->willReturnArgument(0);
		$this->mapper = new ApplicationMapper($this->connectionAdapter, $userHelper, $this->createMock(GroupHelper::class), $this->createMock(CircleHelper::class));
	}

	protected function tearDown(): void {
		$this->connectionAdapter->rollBack();
		parent::tearDown();
	}

	public function testEachShareListsItsDataRightsAndNeverManage(): void {
		$contextId = $this->insertContext();
		$readOnly = $this->insertShare($contextId, 'reader', [true, false, false, false, false]);
		$editorWithAStoredManageFlag = $this->insertShare($contextId, 'editor', [true, true, true, false, true]);

		$sharing = $this->mapper->findById($contextId, self::OWNER)->getSharing();

		$this->assertSame(['read' => true, 'create' => false, 'update' => false, 'delete' => false, 'manage' => false], $sharing[$readOnly]['permissions']);
		$this->assertSame(['read' => true, 'create' => true, 'update' => true, 'delete' => false, 'manage' => false], $sharing[$editorWithAStoredManageFlag]['permissions']);
	}

	private function insertContext(): int {
		$qb = $this->connectionAdapter->getQueryBuilder();
		$qb->insert('tables_applications_application')
			->values([
				'name' => $qb->createNamedParameter('Sharing application'),
				'slug' => $qb->createNamedParameter('sharing_application_' . bin2hex(random_bytes(8))),
				'icon' => $qb->createNamedParameter('app'),
				'description' => $qb->createNamedParameter(''),
				'owner_id' => $qb->createNamedParameter(self::OWNER),
				'owner_type' => $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT),
			])
			->executeStatement();
		return $qb->getLastInsertId();
	}

	/**
	 * @param list<bool> $flags read, create, update, delete, manage
	 */
	private function insertShare(int $contextId, string $receiver, array $flags): int {
		$qb = $this->connectionAdapter->getQueryBuilder();
		$qb->insert('tables_shares')
			->values([
				'sender' => $qb->createNamedParameter(self::OWNER),
				'receiver' => $qb->createNamedParameter($receiver),
				'receiver_type' => $qb->createNamedParameter('user'),
				'node_id' => $qb->createNamedParameter($contextId, IQueryBuilder::PARAM_INT),
				'node_type' => $qb->createNamedParameter('context'),
				'permission_read' => $qb->createNamedParameter($flags[0], IQueryBuilder::PARAM_BOOL),
				'permission_create' => $qb->createNamedParameter($flags[1], IQueryBuilder::PARAM_BOOL),
				'permission_update' => $qb->createNamedParameter($flags[2], IQueryBuilder::PARAM_BOOL),
				'permission_delete' => $qb->createNamedParameter($flags[3], IQueryBuilder::PARAM_BOOL),
				'permission_manage' => $qb->createNamedParameter($flags[4], IQueryBuilder::PARAM_BOOL),
				'created_at' => $qb->createNamedParameter('2026-01-01 00:00:00'),
				'last_edit_at' => $qb->createNamedParameter('2026-01-01 00:00:00'),
			])
			->executeStatement();
		return $qb->getLastInsertId();
	}
}
