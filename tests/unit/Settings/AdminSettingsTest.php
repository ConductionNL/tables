<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Settings;

use OCA\Tables\AppInfo\Application;
use OCA\Tables\Settings\AdminSection;
use OCA\Tables\Settings\AdminSettings;
use OCP\Util;
use PHPUnit\Framework\TestCase;

class AdminSettingsTest extends TestCase {
	public function testFormRendersTheAdminSettingsTemplate(): void {
		$response = (new AdminSettings())->getForm();

		$this->assertSame(Application::APP_ID, $response->getApp());
		$this->assertSame('settings-admin', $response->getTemplateName());
	}

	public function testFormLoadsTheScriptViteBuildsForTheSettingsEntry(): void {
		(new AdminSettings())->getForm();

		// vite.config.ts builds the settings-admin entry as js/tables-settings-admin.mjs
		$this->assertContains(Application::APP_ID . '/js/tables-settings-admin', Util::getScripts());
		$viteConfig = (string)file_get_contents(__DIR__ . '/../../../vite.config.ts');
		$this->assertStringContainsString("'settings-admin': path.join(__dirname, 'src', 'settings-admin.js')", $viteConfig);
	}

	public function testInfoXmlRegistersTheSettingsAndTheirSection(): void {
		$info = simplexml_load_string((string)file_get_contents(__DIR__ . '/../../../appinfo/info.xml'));

		$this->assertNotFalse($info);
		$this->assertSame(AdminSettings::class, (string)$info->settings->admin);
		$this->assertSame(AdminSection::class, (string)$info->settings->{'admin-section'});
	}

	public function testSettingsAreShownInTheTablesSection(): void {
		$this->assertSame(Application::APP_ID, (new AdminSettings())->getSection());
	}
}
