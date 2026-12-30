<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Tables\Tests\Unit\Service;

use OCA\Tables\Controller\PageController;
use OCA\Tables\Service\AppPackageShell;
use OCP\AppFramework\Http\NotFoundResponse;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\IAppConfig;
use OCP\INavigationManager;
use PHPUnit\Framework\TestCase;

class AppPackageShellTest extends TestCase {
	public function testTheGeneratedAppOpensItsApplicationUnderItsOwnNavigationEntry(): void {
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getValueInt')->with('tables_app_crm', 'context_id')->willReturn(13);
		$page = new TemplateResponse('tables', 'main');
		$pageController = $this->createMock(PageController::class);
		$pageController->expects($this->once())->method('context')->with(13)->willReturn($page);
		$navigationManager = $this->createMock(INavigationManager::class);
		$navigationManager->expects($this->once())->method('setActiveEntry')->with('tables_app_crm');

		$this->assertSame($page, (new AppPackageShell($pageController, $appConfig, $navigationManager))->page('tables_app_crm'));
	}

	public function testAnAppWhoseImportDidNotRunHasNoPage(): void {
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getValueInt')->willReturn(0);
		$pageController = $this->createMock(PageController::class);
		$pageController->expects($this->never())->method('context');

		$response = (new AppPackageShell($pageController, $appConfig, $this->createMock(INavigationManager::class)))->page('tables_app_crm');

		$this->assertInstanceOf(NotFoundResponse::class, $response);
	}
}
