<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Settings;

use OCA\Tables\Config\ConfigLexicon;
use OCA\Tables\Service\ConfigService;
use OCA\Tables\Settings\Admin;
use OCP\AppFramework\Services\IInitialState;
use OCP\Config\IUserConfig;
use OCP\IAppConfig;
use PHPUnit\Framework\TestCase;

class AdminTest extends TestCase {
	public function testTheFormCarriesTheStoredThreshold(): void {
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getValueInt')
			->with('tables', ConfigLexicon::ROWS_PAGING_THRESHOLD, ConfigLexicon::ROWS_PAGING_THRESHOLD_DEFAULT)
			->willReturn(750);
		$initialState = $this->createMock(IInitialState::class);
		$initialState->expects($this->once())
			->method('provideInitialState')
			->with('rowsPagingThreshold', 750);

		$admin = new Admin(new ConfigService($this->createMock(IUserConfig::class), $appConfig), $initialState);
		$form = $admin->getForm();

		$this->assertSame('tables', $form->getApp());
		$this->assertSame('admin', $form->getTemplateName());
		$this->assertSame('additional', $admin->getSection());
	}
}
