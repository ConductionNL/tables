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
