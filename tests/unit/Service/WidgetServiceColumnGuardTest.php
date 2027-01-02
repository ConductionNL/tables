<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Service;

use OCA\Tables\Db\ApplicationNodeRelationMapper;
use OCA\Tables\Db\WidgetMapper;
use OCA\Tables\Errors\BadRequestError;
use OCA\Tables\Model\WidgetInput;
use OCA\Tables\Service\WidgetColumnGuard;
use OCA\Tables\Service\WidgetService;
use OCP\IDBConnection;
use PHPUnit\Framework\TestCase;

class WidgetServiceColumnGuardTest extends TestCase {
	public function testAWidgetWithAColumnOutsideItsSourceIsNotSaved(): void {
		$widgets = [new WidgetInput(null, 'stat', null, null, null, 0, 0, 4, 2, ['column' => 99], 5)];
		$widgetMapper = $this->createMock(WidgetMapper::class);
		$widgetMapper->method('findByPageIds')->willReturn([]);
		$widgetMapper->expects($this->never())->method('insert');
		$nodeRelMapper = $this->createMock(ApplicationNodeRelationMapper::class);
		$nodeRelMapper->method('filterIdsOfPageContext')->willReturn([5]);
		$guard = $this->createMock(WidgetColumnGuard::class);
		$guard->expects($this->exactly(2))->method('assertColumnsOfSources')->with($widgets)->willThrowException(new BadRequestError('not a column of its source'));
		$db = $this->createMock(IDBConnection::class);
		$db->expects($this->exactly(2))->method('rollBack');
		$db->expects($this->never())->method('commit');
		$service = new WidgetService($widgetMapper, $nodeRelMapper, $db, $guard);

		foreach ([static fn () => $service->insertAll(3, $widgets), static fn () => $service->syncPage(3, $widgets)] as $write) {
			try {
				$write();
				$this->fail('the write was not refused');
			} catch (BadRequestError $e) {
				$this->assertSame('not a column of its source', $e->getMessage());
			}
		}
	}
}
