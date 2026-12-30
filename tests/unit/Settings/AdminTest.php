<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Settings;

use OCA\Tables\Service\PublicFormService;
use OCA\Tables\Settings\Admin;
use OCP\AppFramework\Services\IInitialState;
use OCP\IAppConfig;
use PHPUnit\Framework\TestCase;

final class AdminTest extends TestCase {
	public function testTheSharingSectionGetsTheStateOfPublicForms(): void {
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getValueBool')->with('tables', PublicFormService::CONFIG_KEY, false)->willReturn(true);
		$initialState = $this->createMock(IInitialState::class);
		$initialState->expects($this->once())->method('provideInitialState')->with('publicForms', true);
		$admin = new Admin($appConfig, $initialState);

		$this->assertSame('sharing', $admin->getSection());
		$this->assertSame('settings-admin', $admin->getForm()->getTemplateName());
	}
}
