<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Listener;

use OCA\Tables\BackgroundJob\ReindexUsergroupCellsJob;
use OCA\Tables\Constants\UsergroupType;
use OCA\Tables\Listener\DisplayNameChangedListener;
use OCP\BackgroundJob\IJobList;
use OCP\Group\Events\GroupChangedEvent;
use OCP\IGroup;
use OCP\IUser;
use OCP\User\Events\UserChangedEvent;
use PHPUnit\Framework\TestCase;

class DisplayNameChangedListenerTest extends TestCase {
	public function testQueuesReindexingTheCellsOfARenamedUser(): void {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('ada');
		$jobList = $this->createMock(IJobList::class);
		$jobList->expects($this->once())->method('add')->with(ReindexUsergroupCellsJob::class, ['type' => UsergroupType::USER, 'id' => 'ada']);

		(new DisplayNameChangedListener($jobList))->handle(new UserChangedEvent($user, 'displayName', 'Ada King', 'Ada Lovelace'));
	}

	public function testQueuesReindexingTheCellsOfARenamedGroup(): void {
		$group = $this->createMock(IGroup::class);
		$group->method('getGID')->willReturn('engineers');
		$jobList = $this->createMock(IJobList::class);
		$jobList->expects($this->once())->method('add')->with(ReindexUsergroupCellsJob::class, ['type' => UsergroupType::GROUP, 'id' => 'engineers']);

		(new DisplayNameChangedListener($jobList))->handle(new GroupChangedEvent($group, 'displayName', 'Engineering', 'Engineers'));
	}

	public function testIgnoresOtherChanges(): void {
		$jobList = $this->createMock(IJobList::class);
		$jobList->expects($this->never())->method('add');

		(new DisplayNameChangedListener($jobList))->handle(new UserChangedEvent($this->createMock(IUser::class), 'eMailAddress', 'a@example.org', 'b@example.org'));
	}
}
