<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit;

use OCA\Tables\Capabilities;
use OCA\Tables\Helper\CircleHelper;
use OCP\App\IAppManager;
use OCP\IConfig;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class CapabilitiesTest extends TestCase {
	private function capabilities(): array {
		$appManager = $this->createMock(IAppManager::class);
		$appManager->method('isEnabledForUser')->willReturn(true);
		$appManager->method('getAppVersion')->willReturn('2.0.0');
		$config = $this->createMock(IConfig::class);
		$config->method('getSystemValueString')->willReturn('35.0.0');
		$circleHelper = $this->createMock(CircleHelper::class);
		$circleHelper->method('isCirclesEnabled')->willReturn(false);

		return (new Capabilities($appManager, $this->createMock(LoggerInterface::class), $config, $circleHelper))->getCapabilities();
	}

	public function testFeaturesAnnounceTheApplicationsRoutes(): void {
		$features = $this->capabilities()['tables']['features'];

		$this->assertContains('applications', $features);
	}

	public function testExistingFeaturesStayListed(): void {
		$features = $this->capabilities()['tables']['features'];

		$this->assertSame(['favorite', 'archive', 'applications', 'formats'], $features);
	}
}
