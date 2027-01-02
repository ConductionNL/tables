<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit;

use OCA\Tables\Capabilities;
use OCA\Tables\Helper\CircleHelper;
use OCA\Tables\Service\PublicFormService;
use OCP\App\IAppManager;
use OCP\IAppConfig;
use OCP\IConfig;
use PHPUnit\Framework\Attributes\DataProvider;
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

		return (new Capabilities($appManager, $this->createMock(LoggerInterface::class), $config, $circleHelper, $this->createMock(IAppConfig::class)))->getCapabilities();
	}

	public function testFeaturesAnnounceTheApplicationsRoutes(): void {
		$features = $this->capabilities()['tables']['features'];

		$this->assertContains('applications', $features);
	}

	public function testEveryColumnTypeWithACreateRouteIsListed(): void {
		$types = $this->capabilities()['tables']['column_types'];

		$this->assertContains('json', $types);
		$this->assertContains('file', $types);
	}

	public function testExistingFeaturesStayListed(): void {
		$features = $this->capabilities()['tables']['features'];

		$this->assertSame(['favorite', 'archive', 'applications', 'formats'], $features);
	}

	/**
	 * @return array<string, array{bool}>
	 */
	public static function publicFormStates(): array {
		return ['on' => [true], 'off' => [false]];
	}

	#[DataProvider('publicFormStates')]
	public function testTheCapabilitiesSayWhetherPublicFormsAreOn(bool $isOn): void {
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getValueBool')->with('tables', PublicFormService::CONFIG_KEY, false)->willReturn($isOn);
		$config = $this->createMock(IConfig::class);
		$config->method('getSystemValueString')->willReturn('35.0.0');
		$capabilities = new Capabilities($this->createMock(IAppManager::class), $this->createMock(LoggerInterface::class), $config, $this->createMock(CircleHelper::class), $appConfig);

		$this->assertSame($isOn, $capabilities->getCapabilities()['tables']['publicForms']);
	}
}
