<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Db;

use OCA\Tables\AppInfo\Application;
use OCA\Tables\Db\Application as ApplicationEntity;
use OCA\Tables\Db\ApplicationMapper;
use OCA\Tables\Db\Share;
use OCA\Tables\Db\ShareMapper;
use OCA\Tables\Helper\CircleHelper;
use OCA\Tables\Helper\GroupHelper;
use OCA\Tables\Helper\UserHelper;
use OCA\Tables\Tests\Unit\Database\DatabaseTestCase;
use Psr\Log\LoggerInterface;

class ApplicationMapperSlugTest extends DatabaseTestCase {
	private ApplicationMapper $contextMapper;
	private ShareMapper $shareMapper;

	protected function setUp(): void {
		parent::setUp();
		$this->cleanupTablesData();

		$userHelper = $this->createMock(UserHelper::class);
		$userHelper->method('getGroupIdsForUser')->willReturnMap([
			['carol', ['sales']],
			['dave', ['sales']],
		]);
		$this->contextMapper = new ApplicationMapper($this->connectionAdapter, $userHelper, $this->createMock(GroupHelper::class), $this->createMock(CircleHelper::class));
		$this->shareMapper = new ShareMapper($this->createMock(LoggerInterface::class), $this->connectionAdapter);
	}

	protected function tearDown(): void {
		$this->cleanupTablesData();
		parent::tearDown();
	}

	public function testFindsTheOwnersApplication(): void {
		$id = $this->insertContext('alice', 'crm');

		$this->assertSame($id, $this->contextMapper->findIdBySlug('crm', 'alice'));
	}

	public function testDoesNotFindAnApplicationThatIsNotSharedWithTheUser(): void {
		$this->insertContext('alice', 'crm');

		$this->assertNull($this->contextMapper->findIdBySlug('crm', 'bob'));
	}

	public function testFindsAnApplicationSharedWithTheUserOnceAlsoWithAGroupShare(): void {
		$id = $this->insertContext('alice', 'crm');
		$this->share($id, 'user', 'bob');
		$this->share($id, 'group', 'sales');
		$this->share($id, 'user', 'carol');

		$this->assertSame($id, $this->contextMapper->findIdBySlug('crm', 'bob'));
		$this->assertSame($id, $this->contextMapper->findIdBySlug('crm', 'carol'));
	}

	public function testFindsAnApplicationSharedOnlyWithAGroupOfTheUser(): void {
		$id = $this->insertContext('alice', 'crm');
		$this->share($id, 'group', 'sales');

		$this->assertSame($id, $this->contextMapper->findIdBySlug('crm', 'dave'));
		$this->assertNull($this->contextMapper->findIdBySlug('crm', 'bob'));
	}

	public function testFindsAnApplicationTheUserSharedWithSomeoneElse(): void {
		$id = $this->insertContext('alice', 'crm');
		$this->share($id, 'user', 'bob', 'erin');

		$this->assertSame($id, $this->contextMapper->findIdBySlug('crm', 'erin'));
	}

	public function testFindsOnlyTheApplicationsTheUserCanAccess(): void {
		$shared = $this->insertContext('alice', 'crm');
		$this->share($shared, 'user', 'bob');
		$this->insertContext('erin', 'sales');

		$this->assertSame($shared, $this->contextMapper->findIdBySlug('crm', 'bob'));
		$this->assertNull($this->contextMapper->findIdBySlug('sales', 'bob'));
	}

	private function insertContext(string $ownerId, string $slug): int {
		$context = new ApplicationEntity();
		$context->setName('Application of ' . $ownerId);
		$context->setIcon('equalizer');
		$context->setDescription('');
		$context->setOwnerId($ownerId);
		$context->setOwnerType(Application::OWNER_TYPE_USER);
		$context->setSlug($slug);
		return $this->contextMapper->insert($context)->getId();
	}

	private function share(int $contextId, string $receiverType, string $receiver, string $sender = 'alice'): void {
		$share = new Share();
		$share->setSender($sender);
		$share->setReceiver($receiver);
		$share->setReceiverType($receiverType);
		$share->setNodeId($contextId);
		$share->setNodeType('context');
		$share->setPermissionRead(true);
		$share->setPermissionCreate(false);
		$share->setPermissionUpdate(false);
		$share->setPermissionDelete(false);
		$share->setPermissionManage(false);
		$share->setCreatedAt('2026-11-16 12:00:00');
		$share->setLastEditAt('2026-11-16 12:00:00');
		$this->shareMapper->insert($share);
	}
}
