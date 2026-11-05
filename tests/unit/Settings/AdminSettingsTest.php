<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Settings;

use OCA\Tables\AppInfo\Application;
use OCA\Tables\Settings\AdminSettings;
use PHPUnit\Framework\TestCase;

class AdminSettingsTest extends TestCase {
	public function testFormRendersTheAdminSettingsTemplate(): void {
		$response = (new AdminSettings())->getForm();

		$this->assertSame(Application::APP_ID, $response->getApp());
		$this->assertSame('settings-admin', $response->getTemplateName());
	}

	public function testSettingsAreShownInTheTablesSection(): void {
		$this->assertSame(Application::APP_ID, (new AdminSettings())->getSection());
	}
}
