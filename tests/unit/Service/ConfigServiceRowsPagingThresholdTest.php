<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Service;

use OCA\Tables\Config\ConfigLexicon;
use OCA\Tables\Service\ConfigService;
use OCP\Config\IUserConfig;
use OCP\IAppConfig;
use PHPUnit\Framework\TestCase;

class ConfigServiceRowsPagingThresholdTest extends TestCase {
	private function serviceReading(int $stored): ConfigService {
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->expects($this->once())
			->method('getValueInt')
			->with('tables', ConfigLexicon::ROWS_PAGING_THRESHOLD, ConfigLexicon::ROWS_PAGING_THRESHOLD_DEFAULT)
			->willReturn($stored);
		return new ConfigService($this->createMock(IUserConfig::class), $appConfig);
	}

	public function testTheStoredThresholdIsReturned(): void {
		$this->assertSame(500, $this->serviceReading(500)->getRowsPagingThreshold());
	}

	public function testZeroTurnsPagingOff(): void {
		$this->assertSame(0, $this->serviceReading(0)->getRowsPagingThreshold());
	}

	public function testANegativeValueReadsAsZero(): void {
		$this->assertSame(0, $this->serviceReading(-5)->getRowsPagingThreshold());
	}
}
