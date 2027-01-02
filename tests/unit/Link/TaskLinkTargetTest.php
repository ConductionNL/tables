<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Link;

use DateTimeImmutable;
use OCA\Tables\Link\TaskLinkTarget;
use OCA\Tables\Link\TaskReader;
use OCP\Calendar\ICalendarQuery;
use OCP\Calendar\IManager;
use OCP\IURLGenerator;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class TaskLinkTargetTest extends TestCase {
	private IManager&MockObject $calendars;
	private TaskLinkTarget $target;

	protected function setUp(): void {
		$urls = $this->createMock(IURLGenerator::class);
		$urls->method('getAbsoluteURL')->willReturnCallback(fn (string $path) => 'https://cloud' . ($path === '' ? '/' : $path));
		$this->calendars = $this->createMock(IManager::class);
		$this->calendars->method('newQuery')->willReturn($this->createMock(ICalendarQuery::class));
		$this->target = new TaskLinkTarget(new TaskReader($this->calendars), $urls);
	}

	private function task(string $uri, string $title, ?string $due = null, string $status = 'NEEDS-ACTION'): array {
		$object = ['SUMMARY' => [[$title, []]], 'STATUS' => [[$status, []]]];
		if ($due !== null) {
			$object['DUE'] = [[new DateTimeImmutable($due), []]];
		}
		return ['uri' => $uri, 'calendar-uri' => 'personal', 'objects' => [$object]];
	}

	public function testATaskTheUserCanReadOpens(): void {
		$this->calendars->method('searchForPrincipal')->willReturn([$this->task('call.ics', 'Call the applicant')]);

		$this->assertTrue($this->target->canOpen('personal/call.ics', 'bob'));
		$this->assertSame(['title' => 'Call the applicant'], $this->target->summary('personal/call.ics', 'bob'));
		$this->assertSame('https://cloud/apps/tasks/#/calendars/personal/call.ics', $this->target->getUrl('personal/call.ics'));
	}

	public function testATaskTheUserCannotReadDoesNotOpen(): void {
		$this->calendars->method('searchForPrincipal')->willReturn([]);

		$this->assertFalse($this->target->canOpen('personal/call.ics', 'carol'));
		$this->assertSame([], $this->target->summary('personal/call.ics', 'carol'));
	}

	public function testAnIdWithoutACalendarIsNotATask(): void {
		$this->assertFalse($this->target->canOpen('call.ics', 'bob'));
		$this->assertNull(TaskLinkTarget::split('/call.ics'));
		$this->assertSame(['personal', 'a/b.ics'], TaskLinkTarget::split('personal/a/b.ics'));
	}

	public function testAUrlOfTheTasksAppNamesTheTask(): void {
		$this->assertSame('personal/call.ics', $this->target->idFromUrl('https://cloud/apps/tasks/#/calendars/personal/tasks/call.ics'));
		$this->assertSame('my cal/call.ics', $this->target->idFromUrl('https://cloud/index.php/apps/tasks/#/calendars/my%20cal/tasks/call.ics'));
		$this->assertNull($this->target->idFromUrl('https://cloud/apps/tasks/#/calendars/personal'));
		$this->assertNull($this->target->idFromUrl('https://cloud/apps/files/'));
	}

	public function testTheReaderKeepsDueDateAndDoneState(): void {
		$this->calendars->method('searchForPrincipal')->willReturn([
			$this->task('a.ics', 'Open', '2027-01-03T10:00:00+00:00'),
			$this->task('b.ics', 'Done', null, 'COMPLETED'),
		]);
		$reader = new TaskReader($this->calendars);

		$found = $reader->findMany('bob', [['personal', 'a.ics'], ['personal', 'b.ics'], ['personal', 'gone.ics']]);

		$this->assertSame(['personal/a.ics', 'personal/b.ics'], array_keys($found));
		$this->assertSame('2027-01-03T10:00:00+00:00', $found['personal/a.ics']['due']);
		$this->assertFalse($found['personal/a.ics']['completed']);
		$this->assertTrue($found['personal/b.ics']['completed']);
		$this->assertNull($found['personal/b.ics']['due']);
	}
}
