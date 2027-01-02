<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Service;

use OCA\Tables\Service\MapTileService;
use OCP\AppFramework\Http\ContentSecurityPolicy;
use OCP\IAppConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class MapTileServiceTest extends TestCase {
	private function service(string $stored): MapTileService {
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getValueString')->with('tables', 'mapTileUrl', '')->willReturn($stored);
		return new MapTileService($appConfig);
	}

	public function testWithoutATileServerNoTilesAndNoPolicyChange(): void {
		$service = $this->service('');
		$this->assertSame('', $service->tileUrl());
		$policy = $this->createMock(ContentSecurityPolicy::class);
		$policy->expects($this->never())->method('addAllowedImageDomain');
		$service->addToPolicy($policy);
	}

	public function testAHttpsTemplateIsKeptAndItsHostAllowedForImages(): void {
		$service = $this->service(' https://tiles.example.org/{z}/{x}/{y}.png ');
		$this->assertSame('https://tiles.example.org/{z}/{x}/{y}.png', $service->tileUrl());
		$policy = $this->createMock(ContentSecurityPolicy::class);
		$policy->expects($this->once())->method('addAllowedImageDomain')->with('https://tiles.example.org');
		$service->addToPolicy($policy);
	}

	public function testASubdomainPlaceholderAllowsEverySubdomain(): void {
		$policy = $this->createMock(ContentSecurityPolicy::class);
		$policy->expects($this->once())->method('addAllowedImageDomain')->with('https://*.tile.example.org');
		$this->service('https://{s}.tile.example.org/{z}/{x}/{y}.png')->addToPolicy($policy);
	}

	public static function refusedTemplates(): array {
		return [
			'plain http' => ['http://tiles.example.org/{z}/{x}/{y}.png'],
			'no placeholders' => ['https://tiles.example.org/tile.png'],
			'no y' => ['https://tiles.example.org/{z}/{x}.png'],
			'no host' => ['https:///{z}/{x}/{y}.png'],
			'a script address' => ['javascript:{z}{x}{y}'],
		];
	}

	#[DataProvider('refusedTemplates')]
	public function testATemplateThatIsNotHttpsWithPlaceholdersIsIgnored(string $stored): void {
		$this->assertSame('', $this->service($stored)->tileUrl());
	}
}
