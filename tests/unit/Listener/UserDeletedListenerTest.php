<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Listener;

use OCA\Tables\Db\Table;
use OCA\Tables\Listener\UserDeletedListener;
use OCA\Tables\Model\TableDeleteRelationMode;
use OCA\Tables\Service\TableService;
use OCP\IUser;
use OCP\User\Events\BeforeUserDeletedEvent;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class UserDeletedListenerTest extends TestCase {
	public function testTheTablesOfADeletedUserOnlyUnlinkTheRelationsOfOtherTables(): void {
		$table = new Table();
		$table->setId(5);
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('bob');
		$tableService = $this->createMock(TableService::class);
		$tableService->method('findAll')->willReturn([$table]);
		$tableService->expects($this->once())->method('delete')->with(5, 'bob', TableDeleteRelationMode::UnlinkOnly);

		(new UserDeletedListener($tableService, $this->createMock(LoggerInterface::class)))->handle(new BeforeUserDeletedEvent($user));
	}
}
