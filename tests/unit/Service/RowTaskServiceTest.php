<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Service;

use DateTime;
use OCA\Tables\Db\Link;
use OCA\Tables\Errors\NotFoundError;
use OCA\Tables\Errors\PermissionError;
use OCA\Tables\Link\TaskReader;
use OCA\Tables\Service\LinkService;
use OCA\Tables\Service\RowService;
use OCA\Tables\Service\RowTaskService;
use OCP\AppFramework\Utility\ITimeFactory;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class RowTaskServiceTest extends TestCase {
	private LinkService&MockObject $linkService;
	private RowService&MockObject $rowService;
	private TaskReader&MockObject $reader;
	private RowTaskService $service;

	protected function setUp(): void {
		$this->linkService = $this->createMock(LinkService::class);
		$this->rowService = $this->createMock(RowService::class);
		$this->reader = $this->createMock(TaskReader::class);
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getDateTime')->willReturn(new DateTime('2027-01-02T12:00:00+00:00'));
		$this->service = new RowTaskService($this->linkService, $this->rowService, $this->reader, $time);
	}

	private function link(int $id, string $targetType, string $targetId, string $summary = '', string $direction = Link::DIRECTION_OUTGOING, ?string $url = 'https://cloud/x'): Link {
		$link = new Link();
		$link->setId($id);
		$link->setEnds('tables_row', '7', $targetType, $targetId);
		$link->setSummary($summary === '' ? null : json_encode(['title' => $summary]));
		$link->setDirection($direction);
		$link->setOpenUrl($url);
		return $link;
	}

	public function testTasksComeByDueDateOverdueMarkedAndUndatedLast(): void {
		$this->linkService->method('findForRow')->with(7, 'bob')->willReturn([
			$this->link(1, 'task', 'p/none.ics'),
			$this->link(2, 'task', 'p/late.ics'),
			$this->link(3, 'task', 'p/soon.ics'),
			$this->link(4, 'file', '12'),
			$this->link(5, 'task', 'p/back.ics', '', Link::DIRECTION_INCOMING),
			$this->link(6, 'task', 'p/done.ics'),
		]);
		$this->reader->method('findMany')->willReturn([
			'p/none.ics' => ['title' => 'No date', 'due' => null, 'completed' => false],
			'p/late.ics' => ['title' => 'Late', 'due' => '2027-01-01T09:00:00+00:00', 'completed' => false],
			'p/soon.ics' => ['title' => 'Soon', 'due' => '2027-01-05T09:00:00+00:00', 'completed' => false],
			'p/done.ics' => ['title' => 'Done', 'due' => '2026-12-01T09:00:00+00:00', 'completed' => true],
		]);

		$tasks = $this->service->findForRow(7, 3, null, 'bob');

		$this->assertSame(['Late', 'Soon', 'No date'], array_column($tasks, 'title'));
		$this->assertSame([true, false, false], array_column($tasks, 'overdue'));
		$this->assertSame([2, 3, 1], array_column($tasks, 'linkId'));
	}

	public function testATaskTheReaderCannotReadShowsItsKeptTitleWithoutAUrl(): void {
		$this->linkService->method('findForRow')->willReturn([$this->link(1, 'task', 'p/secret.ics', 'Call the applicant', Link::DIRECTION_OUTGOING, null)]);
		$this->reader->method('findMany')->willReturn([]);

		$tasks = $this->service->findForRow(7, 3, null, 'carol');

		$this->assertSame([['linkId' => 1, 'title' => 'Call the applicant', 'due' => null, 'overdue' => false, 'completed' => false, 'url' => null]], $tasks);
	}

	public function testOnlyFiveTasksAreReturned(): void {
		$links = [];
		$found = [];
		for ($i = 1; $i <= 8; $i++) {
			$links[] = $this->link($i, 'task', 'p/t' . $i . '.ics');
			$found['p/t' . $i . '.ics'] = ['title' => 'T' . $i, 'due' => '2027-02-0' . $i . 'T09:00:00+00:00', 'completed' => false];
		}
		$this->linkService->method('findForRow')->willReturn($links);
		$this->reader->method('findMany')->willReturn($found);

		$this->assertSame(['T1', 'T2', 'T3', 'T4', 'T5'], array_column($this->service->findForRow(7, 3, null, 'bob'), 'title'));
	}

	public function testARowOutsideTheNodeIsNotFoundAndNothingIsRead(): void {
		$this->rowService->method('findInNode')->willThrowException(new NotFoundError('no row'));
		$this->linkService->expects($this->never())->method('findForRow');

		$this->expectException(NotFoundError::class);
		$this->service->findForRow(7, null, 4, 'bob');
	}

	public function testAReaderWhoMayNotReadTheRowsGetsNoTasks(): void {
		$this->linkService->method('findForRow')->willThrowException(new PermissionError('no'));
		$this->reader->expects($this->never())->method('findMany');

		$this->expectException(PermissionError::class);
		$this->service->findForRow(7, 3, null, 'mallory');
	}
}
