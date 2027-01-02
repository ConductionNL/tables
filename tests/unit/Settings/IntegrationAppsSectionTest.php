<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Settings;

use OCA\Tables\Settings\Admin;
use OCA\Tables\Settings\IntegrationAppsSection;
use OCP\App\IAppManager;
use OCP\IL10N;
use OCP\IURLGenerator;
use PHPUnit\Framework\TestCase;

final class IntegrationAppsSectionTest extends TestCase {
	/**
	 * @param list<string> $enabled
	 * @param list<string> $installed
	 */
	private function section(array $enabled, array $installed): IntegrationAppsSection {
		$appManager = $this->createMock(IAppManager::class);
		$appManager->method('isEnabledForAnyone')->willReturnCallback(fn (string $appId): bool => in_array($appId, $enabled, true));
		$appManager->method('isInstalled')->willReturnCallback(fn (string $appId): bool => in_array($appId, $installed, true));
		$urlGenerator = $this->createMock(IURLGenerator::class);
		$urlGenerator->method('linkToRoute')->willReturn('/settings/apps');
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnArgument(0);
		return new IntegrationAppsSection($appManager, $urlGenerator, $l10n);
	}

	public function testListsOnlyTheAppsThatAreNotEnabled(): void {
		$missing = $this->section(['calendar', 'contacts', 'spreed'], ['calendar', 'contacts', 'spreed', 'deck'])->missingApps();

		$this->assertSame([
			['id' => 'deck', 'name' => 'Deck', 'installed' => true],
			['id' => 'maps', 'name' => 'Maps', 'installed' => false],
		], $missing);
	}

	public function testListsNothingWhenEveryAppIsEnabled(): void {
		$this->assertSame([], $this->section(IntegrationAppsSection::INTEGRATION_APPS, IntegrationAppsSection::INTEGRATION_APPS)->missingApps());
	}

	public function testRendersInTheAdditionalSectionWithTheAppsLink(): void {
		$section = $this->section([], []);
		$params = $section->getForm()->getParams();

		$this->assertSame('additional', $section->getSection());
		$this->assertSame('/settings/apps', $params['appsUrl']);
		$this->assertCount(count(IntegrationAppsSection::INTEGRATION_APPS), $params['missingApps']);
	}

	public function testComesAfterTheTablesAdminFormInTheSameSection(): void {
		$admin = (new \ReflectionClass(Admin::class))->newInstanceWithoutConstructor();
		$section = $this->section([], []);

		$this->assertSame($admin->getSection(), $section->getSection());
		$this->assertGreaterThan($admin->getPriority(), $section->getPriority());
	}
}
