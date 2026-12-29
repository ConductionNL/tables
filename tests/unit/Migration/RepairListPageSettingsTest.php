<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Migration;

use OCA\Tables\Migration\RepairListPageSettings;
use OCA\Tables\Service\PageListService;
use OCP\Migration\IOutput;
use PHPUnit\Framework\TestCase;

class RepairListPageSettingsTest extends TestCase {
	public function testItRepairsThroughTheServiceAndReportsTheCount(): void {
		$service = $this->createMock(PageListService::class);
		$service->expects($this->once())->method('repairStoredSettings')->willReturn(3);
		$output = $this->createMock(IOutput::class);
		$output->expects($this->once())->method('info')->with('3 list pages had their list settings repaired.');

		$step = new RepairListPageSettings($service);
		$step->run($output);

		$this->assertSame('Repair the list settings of list pages', $step->getName());
	}
}
